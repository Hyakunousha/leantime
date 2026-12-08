<?php

namespace Leantime\Plugins\GithubPr\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Leantime\Plugins\GithubPr\Repositories\UserTokenRepository;
use RuntimeException;

/**
 * Per-user GitHub App OAuth client for write operations (Create Branch, Create PR,
 * Merge PR, Draft/Ready toggle via GraphQL, Close/Reopen PR) and permission checks.
 *
 * Security invariant: write operations ALWAYS execute with the acting user's own
 * GitHub OAuth token so GitHub natively enforces repository permissions, Branch
 * Protection Rules, CODEOWNERS, and Required Reviewers.
 */
class GithubUserClient
{
    private const API_VERSION = '2022-11-28';

    private const PERM_CACHE_TTL_SECONDS = 300; // 5 minutes

    private const REFRESH_BUFFER_SECONDS = 300; // Refresh token 5 min before expiry

    private ?Client $apiHttp;

    private ?Client $webHttp;

    public function __construct(
        private readonly GithubAppConfig $config,
        private readonly UserTokenRepository $userTokenRepo,
        ?Client $apiHttp = null,
        ?Client $webHttp = null,
    ) {
        $this->apiHttp = $apiHttp;
        $this->webHttp = $webHttp;
    }

    public function isOAuthConfigured(): bool
    {
        return $this->config->getClientId() !== '' && $this->config->getClientSecret() !== '';
    }

    public function getCallbackUrl(): string
    {
        return $this->config->getAppBaseUrl().'/githubpr/oauth/callback';
    }

    public function buildAuthorizeUrl(string $state): string
    {
        if (! $this->isOAuthConfigured()) {
            throw new RuntimeException('GITHUB_PR_CLIENT_ID and GITHUB_PR_CLIENT_SECRET are not configured.');
        }

        $query = http_build_query([
            'client_id' => $this->config->getClientId(),
            'redirect_uri' => $this->getCallbackUrl(),
            'state' => $state,
        ]);

        return $this->config->getGithubWebBaseUrl().'/login/oauth/authorize?'.$query;
    }

    /**
     * Exchange an OAuth authorization code for a user access token (+ optional refresh token).
     *
     * @return array{access_token: string, refresh_token: ?string, expires_in: ?int}
     */
    public function exchangeCodeForToken(string $code): array
    {
        return $this->postOAuthToken([
            'client_id' => $this->config->getClientId(),
            'client_secret' => $this->config->getClientSecret(),
            'code' => $code,
            'redirect_uri' => $this->getCallbackUrl(),
        ]);
    }

