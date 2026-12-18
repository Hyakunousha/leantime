<?php

namespace Leantime\Plugins\GithubPr\Services;

/**
 * Pure single-source-of-truth helper for extracting Leantime ticket references,
 * mapping ticket types to branch/PR prefixes, building branch names, parsing
 * GitHub PR URLs, and generating pre-filled PR titles/bodies/URLs/AI prompts.
 */
class ReferenceParser
{
    public const DEFAULT_BRANCH_TEMPLATE = '{type}/lt-{id}-{slug}';

    /**
     * Extract unique positive Leantime ticket IDs for a Pull Request.
     *
     * Precedence (prevents cross-task pollution when a PR body mentions a related task like "(with LT-101)"):
     * 1. Primary sources: branch name and PR title (`LT-<id>` or ticket URL in title).
     *    When at least one ticket ID is declared in branch or title, return ONLY those primary IDs.
     * 2. Fallback source: PR body (`LT-<id>` or `tickets/showTicket/<id>` URL), consulted ONLY when
     *    neither branch name nor PR title specifies a ticket ID.
     *
     * Intentionally ignores bare `#88` to avoid colliding with GitHub Issue/PR numbers.
     *
     * @return array<int, int>
     */
    public static function extractTicketIds(string $branch = '', string $title = '', string $body = ''): array
    {
        $primaryIds = [];

        foreach (self::extractLtIdsFromText($branch) as $id) {
            $primaryIds[$id] = $id;
        }
        foreach (self::extractLtIdsFromText($title) as $id) {
            $primaryIds[$id] = $id;
        }
        foreach (self::extractTicketUrlIdsFromText($title) as $id) {
            $primaryIds[$id] = $id;
        }

        if ($primaryIds !== []) {
            return array_values($primaryIds);
        }

        // Fallback: no ticket ID in branch or title — inspect PR body.
        $bodyIds = [];
        foreach (self::extractLtIdsFromText($body) as $id) {
            $bodyIds[$id] = $id;
        }
        foreach (self::extractTicketUrlIdsFromText($body) as $id) {
            $bodyIds[$id] = $id;
        }

        return array_values($bodyIds);
    }

    /**
     * Determine the single owning ticket ID for a branch record (`zp_github_branches` has a unique key
     * on `(repo_full_name, branch_name)` so a branch can only belong to one ticket).
     *
     * Prefers the first `LT-<id>` embedded in the branch name itself (if present in `$candidateTicketIds`),
     * otherwise falls back to the first candidate ticket ID.
     *
     * @param  array<int, int>  $candidateTicketIds
     */
    public static function resolveBranchOwnerTicketId(string $branchName, array $candidateTicketIds): ?int
    {
        $validCandidates = array_values(array_unique(array_filter(array_map('intval', $candidateTicketIds), static fn (int $id): bool => $id > 0)));
        if ($validCandidates === []) {
            return null;
        }

        $branchIds = self::extractLtIdsFromText($branchName);
        foreach ($branchIds as $branchId) {
            if (in_array($branchId, $validCandidates, true)) {
                return $branchId;
            }
        }

        return $validCandidates[0];
    }

