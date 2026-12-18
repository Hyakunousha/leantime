<?php

namespace Leantime\Plugins\GithubPr\Controllers;

use Illuminate\Cache\RateLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Leantime\Core\Configuration\Environment;
use Leantime\Domain\Api\Services\Api as CoreApiService;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Auth\Services\Auth as CoreAuthService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Plugins\GithubPr\Repositories\BranchRepository;
use Leantime\Plugins\GithubPr\Repositories\PrRepository;
use Leantime\Plugins\GithubPr\Repositories\ProjectRepoRepository;
use Leantime\Plugins\GithubPr\Repositories\TicketRepoRepository;
use Leantime\Plugins\GithubPr\Services\GithubAppConfig;
use Leantime\Plugins\GithubPr\Services\ReferenceParser;
use Leantime\Plugins\GithubPr\Services\RepoResolver;
use Leantime\Plugins\GithubPr\Services\TicketStatusService;

/**
 * Authenticated JSON API endpoint (`GET /api/githubpr/tickets/{ticketId}/prs`)
 * consumed by the Leantime MCP gateway (`get_ticket_prs`) and external tools.
 *
 * Authenticates legacy `x-api-key` keys (`lt_*`), Leantime 3.18+ Personal Access
 * Tokens (`Authorization: Bearer <token>` or `x-api-key`), and 2FA-verified browser
 * sessions, enforcing the same failed-auth rate limit as core AuthCheck.
 */
class Api
{
    public function __construct(
        private readonly GithubAppConfig $config,
        private readonly TicketStatusService $statusService,
        private readonly ProjectRepoRepository $projectRepoRepo,
        private readonly TicketRepoRepository $ticketRepoRepo,
        private readonly PrRepository $prRepo,
        private readonly BranchRepository $branchRepo,
        private readonly ProjectService $projectService,
    ) {}

    /**
     * Extract unique non-empty API credential candidates from `x-api-key` and `Authorization` headers.
     *
     * @return array<int, string>
     */
    public static function extractCredentialCandidates(
        string $apiKeyHeader,
        string $authorizationHeader,
        ?string $bearerToken = null,
    ): array {
        $candidates = [];

        $add = static function (string $value) use (&$candidates): void {
            $trimmed = trim($value);
            if ($trimmed !== '' && ! in_array($trimmed, $candidates, true)) {
                $candidates[] = $trimmed;
            }
        };

        $add($apiKeyHeader);

        if ($bearerToken !== null) {
            $add($bearerToken);
        }

        $trimmedAuth = trim($authorizationHeader);
        if (preg_match('/^Bearer\s+(.+)$/i', $trimmedAuth, $m)) {
            $add($m[1]);
        }

        return $candidates;
    }

