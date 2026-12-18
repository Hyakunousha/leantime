<?php

namespace Leantime\Plugins\GithubPr\Services;

/**
 * Single source of truth for multi-repository label derivation, keyword normalization,
 * tiered ticket-to-repository matching, and active target-repo resolution.
 *
 * Pure stateless helper (no DB or session dependencies) shared by TicketPanel,
 * Api, ProjectSettings, and Kanban badge rendering.
 */
class RepoResolver
{
    public const MAX_LABEL_LENGTH = 50;

    public const MAX_MATCH_TAGS_LENGTH = 255;

    /**
     * Extract short repository name (`owner/repo` -> `repo`).
     */
    public static function deriveShortName(string $repoFullName): string
    {
        $trimmed = trim($repoFullName);
        if ($trimmed === '') {
            return '';
        }

        $pos = strrpos($trimmed, '/');

        return $pos === false ? $trimmed : substr($trimmed, $pos + 1);
    }

    /**
     * Extract repository owner (`owner/repo` -> `owner`).
     */
    public static function deriveOwner(string $repoFullName): string
    {
        $trimmed = trim($repoFullName);
        $pos = strpos($trimmed, '/');

        return $pos === false ? '' : substr($trimmed, 0, $pos);
    }

    /**
     * Return a shared GitHub organization/owner if every bound repo belongs to the same owner.
     *
     * @param  array<int, array<string, mixed>>  $projectRepos
     */
    public static function resolveSharedOwner(array $projectRepos): ?string
    {
        $shared = null;
        foreach ($projectRepos as $repo) {
            $owner = self::deriveOwner((string) ($repo['repo_full_name'] ?? ''));
            if ($owner === '') {
                return null;
            }
            if ($shared === null) {
                $shared = $owner;
            } elseif (strcasecmp($shared, $owner) !== 0) {
                return null;
            }
        }

        return $shared;
    }

    /**
     * Sanitize an optional repository role label (`Backend`, `Frontend`, `App`, etc.).
     */
    public static function sanitizeLabel(?string $label): ?string
    {
        if ($label === null) {
            return null;
        }

        $clean = trim(preg_replace('/\s+/u', ' ', $label) ?? $label);
        if ($clean === '') {
            return null;
        }

        return mb_substr($clean, 0, self::MAX_LABEL_LENGTH);
    }

    /**
     * Resolve display label for a project repository binding: configured label or short repo name.
     *
     * @param  array<string, mixed>  $repoBinding
     */
    public static function resolveLabel(array $repoBinding): string
    {
        $configured = self::sanitizeLabel(
            isset($repoBinding['repo_label']) ? (string) $repoBinding['repo_label'] : null
        );
        if ($configured !== null) {
            return $configured;
        }

        return self::deriveShortName((string) ($repoBinding['repo_full_name'] ?? ''));
    }

    /**
     * Build a map of `repo_full_name => display_label` for a project's bound repositories.
     *
     * @param  array<int, array<string, mixed>>  $projectRepos
     * @return array<string, string>
     */
    public static function buildRepoLabelMap(array $projectRepos): array
    {
        $map = [];
        foreach ($projectRepos as $repo) {
            $name = (string) ($repo['repo_full_name'] ?? '');
            if ($name !== '') {
                $map[$name] = self::resolveLabel($repo);
            }
        }

        return $map;
    }

    /**
     * Case-insensitive lookup of a repository's display label with fallback to short repo name.
     *
     * @param  array<string, string>  $repoLabelMap
     */
    public static function lookupRepoLabel(array $repoLabelMap, string $repoFullName): string
    {
        $trimmed = trim($repoFullName);
        if ($trimmed === '') {
            return '';
        }

        if (isset($repoLabelMap[$trimmed]) && $repoLabelMap[$trimmed] !== '') {
            return $repoLabelMap[$trimmed];
        }

        foreach ($repoLabelMap as $key => $label) {
            if (strcasecmp($key, $trimmed) === 0 && $label !== '') {
                return $label;
            }
        }

        return self::deriveShortName($trimmed);
    }