    /**
     * @return array<int, int>
     */
    private static function extractLtIdsFromText(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $ids = [];
        // Match LT-<id> with safe token boundaries so prefixes like PLT-88 are ignored.
        if (preg_match_all('/(?<![A-Za-z0-9])lt-(\d+)(?![0-9])/i', $text, $matches)) {
            foreach ($matches[1] as $rawId) {
                $id = (int) $rawId;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }

        return array_values($ids);
    }

    /**
     * @return array<int, int>
     */
    private static function extractTicketUrlIdsFromText(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $ids = [];
        if (preg_match_all('/tickets\/showTicket\/(\d+)(?![0-9])/i', $text, $matches)) {
            foreach ($matches[1] as $rawId) {
                $id = (int) $rawId;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }

        return array_values($ids);
    }

    /**
     * Map Leantime ticket type (`bug`, `story`, `task`, `subtask`, etc.) to branch & PR prefixes.
     *
     * @return array{branch: string, pr: string, label: string}
     */
    public static function resolveTypePrefix(string $ticketType): array
    {
        return match (strtolower(trim($ticketType))) {
            'bug' => ['branch' => 'fix', 'pr' => 'fix', 'label' => 'Bug'],
            'story' => ['branch' => 'feat', 'pr' => 'feat', 'label' => 'Story'],
            'subtask' => ['branch' => 'task', 'pr' => 'task', 'label' => 'Subtask'],
            'task' => ['branch' => 'task', 'pr' => 'task', 'label' => 'Task'],
            default => ['branch' => 'task', 'pr' => 'chore', 'label' => 'Task'],
        };
    }

    /**
     * Build the direct clickable Leantime task permalink.
     */
    public static function buildTaskUrl(int $ticketId, string $leantimeBaseUrl): string
    {
        return rtrim($leantimeBaseUrl, '/').'/tickets/showTicket/'.$ticketId;
    }

    /**
     * Build a standardized PR title with type prefix and `[LT-<id>]`.
     * Example: `fix: [LT-88] Fix New/Edit Shop modal`
     */
    public static function buildPrTitle(int $ticketId, string $headline, string $ticketType = ''): string
    {
        $prefix = self::resolveTypePrefix($ticketType)['pr'];
        $cleanHeadline = trim(strip_tags($headline));

        return sprintf('%s: [LT-%d] %s', $prefix, $ticketId, $cleanHeadline);
    }

    /**
     * Build a standardized PR description containing a clickable link to the Leantime task.
     */
    public static function buildPrBody(int $ticketId, string $ticketType, string $leantimeBaseUrl): string
    {
        $typeLabel = self::resolveTypePrefix($ticketType)['label'];
        $taskUrl = self::buildTaskUrl($ticketId, $leantimeBaseUrl);

        return sprintf(
            "## Leantime Task\n- **Task:** [LT-%d](%s)\n- **Type:** %s\n",
            $ticketId,
            $taskUrl,
            $typeLabel
        );
    }

    /**
     * Generate a clean Git branch name from a template, ticket ID, headline, and ticket type.
     * Supports `{type}`, `{id}`, and `{slug}` placeholders (default: `{type}/lt-{id}-{slug}`).
     */
    public static function buildBranchName(
        int $ticketId,
        string $headline,
        string $template = self::DEFAULT_BRANCH_TEMPLATE,
        string $ticketType = ''
    ): string {
        $slug = self::slugify($headline);
        $branchPrefix = self::resolveTypePrefix($ticketType)['branch'];
        $tpl = trim($template) !== '' ? trim($template) : self::DEFAULT_BRANCH_TEMPLATE;

        $name = str_replace(
            ['{type}', '{id}', '{slug}'],
            [$branchPrefix, (string) $ticketId, $slug],
            $tpl
        );

        // Collapse repeated hyphens/slashes and trim dangling separators (e.g. non-ASCII headlines).
        $name = preg_replace('/-+/', '-', $name) ?? $name;
        $name = preg_replace('#/+#', '/', $name) ?? $name;
        $name = trim($name, '-/');

        return $name !== '' ? $name : $branchPrefix.'/lt-'.$ticketId;
    }

    /**
     * Convert a ticket headline into a Git-safe lowercase ASCII slug.
     */
    public static function slugify(string $text, int $maxLength = 40): string
    {
        $clean = strtolower(trim($text));
        $clean = preg_replace('/[^a-z0-9]+/', '-', $clean) ?? '';
        $clean = trim($clean, '-');

        if (strlen($clean) > $maxLength) {
            $clean = rtrim(substr($clean, 0, $maxLength), '-');
        }

        return $clean;
    }

    /**
     * Parse a GitHub Pull Request URL into [repoFullName, prNumber].
     *
     * Accepts e.g. `https://github.com/Hyakunousha/h-musubi/pull/305` or `.../pull/305/files`.
     *
     * @return array{repo: string, number: int}|null
     */
    public static function parsePrUrl(string $url): ?array
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('~^https?://[^/]+/([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)/pull/(\d+)(?:/.*|\?.*|#.*)?$~', $trimmed, $m)) {
            $number = (int) $m[2];
            if ($number > 0) {
                return [
                    'repo' => $m[1],
                    'number' => $number,
                ];
            }
        }

        return null;
    }

