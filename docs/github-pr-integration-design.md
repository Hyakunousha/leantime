# Leantime × GitHub PR Integration Design

> **Status:** Complete Engineering Design (Phase 1–3 Implemented)  
> **Target Repo:** `Hyakunousha/leantime` (Source: `plugins/GithubPr/`, baked into runtime `/var/www/html/app/Plugins/GithubPr`)  
> **Deployment:** Self-hosted Docker Compose on Lightsail (`leantime.joseph-yin.com`) via `ghcr.io/hyakunousha/leantime`

---

## 1. Background & Goals

Leantime does not provide a native GitHub Pull Request integration (official marketplace only covers GitHub SSO login). This document designs a self-hosted **Leantime Plugin (`GithubPr`)** that delivers a Jira/Linear-like development workflow directly inside Leantime:

1. **One-click Branch & PR Creation from Task Page:** Developers can create a standardized Git branch or jump directly to GitHub's New PR page with pre-filled title, task link, and summary.
2. **In-Task PR Management:** View real-time PR status, reviewers, CI checks, diff stats, and merge conflicts inside the Task page; perform actions (`Refresh`, `Draft / Ready`, `Merge`, `Close`, `Link / Unlink`) without leaving Leantime.
3. **Strict GitHub Permission Enforcement:** Never allow Leantime to act as a privilege-escalation bypass for GitHub repository permissions or Branch Protection Rules.
4. **Automatic Discovery & Bidirectional Sync:** Automatically link PRs to Tasks via `LT-<id>` references and optionally transition Task status on PR lifecycle events.
5. **Upgrade-Safe Architecture:** Implemented purely as a Leantime Plugin under `app/Plugins/GithubPr` with zero core file modifications.

---

## 2. High-Level Architecture

### 2.1 Dual-Token Architecture (App for Read/Sync, User OAuth for Write)

We register a **single Organization-level GitHub App** (which supports both Installation Tokens and User-to-Server OAuth):

| Capability | Token Used | Why |
|---|---|---|
| Webhook ingestion, PR/Review/CI sync, displaying PR cards to all team members (including PMs without GitHub) | **GitHub App Installation Token** | Org-wide, auto-rotated (1h TTL), no personal PAT expiry risk, works for non-GitHub users |
| `Create Branch`, `Create PR` (API), `Merge PR`, `Convert to Draft / Ready`, `Close PR` | **Acting User's GitHub OAuth Token** | 100% enforces GitHub repo roles, Branch Protection, CODEOWNERS, and Required Reviewers; authentic commit/audit author |

```mermaid
flowchart LR
    subgraph Leantime["Leantime (Docker / Laravel 12)"]
        UI["Task Detail / Kanban / Project Settings (Blade + HTMX)"]
        Plugin["GithubPr Plugin (Controllers, Services, Repositories)"]
        DB[("MySQL: zp_github_*")]
        UI <--> Plugin
        Plugin <--> DB
    end

    subgraph GitHub["GitHub (Org: Hyakunousha)"]
        App["GitHub App (Installation Token + User OAuth)"]
        API["GitHub REST API"]
        WH["GitHub Webhooks"]
    end

    Plugin -- "Read/Sync (App Token)\nWrite/Merge (User OAuth Token)" --> API
    WH -- "POST /webhook/githubpr\n(HMAC-SHA256)" --> Plugin
    UI -- "One-click Compare URL\n(Pre-filled Title & Body)" --> GitHub
```

### 2.2 Why Local Cache + Webhook Instead of Live-Only API Calls
- GitHub Webhooks push PR / Review / CI / Branch events to `POST /webhook/githubpr` and update local MySQL cache tables (`zp_github_prs`, `zp_github_branches`).
- Opening a Task or Kanban board reads directly from MySQL (**zero latency**, no GitHub rate-limit exhaustion).
- A manual **Refresh** button on each PR card / Task panel fetches fresh data from GitHub on demand as a fallback.

---

## 3. Permission & Security Model

### 3.1 Handling Users Without GitHub Merge Permission
When a user views a PR card inside a Leantime Task, two layers of protection apply:

