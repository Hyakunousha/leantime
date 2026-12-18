<?php

namespace Leantime\Plugins\GithubPr\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Plugins\GithubPr\Repositories\BranchRepository;
use Leantime\Plugins\GithubPr\Repositories\PrRepository;
use Leantime\Plugins\GithubPr\Repositories\ProjectRepoRepository;
use Leantime\Plugins\GithubPr\Repositories\TicketRepoRepository;
use Leantime\Plugins\GithubPr\Repositories\UserTokenRepository;
use Leantime\Plugins\GithubPr\Services\GithubAppConfig;
use Leantime\Plugins\GithubPr\Services\GithubUserClient;
use Leantime\Plugins\GithubPr\Services\PrSyncService;
use Leantime\Plugins\GithubPr\Services\ReferenceParser;
use Leantime\Plugins\GithubPr\Services\RepoResolver;
use Leantime\Plugins\GithubPr\Services\TicketStatusService;
use RuntimeException;

/**
 * HTMX controller serving the Task Detail Page GitHub Development panel.
 *
 * Read/sync operations use the Organization GitHub App token.
 * Write operations (Create Branch, Merge PR, Draft/Ready, Close PR) ALWAYS use the
 * acting user's own GitHub OAuth token so GitHub enforces real repository permissions.
 */
class TicketPanel
{
    public function __construct(
        private readonly GithubAppConfig $config,
        private readonly ProjectRepoRepository $projectRepoRepo,
        private readonly TicketRepoRepository $ticketRepoRepo,
        private readonly BranchRepository $branchRepo,
        private readonly PrRepository $prRepo,
        private readonly UserTokenRepository $userTokenRepo,
        private readonly GithubUserClient $userClient,
        private readonly PrSyncService $syncService,
        private readonly TicketStatusService $statusService,
        private readonly ProjectService $projectService,
    ) {}

    public function show(int $ticketId): Response
    {
        return $this->renderPanelResponse($ticketId);
    }

    /**
     * Persist (or reset to auto-detection) the active target repository for a ticket.
     */
    public function setTargetRepo(Request $request, int $ticketId): Response
    {
        $ticket = $this->authorizeTicket($ticketId);
        if ($ticket === null || ! $this->canEditTicketMetadata()) {
            return new Response('Forbidden', 403);
        }

        $repo = trim((string) $request->input('repo_full_name', ''));
        $userId = (int) session('userdata.id');

        if ($repo === '' || $repo === '__auto__') {
            $this->ticketRepoRepo->clearRepoForTicket($ticketId);

            return $this->renderPanelResponse($ticketId, 'Target repository reset to automatic detection.', 'success');
        }

        $binding = $this->projectRepoRepo->findByProjectAndRepo($ticket['projectId'], $repo);
        if ($binding === null) {
            return $this->renderPanelResponse($ticketId, 'Selected repository is not bound to this project.', 'error');
        }

        $this->ticketRepoRepo->setRepoForTicket($ticketId, $repo, $userId);
        $label = RepoResolver::resolveLabel($binding);

        return $this->renderPanelResponse(
            $ticketId,
            sprintf('Target repository set to %s (%s).', $label, $repo),
            'success'
        );
    }

