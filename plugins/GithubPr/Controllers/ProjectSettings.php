<?php

namespace Leantime\Plugins\GithubPr\Controllers;

use Illuminate\Http\Request;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Plugins\GithubPr\Repositories\ProjectRepoRepository;
use Leantime\Plugins\GithubPr\Repositories\TicketRepoRepository;
use Leantime\Plugins\GithubPr\Services\ReferenceParser;
use Leantime\Plugins\GithubPr\Services\RepoResolver;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Handles Project Settings -> GitHub tab form actions (bind/update/unbind repo, default repo, automation rules).
 */
class ProjectSettings
{
    public function __construct(
        private readonly ProjectRepoRepository $projectRepoRepo,
        private readonly TicketRepoRepository $ticketRepoRepo,
        private readonly ProjectService $projectService,
    ) {}

    public function bindRepo(Request $request, int $projectId): RedirectResponse
    {
        if (! $this->canManageProject($projectId)) {
            return $this->redirectProjectTab($projectId, 'Permission denied.', 'error');
        }

        $rawRepo = trim((string) ($request->input('repo_full_name_custom') ?: $request->input('repo_full_name', '')));
        // Also accept pasted full GitHub URLs like https://github.com/Hyakunousha/h-musubi(.git)
        $repo = preg_replace('~^https?://[^/]+/~i', '', $rawRepo) ?? $rawRepo;
        $repo = preg_replace('/\.git$/i', '', trim($repo, '/')) ?? $repo;
        $defaultBranch = trim((string) $request->input('default_branch', 'main')) ?: 'main';
        $isDefault = (bool) $request->boolean('is_default');
        $repoLabel = RepoResolver::sanitizeLabel((string) $request->input('repo_label', ''));
        $matchTags = RepoResolver::normalizeMatchTags((string) $request->input('match_tags', ''));

        if (! ReferenceParser::isValidRepoFullName($repo)) {
            return $this->redirectProjectTab($projectId, 'Invalid repository format. Use owner/repo (e.g. Hyakunousha/h-musubi).', 'error');
        }

        if (! ReferenceParser::isValidBranchName($defaultBranch)) {
            return $this->redirectProjectTab($projectId, 'Invalid base branch name. Use letters, numbers, -, _, /, or . only.', 'error');
        }

        $existingDefault = $this->projectRepoRepo->getDefaultForProject($projectId);
        $branchTemplate = $existingDefault['branch_template'] ?? ReferenceParser::DEFAULT_BRANCH_TEMPLATE;
        $autoConfig = is_array($existingDefault['auto_status_config'] ?? null) ? $existingDefault['auto_status_config'] : [];

        $this->projectRepoRepo->upsert(
            $projectId,
            $repo,
            $defaultBranch,
            $isDefault,
            $branchTemplate,
            $autoConfig,
            $repoLabel,
            $matchTags !== '' ? $matchTags : null
        );

        return $this->redirectProjectTab($projectId, sprintf('Bound repository %s (%s).', $repo, $defaultBranch), 'success');
    }

    public function updateRepo(Request $request, int $projectId, int $bindingId): RedirectResponse
    {
        if (! $this->canManageProject($projectId)) {
            return $this->redirectProjectTab($projectId, 'Permission denied.', 'error');
        }

        $defaultBranch = trim((string) $request->input('default_branch', 'main')) ?: 'main';
        if (! ReferenceParser::isValidBranchName($defaultBranch)) {
            return $this->redirectProjectTab($projectId, 'Invalid base branch name. Use letters, numbers, -, _, /, or . only.', 'error');
        }

        $repoLabel = RepoResolver::sanitizeLabel((string) $request->input('repo_label', ''));
        $matchTags = RepoResolver::normalizeMatchTags((string) $request->input('match_tags', ''));

        $updated = $this->projectRepoRepo->updateBinding($projectId, $bindingId, $defaultBranch, $repoLabel, $matchTags);
        if (! $updated) {
            return $this->redirectProjectTab($projectId, 'Repository binding not found.', 'error');
        }

        return $this->redirectProjectTab($projectId, 'Repository settings updated.', 'success');
    }

    public function setDefaultRepo(Request $request, int $projectId, int $bindingId): RedirectResponse
    {
        if (! $this->canManageProject($projectId)) {
            return $this->redirectProjectTab($projectId, 'Permission denied.', 'error');
        }

        $this->projectRepoRepo->setDefault($projectId, $bindingId);

        return $this->redirectProjectTab($projectId, 'Default repository updated.', 'success');
    }

    public function removeRepo(Request $request, int $projectId, int $bindingId): RedirectResponse
    {
        if (! $this->canManageProject($projectId)) {
            return $this->redirectProjectTab($projectId, 'Permission denied.', 'error');
        }

        $removedRepo = $this->projectRepoRepo->delete($projectId, $bindingId);
        if ($removedRepo !== null) {
            $this->ticketRepoRepo->clearByProjectAndRepo($projectId, $removedRepo);
        }

        return $this->redirectProjectTab($projectId, 'Repository unbound from project.', 'success');
    }

    public function saveAutomation(Request $request, int $projectId): RedirectResponse
    {
        if (! $this->canManageProject($projectId)) {
            return $this->redirectProjectTab($projectId, 'Permission denied.', 'error');
        }

        $branchTemplate = trim((string) $request->input('branch_template', ReferenceParser::DEFAULT_BRANCH_TEMPLATE)) ?: ReferenceParser::DEFAULT_BRANCH_TEMPLATE;

        $normalizeStatus = static function (mixed $value): ?int {
            if ($value === null || $value === '') {
                return null;
            }

            return (int) $value;
        };

        $autoConfig = [
            'enabled' => $request->boolean('auto_enabled'),
            'on_open' => $normalizeStatus($request->input('on_open')),
            'on_review' => $normalizeStatus($request->input('on_review')),
            'on_changes' => $normalizeStatus($request->input('on_changes')),
            'on_merge' => $normalizeStatus($request->input('on_merge')),
            'post_comments' => $request->boolean('post_comments'),
        ];

        $this->projectRepoRepo->updateProjectAutomationConfig($projectId, $branchTemplate, $autoConfig);

        return $this->redirectProjectTab($projectId, 'GitHub automation rules saved.', 'success');
    }

    private function canManageProject(int $projectId): bool
    {
        $userId = (int) session('userdata.id');
        $role = (string) session('userdata.role');

        if ($userId <= 0) {
            return false;
        }

        if (Roles::seesAllProjects($role)) {
            return true;
        }

        return in_array($role, [Roles::$manager, Roles::$admin, Roles::$owner], true)
            && $this->projectService->isUserAssignedToProject($userId, $projectId);
    }

    private function redirectProjectTab(int $projectId, string $message, string $type): RedirectResponse
    {
        session([
            'notification' => $message,
            'notificationType' => $type,
        ]);

        $baseUrl = defined('BASE_URL') ? (string) BASE_URL : '';

        return new RedirectResponse($baseUrl.'/projects/showProject/'.$projectId.'#githubpr');
    }
}
