<?php

namespace Leantime\Plugins\GithubPr\Repositories;

use Illuminate\Database\ConnectionInterface;
use Leantime\Core\Db\Db as DbCore;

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
