<?php

namespace Leantime\Plugins\GithubPr\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Plugins\GithubPr\Repositories\BranchRepository;
use Leantime\Plugins\GithubPr\Repositories\PrRepository;
use Leantime\Plugins\GithubPr\Repositories\ProjectRepoRepository;
use Leantime\Plugins\GithubPr\Services\GithubAppConfig;
use Leantime\Plugins\GithubPr\Services\PrSyncService;
use Leantime\Plugins\GithubPr\Services\ReferenceParser;
use Leantime\Plugins\GithubPr\Services\TicketStatusService;
use RuntimeException;

/**
 * HTMX controller serving the Task Detail Page GitHub Development panel.
 */
class TicketPanel
{
    public function __construct(
        private readonly GithubAppConfig $config,
        private readonly ProjectRepoRepository $projectRepoRepo,
        private readonly BranchRepository $branchRepo,
        private readonly PrRepository $prRepo,
        private readonly PrSyncService $syncService,
        private readonly TicketStatusService $statusService,
        private readonly ProjectService $projectService,
    ) {}

    public function show(int $ticketId): Response
    {
        return $this->renderPanelResponse($ticketId);
    }

    public function linkPr(Request $request, int $ticketId): Response
    {
        $ticket = $this->authorizeTicket($ticketId);
        if ($ticket === null) {
            return new Response('Forbidden', 403);
        }

        if (! $this->config->isAppConfigured()) {
            return $this->renderPanelResponse($ticketId, 'GitHub App is not configured yet. Ask an admin to set GITHUB_PR_* env vars.', 'error');
        }

        $input = trim((string) $request->input('pr_url', ''));
        $parsed = ReferenceParser::parsePrUrl($input);

        if ($parsed === null) {
            return $this->renderPanelResponse($ticketId, 'Please enter a valid GitHub PR URL (e.g. https://github.com/Hyakunousha/h-musubi/pull/123).', 'error');
        }

        try {
            $this->syncService->linkPullRequestToTicket($ticketId, $parsed['repo'], $parsed['number']);

            return $this->renderPanelResponse($ticketId, sprintf('Linked %s#%d.', $parsed['repo'], $parsed['number']), 'success');
        } catch (RuntimeException $e) {
            return $this->renderPanelResponse($ticketId, 'Failed to fetch PR from GitHub: '.$e->getMessage(), 'error');
        }
    }

    public function refreshPr(int $ticketId, int $prRowId): Response
    {
        $ticket = $this->authorizeTicket($ticketId);
        if ($ticket === null) {
            return new Response('Forbidden', 403);
        }

        $row = $this->prRepo->findById($prRowId);
        if ($row === null || $row['ticket_id'] !== $ticketId) {
            return $this->renderPanelResponse($ticketId, 'Linked PR not found.', 'error');
        }

        if (! $this->config->isAppConfigured()) {
            return $this->renderPanelResponse($ticketId, 'GitHub App is not configured.', 'error');
        }

        try {
            $this->syncService->refreshPullRequest((string) $row['repo_full_name'], (int) $row['pr_number']);

            return $this->renderPanelResponse($ticketId, sprintf('Refreshed %s#%d.', $row['repo_full_name'], $row['pr_number']), 'success');
        } catch (RuntimeException $e) {
            return $this->renderPanelResponse($ticketId, 'Refresh failed: '.$e->getMessage(), 'error');
        }
    }

    public function unlinkPr(int $ticketId, int $prRowId): Response
    {
        $ticket = $this->authorizeTicket($ticketId);
        if ($ticket === null) {
            return new Response('Forbidden', 403);
        }

        $this->prRepo->unlink($ticketId, $prRowId);

        return $this->renderPanelResponse($ticketId, 'PR unlinked from task.', 'success');
    }

    /**
     * Build the shared view data array (also called by the `beforeEndRightColumn` hook).
     *
     * @return array<string, mixed>
     */
    public function buildPanelViewData(int $ticketId, ?string $flashMessage = null, string $flashType = 'info'): array
    {
        $ticket = $this->statusService->findTicket($ticketId);
        if ($ticket === null) {
            return [
                'ticket' => null,
                'projectRepos' => [],
                'defaultRepo' => null,
                'branches' => [],
                'prs' => [],
                'createPrUrl' => null,
                'searchPrsUrl' => null,
                'suggestedBranch' => '',
                'isAppConfigured' => $this->config->isAppConfigured(),
                'flashMessage' => $flashMessage,
                'flashType' => $flashType,
            ];
        }

        $projectRepos = $this->projectRepoRepo->getByProject($ticket['projectId']);
        $defaultRepo = $projectRepos[0] ?? null;
        $branches = $this->branchRepo->getActiveByTicket($ticketId);
        $prs = $this->prRepo->getByTicket($ticketId);

        $branchTemplate = (string) ($defaultRepo['branch_template'] ?? 'lt-{id}-{slug}');
        $suggestedBranch = ReferenceParser::buildBranchName($ticketId, $ticket['headline'], $branchTemplate);

        $createPrUrl = null;
        $searchPrsUrl = null;
        if ($defaultRepo !== null) {
            $activeHeadBranch = $branches[0]['branch_name'] ?? null;
            $activeRepo = $branches[0]['repo_full_name'] ?? $defaultRepo['repo_full_name'];
            $activeBase = $branches[0]['base_branch'] ?? $defaultRepo['default_branch'];

            $createPrUrl = ReferenceParser::buildCreatePrUrl(
                (string) $activeRepo,
                (string) $activeBase,
                $activeHeadBranch !== null ? (string) $activeHeadBranch : null,
                $ticketId,
                $ticket['headline'],
                $this->config->getAppBaseUrl(),
                $this->config->getGithubWebBaseUrl()
            );
            $searchPrsUrl = ReferenceParser::buildSearchPrsUrl(
                (string) $defaultRepo['repo_full_name'],
                $ticketId,
                $this->config->getGithubWebBaseUrl()
            );
        }

        return [
            'ticket' => $ticket,
            'projectRepos' => $projectRepos,
            'defaultRepo' => $defaultRepo,
            'branches' => $branches,
            'prs' => $prs,
            'createPrUrl' => $createPrUrl,
            'searchPrsUrl' => $searchPrsUrl,
            'suggestedBranch' => $suggestedBranch,
            'isAppConfigured' => $this->config->isAppConfigured(),
            'flashMessage' => $flashMessage,
            'flashType' => $flashType,
        ];
    }

    private function renderPanelResponse(int $ticketId, ?string $flashMessage = null, string $flashType = 'info'): Response
    {
        if ($this->authorizeTicket($ticketId) === null) {
            return new Response('Forbidden', 403);
        }

        $data = $this->buildPanelViewData($ticketId, $flashMessage, $flashType);
        $html = app('view')->make('githubpr::ticketPanel', $data)->render();

        return new Response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /**
     * @return array{id: int, projectId: int, status: int, headline: string}|null
     */
    private function authorizeTicket(int $ticketId): ?array
    {
        $userId = (int) session('userdata.id');
        $role = (string) session('userdata.role');

        if ($userId <= 0) {
            return null;
        }

        $ticket = $this->statusService->findTicket($ticketId);
        if ($ticket === null) {
            return null;
        }

        if (Roles::seesAllProjects($role)) {
            return $ticket;
        }

        if (! $this->projectService->isUserAssignedToProject($userId, $ticket['projectId'])) {
            return null;
        }

        return $ticket;
    }
}
