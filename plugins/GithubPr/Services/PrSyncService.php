<?php

namespace Leantime\Plugins\GithubPr\Services;

use Illuminate\Support\Facades\Log;
use Leantime\Plugins\GithubPr\Repositories\BranchRepository;
use Leantime\Plugins\GithubPr\Repositories\PrRepository;
use Leantime\Plugins\GithubPr\Repositories\ProjectRepoRepository;
use Leantime\Plugins\GithubPr\Repositories\WebhookDeliveryRepository;
use RuntimeException;

/**
 * Orchestrates GitHub Webhook verification, deduplication, auto-discovery,
 * manual linking/refreshing, and ticket status automation.
 */
class PrSyncService
{
    public function __construct(
        private readonly GithubAppConfig $config,
        private readonly GithubAppClient $githubClient,
        private readonly ProjectRepoRepository $projectRepoRepo,
        private readonly BranchRepository $branchRepo,
        private readonly PrRepository $prRepo,
        private readonly WebhookDeliveryRepository $deliveryRepo,
        private readonly TicketStatusService $statusService,
    ) {}

    /**
     * Verify GitHub `X-Hub-Signature-256` HMAC signature against the raw payload.
     */
    public static function verifySignature(string $rawBody, string $signatureHeader, string $secret): bool
    {
        if ($secret === '' || $signatureHeader === '' || ! str_starts_with($signatureHeader, 'sha256=')) {
            return false;
        }

        $expected = 'sha256='.hash_hmac('sha256', $rawBody, $secret);

        return hash_equals($expected, $signatureHeader);
    }

    /**
     * Process an already-verified GitHub webhook payload.
     *
     * @param  array<string, mixed>  $payload
     * @return array{status: string, event: string, linked_tickets?: array<int, int>}
     */
    public function processWebhook(string $eventName, string $deliveryId, array $payload): array
    {
        if (! $this->deliveryRepo->recordIfNew($deliveryId, $eventName)) {
            return ['status' => 'duplicate', 'event' => $eventName];
        }

        return match ($eventName) {
            'ping' => ['status' => 'pong', 'event' => 'ping'],
            'pull_request' => $this->handlePullRequestEvent($payload),
            'pull_request_review' => $this->handlePullRequestReviewEvent($payload),
            'check_suite' => $this->handleCheckSuiteEvent($payload),
            'status' => $this->handleCommitStatusEvent($payload),
            'delete' => $this->handleDeleteEvent($payload),
            default => ['status' => 'ignored', 'event' => $eventName],
        };
    }

    /**
     * Manually link an existing GitHub PR (by URL or repo + number) to a ticket and sync its latest state.
     *
     * @return array<string, mixed>
     */
    public function linkPullRequestToTicket(int $ticketId, string $repoFullName, int $prNumber): array
    {
        $snapshot = $this->githubClient->fetchPullRequestSnapshot($repoFullName, $prNumber);
        $this->prRepo->upsertForTicket($ticketId, $snapshot);

        return $snapshot;
    }