    /**
     * Normalize comma-separated auto-match keywords (supports ASCII/Chinese commas, deduplicates, lowercases).
     */
    public static function normalizeMatchTags(?string $raw): string
    {
        if ($raw === null || trim($raw) === '') {
            return '';
        }

        $parts = preg_split('/[,，;\r\n]+/u', $raw) ?: [];
        $unique = [];
        foreach ($parts as $part) {
            $token = mb_strtolower(trim($part));
            if ($token !== '' && ! isset($unique[$token])) {
                $unique[$token] = $token;
            }
        }

        $joined = implode(',', array_values($unique));
        if (mb_strlen($joined) <= self::MAX_MATCH_TAGS_LENGTH) {
            return $joined;
        }

        // Trim cleanly on token boundary so a keyword is never cut in half.
        $fitted = [];
        $len = 0;
        foreach ($unique as $token) {
            $addLen = ($fitted === [] ? 0 : 1) + mb_strlen($token);
            if ($len + $addLen > self::MAX_MATCH_TAGS_LENGTH) {
                break;
            }
            $fitted[] = $token;
            $len += $addLen;
        }

        return implode(',', $fitted);
    }

    /**
     * Parse normalized lowercase keyword tokens from a repository's `match_tags` string.
     *
     * @return array<int, string>
     */
    public static function parseMatchTags(?string $raw): array
    {
        $normalized = self::normalizeMatchTags($raw);
        if ($normalized === '') {
            return [];
        }

        return explode(',', $normalized);
    }

    /**
     * Match a ticket's tags and headline against a project's bound repositories using tiered priority:
     *   1. Ticket tags (highest signal — e.g. `frontend` tag beats incidental mention of "backend" in headline)
     *   2. Leading bracketed prefix in headline (e.g. `[Frontend] ...` or `(Backend) ...`)
     *   3. Full headline token-boundary match
     *
     * Returns a binding ONLY when a single repository matches unambiguously at the highest matching tier;
     * returns null when zero or multiple repositories tie so the caller falls back cleanly without guessing.
     *
     * @param  array<int, array<string, mixed>>  $projectRepos
     * @return array<string, mixed>|null
     */
    public static function matchTicketToRepo(array $projectRepos, string $headline, string $tags = ''): ?array
    {
        if (count($projectRepos) === 0) {
            return null;
        }

        $repoKeywords = [];
        foreach ($projectRepos as $index => $repo) {
            $keywords = self::parseMatchTags(isset($repo['match_tags']) ? (string) $repo['match_tags'] : null);
            $label = self::sanitizeLabel(isset($repo['repo_label']) ? (string) $repo['repo_label'] : null);
            if ($label !== null) {
                $lowerLabel = mb_strtolower($label);
                if (! in_array($lowerLabel, $keywords, true)) {
                    $keywords[] = $lowerLabel;
                }
            }
            if ($keywords !== []) {
                $repoKeywords[$index] = $keywords;
            }
        }

        if ($repoKeywords === []) {
            return null;
        }

        $tagTokens = self::parseMatchTags($tags);
        $cleanHeadline = trim(strip_tags($headline));
        $prefixText = self::extractLeadingPrefix($cleanHeadline);

        // Tier 1: Explicit ticket tags.
        if ($tagTokens !== []) {
            $tagMatches = [];
            foreach ($repoKeywords as $index => $keywords) {
                if (self::matchesAnyKeywordInTags($keywords, $tagTokens)) {
                    $tagMatches[] = $index;
                }
            }
            if (count($tagMatches) === 1) {
                return $projectRepos[$tagMatches[0]];
            }
            if (count($tagMatches) > 1) {
                // Multiple repos matched explicit tags; narrow by leading prefix if possible, otherwise ambiguous.
                if ($prefixText !== '') {
                    $narrowed = [];
                    foreach ($tagMatches as $index) {
                        if (self::matchesAnyKeywordInText($repoKeywords[$index], $prefixText)) {
                            $narrowed[] = $index;
                        }
                    }
                    if (count($narrowed) === 1) {
                        return $projectRepos[$narrowed[0]];
                    }
                }

                return null;
            }
        }

        // Tier 2: Leading `[Frontend]` / `(Backend)` / `Frontend:` headline prefix.
        if ($prefixText !== '') {
            $prefixMatches = [];
            foreach ($repoKeywords as $index => $keywords) {
                if (self::matchesAnyKeywordInText($keywords, $prefixText)) {
                    $prefixMatches[] = $index;
                }
            }
            if (count($prefixMatches) === 1) {
                return $projectRepos[$prefixMatches[0]];
            }
            if (count($prefixMatches) > 1) {
                return null;
            }
        }

        // Tier 3: Whole headline boundary match.
        if ($cleanHeadline !== '') {
            $headlineMatches = [];
            foreach ($repoKeywords as $index => $keywords) {
                if (self::matchesAnyKeywordInText($keywords, $cleanHeadline)) {
                    $headlineMatches[] = $index;
                }
            }
            if (count($headlineMatches) === 1) {
                return $projectRepos[$headlineMatches[0]];
            }
        }

        return null;
    }