    public function ticketPrs(Request $request, int $ticketId): JsonResponse
    {
        $authResult = $this->authenticateRequest($request);
        if ($authResult instanceof JsonResponse) {
            return $authResult;
        }

        $userId = $authResult['id'];
        $role = $authResult['role'];

        $ticket = $this->statusService->findTicket($ticketId);
        if ($ticket === null) {
            return response()->json(['error' => 'Ticket not found'], 404);
        }

        if (! Roles::seesAllProjects($role) && ! $this->projectService->isUserAssignedToProject($userId, $ticket['projectId'])) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $boundRepos = $this->projectRepoRepo->getByProject($ticket['projectId']);
        $projectDefaultRepo = $boundRepos[0] ?? null;
        $isMultiRepo = count($boundRepos) > 1;
        $repoLabelMap = RepoResolver::buildRepoLabelMap($boundRepos);

        $explicitRepo = $this->ticketRepoRepo->getRepoForTicket($ticketId);
        $prs = $this->prRepo->getByTicket($ticketId);
        $branches = $this->branchRepo->getActiveByTicket($ticketId);

        $resolution = RepoResolver::resolveTargetRepo(
            $boundRepos,
            $explicitRepo,
            $prs,
            $branches,
            $ticket['headline'],
            $ticket['tags']
        );
        $targetRepo = $resolution['repo'];
        $targetRepoName = $targetRepo !== null ? (string) $targetRepo['repo_full_name'] : null;
        $targetRepoBase = $targetRepo !== null ? (string) $targetRepo['default_branch'] : null;
        $targetRepoLabel = $targetRepo !== null ? RepoResolver::resolveLabel($targetRepo) : null;

        $branchTemplate = (string) ($projectDefaultRepo['branch_template'] ?? ReferenceParser::DEFAULT_BRANCH_TEMPLATE);
        $ticketType = $ticket['type'];
        $suggestedBranch = ReferenceParser::buildBranchName($ticketId, $ticket['headline'], $branchTemplate, $ticketType);

        $branchesByRepo = RepoResolver::indexBranchesByRepo($branches);
        $targetBranchRow = $targetRepoName !== null ? ($branchesByRepo[strtolower($targetRepoName)][0] ?? null) : null;
        $effectiveHeadBranch = $targetBranchRow !== null ? (string) $targetBranchRow['branch_name'] : $suggestedBranch;
        $effectiveBaseBranch = $targetBranchRow !== null && trim((string) ($targetBranchRow['base_branch'] ?? '')) !== ''
            ? (string) $targetBranchRow['base_branch']
            : ($targetRepoBase ?? 'main');

        $aiPrompt = $targetRepoName !== null
            ? ReferenceParser::buildAiWorkPrompt(
                $ticketId,
                $targetRepoName,
                $effectiveBaseBranch,
                $effectiveHeadBranch,
                $this->config->getAppBaseUrl(),
                $ticketType,
                $ticket['headline']
            )
            : null;

        $prsWithLabels = array_map(
            static fn (array $pr): array => array_merge($pr, [
                'repo_label' => RepoResolver::lookupRepoLabel($repoLabelMap, (string) ($pr['repo_full_name'] ?? '')),
            ]),
            $prs
        );

        $branchesWithLabels = array_map(
            static fn (array $branch): array => array_merge($branch, [
                'repo_label' => RepoResolver::lookupRepoLabel($repoLabelMap, (string) ($branch['repo_full_name'] ?? '')),
            ]),
            $branches
        );

        return response()->json([
            'ticket_id' => $ticketId,
            'ticket_type' => $ticketType,
            'task_url' => ReferenceParser::buildTaskUrl($ticketId, $this->config->getAppBaseUrl()),
            'project_id' => $ticket['projectId'],
            'is_multi_repo' => $isMultiRepo,
            'target_repo' => $targetRepoName,
            'target_repo_label' => $targetRepoLabel,
            'target_repo_source' => $resolution['source'],
            'target_branch' => $targetRepoBase,
            // `default_repo` / `default_branch` resolve to the ticket's target repo so existing MCP consumers automatically target the right repo.
            'default_repo' => $targetRepoName,
            'default_branch' => $targetRepoBase,
            'project_default_repo' => $projectDefaultRepo !== null ? (string) $projectDefaultRepo['repo_full_name'] : null,
            'project_default_branch' => $projectDefaultRepo !== null ? (string) $projectDefaultRepo['default_branch'] : null,
            'suggested_branch' => $suggestedBranch,
            'suggested_pr_title' => ReferenceParser::buildPrTitle($ticketId, $ticket['headline'], $ticketType),
            'suggested_pr_body' => ReferenceParser::buildPrBody($ticketId, $ticketType, $this->config->getAppBaseUrl()),
            'ai_prompt' => $aiPrompt,
            'bound_repos' => array_map(
                static fn (array $r): array => [
                    'repo_full_name' => (string) $r['repo_full_name'],
                    'label' => RepoResolver::resolveLabel($r),
                    'match_tags' => (string) ($r['match_tags'] ?? ''),
                    'default_branch' => (string) $r['default_branch'],
                    'is_default' => (bool) $r['is_default'],
                    'is_target' => $targetRepoName !== null && strcasecmp((string) $r['repo_full_name'], $targetRepoName) === 0,
                ],
                $boundRepos
            ),
            'prs' => $prsWithLabels,
            'branches' => $branchesWithLabels,
        ]);
    }

