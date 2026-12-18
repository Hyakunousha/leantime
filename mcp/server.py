#!/usr/bin/env python3
"""Stateless Streamable HTTP MCP in front of Leantime JSON-RPC.

Each request's Authorization bearer is that person's Leantime API key.
The key is forwarded as x-api-key and is never stored on this server.
"""

import json
import os
import re
import time
import urllib.error
import urllib.request
from datetime import date, datetime, timedelta
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

HOST = "0.0.0.0"
PORT = int(os.environ.get("PORT", "8080"))
LEANTIME_URL = os.environ.get("LEANTIME_INTERNAL_URL", "http://leantime:8080").rstrip("/")
MAX_BODY = 1_000_000
MAX_TEXT = 100_000
DEFAULT_TICKET_LIMIT = 50
MAX_TICKET_LIMIT = 200
DEFAULT_QUICK_SEARCH_LIMIT = 4
DEFAULT_SEARCH_LIMIT = 20
MAX_SEARCH_LIMIT = 50
MAX_STATUS_SUMMARY_LIMIT = 500
PROTOCOL = "2025-06-18"
SERVER_VERSION = "1.4.0"

VERBOSE_TICKET_FIELDS = ("description", "acceptanceCriteria", "outcomeImpact")

SEARCH_TYPES = (
    "tickets",
    "projects",
    "wiki",
    "ideas",
    "goals",
    "blueprints",
    "comments",
    "files",
    "users",
)

PRIORITY_ALIASES = {
    "critical": "1",
    "high": "2",
    "medium": "3",
    "low": "4",
    "lowest": "5",
    "none": "",
}

TIMESHEET_KINDS = (
    "GENERAL_BILLABLE",
    "GENERAL_NOT_BILLABLE",
    "PROJECTMANAGEMENT",
    "DEVELOPMENT",
    "BUGFIXING_NOT_BILLABLE",
    "TESTING",
)

TICKET_TYPES = (
    "task",
    "subtask",
    "story",
    "bug",
    "milestone",
)

STATUS_FILTER_KEYWORDS = ("all", "not_done", "done")

STATUS_TYPES = {
    "NEW": "NEW",
    "INPROGRESS": "INPROGRESS",
    "DONE": "DONE",
    "NOTDONE": "NOT_DONE",
}

DATE_ONLY_RE = re.compile(r"^\d{4}-\d{2}-\d{2}$")