    public function createBranch(Request $request, int $ticketId): Response
    {
        $ticket = $this->authorizeTicket($ticketId);
        if ($ticket === null) {
            return new Response('Forbidden', 403);
        }

        $userId = (int) session('userdata.id');
        $repo = trim((string) $request->input('branch_repo', ''));
        $baseBranch = trim((string) $request->input('branch_base', 'main')) ?: 'main';
        $branchName = trim((string) $request->input('branch_name', ''));

        $binding = $this->projectRepoRepo->findByProjectAndRepo($ticket['projectId'], $repo);
        if ($binding === null) {
            return $this->renderPanelResponse($ticketId, 'Selected repository is not bound to this project.', 'error');
        }

        if (! ReferenceParser::isValidBranchName($baseBranch)) {
            return $this->renderPanelResponse($ticketId, 'Invalid base branch name. Use letters, numbers, -, _, /, or . only.', 'error');
        }

        if (! ReferenceParser::isValidBranchName($branchName)) {
            return $this->renderPanelResponse($ticketId, 'Invalid branch name. Use letters, numbers, -, _, /, or . only.', 'error');
        }

        try {
            $this->userClient->createBranch($userId, $repo, $baseBranch, $branchName);
            $this->branchRepo->upsert($ticketId, $repo, $branchName, $baseBranch, $userId);
            if ($this->ticketRepoRepo->getRepoForTicket($ticketId) !== null) {
                $this->ticketRepoRepo->setRepoForTicket($ticketId, $repo, $userId);
            }

            return $this->renderPanelResponse(
                $ticketId,
                sprintf('Created remote branch "%s" from "%s" in %s.', $branchName, $baseBranch, $repo),
                'success'
            );
        } catch (RuntimeException $e) {
            return $this->renderPanelResponse($ticketId, 'Create branch failed: '.$e->getMessage(), 'error');
        }
    }

    public function createPr(Request $request, int $ticketId): Response
    {
        $ticket = $this->authorizeTicket($ticketId);
        if ($ticket === null) {
            return new Response('Forbidden', 403);
        }

        $userId = (int) session('userdata.id');
        $repo = trim((string) $request->input('pr_repo', ''));
        $headBranch = trim((string) $request->input('pr_head', ''));
        $baseBranch = trim((string) $request->input('pr_base', 'main')) ?: 'main';
        $title = trim((string) $request->input('pr_title', ''));
        $body = trim((string) $request->input('pr_body', ''));
        $draft = $request->boolean('pr_draft');

        $binding = $this->projectRepoRepo->findByProjectAndRepo($ticket['projectId'], $repo);
        if ($binding === null) {
            return $this->renderPanelResponse($ticketId, 'Selected repository is not bound to this project.', 'error');
        }

        if (! ReferenceParser::isValidBranchName($headBranch)) {
            return $this->renderPanelResponse($ticketId, 'Invalid source (head) branch name. Use letters, numbers, -, _, /, or . only.', 'error');
        }

        if (! ReferenceParser::isValidBranchName($baseBranch)) {
            return $this->renderPanelResponse($ticketId, 'Invalid base branch name. Use letters, numbers, -, _, /, or . only.', 'error');
        }

        if ($title === '') {
            $title = ReferenceParser::buildPrTitle($ticketId, $ticket['headline'], $ticket['type']);
        }

        if ($body === '') {
            $body = ReferenceParser::buildPrBody($ticketId, $ticket['type'], $this->config->getAppBaseUrl());
        }

        try {
            $created = $this->userClient->createPullRequest($userId, $repo, $title, $headBranch, $baseBranch, $body, $draft);
            $prNumber = (int) ($created['number'] ?? 0);

            if ($prNumber > 0) {
                $snapshot = $this->config->isAppConfigured()
                    ? $this->syncService->linkPullRequestToTicket($ticketId, $repo, $prNumber)
                    : [
                        'repo_full_name' => $repo,
                        'pr_number' => $prNumber,
                        'title' => (string) ($created['title'] ?? $title),
                        'url' => (string) ($created['html_url'] ?? ''),
                        'head_branch' => $headBranch,
                        'base_branch' => $baseBranch,
                        'state' => $draft ? 'draft' : 'open',
                        'review_state' => 'pending',
                        'reviewers' => [],
                        'ci_state' => 'unknown',
                        'ci_url' => null,
                        'mergeable' => null,
                        'mergeable_state' => null,
                        'additions' => 0,
                        'deletions' => 0,
                        'changed_files' => 0,
                        'author_login' => isset($created['user']['login']) ? (string) $created['user']['login'] : null,
                    ];

                if (! $this->config->isAppConfigured()) {
                    $this->prRepo->upsertForTicket($ticketId, $snapshot);
                }

                $this->branchRepo->upsert($ticketId, $repo, $headBranch, $baseBranch, $userId);
                if ($this->ticketRepoRepo->getRepoForTicket($ticketId) !== null) {
                    $this->ticketRepoRepo->setRepoForTicket($ticketId, $repo, $userId);
                }
                $this->statusService->handlePrLifecycleEvent($ticketId, $repo, $draft ? 'opened' : 'ready_for_review', $snapshot);
            }

            return $this->renderPanelResponse(
                $ticketId,
                sprintf('Created %sPR %s#%d.', $draft ? 'Draft ' : '', $repo, $prNumber),
                'success'
            );
        } catch (RuntimeException $e) {
            return $this->renderPanelResponse($ticketId, 'Create PR failed: '.$e->getMessage(), 'error');
        }
    }