1. **Layer 1 — Proactive UI Guard (UX):**
   - **Not connected to GitHub** (e.g., PM or new team member): Can view all PR cards, CI/Review status, and open links to GitHub. Action buttons (`Create Branch`, `Merge`, `Close`) are disabled/hidden with tooltip: *"Connect your GitHub account in Profile Settings to perform actions."*
   - **Connected, but no push/merge permission on repo:** Plugin checks (and caches for 5–10 minutes) the user's permission on `repo_full_name` via GitHub API. `Merge` button is disabled with tooltip: *"You do not have merge permission on `<repo>`."*
   - **Connected with permission, but PR is blocked:** `Merge` button is disabled with exact reason from GitHub state (e.g., *"Requires approving review"*, *"CI checks failing"*, *"Merge conflict"*, *"PR is still Draft"*).
2. **Layer 2 — Hard Enforcement by GitHub (Security):**
   - Every write API call (`PUT /repos/{owner}/{repo}/pulls/{pull_number}/merge`, `POST /git/refs`, etc.) uses the **acting user's encrypted GitHub OAuth Token**.
   - Even if someone bypasses the UI, GitHub natively enforces repository permissions, Branch Protection Rules, Required Checks, and CODEOWNERS, returning `403 Forbidden` / `405 Method Not Allowed`.
   - The resulting merge commit and GitHub audit log record the **real user**, never a shared bot.

### 3.2 Credential & Webhook Security
- **GitHub App Private Key & Webhook Secret:** Stored in Lightsail `.env` / read-only mounted secret file — never committed to Git and never stored in plaintext in DB.
- **User OAuth Tokens:** Encrypted at rest using Laravel's `Crypt::encryptString()` (`APP_KEY` / `LEAN_SESSION_PASSWORD`). Refresh tokens handled automatically when access tokens expire (8h TTL for GitHub App user tokens).
- **Webhook Verification:** Strictly verify `X-Hub-Signature-256` via `hash_equals()`. Reject invalid signatures with `401`. Deduplicate deliveries via `X-GitHub-Delivery` header.

---

## 4. Functional Design

### 4.1 Admin Global Settings
Location: Plugin Settings page (`/plugins/githubpr/settings` or Admin Settings menu).
- Connection status check for GitHub App (App ID, Installation ID, Org name, list of accessible repositories).
- Global default branch naming template: `lt-{id}-{slug}` (configurable).
- Global default PR reference pattern: `LT-{id}` (case-insensitive, e.g., `LT-88` or `lt-88`).

### 4.2 Project Settings — GitHub Tab
Location: Project Settings → **GitHub** tab (injected via `projectTabsList` / `projectTabsContent`).
- **Repository Binding (1-to-Many):**
  - Bind one or more GitHub repos to a Leantime project (e.g., `InStore APP` → `Hyakunousha/h-musubi`; `OMS US` → `Hyakunousha/oms` + display app repo).
  - Mark one repo as the **default repo** and set its **default base branch** (e.g., `main`).
- **Status Automation Rules (per-project toggles):**
  - Because Leantime ticket statuses (`zp_tickets.status`) are customizable per project, the UI **dynamically loads the current project's actual status labels/IDs** rather than hardcoding status integers.
  - `PR Opened` → Transition Task to selected status (e.g., *In Progress*)
  - `PR Ready for Review` → Transition Task to selected status (e.g., *Waiting for Approval / In Review*)
  - `PR Changes Requested` → Transition Task back to selected status (e.g., *In Progress*)
  - `All Linked PRs Merged` → Transition Task to selected status (e.g., *Done*; only triggers when **every** linked PR on the Task is merged, preventing premature closure on multi-PR tasks)
  - `Post Comment on PR Events` → Toggleable brief activity comment on Opened / Merged

### 4.3 User Profile Settings — Connect GitHub
Location: My Profile → **GitHub** tab (injected via `editOwn.blade.php` `tabs` / `tabsContent`).
- `Connect GitHub` OAuth button → redirects to GitHub App OAuth authorize URL → callback stores encrypted user token + GitHub username & avatar.
- Shows connected GitHub account (`@username`) and a `Disconnect` button.