TOOLS = [
    {
        "name": "list_projects",
        "description": "List projects this API key can see.",
        "inputSchema": {"type": "object", "properties": {}},
    },
    {
        "name": "get_project",
        "description": "Get one project by id.",
        "inputSchema": {
            "type": "object",
            "properties": {"project_id": {"type": "integer"}},
            "required": ["project_id"],
        },
    },
    {
        "name": "create_project",
        "description": "Create a project.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "details": {"type": "string"},
                "client_id": {"type": "integer", "description": "Client id (defaults to 0)."},
                "psettings": {
                    "type": "string",
                    "description": "Project visibility: 'restricted' (default), 'clients', or 'all'.",
                },
                "hour_budget": {"type": "number"},
                "dollar_budget": {"type": "number"},
                "start": {"type": "string", "description": "Start date (YYYY-MM-DD)."},
                "end": {"type": "string", "description": "End date (YYYY-MM-DD)."},
            },
            "required": ["name"],
        },
    },
    {
        "name": "list_tickets",
        "description": (
            "List tickets (returns compact summaries by default; max 200, default 50). "
            "Optionally filter by project_id, milestone_id (0 for unassigned), "
            "type, status, status_type, editor_id, priority, sprint, term, exclude_milestones, or limit. "
            "Set include_description=true only when full HTML descriptions are needed, or call get_ticket for details."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "project_id": {"type": "integer", "description": "Filter by project id."},
                "milestone_id": {
                    "type": "integer",
                    "description": "Filter by milestone id (pass 0 for tickets not assigned to any milestone).",
                },
                "type": {
                    "type": "string",
                    "description": "Filter by ticket type (task, subtask, story, bug, milestone) or comma-separated list.",
                },
                "exclude_milestones": {
                    "type": "boolean",
                    "description": "Set true to exclude milestone items and return only work items.",
                },
                "status": {
                    "type": "string",
                    "description": "Filter by status id (e.g. '3', '0'), comma-separated status ids ('3,4'), 'not_done', 'done', or 'all'.",
                },
                "status_type": {
                    "type": "string",
                    "description": "Semantic status filter: NEW, INPROGRESS, DONE, NOT_DONE (or comma-separated).",
                },
                "editor_id": {"type": "integer", "description": "Filter by assignee/collaborator user id."},
                "assignedTo": {"type": "integer", "description": "Alias for editor_id."},
                "priority": {
                    "type": "string",
                    "description": "Filter by priority ('1'-'5' or critical/high/medium/low/lowest).",
                },
                "sprint": {
                    "type": "string",
                    "description": "Filter by sprint id (e.g. '7') or 'backlog'.",
                },
                "term": {"type": "string", "description": "Search headline, description, tags, or ticket id."},
                "limit": {
                    "type": "integer",
                    "description": "Maximum number of tickets to return (default 50, max 200).",
                },
                "include_description": {
                    "type": "boolean",
                    "description": "Set true to include full description/acceptanceCriteria/outcomeImpact fields (default false for compact lists).",
                },
            },
        },
    },
    {
        "name": "list_milestones",
        "description": (
            "List milestones across accessible projects or within a single project_id. "
            "Optionally filter by status, editor_id, dependent_milestone_id, priority, or term."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "project_id": {"type": "integer", "description": "Filter to milestones in this project id."},
                "status": {
                    "type": "string",
                    "description": "Filter by status id (e.g. '3', '0'), comma-separated status ids ('3,4'), 'not_done', 'done', or 'all'.",
                },
                "editor_id": {"type": "integer", "description": "Filter by milestone owner user id."},
                "assignedTo": {"type": "integer", "description": "Alias for editor_id."},
                "dependent_milestone_id": {
                    "type": "integer",
                    "description": "Filter by parent/dependent milestone id (0 for top-level milestones).",
                },
                "priority": {
                    "type": "string",
                    "description": "Filter by priority ('1'-'5' or critical/high/medium/low/lowest).",
                },
                "term": {"type": "string", "description": "Search headline, description, tags, or milestone id."},
            },
        },
    },
    {
        "name": "get_milestone",
        "description": "Get one milestone by id.",
        "inputSchema": {
            "type": "object",
            "properties": {"milestone_id": {"type": "integer"}},
            "required": ["milestone_id"],
        },
    },
    {
        "name": "get_milestone_progress",
        "description": "Get completion percentage (0-100) for a milestone based on its child tickets.",
        "inputSchema": {
            "type": "object",
            "properties": {"milestone_id": {"type": "integer"}},
            "required": ["milestone_id"],
        },
    },
    {
        "name": "create_milestone",
        "description": (
            "Create a milestone under a project to group related tasks. "
            "Returns the new milestone id, which can be passed as milestone_id to create_ticket or update_ticket."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "headline": {"type": "string", "description": "Title of the milestone."},
                "project_id": {"type": "integer", "description": "Project id that owns this milestone."},
                "editor_id": {
                    "type": "integer",
                    "description": "Milestone owner user id (defaults to authenticated user; must have project access).",
                },
                "assignedTo": {"type": "integer", "description": "Alias for editor_id (owner user id)."},
                "color": {
                    "type": "string",
                    "description": "Milestone color hex code for Roadmap (e.g. '#1b75bb'); stored in Leantime tags field.",
                },
                "tags": {"type": "string", "description": "Alias for color (Leantime stores milestone color in tags)."},
                "edit_from": {"type": "string", "description": "Planned start date (YYYY-MM-DD or ISO8601)."},
                "edit_to": {"type": "string", "description": "Planned end date (YYYY-MM-DD or ISO8601)."},
                "dependent_milestone_id": {
                    "type": "integer",
                    "description": "Optional parent/dependent milestone id for nested milestones.",
                },
                "outcome_impact": {
                    "type": "string",
                    "description": "Expected outcome or business impact shown in the milestone dialog.",
                },
                "description": {"type": "string", "description": "Optional detailed description."},
                "status": {"type": "integer", "description": "Optional status id from get_status_labels."},
                "priority": {
                    "type": "string",
                    "description": "Optional priority: '1' (Critical) to '5' (Lowest), or label name.",
                },
            },
            "required": ["headline", "project_id"],
        },
    },
    {
        "name": "update_milestone",
        "description": (
            "Update an existing milestone (partial patch with strict field validation). "
            "Pass only the fields that change. Pass editor_id=0 to unassign or dependent_milestone_id=0 to detach."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "milestone_id": {"type": "integer", "description": "Milestone id to update."},
                "project_id": {"type": "integer", "description": "Optional; set only to move to another project."},
                "headline": {"type": "string", "description": "Title of the milestone."},
                "description": {"type": "string", "description": "Detailed description."},
                "outcome_impact": {"type": "string", "description": "Expected outcome or business impact."},
                "status": {"type": "integer", "description": "Status id from get_status_labels."},
                "priority": {
                    "type": "string",
                    "description": "Priority: '1'-'5', '' to clear, or label name.",
                },
                "editor_id": {"type": "integer", "description": "Milestone owner user id (0 to unassign)."},
                "assignedTo": {"type": "integer", "description": "Alias for editor_id (0 to unassign)."},
                "color": {"type": "string", "description": "Milestone color hex code (e.g. '#1b75bb', or '' to clear)."},
                "tags": {"type": "string", "description": "Alias for color."},
                "edit_from": {"type": "string", "description": "Planned start date (YYYY-MM-DD, or '' to clear)."},
                "edit_to": {"type": "string", "description": "Planned end date (YYYY-MM-DD, or '' to clear)."},
                "dependent_milestone_id": {
                    "type": "integer",
                    "description": "Parent/dependent milestone id (0 to detach).",
                },
            },
            "required": ["milestone_id"],
        },
    },
    {
        "name": "get_ticket",
        "description": "Get one task by id.",
        "inputSchema": {
            "type": "object",
            "properties": {"ticket_id": {"type": "integer"}},
            "required": ["ticket_id"],
        },
    },
    {
        "name": "create_ticket",
        "description": (
            "Create a task. The author is always the authenticated API key user. "
            "Use editor_id (or assignedTo) to assign a project member."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "headline": {"type": "string"},
                "project_id": {"type": "integer"},
                "user_id": {
                    "type": "integer",
                    "description": "Deprecated/ignored by Leantime (author is always the authenticated API key user).",
                },
                "description": {"type": "string"},
                "status": {"type": "integer", "description": "Status id from get_status_labels."},
                "priority": {
                    "type": "string",
                    "description": "Priority: '1' (Critical), '2' (High), '3' (Medium), '4' (Low), '5' (Lowest), or label name.",
                },
                "editor_id": {"type": "integer", "description": "Assignee user id (must have access to the project)."},
                "assignedTo": {"type": "integer", "description": "Alias for editor_id (assignee user id)."},
                "due_date": {"type": "string", "description": "Due date (YYYY-MM-DD)."},
                "date": {"type": "string", "description": "Alias for due_date (YYYY-MM-DD)."},
                "tags": {"type": "string", "description": "Comma-separated tags."},
                "type": {"type": "string", "description": "Ticket type: task, subtask, story, bug, or milestone."},
                "parent_id": {"type": "integer", "description": "Parent ticket id (dependingTicketId)."},
                "milestone_id": {"type": "integer", "description": "Milestone ticket id."},
                "sprint": {"type": "integer", "description": "Sprint id."},
                "storypoints": {"type": "number", "description": "Effort / story points."},
                "plan_hours": {"type": "number", "description": "Planned hours."},
                "hour_remaining": {"type": "number", "description": "Remaining hours."},
                "edit_from": {"type": "string", "description": "Scheduled start date (YYYY-MM-DD)."},
                "edit_to": {"type": "string", "description": "Scheduled end date (YYYY-MM-DD)."},
                "acceptance_criteria": {"type": "string"},
                "outcome_impact": {"type": "string"},
                "collaborators": {
                    "type": "array",
                    "items": {"type": "integer"},
                    "description": "List of collaborator user ids on the project team.",
                },
            },
            "required": ["headline", "project_id"],
        },
    },
    {
        "name": "update_ticket",
        "description": (
            "Update a task (partial patch with strict field validation). "
            "Pass only the fields that change. Pass editor_id=0 (or assignedTo=0) to unassign."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "ticket_id": {"type": "integer"},
                "project_id": {"type": "integer", "description": "Optional; set only to move the task to another project."},
                "headline": {"type": "string"},
                "description": {"type": "string"},
                "status": {"type": "integer", "description": "Status id from get_status_labels."},
                "priority": {
                    "type": "string",
                    "description": "Priority: '1' (Critical), '2' (High), '3' (Medium), '4' (Low), '5' (Lowest), '' to clear, or label name.",
                },
                "editor_id": {"type": "integer", "description": "Assignee user id (0 to unassign)."},
                "assignedTo": {"type": "integer", "description": "Alias for editor_id (assignee user id; 0 to unassign)."},
                "due_date": {"type": "string", "description": "Due date (YYYY-MM-DD, or '' to clear)."},
                "tags": {"type": "string", "description": "Comma-separated tags."},
                "type": {"type": "string", "description": "Ticket type: task, subtask, story, bug, or milestone."},
                "parent_id": {"type": "integer", "description": "Parent ticket id (0 to detach)."},
                "milestone_id": {"type": "integer", "description": "Milestone ticket id (0 to detach)."},
                "sprint": {"type": "integer", "description": "Sprint id (0 to detach)."},
                "storypoints": {"type": "number", "description": "Effort / story points."},
                "plan_hours": {"type": "number", "description": "Planned hours."},
                "hour_remaining": {"type": "number", "description": "Remaining hours."},
                "edit_from": {"type": "string", "description": "Scheduled start date (YYYY-MM-DD)."},
                "edit_to": {"type": "string", "description": "Scheduled end date (YYYY-MM-DD)."},
                "acceptance_criteria": {"type": "string"},
                "outcome_impact": {"type": "string"},
                "collaborators": {
                    "type": "array",
                    "items": {"type": "integer"},
                    "description": "List of collaborator user ids on the project team.",
                },
            },
            "required": ["ticket_id"],
        },
    },
    {
        "name": "get_status_labels",
        "description": "List task status ids and labels. Optionally pass project_id for project-specific statuses.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "project_id": {"type": "integer"},
            },
        },
    },
    {
        "name": "list_users",
        "description": "List users visible to this API key.",
        "inputSchema": {"type": "object", "properties": {}},
    },
    {
        "name": "get_user",
        "description": "Get one user by id.",
        "inputSchema": {
            "type": "object",
            "properties": {"user_id": {"type": "integer"}},
            "required": ["user_id"],
        },
    },
    {
        "name": "add_comment",
        "description": "Add a comment to a ticket or project. module is 'ticket' or 'project'.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "module": {"type": "string", "description": "Entity module: 'ticket' or 'project'."},
                "module_id": {"type": "integer", "description": "Ticket or project id."},
                "comment": {"type": "string", "description": "Comment text (plain text or HTML)."},
                "parent_id": {"type": "integer", "description": "Optional parent comment id for replies."},
                "status": {"type": "string", "description": "Optional project status update color/label when module='project'."},
            },
            "required": ["module", "module_id", "comment"],
        },
    },
    {
        "name": "get_comments",
        "description": "List comments on a ticket or project.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "module": {"type": "string", "description": "Entity module: 'ticket' or 'project'."},
                "module_id": {"type": "integer", "description": "Ticket or project id."},
            },
            "required": ["module", "module_id"],
        },
    },
    {
        "name": "add_timesheet",
        "description": "Log hours on a task.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "ticket_id": {"type": "integer"},
                "hours": {"type": "number"},
                "date": {"type": "string", "description": "Work date (YYYY-MM-DD)."},
                "kind": {
                    "type": "string",
                    "description": (
                        "Work type (default: GENERAL_BILLABLE). Allowed: "
                        + ", ".join(TIMESHEET_KINDS)
                    ),
                },
                "description": {"type": "string"},
                "user_id": {
                    "type": "integer",
                    "description": "Optional user id (defaults to authenticated user; logging for another user requires manager role).",
                },
            },
            "required": ["ticket_id", "hours", "date"],
        },
    },
    {
        "name": "get_timesheets",
        "description": (
            "List timesheets within a date range (defaults to last 30 days). "
            "Non-managers must pass their own user_id."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "date_from": {"type": "string", "description": "Start date (YYYY-MM-DD; defaults to 30 days ago)."},
                "date_to": {"type": "string", "description": "End date (YYYY-MM-DD; defaults to today)."},
                "project_id": {"type": "integer"},
                "user_id": {"type": "integer"},
                "ticket_id": {"type": "integer"},
                "kind": {"type": "string", "description": "Work type filter, or 'all' (default)."},
            },
        },
    },
    {
        "name": "get_ticket_prs",
        "description": (
            "Get GitHub multi-repo bindings (bound_repos with labels/match_tags), "
            "resolved target_repo/target_branch for this task, suggested_branch, ai_prompt, "
            "linked branches, and Pull Requests for a Leantime task."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "ticket_id": {"type": "integer"},
            },
            "required": ["ticket_id"],
        },
    },
    {
        "name": "list_sprints",
        "description": (
            "List all sprints for a project. Each sprint includes an is_current boolean indicating "
            "whether today falls within its startDate..endDate window."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "project_id": {"type": "integer", "description": "Project id to list sprints for."},
            },
            "required": ["project_id"],
        },
    },
    {
        "name": "create_sprint",
        "description": "Create a new sprint in a project with a name, start_date, and end_date (YYYY-MM-DD).",
        "inputSchema": {
            "type": "object",
            "properties": {
                "project_id": {"type": "integer", "description": "Project id that owns this sprint."},
                "name": {"type": "string", "description": "Sprint name (e.g. 'Sprint 14')."},
                "start_date": {"type": "string", "description": "First day of the sprint (YYYY-MM-DD)."},
                "end_date": {"type": "string", "description": "Last day of the sprint (YYYY-MM-DD)."},
            },
            "required": ["project_id", "name", "start_date", "end_date"],
        },
    },
    {
        "name": "list_project_users",
        "description": (
            "List users who have access to a project (valid ticket assignees). "
            "Set team_only=true to return only directly assigned project team members."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "project_id": {"type": "integer", "description": "Project id."},
                "team_only": {
                    "type": "boolean",
                    "description": "When true, return only directly assigned team members instead of all users with project access.",
                },
            },
            "required": ["project_id"],
        },
    },
    {
        "name": "get_project_progress",
        "description": "Get overall completion percentage and estimated/planned completion dates for a project.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "project_id": {"type": "integer", "description": "Project id."},
            },
            "required": ["project_id"],
        },
    },
    {
        "name": "get_status_summary",
        "description": (
            "Get ticket counts grouped by status and status type (NEW/INPROGRESS/DONE) plus a compact list "
            "of active tickets. Useful for standups and project status reports."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "project_id": {
                    "type": "integer",
                    "description": "Optional project id; omit to summarize across all accessible projects.",
                },
                "status_type": {
                    "type": "string",
                    "description": "Status type for the active ticket list: NEW, INPROGRESS (default), DONE, or NOT_DONE.",
                },
                "modified_after": {
                    "type": "string",
                    "description": "Optional filter for tickets modified on or after this date (YYYY-MM-DD or ISO8601).",
                },
                "include_subtasks": {
                    "type": "boolean",
                    "description": "Include subtasks in counts and active list (default true).",
                },
                "active_limit": {
                    "type": "integer",
                    "description": "Maximum number of active tickets to return (1-500, default 50).",
                },
            },
        },
    },
    {
        "name": "search",
        "description": (
            "Search across accessible Leantime entities by keyword. Omit type for cross-entity quick search "
            "(tickets, projects, wiki, ideas, goals, blueprints, comments, files, users). "
            "Specify type to use pagination or filters (project_id, from_date, to_date, mine)."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "term": {"type": "string", "description": "Search query text."},
                "type": {
                    "type": "string",
                    "description": (
                        "Optional entity type to search: " + ", ".join(SEARCH_TYPES) + ". "
                        "Required when using project_id, from_date, to_date, mine, or offset."
                    ),
                },
                "project_id": {"type": "integer", "description": "Filter by project id (requires type)."},
                "from_date": {"type": "string", "description": "Filter results on/after YYYY-MM-DD (requires type)."},
                "to_date": {"type": "string", "description": "Filter results on/before YYYY-MM-DD (requires type)."},
                "mine": {"type": "boolean", "description": "Limit to items owned by or assigned to the caller (requires type)."},
                "limit": {
                    "type": "integer",
                    "description": "Max results (per type for quick search, default 4; or page size for typed search, default 20; max 50).",
                },
                "offset": {"type": "integer", "description": "Pagination offset (requires type; default 0)."},
            },
            "required": ["term"],
        },
    },
]