    /**
     * Force-refresh a linked PR from GitHub API and update all tickets linked to that PR.
     *
     * @return array<string, mixed>
     */
    public function refreshPullRequest(string $repoFullName, int $prNumber): array
    {
        $snapshot = $this->githubClient->fetchPullRequestSnapshot($repoFullName, $prNumber);
        $links = $this->prRepo->getByRepoAndNumber($repoFullName, $prNumber);

        foreach ($links as $link) {
            $this->prRepo->upsertForTicket($link['ticket_id'], $snapshot);
        }

        return $snapshot;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, event: string, linked_tickets: array<int, int>}
     */
    private function handlePullRequestEvent(array $payload): array
    {
        $action = (string) ($payload['action'] ?? '');
        $pr = is_array($payload['pull_request'] ?? null) ? $payload['pull_request'] : [];
        $repoFullName = (string) ($payload['repository']['full_name'] ?? '');
        $prNumber = (int) ($pr['number'] ?? 0);

        if ($repoFullName === '' || $prNumber <= 0) {
            return ['status' => 'ignored', 'event' => 'pull_request', 'linked_tickets' => []];
        }

        $ticketIds = $this->resolveLinkedTicketIds(
            $repoFullName,
            $prNumber,
            (string) ($pr['head']['ref'] ?? ''),
            (string) ($pr['title'] ?? ''),
            (string) ($pr['body'] ?? '')
        );

        if ($ticketIds === []) {
            return ['status' => 'unmatched', 'event' => 'pull_request', 'linked_tickets' => []];
        }

        $snapshot = $this->buildSnapshotWithFallback($repoFullName, $prNumber, $pr);
        $trigger = $this->mapPullRequestActionToTrigger($action, $snapshot);

        $syncedTickets = [];
        foreach ($ticketIds as $ticketId) {
            $ticket = $this->statusService->findTicket($ticketId);
            if ($ticket === null) {
                continue;
            }

            // Only auto-link if the repo is bound to the ticket's project OR already explicitly linked.
            if (! $this->isRepoAllowedForTicket($ticket['projectId'], $ticketId, $repoFullName, $prNumber)) {
                continue;
            }

            $this->prRepo->upsertForTicket($ticketId, $snapshot);

            if ($trigger !== null) {
                $this->statusService->handlePrLifecycleEvent($ticketId, $repoFullName, $trigger, $snapshot);
            }

            // If PR was opened manually without a Leantime task link in its body, post an idempotent backlink comment.
            if ($action === 'opened') {
                $prBody = (string) ($snapshot['body'] ?? ($pr['body'] ?? ''));
                $this->ensurePrBacklinkComment($repoFullName, $prNumber, $prBody, $ticket);
            }

            $syncedTickets[] = $ticketId;
        }

        // Attach the PR's head branch to its single owning ticket only (prevents overwriting branch ownership across tickets).
        $headBranch = (string) ($snapshot['head_branch'] ?? '');
        if ($headBranch !== '' && $syncedTickets !== []) {
            $branchOwnerId = ReferenceParser::resolveBranchOwnerTicketId($headBranch, $syncedTickets);
            if ($branchOwnerId !== null) {
                $this->branchRepo->upsert($branchOwnerId, $repoFullName, $headBranch, (string) $snapshot['base_branch']);
            }
        }

        return ['status' => 'processed', 'event' => 'pull_request', 'linked_tickets' => $syncedTickets];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, event: string, linked_tickets: array<int, int>}
     */
    private function handlePullRequestReviewEvent(array $payload): array
    {
        $action = (string) ($payload['action'] ?? '');
        if (! in_array($action, ['submitted', 'dismissed', 'edited'], true)) {
            return ['status' => 'ignored', 'event' => 'pull_request_review', 'linked_tickets' => []];
        }

        $pr = is_array($payload['pull_request'] ?? null) ? $payload['pull_request'] : [];
        $repoFullName = (string) ($payload['repository']['full_name'] ?? '');
        $prNumber = (int) ($pr['number'] ?? 0);

        if ($repoFullName === '' || $prNumber <= 0) {
            return ['status' => 'ignored', 'event' => 'pull_request_review', 'linked_tickets' => []];
        }

        $existingLinks = $this->prRepo->getByRepoAndNumber($repoFullName, $prNumber);
        if ($existingLinks === []) {
            return ['status' => 'unmatched', 'event' => 'pull_request_review', 'linked_tickets' => []];
        }

        $snapshot = $this->buildSnapshotWithFallback($repoFullName, $prNumber, $pr);
        $reviewState = strtolower((string) ($payload['review']['state'] ?? ''));

        $syncedTickets = [];
        foreach ($existingLinks as $link) {
            $ticketId = (int) $link['ticket_id'];
            $this->prRepo->upsertForTicket($ticketId, $snapshot);

            if ($reviewState === 'changes_requested') {
                $this->statusService->handlePrLifecycleEvent($ticketId, $repoFullName, 'changes_requested', $snapshot);
            }

            $syncedTickets[] = $ticketId;
        }

        return ['status' => 'processed', 'event' => 'pull_request_review', 'linked_tickets' => $syncedTickets];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, event: string}
     */
    private function handleCheckSuiteEvent(array $payload): array
    {
        $repoFullName = (string) ($payload['repository']['full_name'] ?? '');
        $suite = is_array($payload['check_suite'] ?? null) ? $payload['check_suite'] : [];
        $headSha = (string) ($suite['head_sha'] ?? '');
        $headBranch = (string) ($suite['head_branch'] ?? '');

        if ($repoFullName === '' || $headSha === '') {
            return ['status' => 'ignored', 'event' => 'check_suite'];
        }

        $prNumbers = [];
        foreach (($suite['pull_requests'] ?? []) as $prRef) {
            if (! empty($prRef['number'])) {
                $prNumbers[(int) $prRef['number']] = (int) $prRef['number'];
            }
        }

        if ($prNumbers === [] && $headBranch !== '') {
            foreach ($this->prRepo->getByRepoAndHeadBranch($repoFullName, $headBranch) as $row) {
                $prNumbers[(int) $row['pr_number']] = (int) $row['pr_number'];
            }
        }

        foreach ($prNumbers as $prNumber) {
            $links = $this->prRepo->getByRepoAndNumber($repoFullName, $prNumber);
            if ($links === []) {
                continue;
            }

            $prUrl = (string) ($links[0]['url'] ?? '');
            if ($this->config->isAppConfigured()) {
                try {
                    $ci = $this->githubClient->fetchAggregatedCiState($repoFullName, $headSha, $prUrl);
                    $this->prRepo->updateCiForPr($repoFullName, $prNumber, $ci['state'], $ci['url']);
                    continue;
                } catch (RuntimeException $e) {
                    Log::warning('GithubPr: failed to aggregate CI on check_suite', ['error' => $e->getMessage()]);
                }
            }

            $fallbackState = $this->mapCheckSuiteToCiState($suite);
            $this->prRepo->updateCiForPr($repoFullName, $prNumber, $fallbackState, $prUrl !== '' ? rtrim($prUrl, '/').'/checks' : null);
        }

        return ['status' => 'processed', 'event' => 'check_suite'];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, event: string}
     */
    private function handleCommitStatusEvent(array $payload): array
    {
        $repoFullName = (string) ($payload['repository']['full_name'] ?? '');
        $sha = (string) ($payload['sha'] ?? '');
        if ($repoFullName === '' || $sha === '') {
            return ['status' => 'ignored', 'event' => 'status'];
        }

        $branches = is_array($payload['branches'] ?? null) ? $payload['branches'] : [];
        foreach ($branches as $branch) {
            $branchName = (string) ($branch['name'] ?? '');
            if ($branchName === '') {
                continue;
            }

            foreach ($this->prRepo->getByRepoAndHeadBranch($repoFullName, $branchName) as $row) {
                $prNumber = (int) $row['pr_number'];
                $prUrl = (string) ($row['url'] ?? '');
                if ($this->config->isAppConfigured()) {
                    try {
                        $ci = $this->githubClient->fetchAggregatedCiState($repoFullName, $sha, $prUrl);
                        $this->prRepo->updateCiForPr($repoFullName, $prNumber, $ci['state'], $ci['url']);
                        continue;
                    } catch (RuntimeException $e) {
                        Log::warning('GithubPr: failed to aggregate CI on status event', ['error' => $e->getMessage()]);
                    }
                }

                $rawState = (string) ($payload['state'] ?? '');
                $ciState = match ($rawState) {
                    'success' => 'success',
                    'pending' => 'pending',
                    'failure', 'error' => 'failure',
                    default => 'unknown',
                };
                $this->prRepo->updateCiForPr($repoFullName, $prNumber, $ciState, (string) ($payload['target_url'] ?? '') ?: null);
            }
        }

        return ['status' => 'processed', 'event' => 'status'];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, event: string}
     */
    private function handleDeleteEvent(array $payload): array
    {
        if (($payload['ref_type'] ?? '') !== 'branch') {
            return ['status' => 'ignored', 'event' => 'delete'];
        }

        $repoFullName = (string) ($payload['repository']['full_name'] ?? '');
        $branchName = (string) ($payload['ref'] ?? '');

        if ($repoFullName !== '' && $branchName !== '') {
            $this->branchRepo->markDeleted($repoFullName, $branchName);
        }

        return ['status' => 'processed', 'event' => 'delete'];
    }

