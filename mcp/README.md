# Leantime MCP Gateway (Microsoft Copilot Studio)

Stateless **Streamable HTTP** Model Context Protocol (MCP) gateway for Leantime, designed for Microsoft Copilot Studio and IDE/CLI MCP clients.

- **Zero shared secrets**: Each request forwards the caller's own Leantime API key (`X-API-Key` or `Authorization: Bearer <key>`) directly to Leantime (`/api/jsonrpc` and `/api/githubpr/tickets/{id}/prs`). Nothing is stored on the MCP server.
- **Copilot Studio ready**:
  - Streamable HTTP (`POST /mcp`, clean `202` empty response on notifications, `405` on `GET`/`DELETE`, `204` on `OPTIONS`)
  - 26 curated tools (within Copilot Studio's recommended 25–30 tool budget)
  - Compact `list_tickets` responses by default (`limit=50`, max `200`, verbose HTML descriptions stripped unless `include_description=true`) to stay fast and avoid context truncation
  - Flat scalar JSON Schemas (no `$ref`, `anyOf`/`oneOf`, or `enum` incompatibilities)
  - Explicit MCP `annotations` (`title`, `readOnlyHint`, `destructiveHint`, `idempotentHint`, `openWorldHint`) on every tool
  - Structured JSON audit logs (`event: "mcp_tool_call"`, tool name, duration, status/error code) with zero API key or argument leakage

## Deployed Endpoint

- **Live MCP URL**: `https://leantime.joseph-yin.com/mcp`
- **Health check**: `GET http://mcp:8080/health` (internal Docker network)
- **Container image**: `ghcr.io/hyakunousha/leantime-mcp:latest` (built by [`.github/workflows/build-mcp-ghcr.yml`](../.github/workflows/build-mcp-ghcr.yml))

---

## Connect in Microsoft Copilot Studio

### Prerequisites

1. In your Copilot Studio agent, open **Settings → Generative AI** and enable **Generative Orchestration** (required for MCP tools).
2. In Leantime, create a personal API key for each user under **Company Settings → API** (e.g. `mcp-alice`), scoped with that person's project access.

### Option A: Copilot Studio Native MCP Wizard (Recommended)

1. Open your agent in **Copilot Studio** → **Tools** → **Add a tool** → **New tool** → **Model Context Protocol**.
2. Fill in the server details:
   - **Server name**: `Leantime`
   - **Server description**: `Manage Leantime projects, tasks, milestones, comments, timesheets, and linked GitHub PRs.`
   - **Server URL**: `https://leantime.joseph-yin.com/mcp`
3. Configure **Authentication**:
   - **Authentication type**: `API key`
   - **Type**: `Header`
   - **Header name**: `X-API-Key`
   > **Tip:** Using `X-API-Key` lets each user paste their raw Leantime API key (`lt_...`) without typing a `Bearer ` prefix. (`Authorization` with `Bearer <key>` is also accepted.)
4. Click **Create**, then create your connection by pasting your Leantime API key and click **Add to agent**.
5. Verify that all 26 tools load under the Leantime MCP tool group.
6. When publishing to **Microsoft Teams**, leave connection credentials as **End user credentials** so each team member pastes their own Leantime API key once and inherits their own Leantime project permissions.

### Option B: Power Platform Custom Connector (For DLP / Org Governance)

Use [`copilot-studio-connector.yaml`](./copilot-studio-connector.yaml) when you need Power Platform DLP governance or a shared custom connector across multiple agents:

1. Open **Power Apps** or **Power Automate** → **Custom connectors** → **+ New custom connector** → **Import an OpenAPI file**.
2. Upload `mcp/copilot-studio-connector.yaml` (update `host` if your domain differs from `leantime.joseph-yin.com`).
3. Confirm **Security** is set to **API Key**, Parameter name `X-API-Key`, Parameter location `Header`.
4. Confirm the `POST /mcp` action includes `x-ms-agentic-protocol: mcp-streamable-1.0` in the Swagger editor.
5. Click **Create connector**.
6. Return to **Copilot Studio** → **Tools** → **Add a tool** → select the **Leantime MCP Server** custom connector.

---

## Recommended Copilot Studio Agent Instructions

Paste the following into your Copilot Studio agent's **Instructions** field so it uses the Leantime tools accurately in Microsoft Teams:

```text
You are a Leantime project management assistant connected via MCP.

1. Lookup before writing:
   - Before setting or changing a task status, call `get_status_labels` for that project to get the exact numeric status ID.
   - Before assigning a task (`editor_id`), call `list_project_users` for that project to verify the user has project access.
   - Before assigning a sprint or filtering by "current sprint", call `list_sprints` and check `is_current: true`.
2. Keep lists fast and focused:
   - Use `list_tickets` with filters (e.g., `project_id`, `status="not_done"`, `exclude_milestones=true`). `list_tickets` omits long HTML descriptions by default; call `get_ticket` when you need full details.
   - Use `get_status_summary` or `get_project_progress` for standups and high-level progress questions.
   - Use `search` when the user only knows a keyword and not the project.
3. Confirm write operations:
   - Before calling any write tool (`create_project`, `create_ticket`, `update_ticket`, `create_milestone`, `update_milestone`, `create_sprint`, `add_comment`, `add_timesheet`), briefly summarize the target project/ticket and key fields and ask the user to confirm unless they already gave explicit parameters.
4. Always include clickable Leantime links:
   - Format ticket references as `[#<id> <headline>](https://leantime.joseph-yin.com/tickets/showTicket/<id>)`.
   - Format project references as `[<name>](https://leantime.joseph-yin.com/projects/showProject/<id>)`.
5. Handle auth errors clearly:
   - If a tool reports HTTP 401 or a missing API key, instruct the user to update their personal Leantime API key in their Copilot connection settings.
```

---

## Exposed Tools (26)

| Tool | Read-Only | Purpose |
|------|-----------|---------|
| `list_projects` | Yes | List accessible projects |
| `get_project` | Yes | Get one project by ID |
| `create_project` | No | Create a project |
| `get_project_progress` | Yes | Get project completion percentage and estimated/planned dates |
| `list_project_users` | Yes | List users with project access (valid assignees) or directly assigned team (`team_only=true`) |
| `list_sprints` | Yes | List sprints for a project with `is_current` active-window indicator |
| `create_sprint` | No | Create a sprint in a project (`name`, `start_date`, `end_date`) |
| `list_tickets` | Yes | Filter tasks/bugs/stories/subtasks (compact summaries by default; default limit 50, max 200) |
| `get_ticket` | Yes | Get full details of one ticket by ID |
| `create_ticket` | No | Create a task/story/bug/subtask |
| `update_ticket` | No | Partial strict patch on an existing ticket |
| `get_status_labels` | Yes | List status IDs and labels (global or project-specific) |
| `get_status_summary` | Yes | Grouped ticket counts by status/statusType plus active ticket summaries |
| `list_milestones` | Yes | List milestones (single project or cross-project) |
| `get_milestone` | Yes | Get one milestone by ID |
| `get_milestone_progress` | Yes | Get milestone completion percentage (0–100) |
| `create_milestone` | No | Create a milestone under a project |
| `update_milestone` | No | Partial strict patch on an existing milestone |
| `search` | Yes | Cross-entity quick search or typed filtered/paginated search (`tickets`, `projects`, `wiki`, etc.) |
| `list_users` | Yes | List visible users |
| `get_user` | Yes | Get one user by ID |
| `get_comments` | Yes | List comments on a ticket or project |
| `add_comment` | No | Add a comment or reply to a ticket or project |
| `get_timesheets` | Yes | Query timesheets in a date range |
| `add_timesheet` | No | Log hours on a ticket |
| `get_ticket_prs` | Yes | Get bound GitHub repo, suggested branch/PR metadata, and linked PRs via the `GithubPr` plugin |

---

## Smoke Testing

```bash
# 1. Initialize (does not require an API key)
curl -sS https://leantime.joseph-yin.com/mcp \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl","version":"1"}}}'

# 2. List tools (does not require an API key)
curl -sS https://leantime.joseph-yin.com/mcp \
  -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}'

# 3. Call a tool (requires a valid Leantime API key)
curl -sS https://leantime.joseph-yin.com/mcp \
  -H 'Content-Type: application/json' \
  -H 'X-API-Key: <YOUR_LEANTIME_API_KEY>' \
  -d '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"list_projects","arguments":{}}}'
```

## Local Testing & Development

Run the full test suite (unit mappings, adversarial validation, HTTP transport compliance, and Leantime PHP RPC/patchable-column contract checks):

```bash
python3 -m unittest discover -s mcp -p "test_*.py" -v
```

Build the container image locally:

```bash
docker build -f mcp/Dockerfile -t leantime-mcp:local ./mcp
```

## Deployment on Lightsail

`infrastructure/340639097357/ap-east-1/leantime-lightsail/docker-compose.yml` pulls `ghcr.io/hyakunousha/leantime-mcp:${MCP_VERSION:-latest}` (default `latest` from `master`, or pin a branch tag such as `MCP_VERSION=feat-github-pr-integration` while testing a feature branch):

```bash
docker compose pull mcp && docker compose up -d mcp
```