_TOOL_ANNOTATIONS = {
    "list_projects": ("List Projects", True, False, True),
    "get_project": ("Get Project", True, False, True),
    "create_project": ("Create Project", False, False, False),
    "list_tickets": ("List Tickets", True, False, True),
    "list_milestones": ("List Milestones", True, False, True),
    "get_milestone": ("Get Milestone", True, False, True),
    "get_milestone_progress": ("Get Milestone Progress", True, False, True),
    "create_milestone": ("Create Milestone", False, False, False),
    "update_milestone": ("Update Milestone", False, False, True),
    "get_ticket": ("Get Ticket", True, False, True),
    "create_ticket": ("Create Ticket", False, False, False),
    "update_ticket": ("Update Ticket", False, False, True),
    "get_status_labels": ("Get Status Labels", True, False, True),
    "list_users": ("List Users", True, False, True),
    "get_user": ("Get User", True, False, True),
    "add_comment": ("Add Comment", False, False, False),
    "get_comments": ("Get Comments", True, False, True),
    "add_timesheet": ("Log Timesheet", False, False, False),
    "get_timesheets": ("Get Timesheets", True, False, True),
    "get_ticket_prs": ("Get Ticket Pull Requests", True, False, True),
    "list_sprints": ("List Sprints", True, False, True),
    "create_sprint": ("Create Sprint", False, False, False),
    "list_project_users": ("List Project Users", True, False, True),
    "get_project_progress": ("Get Project Progress", True, False, True),
    "get_status_summary": ("Get Status Summary", True, False, True),
    "search": ("Search Leantime", True, False, True),
}

for _tool in TOOLS:
    _title, _read_only, _destructive, _idempotent = _TOOL_ANNOTATIONS[_tool["name"]]
    _tool["annotations"] = {
        "title": _title,
        "readOnlyHint": _read_only,
        "destructiveHint": _destructive,
        "idempotentHint": _idempotent,
        "openWorldHint": False,
    }


TOOLS_BY_NAME = {tool["name"]: tool for tool in TOOLS}


class RpcError(Exception):
    def __init__(self, message, code=-32000):
        super().__init__(message)
        self.code = code


def format_http_error(status_code, detail):
    if status_code == 401:
        return (
            "Authentication failed (HTTP 401): your Leantime API key is invalid, revoked, or expired. "
            "Update your personal API key in your Copilot Studio connection settings or ask your Leantime admin for a new key."
        )
    if status_code == 403:
        return (
            "Permission denied (HTTP 403): your Leantime account does not have access to this resource. "
            "Ask your project manager or Leantime admin to grant project access."
        )
    if status_code == 429:
        return "Leantime rate limit exceeded (HTTP 429): too many requests in a short period. Please wait a few seconds and try again."
    return f"Leantime HTTP {status_code}: {detail}"