    public function linkPr(Request $request, int $ticketId): Response
    {
        $ticket = $this->authorizeTicket($ticketId);
        if ($ticket === null) {
            return new Response('Forbidden', 403);
        }

        if (! $this->config->isAppConfigured()) {
            return $this->renderPanelResponse($ticketId, 'GitHub App is not configured yet. Ask an admin to set GITHUB_PR_* env vars.', 'error');
        }

        $input = trim((string) $request->input('pr_url', ''));
        $parsed = ReferenceParser::parsePrUrl($input);

        if ($parsed === null) {
            return $this->renderPanelResponse($ticketId, 'Please enter a valid GitHub PR URL (e.g. https://github.com/Hyakunousha/h-musubi/pull/123).', 'error');
        }

        try {
            $this->syncService->linkPullRequestToTicket($ticketId, $parsed['repo'], $parsed['number']);

            return $this->renderPanelResponse($ticketId, sprintf('Linked %s#%d.', $parsed['repo'], $parsed['number']), 'success');
        } catch (RuntimeException $e) {
            return $this->renderPanelResponse($ticketId, 'Failed to fetch PR from GitHub: '.$e->getMessage(), 'error');
        }
    }

    public function refreshPr(int $ticketId, int $prRowId): Response
    {
        $ticket = $this->authorizeTicket($ticketId);
        if ($ticket === null) {
            return new Response('Forbidden', 403);
        }

        $row = $this->prRepo->findById($prRowId);
        if ($row === null || $row['ticket_id'] !== $ticketId) {
            return $this->renderPanelResponse($ticketId, 'Linked PR not found.', 'error');
        }

        if (! $this->config->isAppConfigured()) {
            return $this->renderPanelResponse($ticketId, 'GitHub App is not configured.', 'error');
        }

        $userId = (int) session('userdata.id');
        $this->userClient->forgetRepoPermissionCache($userId, (string) $row['repo_full_name']);

        try {
            $this->syncService->refreshPullRequest((string) $row['repo_full_name'], (int) $row['pr_number']);

            return $this->renderPanelResponse($ticketId, sprintf('Refreshed %s#%d.', $row['repo_full_name'], $row['pr_number']), 'success');
        } catch (RuntimeException $e) {
            return $this->renderPanelResponse($ticketId, 'Refresh failed: '.$e->getMessage(), 'error');
        }
    }