### 4.4 Task Detail Page — GitHub Development Panel
Location:
- **Primary mount (universal):** Right sidebar widget via `ticketDetails.blade.php` (`beforeEndRightColumn`), which is included by **both** the modal view (`showTicketModal.blade.php`) and the standalone full-page view (`showTicket.blade.php`).
- *(Note: `showTicket.blade.php` does not dispatch `ticketTabs` / `ticketTabsContent`, so mounting on `beforeEndRightColumn` guarantees consistent UX across all task entry points.)*
- **HTML constraint (critical):** `ticketDetails.blade.php` renders inside an existing `<form class="formModal">`. The injected GitHub panel **must never render a nested `<form>` tag**; all actions use HTMX attributes (`hx-post`, `hx-vals`, `hx-include`) on buttons/containers or open a separate modal outside the ticket form.

**Actions:**
1. **Create Branch (Modal):**
   - Select repository (defaults to project's default repo)
   - Select base branch (defaults to repo's `default_branch`, e.g. `main`)
   - Auto-generated branch name `lt-{ticketId}-{slugified-headline}` (editable)
   - On submit: calls GitHub API (`POST /git/refs`) using user's OAuth token → saves to `zp_github_branches` → displays copyable command: `git fetch origin && git checkout lt-88-fix-shop-modal`.
2. **Create PR on GitHub (One-Click Jump):**
   - If a branch is already linked to this Task: opens GitHub compare page in a new tab with pre-filled parameters:
     ```text
     https://github.com/{owner}/{repo}/compare/{base}...{branch}?expand=1&title=[LT-{id}]+{urlEncodedTitle}&body={urlEncodedBody}
     ```
     Where `body` includes:
     ```markdown
     Leantime Task: https://leantime.joseph-yin.com/#/tickets/showTicket/{id}
     Ref: LT-{id}
     ```
   - Optional secondary mode: **Create PR via API** modal (pick existing remote branch, choose Open or Draft, create directly and immediately show PR card).
3. **Link Existing PR:**
   - Paste any GitHub PR URL (e.g., `https://github.com/Hyakunousha/h-musubi/pull/305`) or enter repo + PR number → fetches PR metadata and links to the Task.

**PR Status Card:**
- Header: `repo#305` + PR title (external link) + status badge (`Draft` / `Open` / `Merged` / `Closed`)
- Meta row: Author, `head → base`, diff stats (`+120 -35`), conflict warning badge if `mergeable === false`
- Review row: Reviewer avatars & states (`Approved` / `Changes Requested` / `Pending`)
- CI row: Aggregated check status (`Passed` / `Running` / `Failed`) with link to GitHub Checks tab
- Action bar (HTMX-powered, no full page reload):
  - `Refresh`
  - `Ready for Review` / `Convert to Draft` (for connected users with write access)
  - `Merge` dropdown (`Squash and merge` / `Create a merge commit` / `Rebase and merge` — guarded by permission + branch protection state)
  - `Close PR` / `Unlink`

### 4.5 Auto-Discovery Rules (Webhook)
When GitHub sends a `pull_request` event, the plugin extracts Task IDs from:
1. Branch name: `lt-(\d+)` (e.g., `lt-88-fix-shop-modal`, `fix/lt-88`)
2. PR title: `\bLT-(\d+)\b` (case-insensitive)
3. PR body: `\bLT-(\d+)\b` or full Leantime ticket URL `showTicket/(\d+)`

> **Note:** Bare `#88` is intentionally **not** matched to avoid colliding with GitHub's own Issue/PR numbers.

### 4.6 Kanban Card Badge & MCP Extension (Phase 3)
- **Kanban Card (`showKanban.blade.php` → `afterDates`):** Batch-load PR summaries for visible ticket IDs (single `WHERE ticket_id IN (...)` query — no N+1) and render a compact pill such as `PR #305 · Approved` or `1/2 Merged`.
- **MCP Extension (`leantime-lightsail/mcp/server.py`):** Expose `get_ticket_prs(ticket_id)` so Copilot / IDE agents can inspect PR status alongside ticket details.

---

## 5. Leantime Plugin Technical Design

Based on the actual `Hyakunousha/leantime` codebase (Laravel 12, Blade + HTMX, Plugin `Registration` service):

### 5.1 Plugin Directory Structure
```text
app/Plugins/GithubPr/
├── composer.json
├── register.php                     # Hook registrations, publicActions filter, assets
├── routes.php                       # Laravel routes (loaded by RouteLoader)
├── Controllers/
│   ├── Settings.php                 # Admin plugin settings
│   ├── ProjectSettings.php          # Save project <-> repo bindings & rules
│   ├── OAuth.php                    # User GitHub OAuth connect / callback / disconnect
│   └── Webhook.php                  # POST /webhook/githubpr (HMAC-verified, public)
├── Hxcontrollers/
│   └── TicketGithub.php             # HTMX endpoints for Task panel (panel, branch, pr, merge, refresh, link)
├── Services/
│   ├── GithubPr.php                 # Plugin lifecycle hooks: install() / uninstall() (DB tables)
│   ├── GithubAppClient.php          # Native RS256 JWT, cached Installation Token, REST API calls
│   ├── GithubUserClient.php         # Per-user OAuth token refresh, REST + GraphQL write calls
│   ├── PrSyncService.php            # Parse webhooks, extract LT-{id}, upsert DB, sessionless sync
│   └── TicketStatusService.php      # Sessionless safe status transitions (multi-PR aware)
├── Repositories/
│   ├── ProjectRepoRepository.php
│   ├── BranchRepository.php
│   ├── PrRepository.php
│   └── UserTokenRepository.php
├── Templates/
│   ├── ticketPanel.blade.php        # HTMX-loaded PR & branch panel in Task view
│   ├── createBranchModal.blade.php
│   ├── kanbanBadge.blade.php
│   ├── projectTab.blade.php
│   ├── userProfileTab.blade.php
│   └── adminSettings.blade.php
└── Language/
    ├── en-US.ini
    └── zh-TW.ini
```

### 5.2 Core Template Hooks Used (Verified in Codebase)

| Feature | Core Template | Verified Hook Name | Notes |
|---|---|---|---|
| Task Right Column Widget (Primary) | `app/Domain/Tickets/Templates/submodules/ticketDetails.blade.php` | `beforeEndRightColumn` | Renders in **both** modal and full-page views; **no nested `<form>` allowed** |
| Kanban Card PR Badge | `app/Domain/Tickets/Templates/showKanban.blade.php` | `afterDates` | Batch-load PR summaries to avoid N+1 |
| Project Settings GitHub Tab | `app/Domain/Projects/Templates/showProject.blade.php` | `projectTabsList`, `projectTabsContent` | Dynamically loads project's status list |
| User Profile OAuth Tab | `app/Domain/Users/Templates/editOwn.blade.php` | `tabs`, `tabsContent` | Connect / Disconnect GitHub OAuth |

### 5.3 Routing, Middleware Order, Auth & Origin Check (Verified in `HttpKernel.php`)
- **Middleware Execution Order:** `LoadPlugins` (line 57) executes **before** `VerifyRequestOrigin` (line 65) and `AuthCheck` (line 67). Therefore, a standard user plugin's `register.php` loads in time to register route exemptions without requiring `LEAN_PLUGINS` system-plugin configuration.
- **Origin / CSRF Exemption:** Core Leantime currently uses `VerifyRequestOrigin` (with `VerifyCsrfToken` commented out in `HttpKernel.php`, though `VerifyCsrfToken` also excludes `webhook/*`). Register a filter in `register.php` on `leantime.core.middleware.verifyrequestorigin.isExemptPath.csrfOriginExemptPaths` to explicitly exempt:
  - `webhook/githubpr`
  - `githubpr/oauth/callback`
- **Public Route Exemption (`AuthCheck`):** Register a filter on `publicActions` (`AuthCheck.php` line 56) adding `'webhook.githubpr'` (matches `$pathSegments[0].'.'.$pathSegments[1]` for `/webhook/githubpr`). Authentication is strictly enforced inside `Controllers\Webhook` via `X-Hub-Signature-256`.
- **HTMX UI Updates:** Use Leantime's standard HTMX conventions (`HtmxUiEvents` for toast notifications, partial swap for the GitHub panel).

### 5.4 Dependencies, Caching & Sessionless Webhook Execution
- **Zero Extra Composer Dependencies:** Core `composer.json` already ships `guzzlehttp/guzzle: ^7.9`. Do **not** add `firebase/php-jwt` to core `vendor/`; sign GitHub App RS256 JWTs directly using native PHP `openssl_sign(..., OPENSSL_ALGO_SHA256)` (~15 lines), keeping the plugin completely self-contained.
- **Token & Permission Caching:**
  - Cache GitHub App Installation Token in Laravel Cache for **50 minutes** (token TTL is 60 minutes) to avoid unnecessary JWT minting.
  - Cache per-user repository permissions (`GET /repos/{owner}/{repo}` → `permissions`) for **5–10 minutes** per `(user_id, repo_full_name)`, invalidated on `Refresh` or `403`.
- **Sessionless Webhook Execution (Critical):** Incoming requests to `POST /webhook/githubpr` have **no logged-in PHP session** (`session('userdata')` and `session('currentProject')` are empty). `PrSyncService` and `TicketStatusService` must **not** call session-dependent ticket/comment service methods directly; instead, update `zp_tickets` / insert comments via Repository methods (or pass explicit `projectId` + configured bot/system `userId`) and dispatch any needed notifications safely without session assumptions.
- **Webhook Delivery Retention:** Prune `zp_github_webhook_deliveries` rows older than 30 days (via Leantime cron hook or lightweight probabilistic cleanup) so the deduplication table never grows unbounded.

---

## 6. Database Schema

Plugin migrations/install script create 5 tables (all prefixed `zp_github_`):

```sql
CREATE TABLE zp_github_project_repos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    repo_full_name VARCHAR(255) NOT NULL,       -- e.g. 'Hyakunousha/h-musubi'
    default_branch VARCHAR(100) NOT NULL DEFAULT 'main',
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    branch_template VARCHAR(150) DEFAULT 'lt-{id}-{slug}',
    auto_status_config JSON NULL,               -- {"on_open": 4, "on_review": 1, "on_changes": 4, "on_merge": 0, "post_comments": true}
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_project_repo (project_id, repo_full_name),
    KEY idx_repo (repo_full_name)
);

CREATE TABLE zp_github_branches (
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
);

CREATE TABLE zp_github_prs (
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
    reviewers_json JSON NULL,                   -- [{"login": "ray", "state": "APPROVED"}]
    ci_state ENUM('unknown', 'pending', 'success', 'failure') NOT NULL DEFAULT 'unknown',
    ci_url VARCHAR(500) NULL,
    mergeable TINYINT(1) NULL,
    mergeable_state VARCHAR(50) NULL,           -- 'clean', 'blocked', 'dirty', 'unstable', etc.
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
);

CREATE TABLE zp_github_user_tokens (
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
);

CREATE TABLE zp_github_webhook_deliveries (
    delivery_id VARCHAR(64) PRIMARY KEY,
    event_name VARCHAR(50) NOT NULL,
    processed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);
```

---

## 7. GitHub App Setup Checklist

### 7.1 App Configuration (Organization Private Repos)
Create a **private** GitHub App under **Organization Settings → Developer settings → GitHub Apps** (owner: `Hyakunousha`):
- **Where can this GitHub App be installed?** Select **"Only on this account"** (keeps the app private to `Hyakunousha`).
- **Installation scope:** Install on `Hyakunousha` and choose **"Only select repositories"** (select your private repos such as `h-musubi`, `oms`, `CRM_backend`, etc.) or **"All repositories"**.
- **Homepage URL:** `https://leantime.joseph-yin.com`
- **Callback URL (User OAuth):** `https://leantime.joseph-yin.com/githubpr/oauth/callback`
- **Webhook URL:** `https://leantime.joseph-yin.com/webhook/githubpr`
- **Webhook Secret:** Random 32+ byte hex string (stored in `.env`)
- **Repository Permissions:**
  - `Contents`: Read & Write (create branches)
  - `Pull requests`: Read & Write (read/create/merge/close PRs)
  - `Checks`: Read-only (CI status)
  - `Commit statuses`: Read-only (legacy CI statuses)
  - `Metadata`: Read-only (required)
- **Subscribe to Events:**
  - `Pull request`
  - `Pull request review`
  - `Check suite`
  - `Status` (legacy commit statuses)
  - `Delete` (branch deletion)
- **User-to-Server Token Expiration:** Enabled (handled via refresh token in `GithubUserClient`)

### 7.2 GitHub API & Private Org Repo Caveats
- **Private Organization Repositories:** Fully supported on GitHub Free, Team, and Enterprise plans. The GitHub App accesses only the private repos granted during installation, and User-to-Server OAuth tokens natively enforce each org member's exact repository role (`Read` / `Triage` / `Write` / `Maintain` / `Admin`). *(Note: Advanced Branch Protection / Required Reviewers / CODEOWNERS on private repos require GitHub Team or Enterprise; on GitHub Free, repository Write/Admin permissions are still strictly enforced.)*
- **Empty Branch Cannot Open a PR Yet:** GitHub requires the `head` branch to be at least 1 commit ahead of `base` before opening a PR. Workflow: click **Create Branch** in Leantime → push at least one commit locally → click **Create PR on GitHub** (compare URL will pre-fill title & task link).
- **Draft ↔ Ready Toggle Uses GraphQL:** GitHub's REST API cannot toggle the `draft` state of an existing PR. Use the GitHub GraphQL API (`https://api.github.com/graphql`) with the same user OAuth token (`markPullRequestReadyForReview` / `convertPullRequestToDraft` mutations).
- **Async `mergeable` Calculation:** Right after a PR is opened or pushed to, GitHub computes merge conflict status asynchronously and may return `mergeable: null` for 1–2 seconds. Display *"Checking…"* in the UI until the next webhook or manual `Refresh`.

---

## 8. Build, GHCR Publishing & Lightsail Deployment

### 8.1 GHCR Image Strategy (`ghcr.io/hyakunousha/leantime`)
Instead of modifying Lightsail manually with rsync/bind-mounts, we publish our own image from `Hyakunousha/leantime` to GitHub Container Registry (`ghcr.io/hyakunousha/leantime`) and pull it in `infrastructure/340639097357/ap-east-1/leantime-lightsail`:

- **Why not reuse upstream `.docker/Dockerfile` directly?**
  - Upstream `.docker/Dockerfile` downloads a release tarball from `Leantime/leantime` (ignoring local fork changes) and compiles all PHP extensions from scratch (~10 min per build).
- **Recommended thin overlay `Dockerfile.ghcr` (~15s CI build, 100% upstream-compatible):**
  - Base on the official image `leantime/leantime:${LEAN_BASE_VERSION}` (pins upstream Leantime version cleanly; easy to bump when upstream releases).
  - Copy `app/Plugins/GithubPr` into a **staging directory outside the mounted volume** (`/opt/leantime-baked-plugins/GithubPr`).
  - Wrap `/start.sh` with a tiny entrypoint script (`/start-with-plugins.sh`) that syncs baked plugins into `/var/www/html/app/Plugins/` on container startup before calling `/start.sh`.

```dockerfile
ARG LEAN_BASE_VERSION=latest
FROM leantime/leantime:${LEAN_BASE_VERSION}

COPY --chown=www-data:www-data plugins/GithubPr /opt/leantime-baked-plugins/GithubPr
COPY --chmod=0755 .docker/start-with-plugins.sh /start-with-plugins.sh

ENTRYPOINT ["/sbin/tini", "--", "/start-with-plugins.sh"]
```

- **Solving the Docker Named Volume Shadowing Trap (Critical):**
  - `leantime-lightsail/docker-compose.yml` mounts an existing persistent named volume at `plugins:/var/www/html/app/Plugins`.
  - Docker **only** initializes a named volume from image layers when the volume is empty. Without the staging sync, pulling a new GHCR image on an existing Lightsail server would leave stale plugin files inside the volume.
  - `.docker/start-with-plugins.sh` solves this cleanly while preserving any other plugins installed in the volume:
    ```sh
    #!/bin/sh
    set -eu
    if [ -d /opt/leantime-baked-plugins/GithubPr ]; then
      rm -rf /var/www/html/app/Plugins/GithubPr
      cp -a /opt/leantime-baked-plugins/GithubPr /var/www/html/app/Plugins/GithubPr
    fi
    exec /start.sh
    ```
  - *(If we later modify Leantime core files beyond `app/Plugins/`, we can switch `Dockerfile.ghcr` to copy/build full repo source on top of the PHP base without changing the Lightsail deployment flow.)*

### 8.2 GitHub Actions Workflow (`.github/workflows/build-ghcr.yml`)
- **Trigger:** Push to `master` (when `app/Plugins/GithubPr/**`, `Dockerfile.ghcr`, or `.docker/start-with-plugins.sh` changes), version tags (`v*`), and manual `workflow_dispatch`.
- **Target Platform:** `linux/amd64` (matches Lightsail `small_3_1` x86_64 instance).
- **Auth:** Uses built-in `GITHUB_TOKEN` with `permissions: { contents: read, packages: write }`.
- **Tags published:** `ghcr.io/hyakunousha/leantime:latest`, `ghcr.io/hyakunousha/leantime:sha-<short>`, and release tag `vX.Y.Z` (easy rollback by pinning `LEAN_VERSION=sha-<short>`).

### 8.3 Lightsail Configuration (`leantime-lightsail`)
1. **One-time GHCR login on Lightsail** (since `Hyakunousha/leantime` is private, the GHCR package is private by default):
   ```bash
   echo "<GITHUB_PAT_WITH_READ_PACKAGES>" | docker login ghcr.io -u <github-user> --password-stdin
   ```
2. **Update `leantime-lightsail/docker-compose.yml`:**
   ```yaml
   leantime:
     image: ${LEAN_IMAGE:-ghcr.io/hyakunousha/leantime}:${LEAN_VERSION:-latest}
     volumes:
       - public_userfiles:/var/www/html/public/userfiles
       - userfiles:/var/www/html/userfiles
       - plugins:/var/www/html/app/Plugins
       - logs:/var/www/html/storage/logs
       - ./secrets/github-app-private-key.pem:/run/secrets/github-app-private-key.pem:ro
   ```
3. **Environment variables in `leantime-lightsail/.env`:**
   ```dotenv
   LEAN_IMAGE=ghcr.io/hyakunousha/leantime
   LEAN_VERSION=latest

   GITHUB_PR_APP_ID=123456
   GITHUB_PR_INSTALLATION_ID=78901234
   GITHUB_PR_CLIENT_ID=Iv1.xxxxxxxxxxxx
   GITHUB_PR_CLIENT_SECRET=replace-me
   GITHUB_PR_WEBHOOK_SECRET=replace-me
   GITHUB_PR_PRIVATE_KEY_PATH=/run/secrets/github-app-private-key.pem
   GITHUB_PR_SYSTEM_USER_ID=1
   ```
   - `GITHUB_PR_SYSTEM_USER_ID`: Leantime user ID used as author when sessionless webhooks post PR activity comments.
   - Private key file permissions on host: `chmod 600 ./secrets/github-app-private-key.pem` (readable by container UID `1000` / `www-data`, e.g. `chown 1000:1000`).
4. **Deploy / Upgrade Flow on Lightsail:**
   ```bash
   docker compose pull leantime
   docker compose up -d leantime
   # First time only (creates zp_github_* tables):
   docker compose exec leantime php bin/leantime plugin:enable GithubPr
   ```
5. **Rollback:** Set `LEAN_VERSION=sha-<previous>` (or `LEAN_IMAGE=leantime/leantime`) in `.env` and run `docker compose up -d leantime`.
6. **Caddy & Backup:**
   - No Caddy changes required: `https://leantime.joseph-yin.com/webhook/githubpr` and `/githubpr/*` are already reverse-proxied to `leantime:8080`.
   - Existing `./scripts/backup.sh` backs up MySQL (all `zp_github_*` tables) and the `plugins` volume.

---

## 9. Testing & Verification Plan

### 9.1 Automated Unit & Integration Tests (`tests/`)
- **Task Reference Extraction (`PrSyncService`):**
  - Matches `lt-88-fix-shop-modal`, `fix/LT-88`, `[LT-88] Fix modal`, `Ref: lt-88`, and `https://leantime.joseph-yin.com/#/tickets/showTicket/88`.
  - Ignores bare `#88`, `PLT-88`, and unrelated numbers so GitHub Issues never falsely link.
- **Webhook Security & Idempotency:**
  - Valid `X-Hub-Signature-256` passes; missing/tampered signature returns `401`.
  - Replaying the same `X-GitHub-Delivery` ID is a safe no-op (`200 OK`, no duplicate comments or transitions).
- **Multi-PR Status Transition Logic (`TicketStatusService`):**
  - Task with 2 linked PRs: merging PR #1 does **not** move Task to *Done*; merging PR #2 triggers *Done*.
  - Closing a PR without merging does **not** trigger *Done*.
  - Runs cleanly with an empty PHP session (webhook context).
- **Permission & Guard Enforcement:**
  - Unconnected user sees read-only PR cards and disabled action buttons.
  - User with `pull`-only repo permission sees disabled Merge button; direct POST to merge endpoint returns `403` from GitHub without mutating DB state.

### 9.2 End-to-End Staging / Local Verification
- Local webhook replay test script (`curl` with computed `X-Hub-Signature-256` HMAC header) verifying `opened`, `ready_for_review`, `review_submitted` (`changes_requested` / `approved`), `check_suite`, and `closed` (`merged: true`) payloads.
- Browser verification in **both** Task Modal (`showTicketModal`) and full-page Task View (`showTicket`): confirm saving the Task itself still works properly (no broken nested `<form>`) and all HTMX panel actions swap cleanly.
- Live GitHub App test against a private `Hyakunousha` test repo with two accounts (one with Write/Admin, one with Read-only) verifying end-to-end permission enforcement.

---

## 10. Implementation Roadmap

### Phase 1 — Core Loop (MVP, ~1–1.5 days)
- [x] Plugin skeleton (`plugins/GithubPr`), `install()` DB migration, native RS256 JWT + cached Installation Token client.
- [x] Project Settings **GitHub** tab: bind private org repos, default base branch, and dynamic project status mapping UI.
- [x] Task Detail panel (`beforeEndRightColumn`, zero nested `<form>`): **One-click Jump to Create PR** (pre-filled title/body) + **Link Existing PR** + **PR Status Cards** (state, reviewers, CI, diff stats, Refresh).
- [x] Webhook endpoint (`POST /webhook/githubpr`) with `publicActions` + `csrfOriginExemptPaths`, HMAC verification, delivery deduplication, and sessionless `LT-<id>` auto-linking & status sync.
- [x] CI/CD & Lightsail switch: add `Dockerfile.ghcr`, `.docker/start-with-plugins.sh`, `.github/workflows/build-ghcr.yml` (`ghcr.io/hyakunousha/leantime`), and update `leantime-lightsail/docker-compose.yml` to pull from GHCR.

### Phase 2 — In-Page Write Actions & Status Automation (~1–1.5 days)
- [x] User Profile **Connect GitHub** (GitHub App User-to-Server OAuth + encrypted token storage & auto-refresh).
- [x] In-Task **Create Branch** panel (remote branch creation via user token + copyable `git fetch && git checkout` command).
- [x] In-Task **Merge PR**, **Ready / Draft** (GraphQL), **Close PR** actions using user OAuth token + proactive repo-permission & branch-protection UI guards.
- [x] Per-project automatic Task status transitions (multi-PR aware, sessionless-safe) & optional activity comments.

### Phase 3 — Board Visibility & MCP (~0.5 day)
- [x] Kanban card PR status badges (single batched `JOIN` query per board, zero N+1, covers all cards with or without due dates).
- [x] Add `GET /api/githubpr/tickets/{ticketId}/prs` endpoint and `get_ticket_prs` tool in `leantime-lightsail/mcp/server.py`.

---

## 11. Open Decisions to Confirm Before Coding

1. **Task Reference Format:** Confirm `LT-<id>` (e.g., `LT-88`, branch `lt-88-fix-shop-modal`) as the team convention.
2. **Auto-Transition Default:** Should per-project status automation default to **OFF** (opt-in per project) or **ON** once a repo is bound?
3. **Phase 1 Kickoff:** Ready to start implementing Phase 1 in `app/Plugins/GithubPr`?