    /**
     * Resolve the active target repository for a ticket using strict precedence:
     *   1. Explicit user-pinned repo for this ticket (if still bound to the project)
     *   2. Linked PR repository (preferring open/draft PRs, then latest updated PR bound to project)
     *   3. Active branch repository (latest active branch bound to project)
     *   4. Automatic tag/headline keyword match (`matchTicketToRepo`)
     *   5. Project default repository (`$projectRepos[0]`)
     *
     * @param  array<int, array<string, mixed>>  $projectRepos
     * @param  array<int, array<string, mixed>>  $prs
     * @param  array<int, array<string, mixed>>  $branches
     * @return array{repo: array<string, mixed>|null, source: string, auto_matched_repo: string|null}
     */
    public static function resolveTargetRepo(
        array $projectRepos,
        ?string $explicitRepo,
        array $prs,
        array $branches,
        string $headline = '',
        string $tags = '',
    ): array {
        if ($projectRepos === []) {
            return [
                'repo' => null,
                'source' => 'none',
                'auto_matched_repo' => null,
            ];
        }

        $byName = [];
        foreach ($projectRepos as $repo) {
            $name = (string) ($repo['repo_full_name'] ?? '');
            if ($name !== '') {
                $byName[strtolower($name)] = $repo;
            }
        }

        $autoMatch = self::matchTicketToRepo($projectRepos, $headline, $tags);
        $autoMatchedName = $autoMatch !== null ? (string) $autoMatch['repo_full_name'] : null;

        // 1. Explicit pinned selection.
        if ($explicitRepo !== null && trim($explicitRepo) !== '') {
            $key = strtolower(trim($explicitRepo));
            if (isset($byName[$key])) {
                return [
                    'repo' => $byName[$key],
                    'source' => 'explicit',
                    'auto_matched_repo' => $autoMatchedName,
                ];
            }
        }

        // 2. Linked PRs: prefer active (open/draft) PRs first, then any PR bound to project.
        $activePrRepo = null;
        $anyPrRepo = null;
        foreach ($prs as $pr) {
            $key = strtolower(trim((string) ($pr['repo_full_name'] ?? '')));
            if ($key === '' || ! isset($byName[$key])) {
                continue;
            }
            $state = (string) ($pr['state'] ?? '');
            if ($activePrRepo === null && ($state === 'open' || $state === 'draft')) {
                $activePrRepo = $byName[$key];
            }
            if ($anyPrRepo === null) {
                $anyPrRepo = $byName[$key];
            }
        }
        $prRepo = $activePrRepo ?? $anyPrRepo;
        if ($prRepo !== null) {
            return [
                'repo' => $prRepo,
                'source' => 'pr',
                'auto_matched_repo' => $autoMatchedName,
            ];
        }

        // 3. Active branches bound to project.
        foreach ($branches as $branch) {
            $key = strtolower(trim((string) ($branch['repo_full_name'] ?? '')));
            if ($key !== '' && isset($byName[$key])) {
                return [
                    'repo' => $byName[$key],
                    'source' => 'branch',
                    'auto_matched_repo' => $autoMatchedName,
                ];
            }
        }

        // 4. Tag / headline auto-match.
        if ($autoMatch !== null) {
            return [
                'repo' => $autoMatch,
                'source' => 'tag_match',
                'auto_matched_repo' => $autoMatchedName,
            ];
        }

        // 5. Project default repo (already ordered by is_default DESC).
        return [
            'repo' => $projectRepos[0],
            'source' => 'default',
            'auto_matched_repo' => $autoMatchedName,
        ];
    }