def api_key_from_headers(headers):
    for header_name in ("Authorization", "X-API-Key"):
        raw = (headers.get(header_name) or "").strip()
        if header_name == "Authorization":
            lowered = raw.lower()
            if lowered == "bearer":
                raw = ""
            elif lowered.startswith("bearer "):
                raw = raw[7:].strip()
        if raw:
            return raw
    raise RpcError(
        "Missing Leantime API key: configure your personal API key in the X-API-Key (or Authorization: Bearer) header in your Copilot Studio connection settings.",
        -32001,
    )


def leantime_call(api_key, method, params):
    body = json.dumps(
        {"jsonrpc": "2.0", "id": 1, "method": method, "params": params or {}}
    ).encode()
    request = urllib.request.Request(
        LEANTIME_URL + "/api/jsonrpc",
        data=body,
        headers={
            "Content-Type": "application/json",
            # Current Leantime accepts Bearer on /api/jsonrpc; keep x-api-key for older builds.
            "Authorization": f"Bearer {api_key}",
            "x-api-key": api_key,
        },
        method="POST",
    )
    try:
        with urllib.request.urlopen(request, timeout=30) as response:
            payload = json.loads(response.read().decode())
    except urllib.error.HTTPError as exc:
        detail = exc.read().decode(errors="replace")[:500]
        raise RpcError(format_http_error(exc.code, detail)) from exc
    except urllib.error.URLError as exc:
        raise RpcError(f"Leantime unreachable: {exc.reason}") from exc
    if "error" in payload:
        err = payload["error"]
        msg = err.get("message", "Leantime error")
        data = err.get("data")
        if data:
            detail = data if isinstance(data, str) else json.dumps(data, ensure_ascii=False, default=str)
            if detail and detail not in msg:
                msg = f"{msg}: {detail}"
        code = err.get("code", -32000)
        if code == -32001 and "permission" not in msg.lower():
            msg = f"Permission denied: {msg}"
        raise RpcError(msg, code)
    return payload.get("result")


def leantime_get_json(api_key, path):
    request = urllib.request.Request(
        LEANTIME_URL + path,
        headers={
            "Accept": "application/json",
            "Authorization": f"Bearer {api_key}",
            "x-api-key": api_key,
        },
        method="GET",
    )
    try:
        with urllib.request.urlopen(request, timeout=30) as response:
            return json.loads(response.read().decode())
    except urllib.error.HTTPError as exc:
        detail = exc.read().decode(errors="replace")[:500]
        raise RpcError(format_http_error(exc.code, detail)) from exc
    except urllib.error.URLError as exc:
        raise RpcError(f"Leantime unreachable: {exc.reason}") from exc


def normalize_priority(raw):
    if isinstance(raw, bool):
        raise RpcError("Invalid priority: expected '1'-'5', '', or label name (critical/high/medium/low/lowest).", -32602)
    if isinstance(raw, int):
        if 0 <= raw <= 5:
            return str(raw)
        raise RpcError(f"Invalid priority {raw!r}: must be between 0 and 5.", -32602)
    if isinstance(raw, str):
        cleaned = raw.strip()
        if cleaned == "":
            return ""
        if cleaned in ("0", "1", "2", "3", "4", "5"):
            return cleaned
        alias = PRIORITY_ALIASES.get(cleaned.lower())
        if alias is not None:
            return alias
        raise RpcError(
            f"Invalid priority {raw!r}: expected '1' (Critical) to '5' (Lowest), '', or label name.",
            -32602,
        )
    raise RpcError(f"Invalid priority {raw!r}: expected string or integer 0-5.", -32602)


def validate_date_input(raw, field_name, allow_empty=False):
    if not isinstance(raw, str):
        raise RpcError(f"Invalid {field_name}: expected YYYY-MM-DD string.", -32602)
    cleaned = raw.strip()
    if cleaned == "":
        if allow_empty:
            return ""
        raise RpcError(f"{field_name} cannot be empty.", -32602)
    if DATE_ONLY_RE.match(cleaned):
        try:
            date.fromisoformat(cleaned)
        except ValueError as exc:
            raise RpcError(f"Invalid {field_name} {raw!r}: {exc}", -32602) from exc
        return cleaned
    try:
        datetime.fromisoformat(cleaned.replace("Z", "+00:00"))
    except ValueError as exc:
        raise RpcError(f"Invalid {field_name} {raw!r}: expected YYYY-MM-DD or ISO8601 datetime.", -32602) from exc
    return cleaned


def normalize_db_datetime(raw, field_name, end_of_day=False):
    cleaned = validate_date_input(raw, field_name, allow_empty=False)
    if DATE_ONLY_RE.match(cleaned):
        suffix = "23:59:59" if end_of_day else "00:00:00"
        return f"{cleaned} {suffix}"
    dt = datetime.fromisoformat(cleaned.replace("Z", "+00:00"))
    return dt.strftime("%Y-%m-%d %H:%M:%S")


def require_int(raw, field_name):
    if isinstance(raw, bool) or not isinstance(raw, int):
        raise RpcError(f"Invalid {field_name}: expected integer.", -32602)
    return raw


def require_positive_int(raw, field_name):
    value = require_int(raw, field_name)
    if value <= 0:
        raise RpcError(f"Invalid {field_name}: expected positive integer.", -32602)
    return value


def require_non_negative_int(raw, field_name):
    value = require_int(raw, field_name)
    if value < 0:
        raise RpcError(f"Invalid {field_name}: expected non-negative integer.", -32602)
    return value


def require_number(raw, field_name):
    if isinstance(raw, bool) or not isinstance(raw, (int, float)):
        raise RpcError(f"Invalid {field_name}: expected number.", -32602)
    return raw


def require_non_empty_str(raw, field_name):
    if not isinstance(raw, str) or not raw.strip():
        raise RpcError(f"{field_name} must be a non-empty string.", -32602)
    return raw.strip()


def require_str(raw, field_name):
    if not isinstance(raw, str):
        raise RpcError(f"Invalid {field_name}: expected string.", -32602)
    return raw


def normalize_ticket_type(raw, allow_multiple=False):
    text = require_non_empty_str(raw, "type")
    parts = [p.strip().lower() for p in text.split(",")] if allow_multiple else [text.lower()]
    if not parts or any(not p for p in parts):
        raise RpcError(
            f"Invalid type {raw!r}: allowed values are {', '.join(TICKET_TYPES)}.",
            -32602,
        )
    invalid = [p for p in parts if p not in TICKET_TYPES]
    if invalid:
        raise RpcError(
            f"Invalid type {raw!r}: allowed values are {', '.join(TICKET_TYPES)}.",
            -32602,
        )
    deduped = list(dict.fromkeys(parts))
    return ",".join(deduped) if allow_multiple else deduped[0]


def normalize_status_filter(raw):
    if isinstance(raw, bool):
        raise RpcError("Invalid status filter: expected status id(s) or 'not_done'/'done'/'all'.", -32602)
    if isinstance(raw, int):
        return str(raw)
    if isinstance(raw, str):
        cleaned = raw.strip()
        if not cleaned:
            raise RpcError("Invalid status filter: cannot be empty.", -32602)
        lowered = cleaned.lower()
        if lowered in STATUS_FILTER_KEYWORDS:
            return lowered
        tokens = [t.strip() for t in cleaned.split(",")]
        if tokens and all(re.fullmatch(r"-?\d+", t) for t in tokens):
            return ",".join(tokens)
    raise RpcError(
        f"Invalid status filter {raw!r}: expected integer status id(s), 'not_done', 'done', or 'all'.",
        -32602,
    )


