<?php

namespace Leantime\Plugins\GithubPr\Repositories;

use Illuminate\Database\ConnectionInterface;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Plugins\GithubPr\Services\GithubPr as SchemaService;
use Leantime\Plugins\GithubPr\Services\RepoResolver;

class ProjectRepoRepository
{
    private ConnectionInterface $db;

    public function __construct(
        DbCore $db,
        private readonly SchemaService $schemaService,
    ) {
        $this->db = $db->getConnection();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getByProject(int $projectId): array
    {
        $this->schemaService->ensureSchema();

        $rows = $this->db->table('zp_github_project_repos')
            ->where('project_id', $projectId)
            ->orderByDesc('is_default')
            ->orderBy('repo_full_name')
            ->get();

        return array_map(fn ($row) => $this->hydrate((array) $row), $rows->toArray());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getDefaultForProject(int $projectId): ?array
    {
        $repos = $this->getByProject($projectId);

        return $repos[0] ?? null;
    }

    /**
     * Find all project bindings for a given `owner/repo`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getByRepoFullName(string $repoFullName): array
    {
        $this->schemaService->ensureSchema();

        $rows = $this->db->table('zp_github_project_repos')
            ->where('repo_full_name', $repoFullName)
            ->get();

        return array_map(fn ($row) => $this->hydrate((array) $row), $rows->toArray());
    }

    /**
     * Find the binding for a specific (project, repo) pair.
     *
     * @return array<string, mixed>|null
     */
    public function findByProjectAndRepo(int $projectId, string $repoFullName): ?array
    {
        $this->schemaService->ensureSchema();

        $row = $this->db->table('zp_github_project_repos')
            ->where('project_id', $projectId)
            ->where('repo_full_name', $repoFullName)
            ->first();

        return $row !== null ? $this->hydrate((array) $row) : null;
    }

    /**
     * Find a binding by primary key scoped to a project.
     *
     * @return array<string, mixed>|null
     */
    public function findByIdForProject(int $projectId, int $bindingId): ?array
    {
        $this->schemaService->ensureSchema();

        $row = $this->db->table('zp_github_project_repos')
            ->where('project_id', $projectId)
            ->where('id', $bindingId)
            ->first();

        return $row !== null ? $this->hydrate((array) $row) : null;
    }

    /**
     * Insert or update a repository binding for a project.
     *
     * @param  array<string, mixed>  $autoStatusConfig
     */
    public function upsert(
        int $projectId,
        string $repoFullName,
        string $defaultBranch,
        bool $isDefault,
        string $branchTemplate = '{type}/lt-{id}-{slug}',
        array $autoStatusConfig = [],
        ?string $repoLabel = null,
        ?string $matchTags = null,
    ): void {
        $this->schemaService->ensureSchema();

        $existing = $this->findByProjectAndRepo($projectId, $repoFullName);
        $hasAny = $this->db->table('zp_github_project_repos')
            ->where('project_id', $projectId)
            ->exists();

        // First repository bound to a project is automatically default.
        if (! $hasAny) {
            $isDefault = true;
        }

        if ($isDefault) {
            $this->db->table('zp_github_project_repos')
                ->where('project_id', $projectId)
                ->update(['is_default' => 0]);
        }

        $cleanLabel = RepoResolver::sanitizeLabel($repoLabel);
        $cleanMatchTags = RepoResolver::normalizeMatchTags($matchTags);

        $payload = [
            'default_branch' => trim($defaultBranch) !== '' ? trim($defaultBranch) : 'main',
            'is_default' => $isDefault ? 1 : 0,
            'branch_template' => trim($branchTemplate) !== '' ? trim($branchTemplate) : '{type}/lt-{id}-{slug}',
            'auto_status_config' => json_encode($autoStatusConfig, JSON_THROW_ON_ERROR),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        // On update, preserve existing label/match_tags unless the caller explicitly provided non-null values.
        if ($existing !== null) {
            if ($repoLabel !== null) {
                $payload['repo_label'] = $cleanLabel;
            }
            if ($matchTags !== null) {
                $payload['match_tags'] = $cleanMatchTags !== '' ? $cleanMatchTags : null;
            }

            $this->db->table('zp_github_project_repos')
                ->where('id', $existing['id'])
                ->update($payload);
        } else {
            $this->db->table('zp_github_project_repos')->insert(array_merge($payload, [
                'project_id' => $projectId,
                'repo_full_name' => $repoFullName,
                'repo_label' => $cleanLabel,
                'match_tags' => $cleanMatchTags !== '' ? $cleanMatchTags : null,
                'created_at' => date('Y-m-d H:i:s'),
            ]));
        }
    }

    /**
     * Inline-update an existing repository binding's default base branch, role label, and auto-match keywords.
     */
    public function updateBinding(
        int $projectId,
        int $bindingId,
        string $defaultBranch,
        ?string $repoLabel,
        ?string $matchTags,
    ): bool {
        $this->schemaService->ensureSchema();

        $existing = $this->findByIdForProject($projectId, $bindingId);
        if ($existing === null) {
            return false;
        }

        $cleanBranch = trim($defaultBranch) !== '' ? trim($defaultBranch) : 'main';
        $cleanLabel = RepoResolver::sanitizeLabel($repoLabel);
        $cleanMatchTags = RepoResolver::normalizeMatchTags($matchTags);

        $this->db->table('zp_github_project_repos')
            ->where('project_id', $projectId)
            ->where('id', $bindingId)
            ->update([
                'default_branch' => $cleanBranch,
                'repo_label' => $cleanLabel,
                'match_tags' => $cleanMatchTags !== '' ? $cleanMatchTags : null,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

        return true;
    }

    /**
     * Update automation rules for all repositories bound to a project (shared project-level settings).
     *
     * @param  array<string, mixed>  $autoStatusConfig
     */
    public function updateProjectAutomationConfig(int $projectId, string $branchTemplate, array $autoStatusConfig): void
    {
        $this->schemaService->ensureSchema();

        $this->db->table('zp_github_project_repos')
            ->where('project_id', $projectId)
            ->update([
                'branch_template' => trim($branchTemplate) !== '' ? trim($branchTemplate) : '{type}/lt-{id}-{slug}',
                'auto_status_config' => json_encode($autoStatusConfig, JSON_THROW_ON_ERROR),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
    }

    public function setDefault(int $projectId, int $bindingId): void
    {
        $this->schemaService->ensureSchema();

        $this->db->table('zp_github_project_repos')
            ->where('project_id', $projectId)
            ->update(['is_default' => 0]);

        $this->db->table('zp_github_project_repos')
            ->where('project_id', $projectId)
            ->where('id', $bindingId)
            ->update(['is_default' => 1, 'updated_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * Delete a project repository binding and return the unbound `repo_full_name` (if it existed).
     */
    public function delete(int $projectId, int $bindingId): ?string
    {
        $this->schemaService->ensureSchema();

        $existing = $this->findByIdForProject($projectId, $bindingId);
        $removedRepo = $existing !== null ? (string) $existing['repo_full_name'] : null;

        $this->db->table('zp_github_project_repos')
            ->where('project_id', $projectId)
            ->where('id', $bindingId)
            ->delete();

        // Ensure another repo becomes default if one remains.
        $hasDefault = $this->db->table('zp_github_project_repos')
            ->where('project_id', $projectId)
            ->where('is_default', 1)
            ->exists();

        if (! $hasDefault) {
            $first = $this->db->table('zp_github_project_repos')
                ->where('project_id', $projectId)
                ->orderBy('id')
                ->first();

            if ($first !== null) {
                $this->db->table('zp_github_project_repos')
                    ->where('id', $first->id)
                    ->update(['is_default' => 1]);
            }
        }

        return $removedRepo;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $decoded = [];
        if (! empty($row['auto_status_config'])) {
            $parsed = json_decode((string) $row['auto_status_config'], true);
            if (is_array($parsed)) {
                $decoded = $parsed;
            }
        }

        $row['id'] = (int) $row['id'];
        $row['project_id'] = (int) $row['project_id'];
        $row['is_default'] = (bool) $row['is_default'];
        $row['repo_label'] = RepoResolver::sanitizeLabel(isset($row['repo_label']) ? (string) $row['repo_label'] : null);
        $row['match_tags'] = RepoResolver::normalizeMatchTags(isset($row['match_tags']) ? (string) $row['match_tags'] : null);
        $row['display_label'] = RepoResolver::resolveLabel($row);
        $row['auto_status_config'] = $decoded;

        return $row;
    }
}