    /**
     * Group active branches by lowercase `repo_full_name`, preserving recency order.
     *
     * @param  array<int, array<string, mixed>>  $branches
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function indexBranchesByRepo(array $branches): array
    {
        $indexed = [];
        foreach ($branches as $branch) {
            $key = strtolower(trim((string) ($branch['repo_full_name'] ?? '')));
            if ($key === '') {
                continue;
            }
            $indexed[$key][] = $branch;
        }

        return $indexed;
    }

    /**
     * Extract leading bracket/prefix tags from a headline, e.g. `[Frontend] [iOS] ...` -> `Frontend iOS`,
     * or `Frontend: ...` -> `Frontend`.
     */
    private static function extractLeadingPrefix(string $headline): string
    {
        if ($headline === '') {
            return '';
        }

        // Collect all consecutive leading [...] or (...) or 【...】 tags.
        if (preg_match('/^(?:\s*[\[\(【]([^\]\)】]{1,40})[\]\)】])+/', $headline, $full)) {
            preg_match_all('/[\[\(【]([^\]\)】]{1,40})[\]\)】]/u', $full[0], $parts);
            if (! empty($parts[1])) {
                return implode(' ', array_map('trim', $parts[1]));
            }
        }

        // Also support `Frontend: ...` or `Backend - ...` prefixes.
        if (preg_match('/^\s*([A-Za-z0-9_\-\x{4e00}-\x{9fff}]{2,24})\s*(?::|：|\s-\s)/u', $headline, $m)) {
            return trim($m[1]);
        }

        return '';
    }

    /**
     * @param  array<int, string>  $keywords
     * @param  array<int, string>  $tagTokens
     */
    private static function matchesAnyKeywordInTags(array $keywords, array $tagTokens): bool
    {
        foreach ($keywords as $kw) {
            foreach ($tagTokens as $tag) {
                if ($tag === $kw || self::keywordMatchesText($kw, $tag)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $keywords
     */
    private static function matchesAnyKeywordInText(array $keywords, string $text): bool
    {
        foreach ($keywords as $kw) {
            if (self::keywordMatchesText($kw, $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Match ASCII keywords on alphanumeric boundaries (prevents `app` matching `apple` or `api` matching `rapid`),
     * and match non-ASCII keywords (e.g. `前端`, `后端`) via case-insensitive substring check.
     */
    private static function keywordMatchesText(string $keyword, string $text): bool
    {
        if ($keyword === '' || $text === '') {
            return false;
        }

        if (preg_match('/^[a-z0-9][a-z0-9._\-\/\s]*[a-z0-9]$|^[a-z0-9]$/i', $keyword)) {
            $pattern = '/(?<![A-Za-z0-9])'.preg_quote($keyword, '/').'(?![A-Za-z0-9])/i';

            return (bool) preg_match($pattern, $text);
        }

        return mb_stripos($text, $keyword) !== false;
    }
}