    /**
     * Refresh an expired GitHub App user-to-server access token.
     *
     * @return array{access_token: string, refresh_token: ?string, expires_in: ?int}
     */
    public function refreshAccessToken(string $refreshToken): array
    {
        return $this->postOAuthToken([
            'client_id' => $this->config->getClientId(),
            'client_secret' => $this->config->getClientSecret(),
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);
    }

    /**
     * Fetch the GitHub identity (`id`, `login`) for a user access token.
     *
     * @return array{id: int, login: string}
     */
    public function fetchAuthenticatedUser(string $accessToken): array
    {
        $data = $this->apiRequest('GET', 'user', $accessToken);
        $id = (int) ($data['id'] ?? 0);
        $login = (string) ($data['login'] ?? '');

        if ($id <= 0 || $login === '') {
            throw new RuntimeException('Failed to resolve GitHub user identity.');
        }

        return ['id' => $id, 'login' => $login];
    }

    /**
     * Return a valid user access token, refreshing automatically when near expiry.
     */
    public function getValidAccessToken(int $userId): ?string
    {
        $record = $this->userTokenRepo->findByUserId($userId);
        if ($record === null) {
            return null;
        }

        $expiresAt = $record['token_expires_at'];
        $needsRefresh = $expiresAt !== null && (strtotime($expiresAt) - time()) <= self::REFRESH_BUFFER_SECONDS;

        if (! $needsRefresh) {
            return $record['access_token'];
        }

        if (empty($record['refresh_token'])) {
            return $record['access_token'];
        }

        try {
            $refreshed = $this->refreshAccessToken($record['refresh_token']);
            $this->userTokenRepo->upsert(
                $userId,
                $record['github_user_id'],
                $record['github_login'],
                $refreshed['access_token'],
                $refreshed['refresh_token'] ?? $record['refresh_token'],
                $refreshed['expires_in']
            );

            return $refreshed['access_token'];
        } catch (RuntimeException $e) {
            Log::warning('GithubPr: failed to refresh user OAuth token', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Query (and cache for 5 min) the user's real GitHub permissions on a repository.
     *
     * @return array{can_push: bool, can_merge: bool, can_admin: bool, accessible: bool}
     */
    public function getUserRepoPermissions(int $userId, string $repoFullName, bool $forceRefresh = false): array
    {
        $denied = ['can_push' => false, 'can_merge' => false, 'can_admin' => false, 'accessible' => false];
        $token = $this->getValidAccessToken($userId);
        if ($token === null) {
            return $denied;
        }

        $cacheKey = $this->permCacheKey($userId, $repoFullName);
        if (! $forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        try {
            $repo = $this->apiRequest('GET', "repos/{$repoFullName}", $token);
            $perms = is_array($repo['permissions'] ?? null) ? $repo['permissions'] : [];
            $canPush = ! empty($perms['push']) || ! empty($perms['maintain']) || ! empty($perms['admin']);
            $result = [
                'can_push' => $canPush,
                'can_merge' => $canPush,
                'can_admin' => ! empty($perms['admin']),
                'accessible' => true,
            ];
        } catch (RuntimeException $e) {
            $result = $denied;
        }

        Cache::put($cacheKey, $result, self::PERM_CACHE_TTL_SECONDS);

        return $result;
    }

    public function forgetRepoPermissionCache(int $userId, string $repoFullName): void
    {
        Cache::forget($this->permCacheKey($userId, $repoFullName));
    }

    /**
     * Pure helper evaluating whether the acting user should be allowed to click Merge in the UI.
     * Always backed by GitHub's server-side enforcement on actual merge calls.
     *
     * @param  array{can_push?: bool, can_merge?: bool, accessible?: bool}  $repoPerms
     * @param  array<string, mixed>  $pr
     * @return array{allowed: bool, reason: ?string}
     */
    public static function evaluateMergeGuard(bool $isUserConnected, array $repoPerms, array $pr): array
    {
        $state = (string) ($pr['state'] ?? '');
        if ($state === 'merged') {
            return ['allowed' => false, 'reason' => 'PR is already merged'];
        }
        if ($state === 'closed') {
            return ['allowed' => false, 'reason' => 'PR is closed'];
        }
        if (! $isUserConnected) {
            return ['allowed' => false, 'reason' => 'Connect your GitHub account in Profile Settings to merge'];
        }
        if (empty($repoPerms['can_merge'])) {
            $repo = (string) ($pr['repo_full_name'] ?? 'this repository');

            return ['allowed' => false, 'reason' => sprintf('You do not have write/merge permission on %s', $repo)];
        }
        if ($state === 'draft') {
            return ['allowed' => false, 'reason' => 'Mark PR ready for review before merging'];
        }
        if (($pr['mergeable'] ?? null) === false || ($pr['mergeable_state'] ?? '') === 'dirty') {
            return ['allowed' => false, 'reason' => 'Resolve merge conflicts before merging'];
        }
        if (($pr['review_state'] ?? '') === 'changes_requested') {
            return ['allowed' => false, 'reason' => 'Changes requested by reviewer'];
        }
        if (($pr['mergeable_state'] ?? '') === 'blocked') {
            return ['allowed' => false, 'reason' => 'Blocked by repository branch protection rules (e.g. required review or checks)'];
        }
        if (($pr['ci_state'] ?? '') === 'failure') {
            return ['allowed' => false, 'reason' => 'CI checks are failing'];
        }

        return ['allowed' => true, 'reason' => null];
    }

    /**
     * Create a new remote branch from `$baseBranch` using the acting user's OAuth token.
     *
     * @return array{ref: string, sha: string}
     */
    public function createBranch(int $userId, string $repoFullName, string $baseBranch, string $newBranch): array
    {
        $token = $this->requireUserToken($userId);

        $baseRef = $this->apiRequest('GET', sprintf('repos/%s/git/ref/heads/%s', $repoFullName, rawurlencode($baseBranch)), $token);
        $sha = (string) ($baseRef['object']['sha'] ?? '');
        if ($sha === '') {
            throw new RuntimeException(sprintf('Could not resolve base branch "%s" in %s.', $baseBranch, $repoFullName));
        }

        $created = $this->apiRequest('POST', sprintf('repos/%s/git/refs', $repoFullName), $token, [
            'ref' => 'refs/heads/'.$newBranch,
            'sha' => $sha,
        ]);

        return [
            'ref' => (string) ($created['ref'] ?? 'refs/heads/'.$newBranch),
            'sha' => (string) ($created['object']['sha'] ?? $sha),
        ];
    }

    /**
     * Create a Pull Request directly via GitHub REST API using the acting user's OAuth token.
     *
     * @return array<string, mixed>
     */
    public function createPullRequest(
        int $userId,
        string $repoFullName,
        string $title,
        string $headBranch,
        string $baseBranch,
        string $body = '',
        bool $draft = false,
    ): array {
        $token = $this->requireUserToken($userId);

        return $this->apiRequest(
            'POST',
            sprintf('repos/%s/pulls', $repoFullName),
            $token,
            [
                'title' => $title,
                'head' => $headBranch,
                'base' => $baseBranch,
                'body' => $body,
                'draft' => $draft,
            ]
        );
    }

    /**
     * Merge a Pull Request using the acting user's OAuth token (`squash | merge | rebase`).
     *
     * @return array<string, mixed>
     */
    public function mergePullRequest(int $userId, string $repoFullName, int $prNumber, string $mergeMethod = 'squash'): array
    {
        $token = $this->requireUserToken($userId);
        $method = in_array($mergeMethod, ['squash', 'merge', 'rebase'], true) ? $mergeMethod : 'squash';

        try {
            return $this->apiRequest(
                'PUT',
                sprintf('repos/%s/pulls/%d/merge', $repoFullName, $prNumber),
                $token,
                ['merge_method' => $method]
            );
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'HTTP 403')) {
                $this->forgetRepoPermissionCache($userId, $repoFullName);
            }

            throw $e;
        }
    }

    /**
     * Close or reopen a Pull Request using the acting user's OAuth token.
     *
     * @return array<string, mixed>
     */
    public function setPullRequestState(int $userId, string $repoFullName, int $prNumber, string $state): array
    {
        $token = $this->requireUserToken($userId);
        $target = $state === 'open' ? 'open' : 'closed';

        return $this->apiRequest(
            'PATCH',
            sprintf('repos/%s/pulls/%d', $repoFullName, $prNumber),
            $token,
            ['state' => $target]
        );
    }

    /**
     * Toggle PR between Draft and Ready for Review using GitHub's GraphQL API
     * (REST API cannot toggle the `draft` field on an existing PR).
     *
     * @return array<string, mixed>
     */
    public function setDraftState(int $userId, string $repoFullName, int $prNumber, bool $draft): array
    {
        $token = $this->requireUserToken($userId);

        $pr = $this->apiRequest('GET', sprintf('repos/%s/pulls/%d', $repoFullName, $prNumber), $token);
        $nodeId = (string) ($pr['node_id'] ?? '');
        if ($nodeId === '') {
            throw new RuntimeException('Could not resolve GraphQL node_id for pull request.');
        }

        $mutation = $draft
            ? 'mutation($id: ID!) { convertPullRequestToDraft(input: { pullRequestId: $id }) { pullRequest { id isDraft } } }'
            : 'mutation($id: ID!) { markPullRequestReadyForReview(input: { pullRequestId: $id }) { pullRequest { id isDraft } } }';

        $resp = $this->apiRequest('POST', 'graphql', $token, [
            'query' => $mutation,
            'variables' => ['id' => $nodeId],
        ]);

        if (! empty($resp['errors']) && is_array($resp['errors'])) {
            $msg = (string) ($resp['errors'][0]['message'] ?? 'GitHub GraphQL error');
            throw new RuntimeException($msg);
        }

        return $resp;
    }

    private function requireUserToken(int $userId): string
    {
        $token = $this->getValidAccessToken($userId);
        if ($token === null || $token === '') {
            throw new RuntimeException('Please connect your GitHub account in Profile Settings first.');
        }

        return $token;
    }

    private function permCacheKey(int $userId, string $repoFullName): string
    {
        return sprintf('githubpr.user_perm.%d.%s', $userId, md5($repoFullName));
    }

    private function apiHttp(): Client
    {
        return $this->apiHttp ??= new Client([
            'base_uri' => $this->config->getGithubApiBaseUrl().'/',
            'timeout' => 15,
            'connect_timeout' => 5,
            'http_errors' => false,
        ]);
    }

    private function webHttp(): Client
    {
        return $this->webHttp ??= new Client([
            'base_uri' => $this->config->getGithubWebBaseUrl().'/',
            'timeout' => 15,
            'connect_timeout' => 5,
            'http_errors' => false,
        ]);
    }

    /**
     * @param  array<string, string>  $formParams
     * @return array{access_token: string, refresh_token: ?string, expires_in: ?int}
     */
    private function postOAuthToken(array $formParams): array
    {
        try {
            $response = $this->webHttp()->request('POST', 'login/oauth/access_token', [
                'headers' => [
                    'Accept' => 'application/json',
                    'User-Agent' => 'Leantime-GithubPr-Plugin/0.2',
                ],
                'form_params' => $formParams,
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('GitHub OAuth request failed: '.$e->getMessage(), 0, $e);
        }

        $decoded = json_decode((string) $response->getBody(), true);
        if (! is_array($decoded) || empty($decoded['access_token'])) {
            $err = is_array($decoded) ? (string) ($decoded['error_description'] ?? $decoded['error'] ?? 'Unknown OAuth error') : 'Invalid OAuth response';
            throw new RuntimeException('GitHub OAuth failed: '.$err);
        }

        return [
            'access_token' => (string) $decoded['access_token'],
            'refresh_token' => isset($decoded['refresh_token']) ? (string) $decoded['refresh_token'] : null,
            'expires_in' => isset($decoded['expires_in']) ? (int) $decoded['expires_in'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @return array<string, mixed>
     */
    private function apiRequest(string $method, string $path, string $bearerToken, ?array $json = null): array
    {
        $options = [
            'headers' => [
                'Authorization' => 'Bearer '.$bearerToken,
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => self::API_VERSION,
                'User-Agent' => 'Leantime-GithubPr-Plugin/0.2',
            ],
        ];

        if ($json !== null) {
            $options['json'] = $json;
        }

        try {
            $response = $this->apiHttp()->request($method, ltrim($path, '/'), $options);
        } catch (GuzzleException $e) {
            throw new RuntimeException('GitHub API request failed: '.$e->getMessage(), 0, $e);
        }

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        $decoded = $body !== '' ? json_decode($body, true) : [];

        if ($status < 200 || $status >= 300) {
            $msg = is_array($decoded) && isset($decoded['message']) ? (string) $decoded['message'] : $body;
            throw new RuntimeException(sprintf('GitHub API HTTP %d: %s', $status, $msg));
        }

        return is_array($decoded) ? $decoded : [];
    }
}
