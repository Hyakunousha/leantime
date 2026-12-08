<?php

namespace Leantime\Plugins\GithubPr\Services;

/**
 * Pure helper for extracting Leantime ticket references, building branch names,
 * parsing GitHub PR URLs, and building pre-filled GitHub Compare / New PR URLs.
 */
class ReferenceParser
{
    /**
     * Extract unique positive Leantime ticket IDs from branch name, PR title, and PR body.
     *
     * Supported patterns (case-insensitive):
     * - Branch name: lt-88, lt-88-fix-shop, feature/lt-88-foo, fix_lt-88
     * - Title / Body: LT-88, [LT-88], Ref: lt-88
     * - Leantime ticket URL: .../tickets/showTicket/88 or #/tickets/showTicket/88
     *
     * Intentionally ignores bare `#88` to avoid colliding with GitHub Issue/PR numbers.
     *
     * @return array<int, int>
     */
    public static function extractTicketIds(string $branch = '', string $title = '', string $body = ''): array
    {
        $ids = [];

        // Match LT-<id> with safe token boundaries so prefixes like PLT-88 are ignored.
        $ltPattern = '/(?<![A-Za-z0-9])lt-(\d+)(?![0-9])/i';
        foreach ([$branch, $title, $body] as $text) {
            if ($text === '') {
                continue;
            }
            if (preg_match_all($ltPattern, $text, $matches)) {
                foreach ($matches[1] as $rawId) {
                    $id = (int) $rawId;
                    if ($id > 0) {
                        $ids[$id] = $id;
                    }
                }
            }
        }

        // Match full or relative Leantime ticket URLs in body/title.
        $urlPattern = '/tickets\/showTicket\/(\d+)(?![0-9])/i';
        foreach ([$title, $body] as $text) {
            if ($text === '') {
                continue;
            }
            if (preg_match_all($urlPattern, $text, $matches)) {
                foreach ($matches[1] as $rawId) {
                    $id = (int) $rawId;
                    if ($id > 0) {
                        $ids[$id] = $id;
                    }
                }
            }
        }

        return array_values($ids);
    }

    /**
     * Generate a clean Git branch name from a template, ticket ID, and headline.
     */
    public static function buildBranchName(int $ticketId, string $headline, string $template = 'lt-{id}-{slug}'): string
    {
        $slug = self::slugify($headline);
        $name = str_replace(
            ['{id}', '{slug}'],
            [(string) $ticketId, $slug],
            $template !== '' ? $template : 'lt-{id}-{slug}'
        );

        // Trim dangling hyphens if headline contained only non-ASCII characters.
        $name = trim(preg_replace('/-+/', '-', $name) ?? $name, '-/');

        return $name !== '' ? $name : 'lt-'.$ticketId;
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
     * Build a GitHub Compare / New PR URL pre-filled with `[LT-<id>]` title and task link body.
     */
    public static function buildCreatePrUrl(
        string $repoFullName,
        string $baseBranch,
        ?string $headBranch,
        int $ticketId,
        string $headline,
        string $leantimeBaseUrl,
        string $githubWebBaseUrl = 'https://github.com'
    ): string {
        $webBase = rtrim($githubWebBaseUrl, '/');
        $cleanHeadline = trim(strip_tags($headline));
        $prTitle = sprintf('[LT-%d] %s', $ticketId, $cleanHeadline);

        $taskUrl = rtrim($leantimeBaseUrl, '/').'/#/tickets/showTicket/'.$ticketId;
        $prBody = sprintf("Leantime Task: %s\nRef: LT-%d\n", $taskUrl, $ticketId);

        $query = http_build_query([
            'expand' => '1',
            'title' => $prTitle,
            'body' => $prBody,
        ]);

        if ($headBranch !== null && trim($headBranch) !== '') {
            $compareSpec = rawurlencode($baseBranch).'...'.rawurlencode(trim($headBranch));

            return sprintf('%s/%s/compare/%s?%s', $webBase, $repoFullName, $compareSpec, $query);
        }

        return sprintf('%s/%s/compare/%s?%s', $webBase, $repoFullName, rawurlencode($baseBranch), $query);
    }

    /**
     * Build a GitHub Pull Requests search URL filtered by `LT-<id>`.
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
     * Build a ready-to-paste AI IDE prompt (Cursor / Antigravity / Claude Code)
     * that drives the Leantime MCP -> git checkout -> PR creation workflow.
     */
    public static function buildAiWorkPrompt(
        int $ticketId,
        string $repoFullName,
        string $baseBranch,
        string $branchName,
        string $leantimeBaseUrl,
    ): string {
        $taskUrl = rtrim($leantimeBaseUrl, '/').'/#/tickets/showTicket/'.$ticketId;

        return sprintf(
            'Work on Leantime task #%d (LT-%d): read full requirements via Leantime MCP get_ticket(%d), checkout branch `%s` from `%s` in repo `%s`, implement and verify the changes, then push and open a PR with `[LT-%d]` in the title referencing %s.',
            $ticketId,
            $ticketId,
            $ticketId,
            $branchName,
            $baseBranch,
            $repoFullName,
            $ticketId,
            $taskUrl
        );
    }
}