def normalize_status_type(raw):
    text = require_non_empty_str(raw, "status_type")
    normalized = []
    for item in text.split(","):
        compact = re.sub(r"[\s_-]+", "", item.strip().upper())
        mapped = STATUS_TYPES.get(compact)
        if not mapped:
            raise RpcError(
                f"Invalid status_type {raw!r}: expected comma-separated NEW, INPROGRESS, DONE, NOT_DONE.",
                -32602,
            )
        if mapped not in normalized:
            normalized.append(mapped)
    return ",".join(normalized)


def _comparable_timestamp(cleaned_date, end_of_day=False):
    if DATE_ONLY_RE.match(cleaned_date):
        suffix = "T23:59:59+00:00" if end_of_day else "T00:00:00+00:00"
        return datetime.fromisoformat(cleaned_date + suffix).timestamp()
    dt = datetime.fromisoformat(cleaned_date.replace("Z", "+00:00"))
    if dt.tzinfo is None:
        dt = datetime.fromisoformat(dt.isoformat() + "+00:00")
    return dt.timestamp()


def validate_date_window(edit_from, edit_to):
    if edit_from and edit_to:
        if _comparable_timestamp(edit_from, end_of_day=False) > _comparable_timestamp(edit_to, end_of_day=True):
            raise RpcError("edit_from cannot be after edit_to.", -32602)


def check_leantime_mutation_error(result, entity_label):
    if result is False:
        raise RpcError(f"Leantime failed to save {entity_label}.")
    if isinstance(result, dict):
        status_val = str(result.get("status", "")).lower()
        type_val = str(result.get("type", "")).lower()
        if status_val == "error" or type_val == "error":
            detail = result.get("message") or result.get("msg") or json.dumps(result, ensure_ascii=False)
            raise RpcError(f"Leantime {entity_label} error: {detail}")
    return result


def build_ticket_search_criteria(args, allow_ticket_only_filters=False):
    criteria = {}
    if args.get("project_id") is not None:
        criteria["currentProject"] = require_positive_int(args["project_id"], "project_id")
    if args.get("status") is not None:
        criteria["status"] = normalize_status_filter(args["status"])

    editor_id = resolve_alias(args, "editor_id", "assignedTo")
    if editor_id is not None:
        criteria["users"] = str(require_positive_int(editor_id, "editor_id/assignedTo"))

    if args.get("priority") is not None:
        normalized_priority = normalize_priority(args["priority"])
        if not normalized_priority:
            raise RpcError("Invalid priority filter: expected '1'-'5' or label name.", -32602)
        criteria["priority"] = normalized_priority

    if args.get("term") is not None:
        criteria["term"] = require_non_empty_str(args["term"], "term")

    milestone_key = "milestone_id" if allow_ticket_only_filters else "dependent_milestone_id"
    if args.get(milestone_key) is not None:
        criteria["milestone"] = str(require_non_negative_int(args[milestone_key], milestone_key))

    if allow_ticket_only_filters:
        if args.get("type") is not None:
            criteria["type"] = normalize_ticket_type(args["type"], allow_multiple=True)
        if args.get("exclude_milestones") is not None:
            if not isinstance(args["exclude_milestones"], bool):
                raise RpcError("Invalid exclude_milestones: expected boolean.", -32602)
            if args["exclude_milestones"]:
                requested_types = criteria.get("type", "").split(",") if criteria.get("type") else []
                if "milestone" in requested_types:
                    raise RpcError(
                        "Conflicting filters: exclude_milestones=true cannot be combined with type='milestone'.",
                        -32602,
                    )
                criteria["excludeType"] = "milestone"
        if args.get("status_type") is not None:
            criteria["statusType"] = normalize_status_type(args["status_type"])
        if args.get("sprint") is not None:
            sprint_raw = args["sprint"]
            if isinstance(sprint_raw, str):
                cleaned_sprint = sprint_raw.strip()
                if cleaned_sprint.lower() == "backlog":
                    criteria["sprint"] = "backlog"
                elif cleaned_sprint.isdigit() and int(cleaned_sprint) > 0:
                    criteria["sprint"] = str(int(cleaned_sprint))
                else:
                    raise RpcError(
                        f"Invalid sprint {sprint_raw!r}: expected positive sprint id or 'backlog'.",
                        -32602,
                    )
            else:
                criteria["sprint"] = str(require_positive_int(sprint_raw, "sprint"))

    return criteria


def reject_unknown_args(tool_name, args):
    allowed = set(TOOLS_BY_NAME[tool_name]["inputSchema"].get("properties", {}).keys())
    unknown = sorted(k for k in args.keys() if k not in allowed)
    if unknown:
        raise RpcError(
            f"Unknown argument(s) for {tool_name}: {', '.join(unknown)}. "
            f"Allowed: {', '.join(sorted(allowed))}.",
            -32602,
        )


def resolve_alias(args, primary, legacy):
    has_primary = args.get(primary) is not None
    has_legacy = args.get(legacy) is not None
    if has_primary and has_legacy and args[primary] != args[legacy]:
        raise RpcError(f"Conflicting values for {primary!r} and {legacy!r}.", -32602)
    if has_primary:
        return args[primary]
    if has_legacy:
        return args[legacy]
    return None


def _common_work_item_values(args):
    values = {}
    if args.get("headline") is not None:
        values["headline"] = require_non_empty_str(args["headline"], "headline")
    if args.get("project_id") is not None:
        values["projectId"] = require_positive_int(args["project_id"], "project_id")
    if args.get("status") is not None:
        values["status"] = require_int(args["status"], "status")

    for src, dest in (
        ("description", "description"),
        ("outcome_impact", "outcomeImpact"),
    ):
        if args.get(src) is not None:
            values[dest] = require_str(args[src], src)

    if args.get("priority") is not None:
        values["priority"] = normalize_priority(args["priority"])

    editor_id = resolve_alias(args, "editor_id", "assignedTo")
    if editor_id is not None:
        values["editorId"] = require_non_negative_int(editor_id, "editor_id/assignedTo")

    for src, dest in (("edit_from", "editFrom"), ("edit_to", "editTo")):
        if args.get(src) is not None:
            values[dest] = validate_date_input(args[src], src, allow_empty=True)

    validate_date_window(values.get("editFrom"), values.get("editTo"))
    return values


def ticket_values(args, allow_legacy_date=True):
    values = _common_work_item_values(args)
    if args.get("type") is not None:
        values["type"] = normalize_ticket_type(args["type"], allow_multiple=False)

    for src, dest in (
        ("tags", "tags"),
        ("acceptance_criteria", "acceptanceCriteria"),
    ):
        if args.get(src) is not None:
            values[dest] = require_str(args[src], src)

    for src, dest in (
        ("parent_id", "dependingTicketId"),
        ("milestone_id", "milestoneid"),
        ("sprint", "sprint"),
    ):
        if args.get(src) is not None:
            values[dest] = require_non_negative_int(args[src], src)

    for src, dest in (
        ("storypoints", "storypoints"),
        ("plan_hours", "planHours"),
        ("hour_remaining", "hourRemaining"),
    ):
        if args.get(src) is not None:
            values[dest] = require_number(args[src], src)

    if args.get("collaborators") is not None:
        collabs = args["collaborators"]
        if not isinstance(collabs, list) or any(isinstance(u, bool) or not isinstance(u, int) for u in collabs):
            raise RpcError("Invalid collaborators: expected list of integer user ids.", -32602)
        values["collaborators"] = collabs

    due_date = resolve_alias(args, "due_date", "date") if allow_legacy_date else args.get("due_date")
    if due_date is not None:
        values["dateToFinish"] = validate_date_input(due_date, "due_date", allow_empty=True)

    return values


