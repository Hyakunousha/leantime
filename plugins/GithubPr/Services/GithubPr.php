<?php

namespace Leantime\Plugins\GithubPr\Services;

use Illuminate\Database\ConnectionInterface;
use Leantime\Core\Db\Db as DbCore;

/**
 * Plugin lifecycle service invoked by Leantime's plugin manager (`install` / `uninstall`).
 */
class GithubPr
{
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
    }

    /**
     * Keep plugin data intact by default on disable/uninstall to avoid accidental data loss.
     */
    public function uninstall(): void
    {
        // Intentionally preserve zp_github_* tables so re-enabling does not lose repo bindings or PR links.
    }
}
