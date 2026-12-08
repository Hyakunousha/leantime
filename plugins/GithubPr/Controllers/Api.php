<?php

namespace Leantime\Plugins\GithubPr\Controllers;

use Illuminate\Http\JsonResponse;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Plugins\GithubPr\Repositories\BranchRepository;
use Leantime\Plugins\GithubPr\Repositories\PrRepository;
use Leantime\Plugins\GithubPr\Repositories\ProjectRepoRepository;
use Leantime\Plugins\GithubPr\Services\GithubAppConfig;
use Leantime\Plugins\GithubPr\Services\ReferenceParser;
use Leantime\Plugins\GithubPr\Services\TicketStatusService;

/**
 * Authenticated JSON API endpoint (`GET /api/githubpr/tickets/{ticketId}/prs`)
 * consumed by the Leantime MCP gateway (`get_ticket_prs`) and external tools.
 */
class Api
{
    public function __construct(
        private readonly GithubAppConfig $config,
        private readonly TicketStatusService $statusService,
        private readonly ProjectRepoRepository $projectRepoRepo,
        private readonly PrRepository $prRepo,
        private readonly BranchRepository $branchRepo,
        private readonly ProjectService $projectService,
    ) {}

    public function ticketPrs(int $ticketId): JsonResponse
    {
        $userId = (int) session('userdata.id');
        $role = (string) session('userdata.role');

        if ($userId <= 0) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $ticket = $this->statusService->findTicket($ticketId);
        if ($ticket === null) {
            return response()->json(['error' => 'Ticket not found'], 404);
        }

        if (! Roles::seesAllProjects($role) && ! $this->projectService->isUserAssignedToProject($userId, $ticket['projectId'])) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $boundRepos = $this->projectRepoRepo->getByProject($ticket['projectId']);
        $defaultRepo = $boundRepos[0] ?? null;
        $branchTemplate = (string) ($defaultRepo['branch_template'] ?? ReferenceParser::DEFAULT_BRANCH_TEMPLATE);
        $ticketType = $ticket['type'];

        return response()->json([
            'ticket_id' => $ticketId,
            'ticket_type' => $ticketType,
            'task_url' => ReferenceParser::buildTaskUrl($ticketId, $this->config->getAppBaseUrl()),
            'project_id' => $ticket['projectId'],
            'default_repo' => $defaultRepo !== null ? (string) $defaultRepo['repo_full_name'] : null,
            'default_branch' => $defaultRepo !== null ? (string) $defaultRepo['default_branch'] : null,
            'suggested_branch' => ReferenceParser::buildBranchName($ticketId, $ticket['headline'], $branchTemplate, $ticketType),
            'suggested_pr_title' => ReferenceParser::buildPrTitle($ticketId, $ticket['headline'], $ticketType),
            'suggested_pr_body' => ReferenceParser::buildPrBody($ticketId, $ticketType, $this->config->getAppBaseUrl()),
            'bound_repos' => array_map(
                fn (array $r) => [
                    'repo_full_name' => (string) $r['repo_full_name'],
                    'default_branch' => (string) $r['default_branch'],
                    'is_default' => (bool) $r['is_default'],
                ],
                $boundRepos
            ),
            'prs' => $this->prRepo->getByTicket($ticketId),
            'branches' => $this->branchRepo->getActiveByTicket($ticketId),
        ]);
    }
}