    public function mergePr(Request $request, int $ticketId, int $prRowId): Response
    {
        $ticket = $this->authorizeTicket($ticketId);
        if ($ticket === null) {
            return new Response('Forbidden', 403);
        }

        $row = $this->prRepo->findById($prRowId);
        if ($row === null || $row['ticket_id'] !== $ticketId) {
            return $this->renderPanelResponse($ticketId, 'Linked PR not found.', 'error');
        }

        $userId = (int) session('userdata.id');
        $repo = (string) $row['repo_full_name'];
        $prNumber = (int) $row['pr_number'];
        $mergeMethod = (string) $request->input('merge_method', 'squash');

        try {
            $this->userClient->mergePullRequest($userId, $repo, $prNumber, $mergeMethod);

            if ($this->config->isAppConfigured()) {
                $snapshot = $this->syncService->refreshPullRequest($repo, $prNumber);
                $this->statusService->handlePrLifecycleEvent($ticketId, $repo, 'merged', $snapshot);
            }

            return $this->renderPanelResponse($ticketId, sprintf('Merged %s#%d (%s).', $repo, $prNumber, $mergeMethod), 'success');
        } catch (RuntimeException $e) {
            return $this->renderPanelResponse($ticketId, 'Merge failed: '.$e->getMessage(), 'error');
        }
    }

    public function toggleDraft(Request $request, int $ticketId, int $prRowId): Response
    {
        $ticket = $this->authorizeTicket($ticketId);
        if ($ticket === null) {
            return new Response('Forbidden', 403);
        }

        $row = $this->prRepo->findById($prRowId);
        if ($row === null || $row['ticket_id'] !== $ticketId) {
            return $this->renderPanelResponse($ticketId, 'Linked PR not found.', 'error');
        }

        $userId = (int) session('userdata.id');
        $repo = (string) $row['repo_full_name'];
        $prNumber = (int) $row['pr_number'];
        $targetDraft = $request->boolean('draft');

        try {
            $this->userClient->setDraftState($userId, $repo, $prNumber, $targetDraft);

            if ($this->config->isAppConfigured()) {
                $snapshot = $this->syncService->refreshPullRequest($repo, $prNumber);
                if (! $targetDraft) {
                    $this->statusService->handlePrLifecycleEvent($ticketId, $repo, 'ready_for_review', $snapshot);
                }
            }

            $label = $targetDraft ? 'converted to Draft' : 'marked Ready for Review';

            return $this->renderPanelResponse($ticketId, sprintf('%s#%d %s.', $repo, $prNumber, $label), 'success');
        } catch (RuntimeException $e) {
            return $this->renderPanelResponse($ticketId, 'Failed to update draft state: '.$e->getMessage(), 'error');
        }
    }

    public function closePr(int $ticketId, int $prRowId): Response
    {
        $ticket = $this->authorizeTicket($ticketId);
        if ($ticket === null) {
            return new Response('Forbidden', 403);
        }

        $row = $this->prRepo->findById($prRowId);
        if ($row === null || $row['ticket_id'] !== $ticketId) {
            return $this->renderPanelResponse($ticketId, 'Linked PR not found.', 'error');
        }

        $userId = (int) session('userdata.id');
        $repo = (string) $row['repo_full_name'];
        $prNumber = (int) $row['pr_number'];

        try {
            $this->userClient->setPullRequestState($userId, $repo, $prNumber, 'closed');

            if ($this->config->isAppConfigured()) {
                $this->syncService->refreshPullRequest($repo, $prNumber);
            }

            return $this->renderPanelResponse($ticketId, sprintf('Closed %s#%d.', $repo, $prNumber), 'success');
        } catch (RuntimeException $e) {
            return $this->renderPanelResponse($ticketId, 'Failed to close PR: '.$e->getMessage(), 'error');
        }
    }

    public function unlinkPr(int $ticketId, int $prRowId): Response
    {
        $ticket = $this->authorizeTicket($ticketId);
        if ($ticket === null) {
            return new Response('Forbidden', 403);
        }

        $row = $this->prRepo->findById($prRowId);
        $this->prRepo->unlink($ticketId, $prRowId);

        if ($row !== null && (int) $row['ticket_id'] === $ticketId) {
            $headBranch = trim((string) ($row['head_branch'] ?? ''));
            $repo = trim((string) ($row['repo_full_name'] ?? ''));
            if ($headBranch !== '' && $repo !== '') {
                $branchTicketIds = ReferenceParser::extractTicketIds($headBranch);
                if ($branchTicketIds !== [] && ! in_array($ticketId, $branchTicketIds, true)) {
                    $this->branchRepo->reassignIfOwnedByTicket($ticketId, $repo, $headBranch, $branchTicketIds[0]);
                }
            }
        }

        return $this->renderPanelResponse($ticketId, 'PR unlinked from task.', 'success');
    }

