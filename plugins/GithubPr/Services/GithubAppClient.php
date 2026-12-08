<?php

namespace Leantime\Plugins\GithubPr\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * GitHub App client for read/sync operations using Installation Tokens.
 *
 * Uses native PHP OpenSSL RS256 JWT signing (zero extra Composer dependencies)
 * and caches the 60-minute Installation Token for 50 minutes.
 */
class GithubAppClient
{
    private const CACHE_KEY_INSTALLATION_TOKEN = 'githubpr.installation_token';

    private const CACHE_KEY_INSTALLATION_REPOS = 'githubpr.installation_repos';

    private const TOKEN_TTL_SECONDS = 3000; // 50 minutes (GitHub token lives 60 minutes)

    private const API_VERSION = '2022-11-28';

    private ?Client $http;

    public function __construct(
        private readonly GithubAppConfig $config,
        ?Client $http = null,
    ) {
        $this->http = $http;
    }

    private function http(): Client
    {
        return $this->http ??= new Client([
            'base_uri' => $this->config->getGithubApiBaseUrl().'/',
            'timeout' => 15,
            'connect_timeout' => 5,
            'http_errors' => false,
        ]);
    }

    /**
     * Sign a short-lived RS256 JWT for authenticating as the GitHub App itself.
     */
    public function createAppJwt(?int $now = null): string
    {
        $appId = $this->config->getAppId();
        $privateKeyPem = $this->config->getPrivateKeyContents();

        if ($appId === '' || $privateKeyPem === '') {
            throw new RuntimeException('GitHub App ID or private key is not configured.');
        }

        $now ??= time();
        $header = self::base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $payload = self::base64UrlEncode(json_encode([
            'iat' => $now - 60, // allow 60s clock drift
            'exp' => $now + 540, // 9 minutes (GitHub max is 10 minutes)
            'iss' => $appId,
        ], JSON_THROW_ON_ERROR));

        $signingInput = $header.'.'.$payload;
        $privateKey = openssl_pkey_get_private($privateKeyPem);
        if ($privateKey === false) {
            throw new RuntimeException('Invalid GitHub App private key PEM.');
        }

        $signature = '';
        if (! openssl_sign($signingInput, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Failed to sign GitHub App JWT with RS256.');
        }

        return $signingInput.'.'.self::base64UrlEncode($signature);
    }

    /**
     * Return a cached Installation Access Token (auto-minted when expired/missing).
     */
    public function getInstallationToken(bool $forceRefresh = false): string
    {
        $cacheKey = self::CACHE_KEY_INSTALLATION_TOKEN.':'.$this->config->getInstallationId();

        if (! $forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        $installationId = $this->config->getInstallationId();
        if ($installationId === '') {
            throw new RuntimeException('GITHUB_PR_INSTALLATION_ID is not configured.');
        }

        $jwt = $this->createAppJwt();
        $response = $this->request('POST', "app/installations/{$installationId}/access_tokens", $jwt);

        $token = (string) ($response['token'] ?? '');
        if ($token === '') {
            throw new RuntimeException('GitHub did not return an installation access token.');
        }

        Cache::put($cacheKey, $token, self::TOKEN_TTL_SECONDS);

        return $token;
    }

    /**
     * List all repositories accessible to the GitHub App installation (cached 5 min).
     *
     * @return array<int, array{full_name: string, default_branch: string, private: bool}>
     */
    public function listInstallationRepositories(bool $forceRefresh = false): array
    {
        if (! $this->config->isAppConfigured()) {
            return [];
        }

        $cacheKey = self::CACHE_KEY_INSTALLATION_REPOS.':'.$this->config->getInstallationId();
        if (! $forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $repos = [];
        $page = 1;
        $maxPages = 10;

        while ($page <= $maxPages) {
            $data = $this->installationGet('installation/repositories', [
                'per_page' => 100,
                'page' => $page,
            ]);

            $items = $data['repositories'] ?? [];
            if (! is_array($items) || count($items) === 0) {
                break;
            }

            foreach ($items as $repo) {
                if (! empty($repo['full_name'])) {
                    $repos[] = [
                        'full_name' => (string) $repo['full_name'],
                        'default_branch' => (string) ($repo['default_branch'] ?? 'main'),
                        'private' => (bool) ($repo['private'] ?? true),
                    ];
                }
            }

            if (count($items) < 100) {
                break;
            }

            $page++;
        }

        usort($repos, fn (array $a, array $b) => strcmp($a['full_name'], $b['full_name']));
        Cache::put($cacheKey, $repos, 300);

        return $repos;
    }

    /**
     * Fetch full Pull Request metadata, latest per-reviewer states, and aggregated CI status.
     *
     * @return array<string, mixed>
     */
    public function fetchPullRequestSnapshot(string $repoFullName, int $prNumber): array
    {
        $pr = $this->installationGet("repos/{$repoFullName}/pulls/{$prNumber}");

        $reviews = [];
        try {
            $reviews = $this->installationGet("repos/{$repoFullName}/pulls/{$prNumber}/reviews", ['per_page' => 100]);
        } catch (RuntimeException $e) {
            Log::warning('GithubPr: failed to fetch PR reviews', ['repo' => $repoFullName, 'pr' => $prNumber, 'error' => $e->getMessage()]);
        }

        $headSha = (string) ($pr['head']['sha'] ?? '');
        $ci = ['state' => 'unknown', 'url' => null];
        if ($headSha !== '') {
            $ci = $this->fetchAggregatedCiState($repoFullName, $headSha, (string) ($pr['html_url'] ?? ''));
        }

        $reviewSummary = self::summarizeReviews(is_array($reviews) ? $reviews : []);

        return [
            'repo_full_name' => $repoFullName,
            'pr_number' => (int) ($pr['number'] ?? $prNumber),
            'title' => (string) ($pr['title'] ?? ''),
            'body' => (string) ($pr['body'] ?? ''),
            'url' => (string) ($pr['html_url'] ?? ''),
            'head_branch' => (string) ($pr['head']['ref'] ?? ''),
            'base_branch' => (string) ($pr['base']['ref'] ?? ''),
            'state' => self::normalizePrState($pr),
            'review_state' => $reviewSummary['state'],
            'reviewers' => $reviewSummary['reviewers'],
            'ci_state' => $ci['state'],
            'ci_url' => $ci['url'],
            'mergeable' => isset($pr['mergeable']) ? ($pr['mergeable'] ? 1 : 0) : null,
            'mergeable_state' => isset($pr['mergeable_state']) ? (string) $pr['mergeable_state'] : null,
            'additions' => (int) ($pr['additions'] ?? 0),
            'deletions' => (int) ($pr['deletions'] ?? 0),
            'changed_files' => (int) ($pr['changed_files'] ?? 0),
            'author_login' => isset($pr['user']['login']) ? (string) $pr['user']['login'] : null,
        ];
    }

    /**
     * Combine Check Runs + legacy Commit Statuses for a commit SHA into a single CI state.
     *
     * @return array{state: string, url: ?string}
     */
    public function fetchAggregatedCiState(string $repoFullName, string $sha, string $prUrl = ''): array
    {
        $states = [];
        $ciUrl = $prUrl !== '' ? rtrim($prUrl, '/').'/checks' : null;

        try {
            $checksResp = $this->installationGet("repos/{$repoFullName}/commits/{$sha}/check-runs", ['per_page' => 100]);
            $runs = $checksResp['check_runs'] ?? [];
            if (is_array($runs)) {
                foreach ($runs as $run) {
                    $status = (string) ($run['status'] ?? '');
                    $conclusion = (string) ($run['conclusion'] ?? '');

                    if ($status !== 'completed') {
                        $states[] = 'pending';
                    } elseif (in_array($conclusion, ['failure', 'timed_out', 'cancelled', 'action_required'], true)) {
                        $states[] = 'failure';
                    } elseif (in_array($conclusion, ['success', 'neutral', 'skipped'], true)) {
                        $states[] = 'success';
                    }
                }
            }
        } catch (RuntimeException $e) {
            Log::debug('GithubPr: failed to fetch check-runs', ['repo' => $repoFullName, 'sha' => $sha, 'error' => $e->getMessage()]);
        }

        try {
            $statusResp = $this->installationGet("repos/{$repoFullName}/commits/{$sha}/status");
            $total = (int) ($statusResp['total_count'] ?? 0);
            if ($total > 0) {
                $combined = (string) ($statusResp['state'] ?? '');
                if (in_array($combined, ['failure', 'error'], true)) {
                    $states[] = 'failure';
                } elseif ($combined === 'pending') {
                    $states[] = 'pending';
                } elseif ($combined === 'success') {
                    $states[] = 'success';
                }
            }
        } catch (RuntimeException $e) {
            Log::debug('GithubPr: failed to fetch commit status', ['repo' => $repoFullName, 'sha' => $sha, 'error' => $e->getMessage()]);
        }

        return [
            'state' => self::aggregateCiStates($states),
            'url' => $states !== [] ? $ciUrl : null,
        ];
    }

    /**
     * Normalize a GitHub PR API object into `draft | open | merged | closed`.
     *
     * @param  array<string, mixed>  $pr
     */
    public static function normalizePrState(array $pr): string
    {
        if (! empty($pr['merged']) || ! empty($pr['merged_at'])) {
            return 'merged';
        }

        $state = strtolower((string) ($pr['state'] ?? 'open'));
        if ($state === 'closed') {
            return 'closed';
        }

        if (! empty($pr['draft'])) {
            return 'draft';
        }

        return 'open';
    }

    /**
     * Compute overall review state (`changes_requested | approved | pending`) and latest state per reviewer.
     *
     * @param  array<int, array<string, mixed>>  $reviews
     * @return array{state: string, reviewers: array<int, array{login: string, state: string}>}
     */
    public static function summarizeReviews(array $reviews): array
    {
        $byUser = [];

        foreach ($reviews as $review) {
            $login = (string) ($review['user']['login'] ?? '');
            $state = strtoupper((string) ($review['state'] ?? ''));

            if ($login === '' || ! in_array($state, ['APPROVED', 'CHANGES_REQUESTED', 'DISMISSED'], true)) {
                continue;
            }

            if ($state === 'DISMISSED') {
                unset($byUser[$login]);
            } else {
                $byUser[$login] = $state;
            }
        }

        $reviewers = [];
        $hasChangesRequested = false;
        $hasApproved = false;

        foreach ($byUser as $login => $state) {
            $reviewers[] = ['login' => $login, 'state' => $state];
            if ($state === 'CHANGES_REQUESTED') {
                $hasChangesRequested = true;
            } elseif ($state === 'APPROVED') {
                $hasApproved = true;
            }
        }

        $overall = 'pending';
        if ($hasChangesRequested) {
            $overall = 'changes_requested';
        } elseif ($hasApproved) {
            $overall = 'approved';
        }

        return [
            'state' => $overall,
            'reviewers' => $reviewers,
        ];
    }

    /**
     * Aggregate individual check states into `failure | pending | success | unknown`.
     *
     * @param  array<int, string>  $states
     */
    public static function aggregateCiStates(array $states): string
    {
        if ($states === []) {
            return 'unknown';
        }

        if (in_array('failure', $states, true)) {
            return 'failure';
        }

        if (in_array('pending', $states, true)) {
            return 'pending';
        }

        return 'success';
    }

    /**
     * List timeline comments on a Pull Request (used for idempotency checks before backlinking).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listPullRequestComments(string $repoFullName, int $prNumber): array
    {
        $result = $this->installationGet("repos/{$repoFullName}/issues/{$prNumber}/comments", ['per_page' => 50]);

        return is_array($result) ? $result : [];
    }

    /**
     * Post a timeline comment on a Pull Request as the GitHub App installation.
     *
     * @return array<string, mixed>
     */
    public function postPullRequestComment(string $repoFullName, int $prNumber, string $body): array
    {
        return $this->installationPost("repos/{$repoFullName}/issues/{$prNumber}/comments", ['body' => $body]);
    }

    /**
     * Execute an authenticated GET against the GitHub API using the Installation Token.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function installationGet(string $path, array $query = []): array
    {
        $token = $this->getInstallationToken();

        try {
            return $this->request('GET', $path, $token, $query);
        } catch (RuntimeException $e) {
            // Retry once with a fresh token if GitHub rejected a stale cached token.
            if (str_contains($e->getMessage(), 'HTTP 401')) {
                $freshToken = $this->getInstallationToken(forceRefresh: true);

                return $this->request('GET', $path, $freshToken, $query);
            }

            throw $e;
        }
    }

    /**
     * Execute an authenticated POST against the GitHub API using the Installation Token.
     *
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    private function installationPost(string $path, array $json): array
    {
        $token = $this->getInstallationToken();

        try {
            return $this->request('POST', $path, $token, [], $json);
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'HTTP 401')) {
                $freshToken = $this->getInstallationToken(forceRefresh: true);

                return $this->request('POST', $path, $freshToken, [], $json);
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $json
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, string $bearerToken, array $query = [], ?array $json = null): array
    {
        $options = [
            'headers' => [
                'Authorization' => 'Bearer '.$bearerToken,
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => self::API_VERSION,
                'User-Agent' => 'Leantime-GithubPr-Plugin/0.1',
            ],
        ];

        if ($query !== []) {
            $options['query'] = $query;
        }

        if ($json !== null) {
            $options['json'] = $json;
        }

        try {
            $response = $this->http()->request($method, ltrim($path, '/'), $options);
        } catch (GuzzleException $e) {
            throw new RuntimeException('GitHub API request failed: '.$e->getMessage(), 0, $e);
        }

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        $decoded = $body !== '' ? json_decode($body, true) : [];

        if ($status < 200 || $status >= 300) {
            $msg = self::formatApiError($decoded, $body);
            throw new RuntimeException(sprintf('GitHub API HTTP %d (%s %s): %s', $status, $method, $path, $msg));
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Extract human-readable error details from GitHub REST API error payloads (including 422 `errors[]`).
     */
    public static function formatApiError(mixed $decoded, string $rawBody = ''): string
    {
        if (! is_array($decoded)) {
            return $rawBody !== '' ? $rawBody : 'Unknown GitHub API error';
        }

        $base = isset($decoded['message']) ? trim((string) $decoded['message']) : '';
        $details = [];

        if (! empty($decoded['errors']) && is_array($decoded['errors'])) {
            foreach ($decoded['errors'] as $err) {
                if (is_string($err) && trim($err) !== '') {
                    $details[] = trim($err);
                } elseif (is_array($err)) {
                    if (! empty($err['message'])) {
                        $details[] = trim((string) $err['message']);
                    } elseif (! empty($err['field']) || ! empty($err['code'])) {
                        $details[] = trim(sprintf(
                            '%s %s',
                            (string) ($err['field'] ?? ''),
                            (string) ($err['code'] ?? '')
                        ));
                    }
                }
            }
        }

        if ($details !== []) {
            $joined = implode('; ', array_unique($details));

            return $base !== '' ? $base.': '.$joined : $joined;
        }

        return $base !== '' ? $base : ($rawBody !== '' ? $rawBody : 'Unknown GitHub API error');
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
