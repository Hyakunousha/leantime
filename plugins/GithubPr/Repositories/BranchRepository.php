<?php

namespace Leantime\Plugins\GithubPr\Repositories;

use Illuminate\Database\ConnectionInterface;
use Leantime\Core\Db\Db as DbCore;

class BranchRepository
{
    private ConnectionInterface $db;

    public function __construct(DbCore $db)
    {
        $this->db = $db->getConnection();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getActiveByTicket(int $ticketId): array
    {
        $rows = $this->db->table('zp_github_branches')
            ->where('ticket_id', $ticketId)
            ->where('status', 'active')
            ->orderByDesc('id')
            ->get();

        return array_map(fn ($row) => (array) $row, $rows->toArray());
    }

    public function upsert(
        int $ticketId,
        string $repoFullName,
        string $branchName,
        string $baseBranch,
        ?int $createdByUserId = null,
    ): void {
        $existing = $this->db->table('zp_github_branches')
            ->where('repo_full_name', $repoFullName)
            ->where('branch_name', $branchName)
            ->first();

        if ($existing !== null) {
            $this->db->table('zp_github_branches')
                ->where('id', $existing->id)
                ->update([
                    'ticket_id' => $ticketId,
                    'base_branch' => $baseBranch,
                    'status' => 'active',
                ]);
        } else {
            $this->db->table('zp_github_branches')->insert([
                'ticket_id' => $ticketId,
                'repo_full_name' => $repoFullName,
                'branch_name' => $branchName,
                'base_branch' => $baseBranch,
                'created_by_user_id' => $createdByUserId,
                'status' => 'active',
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }
    }

    public function markDeleted(string $repoFullName, string $branchName): void
    {
        $this->db->table('zp_github_branches')
            ->where('repo_full_name', $repoFullName)
            ->where('branch_name', $branchName)
            ->update(['status' => 'deleted']);
    }

    /**
     * Reassign a mistakenly attached branch back to its owning ticket when unlinking a cross-referenced PR.
     */
    public function reassignIfOwnedByTicket(
        int $currentTicketId,
        string $repoFullName,
        string $branchName,
        int $ownerTicketId,
    ): void {
        if ($currentTicketId <= 0 || $ownerTicketId <= 0 || $currentTicketId === $ownerTicketId) {
            return;
        }

        $this->db->table('zp_github_branches')
            ->where('ticket_id', $currentTicketId)
            ->where('repo_full_name', $repoFullName)
            ->where('branch_name', $branchName)
            ->update(['ticket_id' => $ownerTicketId]);
    }
}