def milestone_create_payload(args):
    """Build (quickAddMilestone_params, extra_patch_values) with full upfront validation."""
    if args.get("project_id") is None:
        raise RpcError("missing argument 'project_id'", -32602)
    common = _common_work_item_values(args)
    if "headline" not in common:
        raise RpcError("headline must be a non-empty string.", -32602)

    params = {
        "headline": common["headline"],
        "projectId": common["projectId"],
        "origin": "mcp",
    }
    for key in ("editorId", "outcomeImpact", "editFrom", "editTo"):
        if key in common:
            params[key] = common[key]

    color = resolve_alias(args, "color", "tags")
    if color is not None:
        params["tags"] = require_str(color, "color/tags")

    if args.get("dependent_milestone_id") is not None:
        dep_id = require_non_negative_int(args["dependent_milestone_id"], "dependent_milestone_id")
        if dep_id > 0:
            params["dependentMilestone"] = dep_id

    # quickAddMilestone hardcodes description='', status=3, priority=3; apply overrides via strict patchTicket.
    extra_patch = {}
    if "description" in common and common["description"] != "":
        extra_patch["description"] = common["description"]
    if "status" in common:
        extra_patch["status"] = common["status"]
    if "priority" in common:
        extra_patch["priority"] = common["priority"]

    return params, extra_patch


def milestone_patch_values(args, milestone_id):
    values = _common_work_item_values(args)

    color = resolve_alias(args, "color", "tags")
    if color is not None:
        values["tags"] = require_str(color, "color/tags")

    if args.get("dependent_milestone_id") is not None:
        dep_id = require_non_negative_int(args["dependent_milestone_id"], "dependent_milestone_id")
        if dep_id == milestone_id:
            raise RpcError("A milestone cannot depend on itself.", -32602)
        values["milestoneid"] = dep_id

    return values


def project_values(args):
    name = args.get("name")
    if not isinstance(name, str) or not name.strip():
        raise RpcError("Project name must be a non-empty string.", -32602)
    client_id = args.get("client_id")
    values = {
        "name": name.strip(),
        "details": args.get("details") or "",
        "clientId": require_int(client_id, "client_id") if client_id is not None else 0,
    }
    if args.get("psettings") is not None:
        psettings = str(args["psettings"]).strip()
        if psettings not in ("restricted", "clients", "all"):
            raise RpcError("Invalid psettings: expected 'restricted', 'clients', or 'all'.", -32602)
        values["psettings"] = psettings
    if args.get("hour_budget") is not None:
        values["hourBudget"] = args["hour_budget"]
    if args.get("dollar_budget") is not None:
        values["dollarBudget"] = args["dollar_budget"]
    if args.get("start") is not None:
        values["start"] = validate_date_input(args["start"], "start", allow_empty=False)
    if args.get("end") is not None:
        values["end"] = validate_date_input(args["end"], "end", allow_empty=False)
    return values


def require_bool(raw, field_name):
    if not isinstance(raw, bool):
        raise RpcError(f"Invalid {field_name}: expected boolean.", -32602)
    return raw


def require_date_only(raw, field_name):
    cleaned = validate_date_input(raw, field_name, allow_empty=False)
    if not DATE_ONLY_RE.match(cleaned):
        raise RpcError(f"Invalid {field_name} {raw!r}: expected YYYY-MM-DD.", -32602)
    return cleaned


def require_bounded_int(raw, field_name, min_val, max_val):
    value = require_int(raw, field_name)
    if value < min_val or value > max_val:
        raise RpcError(
            f"Invalid {field_name}: expected integer between {min_val} and {max_val}.",
            -32602,
        )
    return value


def _extract_iso_date(raw):
    if not isinstance(raw, str):
        return None
    head = raw.strip()[:10]
    if not DATE_ONLY_RE.match(head):
        return None
    try:
        return date.fromisoformat(head)
    except ValueError:
        return None


def annotate_sprints(sprints, today=None):
    if not isinstance(sprints, list):
        return sprints
    ref_day = today or date.today()
    annotated = []
    for item in sprints:
        if not isinstance(item, dict):
            annotated.append(item)
            continue
        start_d = _extract_iso_date(item.get("startDate"))
        end_d = _extract_iso_date(item.get("endDate"))
        entry = dict(item)
        entry["is_current"] = bool(start_d and end_d and start_d <= ref_day <= end_d)
        annotated.append(entry)
    return annotated


def slim_ticket_list(result):
    if not isinstance(result, list):
        return result
    slimmed = []
    for item in result:
        if isinstance(item, dict):
            slimmed.append({k: v for k, v in item.items() if k not in VERBOSE_TICKET_FIELDS})
        else:
            slimmed.append(item)
    return slimmed


def log_tool_call(tool_name, rpc_id, ok, duration_ms, error_code=None):
    entry = {
        "event": "mcp_tool_call",
        "tool": tool_name,
        "rpc_id": rpc_id,
        "ok": ok,
        "duration_ms": round(duration_ms, 2),
    }
    if error_code is not None:
        entry["error_code"] = error_code
    print(json.dumps(entry, ensure_ascii=False), flush=True)


