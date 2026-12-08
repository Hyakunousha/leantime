<?php

namespace Leantime\Plugins\GithubPr\Controllers;

use Illuminate\Http\JsonResponse;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Plugins\GithubPr\Repositories\BranchRepository;
use Leantime\Plugins\GithubPr\Repositories\PrRepository;
use Leantime\Plugins\GithubPr\Services\TicketStatusService;

/**
 * Authenticated JSON API endpoint (`GET /api/githubpr/tickets/{ticketId}/prs`)
 * consumed by the Leantime MCP gateway (`get_ticket_prs`) and external tools.
 */
class Api
{
    public function __construct(
        private readonly TicketStatusService $statusService,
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

        return response()->json([
            'ticket_id' => $ticketId,
            'project_id' => $ticket['projectId'],
            'prs' => $this->prRepo->getByTicket($ticketId),
            'branches' => $this->branchRepo->getActiveByTicket($ticketId),
        ]);
    }
}
