<?php

namespace Leantime\Plugins\GithubPr\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Plugins\GithubPr\Repositories\PrRepository;
use Leantime\Plugins\GithubPr\Repositories\ProjectRepoRepository;

/**
 * Sessionless-safe ticket status transition and activity comment service.
 *
 * Operates directly via the database connection instead of session-dependent domain
 * services so it executes reliably inside unauthenticated GitHub Webhook requests.
 */
class TicketStatusService
{
    private ConnectionInterface $db;

    public function __construct(
        DbCore $db,
        private readonly ProjectRepoRepository $projectRepoRepo,
        private readonly PrRepository $prRepo,
        private readonly GithubAppConfig $config,
    ) {
        $this->db = $db->getConnection();
    }

    /**
     * Look up minimal ticket info (`id`, `projectId`, `status`, `headline`, `type`, `tags`) without session checks.
     *
     * @return array{id: int, projectId: int, status: int, headline: string, type: string, tags: string}|null
     */
    public function findTicket(int $ticketId): ?array
    {
        $row = $this->db->table('zp_tickets')
            ->select('id', 'projectId', 'status', 'headline', 'type', 'tags')
            ->where('id', $ticketId)
            ->first();

        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row->id,
            'projectId' => (int) $row->projectId,
            'status' => (int) $row->status,
            'headline' => (string) ($row->headline ?? ''),
            'type' => strtolower(trim((string) ($row->type ?? 'task'))),
            'tags' => trim((string) ($row->tags ?? '')),
        ];
    }

    /**
     * Evaluate whether a PR lifecycle trigger should transition the ticket status,
     * applying the multi-PR all-merged guard for `on_merge`.
     *
     * @param  array<string, mixed>  $autoConfig
     * @param  array<int, array<string, mixed>>  $allTicketPrs
     */
    public static function resolveTargetStatus(string $trigger, array $autoConfig, array $allTicketPrs): ?int
    {
        if (empty($autoConfig['enabled'])) {
            return null;
        }

        $keyMap = [
            'opened' => 'on_open',
            'ready_for_review' => 'on_review',
            'changes_requested' => 'on_changes',
            'merged' => 'on_merge',
        ];

        $configKey = $keyMap[$trigger] ?? null;
        if ($configKey === null || ! array_key_exists($configKey, $autoConfig)) {
            return null;
        }

        $rawTarget = $autoConfig[$configKey];
        if ($rawTarget === '' || $rawTarget === null) {
            return null;
        }

        // Guard: transition on merge when at least one PR is merged and NO PR remains open/draft.
        // Closed (unmerged/abandoned) PRs do not block completion once a replacement PR is merged.
        if ($trigger === 'merged') {
            if ($allTicketPrs === []) {
                return null;
            }
            $mergedCount = 0;
            foreach ($allTicketPrs as $pr) {
                $state = (string) ($pr['state'] ?? '');
                if ($state === 'merged') {
                    $mergedCount++;
                } elseif ($state !== 'closed') {
                    return null;
                }
            }
            if ($mergedCount === 0) {
                return null;
            }
        }

        return (int) $rawTarget;
    }

    /**
     * Apply configured status transition & optional activity comment for a PR event.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function handlePrLifecycleEvent(int $ticketId, string $repoFullName, string $trigger, array $snapshot): void
    {
        $ticket = $this->findTicket($ticketId);
        if ($ticket === null) {
            return;
        }

        $binding = $this->projectRepoRepo->findByProjectAndRepo($ticket['projectId'], $repoFullName);
        if ($binding === null) {
            return;
        }

        $autoConfig = is_array($binding['auto_status_config'] ?? null) ? $binding['auto_status_config'] : [];
        $allPrs = $this->prRepo->getByTicket($ticketId);

        $targetStatus = self::resolveTargetStatus($trigger, $autoConfig, $allPrs);
        if ($targetStatus !== null && $targetStatus !== $ticket['status']) {
            $this->db->table('zp_tickets')
                ->where('id', $ticketId)
                ->update([
                    'status' => $targetStatus,
                    'modified' => date('Y-m-d H:i:s'),
                ]);

            Log::info('GithubPr: auto-transitioned ticket status', [
                'ticket_id' => $ticketId,
                'from' => $ticket['status'],
                'to' => $targetStatus,
                'trigger' => $trigger,
                'pr' => $repoFullName.'#'.($snapshot['pr_number'] ?? ''),
            ]);
        }

        if (! empty($autoConfig['post_comments']) && in_array($trigger, ['opened', 'merged'], true)) {
            $this->postPrComment($ticketId, $trigger, $snapshot);
        }
    }

    /**
     * Post a concise, escaped HTML comment on a ticket for major PR events.
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function postPrComment(int $ticketId, string $trigger, array $snapshot): void
    {
        $repo = htmlspecialchars((string) ($snapshot['repo_full_name'] ?? ''), ENT_QUOTES, 'UTF-8');
        $number = (int) ($snapshot['pr_number'] ?? 0);
        $title = htmlspecialchars((string) ($snapshot['title'] ?? ''), ENT_QUOTES, 'UTF-8');
        $url = htmlspecialchars((string) ($snapshot['url'] ?? ''), ENT_QUOTES, 'UTF-8');
        $author = htmlspecialchars((string) ($snapshot['author_login'] ?? 'GitHub'), ENT_QUOTES, 'UTF-8');

        $verb = $trigger === 'merged' ? 'merged' : 'opened';
        $text = sprintf(
            '<p><strong>[GitHub]</strong> PR <a href="%s" target="_blank" rel="noopener noreferrer">%s#%d</a> (%s) was %s by <code>%s</code>.</p>',
            $url,
            $repo,
            $number,
            $title,
            $verb,
            $author
        );

        $this->db->table('zp_comment')->insert([
            'text' => $text,
            'userId' => $this->config->getSystemUserId(),
            'date' => date('Y-m-d H:i:s'),
            'moduleId' => $ticketId,
            'module' => 'ticket',
            'commentParent' => 0,
            'status' => '',
        ]);
    }
}