    /**
     * Build the shared view data array (also called by the `beforeEndRightColumn` hook).
     *
     * @return array<string, mixed>
     */
    public function buildPanelViewData(int $ticketId, ?string $flashMessage = null, string $flashType = 'info'): array
    {
        $ticket = $this->statusService->findTicket($ticketId);
        if ($ticket === null) {
            return [
                'ticket' => null,
                'projectRepos' => [],
                'defaultRepo' => null,
                'targetRepo' => null,
                'targetRepoSource' => 'none',
                'isMultiRepo' => false,
                'branches' => [],
                'prs' => [],
                'createPrUrl' => null,
                'searchPrsUrl' => null,
                'aiPrompt' => null,
                'gitCmd' => '',
                'hasTargetBranch' => false,
                'suggestedBranch' => '',
                'activeHeadDefault' => '',
                'activeBaseBranch' => 'main',
                'defaultPrTitle' => '',
                'defaultPrBody' => '',
                'isAppConfigured' => $this->config->isAppConfigured(),
                'isOAuthConfigured' => $this->userClient->isOAuthConfigured(),
                'userGithub' => null,
                'canCreateBranch' => false,
                'canPinTargetRepo' => false,
                'flashMessage' => $flashMessage,
                'flashType' => $flashType,
            ];
        }

        $userId = (int) session('userdata.id');
        $userGithub = $userId > 0 ? $this->userTokenRepo->getConnectionSummary($userId) : null;
        $isUserConnected = $userGithub !== null;

        $projectRepos = $this->projectRepoRepo->getByProject($ticket['projectId']);
        $defaultRepo = $projectRepos[0] ?? null;
        $isMultiRepo = count($projectRepos) > 1;
        $repoLabelMap = RepoResolver::buildRepoLabelMap($projectRepos);
        $explicitRepo = $this->ticketRepoRepo->getRepoForTicket($ticketId);
        $branches = $this->branchRepo->getActiveByTicket($ticketId);
        $prs = $this->prRepo->getByTicket($ticketId);

        $resolution = RepoResolver::resolveTargetRepo(
            $projectRepos,
            $explicitRepo,
            $prs,
            $branches,
            $ticket['headline'],
            $ticket['tags']
        );
        $targetRepo = $resolution['repo'];
        $targetRepoSource = $resolution['source'];

        // Fetch cached user permissions once per distinct repository in this ticket view.
        $repoPermMap = [];
        if ($isUserConnected && $userId > 0) {
            $distinctRepos = [];
            foreach ($projectRepos as $r) {
                $distinctRepos[(string) $r['repo_full_name']] = true;
            }
            foreach ($prs as $pr) {
                $distinctRepos[(string) $pr['repo_full_name']] = true;
            }
            foreach (array_keys($distinctRepos) as $repoName) {
                $repoPermMap[$repoName] = $this->userClient->getUserRepoPermissions($userId, $repoName);
            }
        }

        $prBranchKeys = [];
        foreach ($prs as &$pr) {
            $repoName = (string) $pr['repo_full_name'];
            $perms = $repoPermMap[$repoName] ?? ['can_push' => false, 'can_merge' => false, 'accessible' => false];
            $pr['_can_write'] = $isUserConnected && ! empty($perms['can_push']);
            $pr['_merge_guard'] = GithubUserClient::evaluateMergeGuard($isUserConnected, $perms, $pr);
            $pr['_repo_label'] = RepoResolver::lookupRepoLabel($repoLabelMap, $repoName);

            if (($pr['state'] ?? '') !== 'closed') {
                $prBranchKeys[strtolower($repoName).'|'.(string) ($pr['head_branch'] ?? '')] = true;
            }
        }
        unset($pr);

        $canCreateBranch = false;
        if ($isUserConnected && $defaultRepo !== null) {
            foreach ($projectRepos as $r) {
                $perms = $repoPermMap[(string) $r['repo_full_name']] ?? [];
                if (! empty($perms['can_push'])) {
                    $canCreateBranch = true;
                    break;
                }
            }
        }

        $branchTemplate = (string) ($defaultRepo['branch_template'] ?? ReferenceParser::DEFAULT_BRANCH_TEMPLATE);
        $suggestedBranch = ReferenceParser::buildBranchName($ticketId, $ticket['headline'], $branchTemplate, $ticket['type']);
        $defaultPrTitle = ReferenceParser::buildPrTitle($ticketId, $ticket['headline'], $ticket['type']);
        $defaultPrBody = ReferenceParser::buildPrBody($ticketId, $ticket['type'], $this->config->getAppBaseUrl());

        $branchesByRepo = RepoResolver::indexBranchesByRepo($branches);

        foreach ($projectRepos as &$r) {
            $rName = (string) $r['repo_full_name'];
            $rKey = strtolower($rName);
            $repoBranches = $branchesByRepo[$rKey] ?? [];
            $r['_display_label'] = RepoResolver::resolveLabel($r);
            $r['_active_branch'] = $repoBranches !== [] ? (string) $repoBranches[0]['branch_name'] : $suggestedBranch;
            $r['_active_base'] = ($repoBranches !== [] && trim((string) ($repoBranches[0]['base_branch'] ?? '')) !== '')
                ? (string) $repoBranches[0]['base_branch']
                : (string) $r['default_branch'];
            $r['_can_push'] = $isUserConnected && ! empty(($repoPermMap[$rName] ?? [])['can_push']);
        }
        unset($r);

        foreach ($branches as &$branch) {
            $bRepo = (string) ($branch['repo_full_name'] ?? '');
            $bName = (string) ($branch['branch_name'] ?? '');
            $bBase = trim((string) ($branch['base_branch'] ?? 'main')) ?: 'main';
            $branch['_repo_label'] = RepoResolver::lookupRepoLabel($repoLabelMap, $bRepo);
            $branch['_git_cmd'] = ReferenceParser::buildGitCheckoutCommand($bName, $bName, $bBase);
            $branch['_has_pr'] = isset($prBranchKeys[strtolower($bRepo).'|'.$bName]);
            $branch['_create_pr_url'] = ReferenceParser::buildCreatePrUrl(
                $bRepo,
                $bBase,
                $bName,
                $ticketId,
                $ticket['headline'],
                $this->config->getAppBaseUrl(),
                $this->config->getGithubWebBaseUrl(),
                $ticket['type']
            );
        }
        unset($branch);

        $createPrUrl = null;
        $searchPrsUrl = null;
        $aiPrompt = null;
        $gitCmd = '';
        $hasTargetBranch = false;
        $activeHeadDefault = $suggestedBranch;
        $activeBaseBranch = $targetRepo !== null ? (string) $targetRepo['default_branch'] : 'main';

        if ($targetRepo !== null) {
            $targetRepoName = (string) $targetRepo['repo_full_name'];
            $targetKey = strtolower($targetRepoName);
            $targetBranchRow = $branchesByRepo[$targetKey][0] ?? null;
            $hasTargetBranch = $targetBranchRow !== null;
            $activeHeadBranch = $targetBranchRow !== null ? (string) $targetBranchRow['branch_name'] : null;
            $activeBase = $targetBranchRow !== null && trim((string) ($targetBranchRow['base_branch'] ?? '')) !== ''
                ? (string) $targetBranchRow['base_branch']
                : (string) $targetRepo['default_branch'];

            $activeHeadDefault = $activeHeadBranch ?? $suggestedBranch;
            $activeBaseBranch = $activeBase;
            $gitCmd = ReferenceParser::buildGitCheckoutCommand($activeHeadBranch, $suggestedBranch, $activeBase);

            $createPrUrl = ReferenceParser::buildCreatePrUrl(
                $targetRepoName,
                $activeBase,
                $activeHeadBranch,
                $ticketId,
                $ticket['headline'],
                $this->config->getAppBaseUrl(),
                $this->config->getGithubWebBaseUrl(),
                $ticket['type']
            );

            $sharedOwner = $isMultiRepo ? RepoResolver::resolveSharedOwner($projectRepos) : null;
            $searchPrsUrl = $sharedOwner !== null
                ? ReferenceParser::buildOrgSearchPrsUrl($sharedOwner, $ticketId, $this->config->getGithubWebBaseUrl())
                : ReferenceParser::buildSearchPrsUrl($targetRepoName, $ticketId, $this->config->getGithubWebBaseUrl());

            $aiPrompt = ReferenceParser::buildAiWorkPrompt(
                $ticketId,
                $targetRepoName,
                $activeBase,
                $activeHeadDefault,
                $this->config->getAppBaseUrl(),
                $ticket['type'],
                $ticket['headline']
            );
        }

        return [
            'ticket' => $ticket,
            'projectRepos' => $projectRepos,
            'defaultRepo' => $defaultRepo,
            'targetRepo' => $targetRepo,
            'targetRepoSource' => $targetRepoSource,
            'isMultiRepo' => $isMultiRepo,
            'branches' => $branches,
            'prs' => $prs,
            'createPrUrl' => $createPrUrl,
            'searchPrsUrl' => $searchPrsUrl,
            'aiPrompt' => $aiPrompt,
            'gitCmd' => $gitCmd,
            'hasTargetBranch' => $hasTargetBranch,
            'suggestedBranch' => $suggestedBranch,
            'activeHeadDefault' => $activeHeadDefault,
            'activeBaseBranch' => $activeBaseBranch,
            'defaultPrTitle' => $defaultPrTitle,
            'defaultPrBody' => $defaultPrBody,
            'isAppConfigured' => $this->config->isAppConfigured(),
            'isOAuthConfigured' => $this->userClient->isOAuthConfigured(),
            'userGithub' => $userGithub,
            'canCreateBranch' => $canCreateBranch,
            'canPinTargetRepo' => $this->canEditTicketMetadata(),
            'flashMessage' => $flashMessage,
            'flashType' => $flashType,
        ];
    }