    /**
     * @return array<int, int>
     */
    private function resolveLinkedTicketIds(
        string $repoFullName,
        int $prNumber,
        string $branch,
        string $title,
        string $body,
    ): array {
        $ids = [];

        foreach (ReferenceParser::extractTicketIds($branch, $title, $body) as $id) {
            $ids[$id] = $id;
        }

        foreach ($this->prRepo->getByRepoAndNumber($repoFullName, $prNumber) as $existing) {
            $id = (int) $existing['ticket_id'];
            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    /**
     * Ensure auto-discovery only links PRs whose repo is bound to that ticket's project
     * (unless already explicitly linked via UI).
     */
    private function isRepoAllowedForTicket(int $projectId, int $ticketId, string $repoFullName, int $prNumber): bool
    {
        if ($this->projectRepoRepo->findByProjectAndRepo($projectId, $repoFullName) !== null) {
            return true;
        }

        foreach ($this->prRepo->getByRepoAndNumber($repoFullName, $prNumber) as $link) {
            if ((int) $link['ticket_id'] === $ticketId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Prefer live snapshot from GitHub API (includes reviews & CI); gracefully fall back
     * to the webhook PR payload if API is unavailable.
     *
     * @param  array<string, mixed>  $webhookPr
     * @return array<string, mixed>
     */
    private function buildSnapshotWithFallback(string $repoFullName, int $prNumber, array $webhookPr): array
    {
        if ($this->config->isAppConfigured()) {
            try {
                return $this->githubClient->fetchPullRequestSnapshot($repoFullName, $prNumber);
            } catch (RuntimeException $e) {
                Log::warning('GithubPr: falling back to webhook payload snapshot', [
                    'repo' => $repoFullName,
                    'pr' => $prNumber,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'repo_full_name' => $repoFullName,
            'pr_number' => $prNumber,
            'title' => (string) ($webhookPr['title'] ?? ''),
            'url' => (string) ($webhookPr['html_url'] ?? ''),
            'head_branch' => (string) ($webhookPr['head']['ref'] ?? ''),
            'base_branch' => (string) ($webhookPr['base']['ref'] ?? ''),
            'state' => GithubAppClient::normalizePrState($webhookPr),
            'review_state' => 'pending',
            'reviewers' => [],
            'ci_state' => 'unknown',
            'ci_url' => null,
            'mergeable' => isset($webhookPr['mergeable']) ? ($webhookPr['mergeable'] ? 1 : 0) : null,
            'mergeable_state' => isset($webhookPr['mergeable_state']) ? (string) $webhookPr['mergeable_state'] : null,
            'additions' => (int) ($webhookPr['additions'] ?? 0),
            'deletions' => (int) ($webhookPr['deletions'] ?? 0),
            'changed_files' => (int) ($webhookPr['changed_files'] ?? 0),
            'author_login' => isset($webhookPr['user']['login']) ? (string) $webhookPr['user']['login'] : null,
        ];
    }

    /**
     * Post a single idempotent Leantime Task backlink comment on a GitHub PR
     * if neither the PR description nor existing comments already link to that task.
     *
     * @param  array{id: int, projectId: int, status: int, headline: string, type: string}  $ticket
     */
    private function ensurePrBacklinkComment(string $repoFullName, int $prNumber, string $prBody, array $ticket): void
    {
        if (! $this->config->isAppConfigured()) {
            return;
        }

        $ticketId = (int) $ticket['id'];
        if (ReferenceParser::prTextContainsTaskLink($prBody, $ticketId)) {
            return;
        }

        try {
            foreach ($this->githubClient->listPullRequestComments($repoFullName, $prNumber) as $comment) {
                if (ReferenceParser::prTextContainsTaskLink((string) ($comment['body'] ?? ''), $ticketId)) {
                    return;
                }
            }

            $commentBody = ReferenceParser::buildBacklinkComment(
                $ticketId,
                (string) $ticket['headline'],
                (string) ($ticket['type'] ?? 'task'),
                $this->config->getAppBaseUrl()
            );

            $this->githubClient->postPullRequestComment($repoFullName, $prNumber, $commentBody);
        } catch (RuntimeException $e) {
            Log::warning('GithubPr: failed to post backlink comment on PR', [
                'repo' => $repoFullName,
                'pr' => $prNumber,
                'ticket_id' => $ticketId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function mapPullRequestActionToTrigger(string $action, array $snapshot): ?string
    {
        if ($action === 'closed' && ($snapshot['state'] ?? '') === 'merged') {
            return 'merged';
        }

        if ($action === 'ready_for_review') {
            return 'ready_for_review';
        }

        if (in_array($action, ['opened', 'reopened'], true)) {
            return ($snapshot['state'] ?? '') === 'draft' ? 'opened' : 'ready_for_review';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $suite
     */
    private function mapCheckSuiteToCiState(array $suite): string
    {
        $status = (string) ($suite['status'] ?? '');
        $conclusion = (string) ($suite['conclusion'] ?? '');

        if ($status !== 'completed') {
            return 'pending';
        }

        if (in_array($conclusion, ['failure', 'timed_out', 'cancelled', 'action_required'], true)) {
            return 'failure';
        }

        if (in_array($conclusion, ['success', 'neutral', 'skipped'], true)) {
            return 'success';
        }

        return 'unknown';
    }
}
