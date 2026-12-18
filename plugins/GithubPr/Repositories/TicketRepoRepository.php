<?php

namespace Leantime\Plugins\GithubPr\Repositories;

use Illuminate\Database\ConnectionInterface;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Plugins\GithubPr\Services\GithubPr as SchemaService;

/**
 * Persists a ticket's explicit target repository selection (`zp_github_ticket_repos`).
 */
class TicketRepoRepository
{
    private ConnectionInterface $db;

    public function __construct(
        DbCore $db,
        private readonly SchemaService $schemaService,
    ) {
        $this->db = $db->getConnection();
    }

    public function getRepoForTicket(int $ticketId): ?string
    {
        if ($ticketId <= 0) {
            return null;
        }

        $this->schemaService->ensureSchema();

        $row = $this->db->table('zp_github_ticket_repos')
            ->select('repo_full_name')
            ->where('ticket_id', $ticketId)
            ->first();

        if ($row === null) {
            return null;
        }

        $repo = trim((string) ($row->repo_full_name ?? ''));

        return $repo !== '' ? $repo : null;
    }

    public function setRepoForTicket(int $ticketId, string $repoFullName, ?int $userId = null): void
    {
        if ($ticketId <= 0 || trim($repoFullName) === '') {
            return;
        }

        $this->schemaService->ensureSchema();

        $now = date('Y-m-d H:i:s');
        $repo = trim($repoFullName);

        $existing = $this->db->table('zp_github_ticket_repos')
            ->where('ticket_id', $ticketId)
            ->first();

        if ($existing !== null) {
            $this->db->table('zp_github_ticket_repos')
                ->where('ticket_id', $ticketId)
                ->update([
                    'repo_full_name' => $repo,
                    'updated_by_user_id' => $userId,
                    'updated_at' => $now,
                ]);
        } else {
            $this->db->table('zp_github_ticket_repos')->insert([
                'ticket_id' => $ticketId,
                'repo_full_name' => $repo,
                'updated_by_user_id' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function clearRepoForTicket(int $ticketId): void
    {
        if ($ticketId <= 0) {
            return;
        }

        $this->schemaService->ensureSchema();

        $this->db->table('zp_github_ticket_repos')
            ->where('ticket_id', $ticketId)
            ->delete();
    }

    /**
     * Remove explicit ticket pointers inside a project when a repository is unbound from that project.
     */
    public function clearByProjectAndRepo(int $projectId, string $repoFullName): void
    {
        if ($projectId <= 0 || trim($repoFullName) === '') {
            return;
        }

        $this->schemaService->ensureSchema();

        $this->db->table('zp_github_ticket_repos')
            ->where('repo_full_name', trim($repoFullName))
            ->whereExists(function ($query) use ($projectId): void {
                $query->selectRaw('1')
                    ->from('zp_tickets')
                    ->whereColumn('zp_tickets.id', 'zp_github_ticket_repos.ticket_id')
                    ->where('zp_tickets.projectId', $projectId);
            })
            ->delete();
    }
}