    private function renderPanelResponse(int $ticketId, ?string $flashMessage = null, string $flashType = 'info'): Response
    {
        if ($this->authorizeTicket($ticketId) === null) {
            return new Response('Forbidden', 403);
        }

        $data = $this->buildPanelViewData($ticketId, $flashMessage, $flashType);
        $html = app('view')->make('githubpr::ticketPanel', $data)->render();

        return new Response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /**
     * @return array{id: int, projectId: int, status: int, headline: string, type: string, tags: string}|null
     */
    private function authorizeTicket(int $ticketId): ?array
    {
        $userId = (int) session('userdata.id');
        $role = (string) session('userdata.role');

        if ($userId <= 0) {
            return null;
        }

        $ticket = $this->statusService->findTicket($ticketId);
        if ($ticket === null) {
            return null;
        }

        if (Roles::seesAllProjects($role)) {
            return $ticket;
        }

        if (! $this->projectService->isUserAssignedToProject($userId, $ticket['projectId'])) {
            return null;
        }

        return $ticket;
    }

    private function canEditTicketMetadata(): bool
    {
        $userId = (int) session('userdata.id');
        $role = (string) session('userdata.role');

        if ($userId <= 0) {
            return false;
        }

        return ! in_array($role, [Roles::$readonly, Roles::$commenter], true);
    }
}