    /**
     * Authenticate via explicit API key / Personal Access Token (priority when headers are present)
     * or an active 2FA-satisfied browser session.
     *
     * @return array{id: int, role: string}|JsonResponse
     */
    private function authenticateRequest(Request $request): array|JsonResponse
    {
        $apiKeyHeader = (string) ($request->headers->get('x-api-key') ?? '');
        $authHeader = $this->readAuthorizationHeader($request);
        $bearer = method_exists($request, 'getBearerToken')
            ? $request->getBearerToken()
            : $request->bearerToken();

        $presentedHeader = $request->headers->has('x-api-key') || $authHeader !== '' || ! empty($bearer);
        $candidates = self::extractCredentialCandidates($apiKeyHeader, $authHeader, is_string($bearer) ? $bearer : null);

        if ($presentedHeader) {
            $failedKey = 'api-auth-failures:'.(string) $request->getClientIp();
            $envConfig = app(Environment::class);
            $limit = (int) ($envConfig->ratelimitAuth ?? 20);
            $limiter = app(RateLimiter::class);

            if ($limiter->tooManyAttempts($failedKey, $limit)) {
                return response()->json(['error' => 'Too many failed authentication attempts. Try again later.'], 429);
            }

            foreach ($candidates as $token) {
                $authUser = $this->resolveUserFromToken($token);
                if ($authUser !== null) {
                    return $authUser;
                }
            }

            $limiter->hit($failedKey, 60);

            return response()->json(['error' => 'Invalid API Key'], 401);
        }

        // No explicit API credential header: match core AuthCheck::authenticateApi() by honouring
        // the stateful web session only for same-origin XHR calls whose 2FA has been satisfied.
        if (! $request->ajax()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $sessionUserId = (int) session('userdata.id');
        if ($sessionUserId <= 0) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $twoFaSatisfied = ! session('userdata.twoFAEnabled') || (bool) session('userdata.twoFAVerified');
        if (! $twoFaSatisfied) {
            return response()->json(['error' => 'Two-factor authentication required'], 401);
        }

        return [
            'id' => $sessionUserId,
            'role' => (string) session('userdata.role'),
        ];
    }

    /**
     * Validate a credential against both legacy Leantime API keys (`lt_*`) and Personal Access Tokens
     * without mutating persistent cookie sessions (StartSession does not mark `/api/githubpr/*` as token-only).
     *
     * @return array{id: int, role: string}|null
     */
    private function resolveUserFromToken(string $token): ?array
    {
        $coreApiService = app(CoreApiService::class);
        $hadSession = session()->has('userdata');
        $previousUserdata = $hadSession ? session()->get('userdata') : null;

        try {
            $apiUser = $coreApiService->getAPIKeyUser($token);
        } finally {
            // CoreApiService::getAPIKeyUser() populates session('userdata') as a side effect;
            // restore previous state so stateless API calls never leak or persist a cookie session.
            if ($hadSession) {
                session(['userdata' => $previousUserdata]);
            } else {
                session()->forget('userdata');
            }
        }

        if (is_array($apiUser) && ! empty($apiUser['id'])) {
            return [
                'id' => (int) $apiUser['id'],
                'role' => self::resolveRoleName($apiUser['role'] ?? ''),
            ];
        }

        $coreAuthService = app(CoreAuthService::class);
        if (method_exists($coreAuthService, 'getUserByToken')) {
            $patUser = $coreAuthService->getUserByToken($token);
            if (is_array($patUser) && ! empty($patUser['id'])) {
                return [
                    'id' => (int) $patUser['id'],
                    'role' => self::resolveRoleName($patUser['role'] ?? ''),
                ];
            }
        }

        return null;
    }

    /**
     * Convert a numeric role key (`50`) or string role name (`owner`) into Leantime's canonical role name.
     */
    private static function resolveRoleName(mixed $rawRole): string
    {
        if (is_int($rawRole) || (is_string($rawRole) && ctype_digit($rawRole))) {
            $resolved = Roles::getRoleString((int) $rawRole);
            if (is_string($resolved) && $resolved !== '') {
                return $resolved;
            }
        }

        return is_string($rawRole) ? trim($rawRole) : '';
    }

    private function readAuthorizationHeader(Request $request): string
    {
        foreach (['Authorization', 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            $value = trim((string) ($request->headers->get($key) ?? $request->server->get($key) ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }
}