def run_tool(name, args, api_key):
    if name not in TOOLS_BY_NAME:
        raise RpcError(f"unknown tool {name}", -32601)
    args = args or {}
    if not isinstance(args, dict):
        raise RpcError("Tool arguments must be a JSON object.", -32602)
    reject_unknown_args(name, args)

    if name == "list_projects":
        return leantime_call(api_key, "leantime.rpc.Projects.getAll", {})
    if name == "get_project":
        return leantime_call(api_key, "leantime.rpc.Projects.getProject", {"id": require_int(args["project_id"], "project_id")})
    if name == "create_project":
        return leantime_call(
            api_key,
            "leantime.rpc.Projects.addProject",
            {"values": project_values(args)},
        )
    if name == "list_tickets":
        criteria = build_ticket_search_criteria(args, allow_ticket_only_filters=True)
        include_description = False
        if args.get("include_description") is not None:
            include_description = require_bool(args["include_description"], "include_description")
        limit = DEFAULT_TICKET_LIMIT
        if args.get("limit") is not None:
            limit = require_bounded_int(args["limit"], "limit", 1, MAX_TICKET_LIMIT)
        rpc_params = {"searchCriteria": criteria, "limit": limit}
        result = leantime_call(api_key, "leantime.rpc.Tickets.Tickets.getAll", rpc_params)
        return result if include_description else slim_ticket_list(result)
    if name == "list_milestones":
        criteria = build_ticket_search_criteria(args, allow_ticket_only_filters=False)
        return leantime_call(
            api_key,
            "leantime.rpc.Tickets.Tickets.getAllMilestonesOverview",
            {"searchCriteria": criteria},
        )
    if name == "get_milestone":
        milestone_id = require_positive_int(args["milestone_id"], "milestone_id")
        result = leantime_call(api_key, "leantime.rpc.Tickets.Tickets.getTicket", {"id": milestone_id})
        if isinstance(result, dict):
            ticket_type = result.get("type")
            if ticket_type and str(ticket_type).lower() != "milestone":
                raise RpcError(f"Ticket {milestone_id} has type {ticket_type!r}, not 'milestone'.", -32602)
        return result
    if name == "get_milestone_progress":
        milestone_id = require_positive_int(args["milestone_id"], "milestone_id")
        return leantime_call(
            api_key,
            "leantime.rpc.Tickets.Tickets.getMilestoneProgress",
            {"milestoneId": milestone_id},
        )
    if name == "create_milestone":
        params, extra_patch = milestone_create_payload(args)
        result = leantime_call(
            api_key,
            "leantime.rpc.Tickets.Tickets.quickAddMilestone",
            {"params": params},
        )
        result = check_leantime_mutation_error(result, "milestone")
        if isinstance(result, str) and result.isdigit():
            result = int(result)
        if extra_patch:
            if isinstance(result, bool) or not isinstance(result, int) or result <= 0:
                raise RpcError(f"Unexpected milestone id returned by Leantime: {result!r}")
            try:
                leantime_call(
                    api_key,
                    "leantime.rpc.Tickets.Tickets.patchTicket",
                    {"id": result, "values": extra_patch, "strict": True},
                )
            except RpcError as exc:
                raise RpcError(
                    f"Milestone {result} was created, but applying extra fields failed: {exc}",
                    exc.code,
                ) from exc
        return result
    if name == "update_milestone":
        milestone_id = require_positive_int(args["milestone_id"], "milestone_id")
        values = milestone_patch_values(args, milestone_id)
        if not values:
            raise RpcError("No fields to update were provided.", -32602)
        return leantime_call(
            api_key,
            "leantime.rpc.Tickets.Tickets.patchTicket",
            {"id": milestone_id, "values": values, "strict": True},
        )
    if name == "get_ticket":
        return leantime_call(
            api_key, "leantime.rpc.Tickets.Tickets.getTicket", {"id": require_positive_int(args["ticket_id"], "ticket_id")}
        )
    if name == "create_ticket":
        if not args.get("headline") or not isinstance(args.get("headline"), str) or not args["headline"].strip():
            raise RpcError("headline must be a non-empty string.", -32602)
        if args.get("project_id") is None:
            raise RpcError("missing argument 'project_id'", -32602)
        result = leantime_call(
            api_key,
            "leantime.rpc.Tickets.Tickets.addTicket",
            {"values": ticket_values(args, allow_legacy_date=True)},
        )
        return check_leantime_mutation_error(result, "ticket")
    if name == "update_ticket":
        ticket_id = require_positive_int(args["ticket_id"], "ticket_id")
        values = ticket_values(args, allow_legacy_date=False)
        if values.get("dependingTicketId") == ticket_id:
            raise RpcError("A ticket cannot be its own parent.", -32602)
        if values.get("milestoneid") == ticket_id:
            raise RpcError("A ticket cannot reference itself as its milestone.", -32602)
        if not values:
            raise RpcError("No fields to update were provided.", -32602)
        return leantime_call(
            api_key,
            "leantime.rpc.Tickets.Tickets.patchTicket",
            {"id": ticket_id, "values": values, "strict": True},
        )
    if name == "get_status_labels":
        params = {}
        if args.get("project_id") is not None:
            params["projectId"] = require_int(args["project_id"], "project_id")
        return leantime_call(api_key, "leantime.rpc.Tickets.Tickets.getStatusLabels", params)
    if name == "list_users":
        return leantime_call(api_key, "leantime.rpc.Users.getAll", {})
    if name == "get_user":
        return leantime_call(api_key, "leantime.rpc.Users.getUser", {"id": require_int(args["user_id"], "user_id")})
    if name == "add_comment":
        text = args["comment"]
        if not isinstance(text, str) or not text.strip():
            raise RpcError("comment must be a non-empty string.", -32602)
        module = args["module"]
        if not isinstance(module, str) or not module.strip():
            raise RpcError("module must be a non-empty string.", -32602)
        values = {"text": text}
        if args.get("parent_id") is not None:
            values["father"] = require_int(args["parent_id"], "parent_id")
        if args.get("status"):
            values["status"] = args["status"]
        return leantime_call(
            api_key,
            "leantime.rpc.Comments.addComment",
            {"values": values, "module": module.strip(), "entityId": require_int(args["module_id"], "module_id")},
        )
    if name == "get_comments":
        module = args["module"]
        if not isinstance(module, str) or not module.strip():
            raise RpcError("module must be a non-empty string.", -32602)
        return leantime_call(
            api_key,
            "leantime.rpc.Comments.getComments",
            {"module": module.strip(), "entityId": require_int(args["module_id"], "module_id"), "strict": True},
        )
    if name == "add_timesheet":
        hours = args["hours"]
        if isinstance(hours, bool) or not isinstance(hours, (int, float)) or hours <= 0:
            raise RpcError("hours must be a positive number.", -32602)
        work_date = validate_date_input(args["date"], "date", allow_empty=False)
        kind = (args.get("kind") or "GENERAL_BILLABLE").strip().upper()
        if kind not in TIMESHEET_KINDS:
            raise RpcError(
                f"Invalid timesheet kind {kind!r}. Allowed: {', '.join(TIMESHEET_KINDS)}.",
                -32602,
            )
        params = {
            "date": work_date,
            "hours": hours,
            "kind": kind,
            "description": args.get("description") or "",
        }
        if args.get("user_id") is not None:
            params["userId"] = require_int(args["user_id"], "user_id")
        return leantime_call(
            api_key,
            "leantime.rpc.Timesheets.logTime",
            {"ticketId": require_int(args["ticket_id"], "ticket_id"), "params": params},
        )
    if name == "get_timesheets":
        today = date.today()
        date_from_raw = args.get("date_from") or (today - timedelta(days=30)).isoformat()
        date_to_raw = args.get("date_to") or today.isoformat()
        date_from = normalize_db_datetime(date_from_raw, "date_from", end_of_day=False)
        date_to = normalize_db_datetime(date_to_raw, "date_to", end_of_day=True)
        if date_from > date_to:
            raise RpcError("date_from cannot be after date_to.", -32602)
        kind_raw = (args.get("kind") or "all").strip()
        if kind_raw.lower() == "all":
            kind = "all"
        elif kind_raw.upper() in TIMESHEET_KINDS:
            kind = kind_raw.upper()
        else:
            raise RpcError(
                f"Invalid timesheet kind {kind_raw!r}. Allowed: 'all' or {', '.join(TIMESHEET_KINDS)}.",
                -32602,
            )
        params = {
            "dateFrom": date_from,
            "dateTo": date_to,
            "projectId": require_int(args["project_id"], "project_id") if args.get("project_id") is not None else -1,
            "kind": kind,
        }
        if args.get("user_id") is not None:
            params["userId"] = require_int(args["user_id"], "user_id")
        if args.get("ticket_id") is not None:
            params["ticketFilter"] = str(require_int(args["ticket_id"], "ticket_id"))
        return leantime_call(api_key, "leantime.rpc.Timesheets.getAll", params)
    if name == "get_ticket_prs":
        ticket_id = require_int(args["ticket_id"], "ticket_id")
        return leantime_get_json(api_key, f"/api/githubpr/tickets/{ticket_id}/prs")
    if name == "list_sprints":
        project_id = require_positive_int(args["project_id"], "project_id")
        result = leantime_call(api_key, "leantime.rpc.Sprints.getAllSprints", {"projectId": project_id})
        return annotate_sprints(result)
    if name == "create_sprint":
        project_id = require_positive_int(args["project_id"], "project_id")
        sprint_name = require_non_empty_str(args["name"], "name")
        start_date = require_date_only(args["start_date"], "start_date")
        end_date = require_date_only(args["end_date"], "end_date")
        validate_date_window(start_date, end_date)
        result = leantime_call(
            api_key,
            "leantime.rpc.Sprints.addSprint",
            {
                "params": {
                    "projectId": project_id,
                    "name": sprint_name,
                    "startDate": start_date,
                    "endDate": end_date,
                }
            },
        )
        return check_leantime_mutation_error(result, "sprint")
    if name == "list_project_users":
        project_id = require_positive_int(args["project_id"], "project_id")
        team_only = False
        if args.get("team_only") is not None:
            team_only = require_bool(args["team_only"], "team_only")
        if team_only:
            return leantime_call(
                api_key,
                "leantime.rpc.Projects.getUsersAssignedToProject",
                {"projectId": project_id, "teamOnly": True},
            )
        return leantime_call(
            api_key,
            "leantime.rpc.Projects.getUsersWithAccessToProject",
            {"projectId": project_id},
        )
    if name == "get_project_progress":
        project_id = require_positive_int(args["project_id"], "project_id")
        return leantime_call(api_key, "leantime.rpc.Projects.getProjectProgress", {"projectId": project_id})
    if name == "get_status_summary":
        params = {}
        if args.get("project_id") is not None:
            params["projectId"] = require_positive_int(args["project_id"], "project_id")
        if args.get("status_type") is not None:
            params["statusType"] = normalize_status_type(args["status_type"])
        if args.get("modified_after") is not None:
            params["modifiedAfter"] = validate_date_input(args["modified_after"], "modified_after", allow_empty=False)
        if args.get("include_subtasks") is not None:
            params["includeSubtasks"] = require_bool(args["include_subtasks"], "include_subtasks")
        if args.get("active_limit") is not None:
            params["activeLimit"] = require_bounded_int(args["active_limit"], "active_limit", 1, MAX_STATUS_SUMMARY_LIMIT)
        return leantime_call(api_key, "leantime.rpc.Tickets.Tickets.getStatusSummary", params)
    if name == "search":
        term = require_non_empty_str(args["term"], "term")
        raw_type = args.get("type")
        typed_only_keys = [k for k in ("project_id", "from_date", "to_date", "mine", "offset") if args.get(k) is not None]
        if raw_type is None:
            if typed_only_keys:
                raise RpcError(
                    f"Argument(s) {', '.join(typed_only_keys)} require specifying 'type' "
                    f"(allowed: {', '.join(SEARCH_TYPES)}).",
                    -32602,
                )
            per_type = DEFAULT_QUICK_SEARCH_LIMIT
            if args.get("limit") is not None:
                per_type = require_bounded_int(args["limit"], "limit", 1, MAX_SEARCH_LIMIT)
            return leantime_call(api_key, "leantime.rpc.Search.quickSearch", {"term": term, "perType": per_type})

        search_type = require_non_empty_str(raw_type, "type").lower()
        if search_type not in SEARCH_TYPES:
            raise RpcError(
                f"Invalid type {raw_type!r}: allowed values are {', '.join(SEARCH_TYPES)}.",
                -32602,
            )
        limit = DEFAULT_SEARCH_LIMIT
        if args.get("limit") is not None:
            limit = require_bounded_int(args["limit"], "limit", 1, MAX_SEARCH_LIMIT)
        offset = 0
        if args.get("offset") is not None:
            offset = require_non_negative_int(args["offset"], "offset")
        filters = {}
        if args.get("project_id") is not None:
            filters["projectId"] = require_positive_int(args["project_id"], "project_id")
        if args.get("from_date") is not None:
            filters["from"] = require_date_only(args["from_date"], "from_date")
        if args.get("to_date") is not None:
            filters["to"] = require_date_only(args["to_date"], "to_date")
        validate_date_window(filters.get("from"), filters.get("to"))
        if args.get("mine") is not None:
            filters["mine"] = require_bool(args["mine"], "mine")
        return leantime_call(
            api_key,
            "leantime.rpc.Search.search",
            {"term": term, "type": search_type, "limit": limit, "offset": offset, "filters": filters},
        )
    raise RpcError(f"unknown tool {name}", -32601)


