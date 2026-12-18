<?php

namespace Leantime\Plugins\GithubPr\Repositories;

use Illuminate\Database\ConnectionInterface;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Plugins\GithubPr\Services\RepoResolver;

class PrRepository
{
    private ConnectionInterface $db;

    public function __construct(DbCore $db)
    {
        $this->db = $db->getConnection();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getByTicket(int $ticketId): array
    {
        $rows = $this->db->table('zp_github_prs')
            ->where('ticket_id', $ticketId)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        return array_map(fn ($row) => $this->hydrate((array) $row), $rows->toArray());
    }

    /**
     * Batch-load PR summaries for multiple tickets in a single IN(...) query (no N+1).
     *
     * @param  array<int, int>  $ticketIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function getByTickets(array $ticketIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ticketIds), fn ($id) => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $rows = $this->db->table('zp_github_prs')
            ->whereIn('ticket_id', $ids)
            ->orderByDesc('updated_at')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $hydrated = $this->hydrate((array) $row);
            $grouped[$hydrated['ticket_id']][] = $hydrated;
        }

        return $grouped;
    }

    /**
     * Batch-load all linked PRs for a project in a single JOIN query (zero N+1 for Kanban).
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function getByProject(int $projectId): array
    {
        if ($projectId <= 0) {
            return [];
        }

        $rows = $this->db->table('zp_github_prs as pr')
            ->select('pr.*')
            ->join('zp_tickets as t', 't.id', '=', 'pr.ticket_id')
            ->where('t.projectId', $projectId)
            ->orderByDesc('pr.updated_at')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $hydrated = $this->hydrate((array) $row);
            $grouped[$hydrated['ticket_id']][] = $hydrated;
        }

        return $grouped;
    }

    /**
     * Produce a compact Kanban badge summary (`label`, `tone`, `url`, `title`, optional `pills`)
     * for a ticket's PR list. Multi-repo projects include short repo labels (`[Backend]`, `[Frontend]`)
     * and clickable per-PR pills (up to 3) so teams can see & jump to each side directly from Kanban.
     *
     * @param  array<int, array<string, mixed>>  $prs
     * @param  array<string, string>  $repoLabels  Map of `repo_full_name => display_label`
     * @return array{label: string, tone: string, url: string, title?: string, pills?: array<int, array{label: string, tone: string, url: string, title: string}>}|null
     */
    public static function summarizeForKanbanBadge(array $prs, array $repoLabels = [], bool $isMultiRepo = false): ?array
    {
        if ($prs === []) {
            return null;
        }

        $distinctRepos = [];
        foreach ($prs as $pr) {
            $repoName = trim((string) ($pr['repo_full_name'] ?? ''));
            if ($repoName !== '') {
                $distinctRepos[strtolower($repoName)] = true;
            }
        }
        $showRepoPrefix = $isMultiRepo || count($repoLabels) > 1 || count($distinctRepos) > 1;

        // Ignore abandoned `closed` PRs when active or merged PRs exist for this ticket.
        $nonClosed = array_values(array_filter(
            $prs,
            static fn (array $pr): bool => ($pr['state'] ?? '') !== 'closed'
        ));
        $relevant = $nonClosed !== [] ? $nonClosed : $prs;
        $count = count($relevant);

        if ($count === 1) {
            $pr = $relevant[0];
            $prefix = $showRepoPrefix ? self::resolvePrRepoLabel($pr, $repoLabels) : null;
            $single = self::buildSinglePrBadge($pr, $prefix);

            return [
                'label' => $single['label'],
                'tone' => $single['tone'],
                'url' => $single['url'],
                'title' => $single['title'],
                'pills' => [[
                    'label' => $single['label'],
                    'tone' => $single['tone'],
                    'url' => $single['url'],
                    'title' => $single['title'],
                ]],
            ];
        }

        $merged = 0;
        $closed = 0;
        $hasIssue = false;
        $pills = [];
        $shortParts = [];
        $tooltipParts = [];

        foreach ($relevant as $pr) {
            $state = (string) ($pr['state'] ?? 'open');
            if ($state === 'merged') {
                $merged++;
            } elseif ($state === 'closed') {
                $closed++;
            } elseif (
                ($pr['review_state'] ?? '') === 'changes_requested'
                || ($pr['ci_state'] ?? '') === 'failure'
                || ($pr['mergeable'] ?? null) === false
            ) {
                $hasIssue = true;
            }

            $prefix = $showRepoPrefix ? self::resolvePrRepoLabel($pr, $repoLabels) : null;
            $badge = self::buildSinglePrBadge($pr, $prefix);
            $pills[] = $badge;
            $tooltipParts[] = $badge['title'];

            if ($prefix !== null && $prefix !== '') {
                $shortParts[] = sprintf('[%s] %s', $prefix, $badge['status_text']);
            }
        }

        $allMerged = $merged === $count;
        $allClosed = $closed === $count;
        $tone = $allMerged ? 'merged' : ($allClosed ? 'closed' : ($hasIssue ? 'warning' : 'open'));

        if ($showRepoPrefix && $count <= 3 && count($shortParts) === $count) {
            $label = implode(' · ', $shortParts);
        } elseif ($allClosed) {
            $label = sprintf('%d/%d PRs Closed', $closed, $count);
        } else {
            $label = sprintf('%d/%d PRs Merged', $merged, $count);
        }

        $result = [
            'label' => $label,
            'tone' => $tone,
            'url' => (string) ($relevant[0]['url'] ?? ''),
            'title' => implode("\n", $tooltipParts),
        ];

        if ($showRepoPrefix && $count <= 3) {
            $result['pills'] = array_map(
                static fn (array $p): array => [
                    'label' => $p['label'],
                    'tone' => $p['tone'],
                    'url' => $p['url'],
                    'title' => $p['title'],
                ],
                $pills
            );
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $pr
     * @param  array<string, string>  $repoLabels
     */
    private static function resolvePrRepoLabel(array $pr, array $repoLabels): string
    {
        return RepoResolver::lookupRepoLabel($repoLabels, (string) ($pr['repo_full_name'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $pr
     * @return array{label: string, tone: string, url: string, title: string, status_text: string}
     */
    private static function buildSinglePrBadge(array $pr, ?string $repoPrefix): array
    {
        $num = (int) ($pr['pr_number'] ?? 0);
        $state = (string) ($pr['state'] ?? 'open');
        $review = (string) ($pr['review_state'] ?? 'pending');
        $ci = (string) ($pr['ci_state'] ?? 'unknown');
        $url = (string) ($pr['url'] ?? '');
        $repoFullName = trim((string) ($pr['repo_full_name'] ?? ''));
        $prTitle = trim((string) ($pr['title'] ?? ''));

        if ($state === 'merged') {
            $statusText = 'Merged';
            $tone = 'merged';
        } elseif ($state === 'closed') {
            $statusText = 'Closed';
            $tone = 'closed';
        } elseif ($state === 'draft') {
            $statusText = 'Draft';
            $tone = 'draft';
        } elseif ($review === 'changes_requested' || $ci === 'failure' || ($pr['mergeable'] ?? null) === false) {
            $statusText = $review === 'changes_requested' ? 'Changes' : ($ci === 'failure' ? 'CI Failed' : 'Conflict');
            $tone = 'warning';
        } elseif ($review === 'approved') {
            $statusText = 'Approved';
            $tone = 'approved';
        } else {
            $statusText = 'Open';
            $tone = 'open';
        }

        $label = ($repoPrefix !== null && $repoPrefix !== '')
            ? sprintf('[%s] #%d · %s', $repoPrefix, $num, $statusText)
            : sprintf('PR #%d · %s', $num, $statusText);

        $ref = $repoFullName !== '' ? sprintf('%s#%d', $repoFullName, $num) : sprintf('PR #%d', $num);
        $title = $prTitle !== ''
            ? sprintf('%s — %s (%s)', $ref, $prTitle, $statusText)
            : sprintf('%s (%s)', $ref, $statusText);

        return [
            'label' => $label,
            'tone' => $tone,
            'url' => $url,
            'title' => $title,
            'status_text' => $statusText,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getByRepoAndNumber(string $repoFullName, int $prNumber): array
    {
        $rows = $this->db->table('zp_github_prs')
            ->where('repo_full_name', $repoFullName)
            ->where('pr_number', $prNumber)
            ->get();

        return array_map(fn ($row) => $this->hydrate((array) $row), $rows->toArray());
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getByRepoAndHeadBranch(string $repoFullName, string $headBranch): array
    {
        $rows = $this->db->table('zp_github_prs')
            ->where('repo_full_name', $repoFullName)
            ->where('head_branch', $headBranch)
            ->get();

        return array_map(fn ($row) => $this->hydrate((array) $row), $rows->toArray());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $row = $this->db->table('zp_github_prs')
            ->where('id', $id)
            ->first();

        return $row !== null ? $this->hydrate((array) $row) : null;
    }

    /**
     * Insert or update a ticket <-> PR link with the latest metadata snapshot.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function upsertForTicket(int $ticketId, array $snapshot): void
    {
        $now = date('Y-m-d H:i:s');
        $repoFullName = (string) $snapshot['repo_full_name'];
        $prNumber = (int) $snapshot['pr_number'];

        $existing = $this->db->table('zp_github_prs')
            ->where('ticket_id', $ticketId)
            ->where('repo_full_name', $repoFullName)
            ->where('pr_number', $prNumber)
            ->first();

        $payload = [
            'title' => mb_substr((string) ($snapshot['title'] ?? ''), 0, 500),
            'url' => (string) ($snapshot['url'] ?? ''),
            'head_branch' => (string) ($snapshot['head_branch'] ?? ''),
            'base_branch' => (string) ($snapshot['base_branch'] ?? ''),
            'state' => (string) ($snapshot['state'] ?? 'open'),
            'review_state' => (string) ($snapshot['review_state'] ?? 'pending'),
            'reviewers_json' => json_encode($snapshot['reviewers'] ?? [], JSON_THROW_ON_ERROR),
            'ci_state' => (string) ($snapshot['ci_state'] ?? 'unknown'),
            'ci_url' => $snapshot['ci_url'] ?? null,
            'mergeable' => $snapshot['mergeable'] ?? null,
            'mergeable_state' => $snapshot['mergeable_state'] ?? null,
            'additions' => (int) ($snapshot['additions'] ?? 0),
            'deletions' => (int) ($snapshot['deletions'] ?? 0),
            'changed_files' => (int) ($snapshot['changed_files'] ?? 0),
            'author_login' => $snapshot['author_login'] ?? null,
            'synced_at' => $now,
            'updated_at' => $now,
        ];

        if ($existing !== null) {
            $this->db->table('zp_github_prs')
                ->where('id', $existing->id)
                ->update($payload);
        } else {
            $this->db->table('zp_github_prs')->insert(array_merge($payload, [
                'ticket_id' => $ticketId,
                'repo_full_name' => $repoFullName,
                'pr_number' => $prNumber,
                'created_at' => $now,
            ]));
        }
    }

    /**
     * Update CI state on all ticket links matching a repo + PR number.
     */
    public function updateCiForPr(string $repoFullName, int $prNumber, string $ciState, ?string $ciUrl): void
    {
        $now = date('Y-m-d H:i:s');

        $this->db->table('zp_github_prs')
            ->where('repo_full_name', $repoFullName)
            ->where('pr_number', $prNumber)
            ->update([
                'ci_state' => $ciState,
                'ci_url' => $ciUrl,
                'synced_at' => $now,
                'updated_at' => $now,
            ]);
    }

    public function unlink(int $ticketId, int $prRowId): void
    {
        $this->db->table('zp_github_prs')
            ->where('id', $prRowId)
            ->where('ticket_id', $ticketId)
            ->delete();
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $reviewers = [];
        if (! empty($row['reviewers_json'])) {
            $decoded = json_decode((string) $row['reviewers_json'], true);
            if (is_array($decoded)) {
                $reviewers = $decoded;
            }
        }

        $row['id'] = (int) $row['id'];
        $row['ticket_id'] = (int) $row['ticket_id'];
        $row['pr_number'] = (int) $row['pr_number'];
        $row['additions'] = (int) ($row['additions'] ?? 0);
        $row['deletions'] = (int) ($row['deletions'] ?? 0);
        $row['changed_files'] = (int) ($row['changed_files'] ?? 0);
        $row['mergeable'] = $row['mergeable'] === null ? null : (bool) $row['mergeable'];
        $row['reviewers'] = $reviewers;

        return $row;
    }
}
