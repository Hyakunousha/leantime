<?php

namespace Leantime\Plugins\GithubPr\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Db\Db as DbCore;

/**
 * Plugin lifecycle service invoked by Leantime's plugin manager (`install` / `uninstall`)
 * plus idempotent zero-downtime schema upgrade helper (`ensureSchema`).
 */
class GithubPr
{
    public const SCHEMA_VERSION = 2;

    private const SCHEMA_CACHE_KEY = 'githubpr.schema_version';

    private static int $verifiedSchemaVersion = 0;

    private ConnectionInterface $db;

    public function __construct(DbCore $db)
    {
        $this->db = $db->getConnection();
    }

    /**
     * Create plugin tables idempotently when installing/enabling the plugin.
     */
    public function install(): void
    {
        $this->db->statement("
            CREATE TABLE IF NOT EXISTS zp_github_project_repos (
                id INT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                repo_full_name VARCHAR(255) NOT NULL,
                repo_label VARCHAR(50) NULL DEFAULT NULL,
                match_tags VARCHAR(255) NULL DEFAULT NULL,
                default_branch VARCHAR(100) NOT NULL DEFAULT 'main',
                is_default TINYINT(1) NOT NULL DEFAULT 0,
                branch_template VARCHAR(150) NOT NULL DEFAULT '{type}/lt-{id}-{slug}',
                auto_status_config JSON NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_project_repo (project_id, repo_full_name),
                KEY idx_repo (repo_full_name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->db->statement("
            CREATE TABLE IF NOT EXISTS zp_github_ticket_repos (
                ticket_id INT PRIMARY KEY,
                repo_full_name VARCHAR(255) NOT NULL,
                updated_by_user_id INT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY idx_repo (repo_full_name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->db->statement("
            CREATE TABLE IF NOT EXISTS zp_github_branches (
                id INT AUTO_INCREMENT PRIMARY KEY,
                ticket_id INT NOT NULL,
                repo_full_name VARCHAR(255) NOT NULL,
                branch_name VARCHAR(255) NOT NULL,
                base_branch VARCHAR(100) NOT NULL DEFAULT 'main',
                created_by_user_id INT NULL,
                status ENUM('active', 'deleted') NOT NULL DEFAULT 'active',
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_repo_branch (repo_full_name, branch_name),
                KEY idx_ticket (ticket_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->db->statement("
            CREATE TABLE IF NOT EXISTS zp_github_prs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                ticket_id INT NOT NULL,
                repo_full_name VARCHAR(255) NOT NULL,
                pr_number INT NOT NULL,
                title VARCHAR(500) NOT NULL,
                url VARCHAR(500) NOT NULL,
                head_branch VARCHAR(255) NOT NULL,
                base_branch VARCHAR(100) NOT NULL,
                state ENUM('draft', 'open', 'merged', 'closed') NOT NULL DEFAULT 'open',
                review_state ENUM('pending', 'approved', 'changes_requested') NOT NULL DEFAULT 'pending',
                reviewers_json JSON NULL,
                ci_state ENUM('unknown', 'pending', 'success', 'failure') NOT NULL DEFAULT 'unknown',
                ci_url VARCHAR(500) NULL,
                mergeable TINYINT(1) NULL,
                mergeable_state VARCHAR(50) NULL,
                additions INT NOT NULL DEFAULT 0,
                deletions INT NOT NULL DEFAULT 0,
                changed_files INT NOT NULL DEFAULT 0,
                author_login VARCHAR(100) NULL,
                synced_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_ticket_pr (ticket_id, repo_full_name, pr_number),
                KEY idx_repo_pr (repo_full_name, pr_number),
                KEY idx_ticket (ticket_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->db->statement("
            CREATE TABLE IF NOT EXISTS zp_github_user_tokens (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                github_user_id BIGINT NOT NULL,
                github_login VARCHAR(100) NOT NULL,
                access_token_encrypted TEXT NOT NULL,
                refresh_token_encrypted TEXT NULL,
                token_expires_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->db->statement("
            CREATE TABLE IF NOT EXISTS zp_github_webhook_deliveries (
                delivery_id VARCHAR(64) PRIMARY KEY,
                event_name VARCHAR(50) NOT NULL,
                processed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_processed_at (processed_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->ensureSchema(force: true);
    }

    /**
     * Lazily apply additive schema migrations on existing deployments where `install()`
     * already ran in an earlier plugin version. Cached per schema version so normal
     * requests incur zero database queries.
     */
    public function ensureSchema(bool $force = false): void
    {
        if (! $force && self::$verifiedSchemaVersion >= self::SCHEMA_VERSION) {
            return;
        }

        if (! $force) {
            try {
                if ((int) Cache::get(self::SCHEMA_CACHE_KEY, 0) >= self::SCHEMA_VERSION) {
                    self::$verifiedSchemaVersion = self::SCHEMA_VERSION;

                    return;
                }
            } catch (\Throwable) {
                // Proceed without cache if cache backend is unavailable.
            }
        }

        try {
            $columns = $this->db->select('SHOW COLUMNS FROM zp_github_project_repos');
        } catch (\Throwable $e) {
            Log::warning('GithubPr: zp_github_project_repos not ready during ensureSchema', ['error' => $e->getMessage()]);

            return;
        }

        $columnNames = [];
        foreach ($columns as $col) {
            $name = is_object($col) ? (string) ($col->Field ?? '') : (string) ($col['Field'] ?? '');
            if ($name !== '') {
                $columnNames[strtolower($name)] = true;
            }
        }

        if (! isset($columnNames['repo_label'])) {
            $this->runIdempotentAlter(
                'ALTER TABLE zp_github_project_repos ADD COLUMN repo_label VARCHAR(50) NULL DEFAULT NULL AFTER repo_full_name'
            );
        }

        if (! isset($columnNames['match_tags'])) {
            $this->runIdempotentAlter(
                'ALTER TABLE zp_github_project_repos ADD COLUMN match_tags VARCHAR(255) NULL DEFAULT NULL AFTER repo_label'
            );
        }

        $this->db->statement("
            CREATE TABLE IF NOT EXISTS zp_github_ticket_repos (
                ticket_id INT PRIMARY KEY,
                repo_full_name VARCHAR(255) NOT NULL,
                updated_by_user_id INT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY idx_repo (repo_full_name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        self::$verifiedSchemaVersion = self::SCHEMA_VERSION;
        try {
            Cache::put(self::SCHEMA_CACHE_KEY, self::SCHEMA_VERSION, 86400);
        } catch (\Throwable) {
            // Non-fatal: static flag still protects current request.
        }
    }

    private function runIdempotentAlter(string $sql): void
    {
        try {
            $this->db->statement($sql);
        } catch (\Throwable $e) {
            // Ignore MySQL duplicate-column race (SQLSTATE 42S21 / error 1060) under concurrent boot.
            $msg = $e->getMessage();
            if (! str_contains($msg, 'Duplicate column') && ! str_contains($msg, '1060') && ! str_contains($msg, '42S21')) {
                throw $e;
            }
        }
    }

    /**
     * Keep plugin data intact by default on disable/uninstall to avoid accidental data loss.
     */
    public function uninstall(): void
    {
        // Intentionally preserve zp_github_* tables so re-enabling does not lose repo bindings or PR links.
    }
}