def tool_result(value, is_error=False):
    text = value if isinstance(value, str) else json.dumps(value, ensure_ascii=False, default=str)
    if len(text) > MAX_TEXT:
        text = text[:MAX_TEXT] + "\n…truncated"
    return {"content": [{"type": "text", "text": text}], "isError": is_error}


def handle_rpc(message, headers):
    method = message.get("method")
    if not isinstance(method, str) or not method:
        raise RpcError("invalid request: missing method", -32600)
    params = message.get("params")
    if params is None:
        params = {}
    elif not isinstance(params, dict):
        raise RpcError("invalid params: expected JSON object", -32602)
    if method == "initialize":
        raw_version = params.get("protocolVersion")
        version = raw_version.strip() if isinstance(raw_version, str) and raw_version.strip() else PROTOCOL
        return {
            "protocolVersion": version,
            "capabilities": {"tools": {"listChanged": False}},
            "serverInfo": {"name": "leantime-mcp", "version": SERVER_VERSION},
        }
    if method == "ping":
        return {}
    if method == "tools/list":
        return {"tools": TOOLS}
    if method == "resources/list":
        return {"resources": []}
    if method == "resources/templates/list":
        return {"resourceTemplates": []}
    if method == "prompts/list":
        return {"prompts": []}
    if method == "tools/call":
        tool_name = params.get("name")
        rpc_id = message.get("id")
        started = time.monotonic()
        try:
            api_key = api_key_from_headers(headers)
        except RpcError as exc:
            log_tool_call(tool_name, rpc_id, False, (time.monotonic() - started) * 1000, error_code=exc.code)
            raise
        try:
            result = run_tool(tool_name, params.get("arguments") or {}, api_key)
            log_tool_call(tool_name, rpc_id, True, (time.monotonic() - started) * 1000)
            return tool_result(result)
        except RpcError as exc:
            log_tool_call(tool_name, rpc_id, False, (time.monotonic() - started) * 1000, error_code=exc.code)
            return tool_result(str(exc), is_error=True)
        except KeyError as exc:
            log_tool_call(tool_name, rpc_id, False, (time.monotonic() - started) * 1000, error_code=-32602)
            return tool_result(f"missing argument {exc}", is_error=True)
    raise RpcError(f"method not found: {method}", -32601)


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, fmt, *args):
        print(f"{self.address_string()} {fmt % args}", flush=True)

    def _clean_path(self):
        return self.path.split("?", 1)[0]

    def do_GET(self):
        path = self._clean_path()
        if path == "/health":
            self._send(200, {"ok": True, "service": "leantime-mcp", "version": SERVER_VERSION})
            return
        if path in ("/mcp", "/mcp/"):
            self._send(405, {"error": "use POST /mcp"}, extra_headers={"Allow": "POST, OPTIONS"})
            return
        self._send(404, {"error": "not found"})

    def do_DELETE(self):
        path = self._clean_path()
        if path in ("/mcp", "/mcp/"):
            self._send(
                405,
                {"error": "stateless server does not maintain sessions"},
                extra_headers={"Allow": "POST, OPTIONS"},
            )
            return
        self._send(404, {"error": "not found"})

    def do_OPTIONS(self):
        path = self._clean_path()
        if path in ("/mcp", "/mcp/"):
            self._send(204, None, extra_headers={"Allow": "POST, OPTIONS"})
            return
        if path == "/health":
            self._send(204, None, extra_headers={"Allow": "GET, OPTIONS"})
            return
        self._send(404, {"error": "not found"})

    def do_POST(self):
        path = self._clean_path()
        if path not in ("/mcp", "/mcp/"):
            self._send(404, {"error": "not found"})
            return
        raw_length = self.headers.get("Content-Length")
        try:
            length = int(raw_length) if raw_length is not None else 0
        except ValueError:
            self._send(400, {"error": "invalid Content-Length"})
            return
        if length < 0:
            self._send(400, {"error": "invalid Content-Length"})
            return
        if length > MAX_BODY:
            self._send(413, {"error": "body too large"})
            return
        raw = self.rfile.read(length)
        try:
            message = json.loads(raw.decode("utf-8") or "{}")
        except (UnicodeDecodeError, json.JSONDecodeError):
            self._send(200, {"jsonrpc": "2.0", "id": None, "error": {"code": -32700, "message": "parse error"}})
            return
        if not isinstance(message, dict):
            self._send(200, {"jsonrpc": "2.0", "id": None, "error": {"code": -32600, "message": "invalid request"}})
            return
        if "id" not in message:
            self._send(202, None)
            return
        try:
            result = handle_rpc(message, self.headers)
            self._send(200, {"jsonrpc": "2.0", "id": message["id"], "result": result})
        except RpcError as exc:
            self._send(
                200,
                {
                    "jsonrpc": "2.0",
                    "id": message.get("id"),
                    "error": {"code": exc.code, "message": str(exc)},
                },
            )

    def _send(self, status, payload, extra_headers=None):
        if payload is None:
            body = b""
        else:
            body = json.dumps(payload).encode("utf-8")
        self.send_response(status)
        if payload is not None:
            self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        for header_name, header_value in (extra_headers or {}).items():
            self.send_header(header_name, header_value)
        self.end_headers()
        if body:
            self.wfile.write(body)


if __name__ == "__main__":
    print(f"leantime mcp listening on {PORT}, upstream {LEANTIME_URL}", flush=True)
    ThreadingHTTPServer((HOST, PORT), Handler).serve_forever()