    /**
     * Validate an `owner/repo` string.
     */
    public static function isValidRepoFullName(string $repo): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', trim($repo));
    }

    /**
     * Validate a Git branch name (safe for GitHub refs, URLs, and copyable git commands).
     */
    public static function isValidBranchName(string $branch): bool
    {
        $trimmed = trim($branch);
        if ($trimmed === '' || strlen($trimmed) > 255) {
            return false;
        }

        if (str_contains($trimmed, '..') || str_starts_with($trimmed, '/') || str_ends_with($trimmed, '/') || str_starts_with($trimmed, '-')) {
            return false;
        }

        return (bool) preg_match('/^[A-Za-z0-9._\/-]+$/', $trimmed);
    }

    /**
     * Build a GitHub Compare / New PR URL pre-filled with type-prefixed title and clickable task link body.
     */
    public static function buildCreatePrUrl(
        string $repoFullName,
        string $baseBranch,
        ?string $headBranch,
        int $ticketId,
        string $headline,
        string $leantimeBaseUrl,
        string $githubWebBaseUrl = 'https://github.com',
        string $ticketType = ''
    ): string {
        $webBase = rtrim($githubWebBaseUrl, '/');
        $prTitle = self::buildPrTitle($ticketId, $headline, $ticketType);
        $prBody = self::buildPrBody($ticketId, $ticketType, $leantimeBaseUrl);

        $query = http_build_query([
            'expand' => '1',
            'title' => $prTitle,
            'body' => $prBody,
        ]);

        if ($headBranch !== null && trim($headBranch) !== '') {
            // Preserve `/` in branch names like `fix/lt-88-...` while encoding unsafe chars per segment.
            $encodedHead = implode('/', array_map('rawurlencode', explode('/', trim($headBranch))));
            $encodedBase = implode('/', array_map('rawurlencode', explode('/', trim($baseBranch))));
            $compareSpec = $encodedBase.'...'.$encodedHead;

            return sprintf('%s/%s/compare/%s?%s', $webBase, $repoFullName, $compareSpec, $query);
        }

        $encodedBase = implode('/', array_map('rawurlencode', explode('/', trim($baseBranch))));

        return sprintf('%s/%s/compare/%s?%s', $webBase, $repoFullName, $encodedBase, $query);
    }

    /**
     * Build a GitHub Pull Requests search URL filtered by `LT-<id>` for a single repository.
     */
    public static function buildSearchPrsUrl(
        string $repoFullName,
        int $ticketId,
        string $githubWebBaseUrl = 'https://github.com'
    ): string {
        $webBase = rtrim($githubWebBaseUrl, '/');
        $query = http_build_query([
            'q' => sprintf('is:pr LT-%d', $ticketId),
        ]);

        return sprintf('%s/%s/pulls?%s', $webBase, $repoFullName, $query);
    }

    /**
     * Build a GitHub organization-wide Pull Requests search URL filtered by `LT-<id>`.
     * Useful for multi-repo projects (e.g. backend + frontend repos under the same org).
     */
    public static function buildOrgSearchPrsUrl(
        string $orgOrOwner,
        int $ticketId,
        string $githubWebBaseUrl = 'https://github.com'
    ): string {
        $webBase = rtrim($githubWebBaseUrl, '/');
        $query = http_build_query([
            'q' => sprintf('is:pr org:%s LT-%d', trim($orgOrOwner), $ticketId),
        ]);

        return sprintf('%s/pulls?%s', $webBase, $query);
    }

    /**
     * Build a ready-to-copy local git checkout command for an existing remote branch
     * or a new branch cut cleanly from `origin/<baseBranch>`.
     */
    public static function buildGitCheckoutCommand(
        ?string $existingBranch,
        string $suggestedBranch,
        string $baseBranch = 'main'
    ): string {
        if ($existingBranch !== null && trim($existingBranch) !== '') {
            return 'git fetch origin && git checkout '.trim($existingBranch);
        }

        $base = trim($baseBranch) !== '' ? trim($baseBranch) : 'main';

        return sprintf('git fetch origin && git checkout -b %s origin/%s', trim($suggestedBranch), $base);
    }

    /**
     * Check whether a PR description or comment already contains a direct link to the given task ID.
     */
    public static function prTextContainsTaskLink(string $text, int $ticketId): bool
    {
        if ($text === '' || $ticketId <= 0) {
            return false;
        }

        if (str_contains($text, sprintf('<!-- leantime-githubpr:task-%d -->', $ticketId))) {
            return true;
        }

        return (bool) preg_match(sprintf('/tickets\/showTicket\/%d(?![0-9])/i', $ticketId), $text);
    }

    /**
     * Build the idempotent Markdown comment posted by the GitHub App when a PR lacks a Leantime task link.
     */
    public static function buildBacklinkComment(
        int $ticketId,
        string $headline,
        string $ticketType,
        string $leantimeBaseUrl
    ): string {
        $typeLabel = self::resolveTypePrefix($ticketType)['label'];
        $taskUrl = self::buildTaskUrl($ticketId, $leantimeBaseUrl);
        $cleanHeadline = trim(strip_tags($headline));
        $linkText = $cleanHeadline !== ''
            ? sprintf('LT-%d — %s', $ticketId, str_replace(['[', ']'], ['(', ')'], $cleanHeadline))
            : sprintf('LT-%d', $ticketId);

        return sprintf(
            "<!-- leantime-githubpr:task-%d -->\n**Leantime Task:** [%s](%s) (`%s`)\n",
            $ticketId,
            $linkText,
            $taskUrl,
            $typeLabel
        );
    }

    /**
     * Build a ready-to-paste AI IDE prompt (Cursor / Antigravity / Claude Code)
     * that drives the Leantime MCP -> git checkout -> PR creation workflow.
     */
    public static function buildAiWorkPrompt(
        int $ticketId,
        string $repoFullName,
        string $baseBranch,
        string $branchName,
        string $leantimeBaseUrl,
        string $ticketType = '',
        string $headline = ''
    ): string {
        $taskUrl = self::buildTaskUrl($ticketId, $leantimeBaseUrl);
        $prTitle = $headline !== ''
            ? self::buildPrTitle($ticketId, $headline, $ticketType)
            : sprintf('%s: [LT-%d]', self::resolveTypePrefix($ticketType)['pr'], $ticketId);

        return sprintf(
            'Work on Leantime task #%d (LT-%d): read full requirements via Leantime MCP get_ticket(%d), checkout branch `%s` from `%s` in repo `%s`, implement and verify the changes, then push and open a PR titled `%s` with link %s in the PR description.',
            $ticketId,
            $ticketId,
            $ticketId,
            $branchName,
            $baseBranch,
            $repoFullName,
            $prTitle,
            $taskUrl
        );
    }
}
