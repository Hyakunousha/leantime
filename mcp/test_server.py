#!/usr/bin/env python3
"""Unit and contract tests for Leantime Lightsail MCP server."""

import contextlib
import http.client
import io
import json
import pathlib
import re
import unittest
from datetime import date
from unittest.mock import patch

import server


def _find_leantime_domain_dir():
    parents = pathlib.Path(__file__).resolve().parents
    candidates = []
    if len(parents) > 1:
        candidates.append(parents[1] / "app" / "Domain")
    if len(parents) > 5:
        candidates.append(parents[5] / "leantime" / "app" / "Domain")
    for candidate in candidates:
        if candidate.is_dir():
            return candidate
    return pathlib.Path("__missing__")


LEANTIME_DOMAIN_DIR = _find_leantime_domain_dir()


class FakeLeantimeCall:
    def __init__(self, return_value=True, side_effects=None):
        self.calls = []
        self.return_value = return_value
        self.side_effects = list(side_effects) if side_effects is not None else None

    def __call__(self, api_key, method, params):
        self.calls.append((api_key, method, params))
        if self.side_effects is not None:
            effect = self.side_effects.pop(0)
            if isinstance(effect, Exception):
                raise effect
            return effect
        return self.return_value


class TestServerMappings(unittest.TestCase):
    def run_with_spy(self, tool_name, args, return_value=True):
        spy = FakeLeantimeCall(return_value=return_value)
        with patch.object(server, "leantime_call", spy):
            result = server.run_tool(tool_name, args, "test-key")
        self.assertEqual(len(spy.calls), 1)
        return result, spy.calls[0]

    def test_create_ticket_maps_assignedTo_and_editor_id_to_editorId(self):
        _, (_, method, params) = self.run_with_spy(
            "create_ticket",
            {"headline": "Task A", "project_id": 3, "assignedTo": 2},
            return_value=98,
        )
        self.assertEqual(method, "leantime.rpc.Tickets.Tickets.addTicket")
        self.assertEqual(params, {"values": {"headline": "Task A", "projectId": 3, "editorId": 2}})
        self.assertNotIn("assignedTo", params["values"])
        self.assertNotIn("date", params["values"])
        self.assertNotIn("dateToFinish", params["values"])

        _, (_, _, params2) = self.run_with_spy(
            "create_ticket",
            {"headline": "Task B", "project_id": 3, "editor_id": 2, "user_id": 1},
            return_value=99,
        )
        self.assertEqual(params2, {"values": {"headline": "Task B", "projectId": 3, "editorId": 2}})
        self.assertNotIn("userId", params2["values"])

    def test_create_ticket_maps_due_date_and_legacy_date_to_dateToFinish(self):
        _, (_, _, params) = self.run_with_spy(
            "create_ticket",
            {"headline": "Due", "project_id": 3, "date": "2026-12-31"},
        )
        self.assertEqual(params["values"]["dateToFinish"], "2026-12-31")
        self.assertNotIn("date", params["values"])

        _, (_, _, params2) = self.run_with_spy(
            "create_ticket",
            {"headline": "Due2", "project_id": 3, "due_date": "2026-12-31", "date": "2026-12-31"},
        )
        self.assertEqual(params2["values"]["dateToFinish"], "2026-12-31")

    def test_update_ticket_uses_strict_patchTicket_without_requiring_project_id(self):
        _, (_, method, params) = self.run_with_spy(
            "update_ticket",
            {
                "ticket_id": 98,
                "assignedTo": 2,
                "tags": "us,inventory",
                "due_date": "2026-12-20",
                "priority": "High",
                "parent_id": 10,
                "milestone_id": 5,
                "collaborators": [1, 2],
            },
        )
        self.assertEqual(method, "leantime.rpc.Tickets.Tickets.patchTicket")
        self.assertEqual(
            params,
            {
                "id": 98,
                "strict": True,
                "values": {
                    "editorId": 2,
                    "tags": "us,inventory",
                    "dateToFinish": "2026-12-20",
                    "priority": "2",
                    "dependingTicketId": 10,
                    "milestoneid": 5,
                    "collaborators": [1, 2],
                },
            },
        )

    def test_update_ticket_unassign_and_clear_due_date(self):
        _, (_, _, params) = self.run_with_spy(
            "update_ticket",
            {"ticket_id": 98, "editor_id": 0, "due_date": "", "priority": ""},
        )
        self.assertEqual(
            params["values"],
            {"editorId": 0, "dateToFinish": "", "priority": ""},
        )

    def test_create_project_wraps_values_and_defaults_clientId(self):
        _, (_, method, params) = self.run_with_spy(
            "create_project",
            {"name": " US Ops ", "details": "Ops project"},
            return_value=12,
        )
        self.assertEqual(method, "leantime.rpc.Projects.addProject")
        self.assertEqual(
            params,
            {"values": {"name": "US Ops", "details": "Ops project", "clientId": 0}},
        )

        _, (_, _, params2) = self.run_with_spy(
            "create_project",
            {
                "name": "Client Proj",
                "client_id": 1,
                "psettings": "all",
                "hour_budget": 40,
                "dollar_budget": 1000,
                "start": "2026-12-01",
                "end": "2026-12-31",
            },
        )
        self.assertEqual(
            params2["values"],
            {
                "name": "Client Proj",
                "details": "",
                "clientId": 1,
                "psettings": "all",
                "hourBudget": 40,
                "dollarBudget": 1000,
                "start": "2026-12-01",
                "end": "2026-12-31",
            },
        )

    def test_add_comment_and_get_comments_use_entityId_and_values_text(self):
        _, (_, method, params) = self.run_with_spy(
            "add_comment",
            {"module": "ticket", "module_id": 98, "comment": "Looks good", "parent_id": 5},
        )
        self.assertEqual(method, "leantime.rpc.Comments.addComment")
        self.assertEqual(
            params,
            {
                "values": {"text": "Looks good", "father": 5},
                "module": "ticket",
                "entityId": 98,
            },
        )

        _, (_, method2, params2) = self.run_with_spy(
            "get_comments",
            {"module": "ticket", "module_id": 98},
            return_value=[],
        )
        self.assertEqual(method2, "leantime.rpc.Comments.getComments")
        self.assertEqual(params2, {"module": "ticket", "entityId": 98, "strict": True})

    def test_add_timesheet_uses_logTime_with_default_kind(self):
        _, (_, method, params) = self.run_with_spy(
            "add_timesheet",
            {"ticket_id": 98, "hours": 1.5, "date": "2026-12-10", "description": "Fixing MCP"},
        )
        self.assertEqual(method, "leantime.rpc.Timesheets.logTime")
        self.assertEqual(
            params,
            {
                "ticketId": 98,
                "params": {
                    "date": "2026-12-10",
                    "hours": 1.5,
                    "kind": "GENERAL_BILLABLE",
                    "description": "Fixing MCP",
                },
            },
        )

        _, (_, _, params2) = self.run_with_spy(
            "add_timesheet",
            {"ticket_id": 98, "hours": 2, "date": "2026-12-10", "kind": "development", "user_id": 2},
        )
        self.assertEqual(params2["params"]["kind"], "DEVELOPMENT")
        self.assertEqual(params2["params"]["userId"], 2)

    def test_get_timesheets_uses_getAll_with_db_datetime_range(self):
        _, (_, method, params) = self.run_with_spy(
            "get_timesheets",
            {
                "date_from": "2026-12-01",
                "date_to": "2026-12-10",
                "project_id": 3,
                "user_id": 1,
                "ticket_id": 98,
                "kind": "development",
            },
            return_value=[],
        )
        self.assertEqual(method, "leantime.rpc.Timesheets.getAll")
        self.assertEqual(
            params,
            {
                "dateFrom": "2026-12-01 00:00:00",
                "dateTo": "2026-12-10 23:59:59",
                "projectId": 3,
                "kind": "DEVELOPMENT",
                "userId": 1,
                "ticketFilter": "98",
            },
        )

    def test_get_status_labels_optional_project_id(self):
        _, (_, method, params) = self.run_with_spy("get_status_labels", {}, return_value={})
        self.assertEqual(method, "leantime.rpc.Tickets.Tickets.getStatusLabels")
        self.assertEqual(params, {})

        _, (_, _, params2) = self.run_with_spy("get_status_labels", {"project_id": 3}, return_value={})
        self.assertEqual(params2, {"projectId": 3})

    def test_list_milestones_project_scoped_and_cross_project(self):
        _, (_, method, params) = self.run_with_spy("list_milestones", {}, return_value=[])
        self.assertEqual(method, "leantime.rpc.Tickets.Tickets.getAllMilestonesOverview")
        self.assertEqual(params, {"searchCriteria": {}})

        _, (_, method2, params2) = self.run_with_spy(
            "list_milestones",
            {
                "project_id": 4,
                "status": 0,
                "assignedTo": 1,
                "dependent_milestone_id": 0,
                "priority": "High",
                "term": "Survey",
            },
            return_value=[],
        )
        self.assertEqual(method2, "leantime.rpc.Tickets.Tickets.getAllMilestonesOverview")
        self.assertEqual(
            params2,
            {
                "searchCriteria": {
                    "currentProject": 4,
                    "status": "0",
                    "users": "1",
                    "milestone": "0",
                    "priority": "2",
                    "term": "Survey",
                }
            },
        )

    def test_get_milestone_and_progress(self):
        result, (_, method, params) = self.run_with_spy(
            "get_milestone",
            {"milestone_id": 102},
            return_value={"id": 102, "type": "milestone", "headline": "M1"},
        )
        self.assertEqual(method, "leantime.rpc.Tickets.Tickets.getTicket")
        self.assertEqual(params, {"id": 102})
        self.assertEqual(result["id"], 102)

        progress, (_, method2, params2) = self.run_with_spy(
            "get_milestone_progress",
            {"milestone_id": 102},
            return_value=50.0,
        )
        self.assertEqual(method2, "leantime.rpc.Tickets.Tickets.getMilestoneProgress")
        self.assertEqual(params2, {"milestoneId": 102})
        self.assertEqual(progress, 50.0)

    def test_create_milestone_single_call_via_quickAddMilestone(self):
        res, (_, method, params) = self.run_with_spy(
            "create_milestone",
            {
                "headline": " Post-Order Survey ",
                "project_id": 4,
                "editor_id": 1,
                "color": "#1b75bb",
                "edit_from": "2026-12-15",
                "edit_to": "2026-12-31",
                "dependent_milestone_id": 12,
                "outcome_impact": "Increase survey completion rate",
                "description": "",
            },
            return_value="102",
        )
        self.assertEqual(res, 102)
        self.assertEqual(method, "leantime.rpc.Tickets.Tickets.quickAddMilestone")
        self.assertEqual(
            params,
            {
                "params": {
                    "headline": "Post-Order Survey",
                    "projectId": 4,
                    "origin": "mcp",
                    "editorId": 1,
                    "tags": "#1b75bb",
                    "editFrom": "2026-12-15",
                    "editTo": "2026-12-31",
                    "dependentMilestone": 12,
                    "outcomeImpact": "Increase survey completion rate",
                }
            },
        )

        # dependent_milestone_id=0 is omitted rather than sent as 0.
        _, (_, _, params2) = self.run_with_spy(
            "create_milestone",
            {"headline": "Top Level", "project_id": 4, "dependent_milestone_id": 0, "tags": "#2ecc71"},
            return_value=103,
        )
        self.assertNotIn("dependentMilestone", params2["params"])
        self.assertEqual(params2["params"]["tags"], "#2ecc71")

    def test_create_milestone_with_extra_patch_fields_runs_followup_patchTicket(self):
        spy = FakeLeantimeCall(side_effects=[105, True])
        with patch.object(server, "leantime_call", spy):
            res = server.run_tool(
                "create_milestone",
                {
                    "headline": "Release 1",
                    "project_id": 4,
                    "description": "Business scope",
                    "status": 4,
                    "priority": "high",
                },
                "test-key",
            )
        self.assertEqual(res, 105)
        self.assertEqual(len(spy.calls), 2)
        self.assertEqual(spy.calls[0][1], "leantime.rpc.Tickets.Tickets.quickAddMilestone")
        self.assertEqual(spy.calls[1][1], "leantime.rpc.Tickets.Tickets.patchTicket")
        self.assertEqual(
            spy.calls[1][2],
            {
                "id": 105,
                "strict": True,
                "values": {
                    "description": "Business scope",
                    "status": 4,
                    "priority": "2",
                },
            },
        )

    def test_update_milestone_uses_strict_patchTicket(self):
        _, (_, method, params) = self.run_with_spy(
            "update_milestone",
            {
                "milestone_id": 102,
                "headline": "Renamed",
                "color": "#e74c3c",
                "edit_from": "2026-12-16",
                "edit_to": "2026-12-30",
                "outcome_impact": "Updated impact",
                "dependent_milestone_id": 0,
                "editor_id": 0,
                "status": 4,
            },
        )
        self.assertEqual(method, "leantime.rpc.Tickets.Tickets.patchTicket")
        self.assertEqual(
            params,
            {
                "id": 102,
                "strict": True,
                "values": {
                    "headline": "Renamed",
                    "tags": "#e74c3c",
                    "editFrom": "2026-12-16",
                    "editTo": "2026-12-30",
                    "outcomeImpact": "Updated impact",
                    "milestoneid": 0,
                    "editorId": 0,
                    "status": 4,
                },
            },
        )

    def test_list_tickets_supports_milestone_and_work_item_filters(self):
        _, (_, method, params) = self.run_with_spy(
            "list_tickets",
            {
                "project_id": 4,
                "milestone_id": 102,
                "type": "Task, bug, task",
                "exclude_milestones": True,
                "status": "not_done",
                "status_type": "new, in_progress",
                "editor_id": 1,
                "priority": "High",
                "sprint": "backlog",
                "term": "Freshdesk",
                "limit": 25,
            },
            return_value=[],
        )
        self.assertEqual(method, "leantime.rpc.Tickets.Tickets.getAll")
        self.assertEqual(
            params,
            {
                "searchCriteria": {
                    "currentProject": 4,
                    "milestone": "102",
                    "type": "task,bug",
                    "excludeType": "milestone",
                    "status": "not_done",
                    "statusType": "NEW,INPROGRESS",
                    "users": "1",
                    "priority": "2",
                    "sprint": "backlog",
                    "term": "Freshdesk",
                },
                "limit": 25,
            },
        )

        # milestone_id=0 filters for tickets unassigned to any milestone; string sprint id works too.
        # Omitting limit applies DEFAULT_TICKET_LIMIT (50) and strips verbose HTML fields by default.
        sample_tickets = [
            {
                "id": 10,
                "headline": "Compact task",
                "status": "3",
                "description": "<p>Very long HTML description</p>",
                "acceptanceCriteria": "<p>Long AC</p>",
                "outcomeImpact": "<p>Long impact</p>",
            }
        ]
        res2, (_, _, params2) = self.run_with_spy(
            "list_tickets",
            {"project_id": 4, "milestone_id": 0, "status": "3, 4", "sprint": "7"},
            return_value=sample_tickets,
        )
        self.assertEqual(
            params2,
            {
                "searchCriteria": {
                    "currentProject": 4,
                    "milestone": "0",
                    "status": "3,4",
                    "sprint": "7",
                },
                "limit": server.DEFAULT_TICKET_LIMIT,
            },
        )
        self.assertEqual(res2, [{"id": 10, "headline": "Compact task", "status": "3"}])

        # include_description=True preserves full verbose fields.
        res3, (_, _, params3) = self.run_with_spy(
            "list_tickets",
            {"project_id": 4, "include_description": True, "limit": 200},
            return_value=sample_tickets,
        )
        self.assertEqual(params3["limit"], 200)
        self.assertEqual(res3[0]["description"], "<p>Very long HTML description</p>")
        self.assertEqual(res3[0]["acceptanceCriteria"], "<p>Long AC</p>")

    def test_list_sprints_annotates_current_sprint_across_date_formats(self):
        raw_sprints = [
            {"id": 1, "name": "Past", "startDate": "2026-11-01 00:00:00", "endDate": "2026-11-14 23:59:59"},
            {"id": 2, "name": "Active", "startDate": "2026-12-01", "endDate": "2026-12-31T23:59:59Z"},
            {"id": 3, "name": "Missing dates", "startDate": None, "endDate": ""},
        ]
        annotated = server.annotate_sprints(raw_sprints, today=date(2026, 12, 15))
        self.assertEqual([s["is_current"] for s in annotated], [False, True, False])
        # Original dicts are not mutated in place.
        self.assertNotIn("is_current", raw_sprints[0])

        res, (_, method, params) = self.run_with_spy("list_sprints", {"project_id": 4}, return_value=raw_sprints)
        self.assertEqual(method, "leantime.rpc.Sprints.getAllSprints")
        self.assertEqual(params, {"projectId": 4})
        self.assertTrue(all("is_current" in item for item in res))

    def test_create_sprint_maps_params_and_validates_window(self):
        res, (_, method, params) = self.run_with_spy(
            "create_sprint",
            {"project_id": 4, "name": "Sprint 14", "start_date": "2026-12-15", "end_date": "2026-12-28"},
            return_value=14,
        )
        self.assertEqual(res, 14)
        self.assertEqual(method, "leantime.rpc.Sprints.addSprint")
        self.assertEqual(
            params,
            {
                "params": {
                    "projectId": 4,
                    "name": "Sprint 14",
                    "startDate": "2026-12-15",
                    "endDate": "2026-12-28",
                }
            },
        )

    def test_list_project_users_and_get_project_progress(self):
        _, (_, method, params) = self.run_with_spy("list_project_users", {"project_id": 4}, return_value=[])
        self.assertEqual(method, "leantime.rpc.Projects.getUsersWithAccessToProject")
        self.assertEqual(params, {"projectId": 4})

        _, (_, method2, params2) = self.run_with_spy(
            "list_project_users",
            {"project_id": 4, "team_only": True},
            return_value=[],
        )
        self.assertEqual(method2, "leantime.rpc.Projects.getUsersAssignedToProject")
        self.assertEqual(params2, {"projectId": 4, "teamOnly": True})

        _, (_, method3, params3) = self.run_with_spy(
            "get_project_progress",
            {"project_id": 4},
            return_value={"percent": 65},
        )
        self.assertEqual(method3, "leantime.rpc.Projects.getProjectProgress")
        self.assertEqual(params3, {"projectId": 4})

    def test_get_status_summary_defaults_and_filters(self):
        _, (_, method, params) = self.run_with_spy("get_status_summary", {}, return_value={})
        self.assertEqual(method, "leantime.rpc.Tickets.Tickets.getStatusSummary")
        self.assertEqual(params, {})

        _, (_, method2, params2) = self.run_with_spy(
            "get_status_summary",
            {
                "project_id": 4,
                "status_type": "not_done",
                "modified_after": "2026-12-01",
                "include_subtasks": False,
                "active_limit": 100,
            },
            return_value={},
        )
        self.assertEqual(method2, "leantime.rpc.Tickets.Tickets.getStatusSummary")
        self.assertEqual(
            params2,
            {
                "projectId": 4,
                "statusType": "NOT_DONE",
                "modifiedAfter": "2026-12-01",
                "includeSubtasks": False,
                "activeLimit": 100,
            },
        )

    def test_search_quick_and_typed_with_filters(self):
        _, (_, method, params) = self.run_with_spy("search", {"term": "invoice"}, return_value={})
        self.assertEqual(method, "leantime.rpc.Search.quickSearch")
        self.assertEqual(params, {"term": "invoice", "perType": server.DEFAULT_QUICK_SEARCH_LIMIT})

        _, (_, method2, params2) = self.run_with_spy(
            "search",
            {
                "term": "invoice",
                "type": "TICKETS",
                "project_id": 4,
                "from_date": "2026-12-01",
                "to_date": "2026-12-31",
                "mine": True,
                "limit": 15,
                "offset": 10,
            },
            return_value=[],
        )
        self.assertEqual(method2, "leantime.rpc.Search.search")
        self.assertEqual(
            params2,
            {
                "term": "invoice",
                "type": "tickets",
                "limit": 15,
                "offset": 10,
                "filters": {
                    "projectId": 4,
                    "from": "2026-12-01",
                    "to": "2026-12-31",
                    "mine": True,
                },
            },
        )

    def test_initialize_and_tools_list_report_v1_4_0_with_copilot_studio_compatible_schemas(self):
        init = server.handle_rpc({"method": "initialize", "id": 1, "params": {}}, {})
        self.assertEqual(init["serverInfo"]["version"], server.SERVER_VERSION)
        self.assertEqual(init["serverInfo"]["version"], "1.4.0")
        listed = server.handle_rpc({"method": "tools/list", "id": 2, "params": {}}, {})
        self.assertEqual(len(listed["tools"]), 26)
        names = {t["name"] for t in listed["tools"]}
        for expected in (
            "list_milestones",
            "get_milestone",
            "get_milestone_progress",
            "create_milestone",
            "update_milestone",
            "get_ticket_prs",
            "list_sprints",
            "create_sprint",
            "list_project_users",
            "get_project_progress",
            "get_status_summary",
            "search",
        ):
            self.assertIn(expected, names)
        disallowed_schema_keys = {"$ref", "anyOf", "oneOf", "allOf", "enum"}
        for tool in listed["tools"]:
            annotations = tool.get("annotations")
            self.assertIsInstance(annotations, dict, f"{tool['name']} missing annotations")
            self.assertIsInstance(annotations.get("title"), str)
            self.assertTrue(annotations["title"].strip())
            for hint in ("readOnlyHint", "destructiveHint", "idempotentHint", "openWorldHint"):
                self.assertIsInstance(annotations.get(hint), bool, f"{tool['name']} missing bool {hint}")

            input_schema = tool["inputSchema"]
            self.assertEqual(input_schema.get("type"), "object")
            for prop_name, prop_schema in input_schema.get("properties", {}).items():
                self.assertIsInstance(
                    prop_schema.get("type"),
                    str,
                    f"{tool['name']}.{prop_name} must use a single scalar JSON Schema type for Copilot Studio compatibility",
                )
                overlap = disallowed_schema_keys.intersection(prop_schema.keys())
                self.assertEqual(
                    overlap,
                    set(),
                    f"{tool['name']}.{prop_name} uses Copilot-Studio-incompatible schema keys: {overlap}",
                )
                if prop_schema["type"] == "array":
                    items = prop_schema.get("items")
                    self.assertIsInstance(items, dict)
                    self.assertIsInstance(items.get("type"), str)


class TestAdversarialInputs(unittest.TestCase):
    def assert_rpc_error(self, tool_name, args):
        spy = FakeLeantimeCall()
        with patch.object(server, "leantime_call", spy):
            with self.assertRaises(server.RpcError):
                server.run_tool(tool_name, args, "test-key")
        self.assertEqual(spy.calls, [], "Invalid input must fail before calling Leantime")

    def test_priority_validation_rejects_invalid_and_bools(self):
        self.assertEqual(server.normalize_priority("critical"), "1")
        self.assertEqual(server.normalize_priority(" HIGH "), "2")
        self.assertEqual(server.normalize_priority(3), "3")
        self.assertEqual(server.normalize_priority("5"), "5")
        self.assertEqual(server.normalize_priority("none"), "")
        self.assertEqual(server.normalize_priority(""), "")

        for bad in (True, False, -1, 6, 99, "urgent", "P1", "10", 2.5, ["1"]):
            with self.assertRaises(server.RpcError, msg=f"Should reject {bad!r}"):
                server.normalize_priority(bad)

    def test_conflicting_aliases_rejected(self):
        self.assert_rpc_error(
            "create_ticket",
            {"headline": "Conflict", "project_id": 3, "editor_id": 2, "assignedTo": 3},
        )
        self.assert_rpc_error(
            "create_ticket",
            {"headline": "Conflict", "project_id": 3, "due_date": "2026-12-10", "date": "2026-12-11"},
        )
        self.assert_rpc_error(
            "update_ticket",
            {"ticket_id": 98, "editor_id": 2, "assignedTo": 3},
        )

    def test_mixed_valid_and_unknown_args_rejected(self):
        self.assert_rpc_error(
            "update_ticket",
            {"ticket_id": 98, "headline": "Valid headline", "assignee": 2},
        )
        self.assert_rpc_error(
            "create_ticket",
            {"headline": "Valid", "project_id": 3, "assigned_to": 2},
        )

    def test_empty_update_rejected(self):
        self.assert_rpc_error("update_ticket", {"ticket_id": 98})

    def test_invalid_dates_and_inverted_ranges_rejected(self):
        self.assert_rpc_error(
            "create_ticket",
            {"headline": "Bad date", "project_id": 3, "due_date": "2026-02-31"},
        )
        self.assert_rpc_error(
            "create_ticket",
            {"headline": "Bad date", "project_id": 3, "due_date": "tomorrow"},
        )
        self.assert_rpc_error(
            "get_timesheets",
            {"date_from": "2026-12-15", "date_to": "2026-12-01"},
        )
        self.assert_rpc_error(
            "add_timesheet",
            {"ticket_id": 98, "hours": 1, "date": ""},
        )

    def test_dirty_numbers_and_booleans_rejected(self):
        for bad_hours in (0, -1.5, True, False, "1.5"):
            self.assert_rpc_error(
                "add_timesheet",
                {"ticket_id": 98, "hours": bad_hours, "date": "2026-12-10"},
            )
        self.assert_rpc_error("update_ticket", {"ticket_id": True, "headline": "x"})
        self.assert_rpc_error("update_ticket", {"ticket_id": 98, "editor_id": True})
        self.assert_rpc_error("update_ticket", {"ticket_id": 98, "collaborators": [1, True]})
        self.assert_rpc_error("update_ticket", {"ticket_id": 98, "collaborators": 2})

    def test_blank_strings_and_invalid_enums_rejected(self):
        self.assert_rpc_error("create_ticket", {"headline": "   ", "project_id": 3})
        self.assert_rpc_error("create_project", {"name": "   "})
        self.assert_rpc_error("create_project", {"name": "X", "psettings": "public"})
        self.assert_rpc_error("add_comment", {"module": "ticket", "module_id": 98, "comment": "   "})
        self.assert_rpc_error("add_comment", {"module": "  ", "module_id": 98, "comment": "hi"})
        self.assert_rpc_error(
            "add_timesheet",
            {"ticket_id": 98, "hours": 1, "date": "2026-12-10", "kind": "MEETING"},
        )
        self.assert_rpc_error("get_timesheets", {"kind": "BOGUS"})

    def test_milestone_adversarial_validation_fails_before_rpc(self):
        # Mixed valid + invalid args must never trigger quickAddMilestone.
        self.assert_rpc_error(
            "create_milestone",
            {"headline": "Valid", "project_id": 4, "status": True},
        )
        self.assert_rpc_error(
            "create_milestone",
            {"headline": "Valid", "project_id": 4, "priority": "urgent"},
        )
        self.assert_rpc_error(
            "create_milestone",
            {"headline": "Valid", "project_id": 0},
        )
        self.assert_rpc_error(
            "create_milestone",
            {"headline": "Valid", "project_id": 4, "color": "#111", "tags": "#222"},
        )
        self.assert_rpc_error(
            "create_milestone",
            {"headline": "Valid", "project_id": 4, "edit_from": "2026-12-31", "edit_to": "2026-12-01"},
        )
        # Mixed naive/date-only vs timezone-aware ISO8601 inverted window must not raise TypeError.
        self.assert_rpc_error(
            "create_milestone",
            {
                "headline": "Valid",
                "project_id": 4,
                "edit_from": "2026-12-31T10:00:00+08:00",
                "edit_to": "2026-12-01",
            },
        )
        self.assert_rpc_error(
            "create_milestone",
            {"headline": "Valid", "project_id": 4, "dependent_milestone_id": -1},
        )
        # Self-dependency and self-parenting guards.
        self.assert_rpc_error(
            "update_milestone",
            {"milestone_id": 102, "dependent_milestone_id": 102},
        )
        self.assert_rpc_error(
            "update_ticket",
            {"ticket_id": 100, "milestone_id": 100},
        )
        self.assert_rpc_error(
            "update_ticket",
            {"ticket_id": 100, "parent_id": 100},
        )
        self.assert_rpc_error("update_milestone", {"milestone_id": 102})
        self.assert_rpc_error("update_milestone", {"milestone_id": 102, "headline": "   "})
        self.assert_rpc_error("update_ticket", {"ticket_id": 100, "headline": "   "})
        self.assert_rpc_error("update_ticket", {"ticket_id": 100, "milestone_id": True})
        self.assert_rpc_error("update_ticket", {"ticket_id": 100, "milestone_id": -5})
        self.assert_rpc_error("create_ticket", {"headline": "X", "project_id": 4, "type": "epic"})
        self.assert_rpc_error("get_milestone", {"milestone_id": 0})
        self.assert_rpc_error("get_milestone_progress", {"milestone_id": -2})

    def test_list_filters_reject_conflicts_and_invalid_values(self):
        self.assert_rpc_error(
            "list_tickets",
            {"project_id": 4, "type": "milestone", "exclude_milestones": True},
        )
        self.assert_rpc_error(
            "list_tickets",
            {"project_id": 4, "type": "task,milestone", "exclude_milestones": True},
        )
        self.assert_rpc_error("list_tickets", {"exclude_milestones": "true"})
        self.assert_rpc_error("list_tickets", {"milestone_id": -1})
        self.assert_rpc_error("list_tickets", {"milestone_id": True})
        self.assert_rpc_error("list_tickets", {"status": "pending"})
        self.assert_rpc_error("list_tickets", {"status": True})
        self.assert_rpc_error("list_tickets", {"status_type": "OPEN"})
        self.assert_rpc_error("list_tickets", {"limit": 0})
        self.assert_rpc_error("list_tickets", {"sprint": 0})
        self.assert_rpc_error("list_tickets", {"sprint": "0"})
        self.assert_rpc_error("list_tickets", {"sprint": "abc"})
        self.assert_rpc_error("list_tickets", {"sprint": True})
        self.assert_rpc_error("list_milestones", {"priority": ""})
        self.assert_rpc_error("list_milestones", {"term": "   "})

    def test_get_milestone_rejects_non_milestone_ticket(self):
        spy = FakeLeantimeCall(return_value={"id": 100, "type": "task", "headline": "Not a milestone"})
        with patch.object(server, "leantime_call", spy):
            with self.assertRaises(server.RpcError) as ctx:
                server.run_tool("get_milestone", {"milestone_id": 100}, "test-key")
        self.assertIn("not 'milestone'", str(ctx.exception))

    def test_mutation_error_dicts_and_partial_patch_failure_raise_rpc_error(self):
        # quickAddMilestone returning error dict must become RpcError and skip patchTicket.
        spy = FakeLeantimeCall(return_value={"status": "error", "message": "Headline Missing"})
        with patch.object(server, "leantime_call", spy):
            with self.assertRaises(server.RpcError) as ctx:
                server.run_tool(
                    "create_milestone",
                    {"headline": "M1", "project_id": 4, "description": "Desc"},
                    "test-key",
                )
        self.assertEqual(len(spy.calls), 1)
        self.assertIn("Headline Missing", str(ctx.exception))

        # addTicket returning false must become RpcError.
        spy2 = FakeLeantimeCall(return_value=False)
        with patch.object(server, "leantime_call", spy2):
            with self.assertRaises(server.RpcError):
                server.run_tool("create_ticket", {"headline": "T1", "project_id": 4}, "test-key")

        # Follow-up patch failure must report the created milestone id so caller can recover.
        spy3 = FakeLeantimeCall(side_effects=[108, server.RpcError("Unknown status", -32602)])
        with patch.object(server, "leantime_call", spy3):
            with self.assertRaises(server.RpcError) as ctx3:
                server.run_tool(
                    "create_milestone",
                    {"headline": "M2", "project_id": 4, "status": 999},
                    "test-key",
                )
        self.assertIn("108", str(ctx3.exception))
        self.assertIn("Unknown status", str(ctx3.exception))

    def test_new_tools_and_list_limits_adversarial_validation(self):
        # list_tickets limit bounds and include_description type checks
        for bad in (
            {"limit": 0},
            {"limit": -5},
            {"limit": server.MAX_TICKET_LIMIT + 1},
            {"limit": True},
            {"include_description": "yes"},
        ):
            self.assert_rpc_error("list_tickets", bad)

        # create_sprint: inverted dates, full timestamps instead of YYYY-MM-DD, blank name, bad project_id
        for bad in (
            {"project_id": 4, "name": "S1", "start_date": "2026-12-20", "end_date": "2026-12-10"},
            {"project_id": 4, "name": "S1", "start_date": "2026-12-10T09:00:00Z", "end_date": "2026-12-20"},
            {"project_id": 4, "name": "   ", "start_date": "2026-12-10", "end_date": "2026-12-20"},
            {"project_id": 0, "name": "S1", "start_date": "2026-12-10", "end_date": "2026-12-20"},
        ):
            self.assert_rpc_error("create_sprint", bad)

        # list_sprints / list_project_users / get_project_progress invalid ids and non-bools
        self.assert_rpc_error("list_sprints", {"project_id": 0})
        self.assert_rpc_error("list_project_users", {"project_id": 4, "team_only": "true"})
        self.assert_rpc_error("get_project_progress", {"project_id": -1})

        # get_status_summary bounds and invalid filters
        for bad in (
            {"active_limit": 0},
            {"active_limit": server.MAX_STATUS_SUMMARY_LIMIT + 1},
            {"include_subtasks": 1},
            {"status_type": "UNKNOWN"},
            {"modified_after": "2026-99-99"},
            {"project_id": 0},
        ):
            self.assert_rpc_error("get_status_summary", bad)

        # search: typed-only filters without type, unknown type, inverted dates, timestamp date, out-of-range limit
        for bad in (
            {"term": "   "},
            {"term": "bug", "project_id": 4},
            {"term": "bug", "from_date": "2026-12-01"},
            {"term": "bug", "mine": True},
            {"term": "bug", "offset": 5},
            {"term": "bug", "type": "invalid_entity"},
            {"term": "bug", "type": "tickets", "from_date": "2026-12-20", "to_date": "2026-12-10"},
            {"term": "bug", "type": "tickets", "from_date": "2026-12-01T00:00:00Z"},
            {"term": "bug", "type": "tickets", "limit": 0},
            {"term": "bug", "type": "tickets", "limit": server.MAX_SEARCH_LIMIT + 1},
            {"term": "bug", "type": "tickets", "offset": -1},
            {"term": "bug", "type": "tickets", "mine": "true"},
        ):
            self.assert_rpc_error("search", bad)

    def test_friendly_http_error_messages(self):
        self.assertIn("API key", server.format_http_error(401, "Unauthorized"))
        self.assertIn("Permission denied", server.format_http_error(403, "Forbidden"))
        self.assertIn("rate limit", server.format_http_error(429, "Too Many Requests"))
        self.assertIn("Leantime HTTP 502", server.format_http_error(502, "Bad Gateway"))


@unittest.skipUnless(LEANTIME_DOMAIN_DIR.is_dir(), "Sibling Leantime repo not found")
class TestLeantimePhpContract(unittest.TestCase):
    """Verify every RPC method & top-level param name sent by server.py matches Leantime PHP source."""

    def _resolve_php_method_params(self, rpc_method):
        parts = rpc_method.split(".")
        self.assertTrue(rpc_method.startswith("leantime.rpc."))
        if len(parts) == 4:
            module, service, fn = parts[2], parts[2], parts[3]
        elif len(parts) == 5:
            module, service, fn = parts[2], parts[3], parts[4]
        else:
            self.fail(f"Bad RPC method format: {rpc_method}")

        php_file = LEANTIME_DOMAIN_DIR / module / "Services" / f"{service}.php"
        self.assertTrue(php_file.is_file(), f"Missing PHP service file {php_file}")
        source = php_file.read_text()
        m = re.search(rf"public function {re.escape(fn)}\s*\(([^)]*)\)", source)
        self.assertIsNotNone(m, f"Method {fn} not found in {php_file}")

        # Verify @api tag appears in the docblock directly before the method.
        prefix = source[max(0, m.start() - 4000) : m.start()]
        doc_start = prefix.rfind("/**")
        self.assertNotEqual(doc_start, -1, f"No docblock for {rpc_method}")
        docblock = prefix[doc_start:]
        self.assertRegex(docblock, r"(?m)^\s*\*\s*@api\b", f"{rpc_method} is not marked @api")

        raw_params = m.group(1).strip()
        all_names = []
        required_names = []
        if raw_params:
            for item in raw_params.split(","):
                item = item.strip()
                if not item:
                    continue
                name_m = re.search(r"\$([A-Za-z_][A-Za-z0-9_]*)", item)
                self.assertIsNotNone(name_m, f"Could not parse PHP param: {item}")
                param_name = name_m.group(1)
                all_names.append(param_name)
                if "=" not in item:
                    required_names.append(param_name)
        return set(all_names), set(required_names)

    def test_all_rpc_tools_match_leantime_php_signatures(self):
        samples = [
            ("list_projects", {}),
            ("get_project", {"project_id": 3}),
            ("create_project", {"name": "Test"}),
            ("list_tickets", {"project_id": 3, "milestone_id": 5, "limit": 20}),
            ("list_milestones", {"project_id": 3}),
            ("get_milestone", {"milestone_id": 5}),
            ("get_milestone_progress", {"milestone_id": 5}),
            ("create_milestone", {"headline": "M1", "project_id": 3, "color": "#1b75bb"}),
            ("update_milestone", {"milestone_id": 5, "headline": "M1 updated", "color": "#2ecc71"}),
            ("get_ticket", {"ticket_id": 98}),
            ("create_ticket", {"headline": "Test", "project_id": 3, "editor_id": 2, "milestone_id": 5}),
            ("update_ticket", {"ticket_id": 98, "editor_id": 2, "tags": "a", "milestone_id": 5}),
            ("get_status_labels", {"project_id": 3}),
            ("list_users", {}),
            ("get_user", {"user_id": 1}),
            ("add_comment", {"module": "ticket", "module_id": 98, "comment": "hi"}),
            ("get_comments", {"module": "ticket", "module_id": 98}),
            ("add_timesheet", {"ticket_id": 98, "hours": 1, "date": "2026-12-10"}),
            ("get_timesheets", {"project_id": 3, "user_id": 1}),
            ("list_sprints", {"project_id": 3}),
            ("create_sprint", {"project_id": 3, "name": "Sprint 1", "start_date": "2026-12-01", "end_date": "2026-12-14"}),
            ("list_project_users", {"project_id": 3}),
            ("list_project_users", {"project_id": 3, "team_only": True}),
            ("get_project_progress", {"project_id": 3}),
            ("get_status_summary", {"project_id": 3, "status_type": "INPROGRESS", "active_limit": 20}),
            ("search", {"term": "test"}),
            ("search", {"term": "test", "type": "tickets", "project_id": 3, "limit": 10, "offset": 0}),
        ]
        for tool_name, args in samples:
            spy = FakeLeantimeCall(return_value={})
            with patch.object(server, "leantime_call", spy):
                server.run_tool(tool_name, args, "key")
            self.assertEqual(len(spy.calls), 1, f"{tool_name} should make 1 RPC call")
            _, rpc_method, sent_params = spy.calls[0]
            all_php_params, req_php_params = self._resolve_php_method_params(rpc_method)
            sent_keys = set(sent_params.keys())
            self.assertTrue(
                req_php_params.issubset(sent_keys),
                f"{tool_name} -> {rpc_method} missing required PHP params {req_php_params - sent_keys}",
            )
            self.assertTrue(
                sent_keys.issubset(all_php_params),
                f"{tool_name} -> {rpc_method} sends unknown PHP params {sent_keys - all_php_params}",
            )

    def test_all_update_ticket_fields_are_patchable_in_leantime(self):
        repo_php = (LEANTIME_DOMAIN_DIR / "Tickets" / "Repositories" / "Tickets.php").read_text()
        m = re.search(r"PATCHABLE_COLUMNS\s*=\s*\[([\s\S]*?)\];", repo_php)
        self.assertIsNotNone(m)
        patchable = {k.lower() for k in re.findall(r"'([A-Za-z0-9_]+)'\s*=>\s*true", m.group(1))}
        patchable.update({"collaborators", "timetofinish", "timefrom", "timeto"})

        full_args = {
            "ticket_id": 98,
            "project_id": 3,
            "headline": "H",
            "description": "D",
            "status": 3,
            "priority": "2",
            "editor_id": 2,
            "due_date": "2026-12-31",
            "tags": "t",
            "type": "task",
            "parent_id": 1,
            "milestone_id": 2,
            "sprint": 1,
            "storypoints": 3,
            "plan_hours": 4,
            "hour_remaining": 2,
            "edit_from": "2026-12-10",
            "edit_to": "2026-12-20",
            "acceptance_criteria": "AC",
            "outcome_impact": "Impact",
            "collaborators": [1, 2],
        }
        spy = FakeLeantimeCall(return_value=True)
        with patch.object(server, "leantime_call", spy):
            server.run_tool("update_ticket", full_args, "key")
        sent_values = spy.calls[0][2]["values"]
        unknown = [k for k in sent_values if k.lower() not in patchable]
        self.assertEqual(unknown, [], f"Unpatchable fields sent to patchTicket: {unknown}")

    def test_all_update_milestone_fields_are_patchable_in_leantime(self):
        repo_php = (LEANTIME_DOMAIN_DIR / "Tickets" / "Repositories" / "Tickets.php").read_text()
        m = re.search(r"PATCHABLE_COLUMNS\s*=\s*\[([\s\S]*?)\];", repo_php)
        self.assertIsNotNone(m)
        patchable = {k.lower() for k in re.findall(r"'([A-Za-z0-9_]+)'\s*=>\s*true", m.group(1))}

        full_args = {
            "milestone_id": 5,
            "project_id": 3,
            "headline": "M1",
            "description": "D",
            "outcome_impact": "Outcome",
            "status": 3,
            "priority": "2",
            "editor_id": 2,
            "color": "#1b75bb",
            "edit_from": "2026-12-10",
            "edit_to": "2026-12-20",
            "dependent_milestone_id": 1,
        }
        spy = FakeLeantimeCall(return_value=True)
        with patch.object(server, "leantime_call", spy):
            server.run_tool("update_milestone", full_args, "key")
        sent_values = spy.calls[0][2]["values"]
        unknown = [k for k in sent_values if k.lower() not in patchable]
        self.assertEqual(unknown, [], f"Unpatchable fields sent by update_milestone: {unknown}")


class _FakeSocket:
    """In-memory socket for driving server.Handler over real HTTP/1.1 wire bytes."""

    def __init__(self, raw_request: bytes):
        self._rfile = io.BytesIO(raw_request)
        self._wfile = io.BytesIO()

    def makefile(self, mode, *args, **kwargs):
        return self._rfile if "r" in mode else self._wfile

    def sendall(self, data):
        self._wfile.write(data)

    def raw_response(self) -> bytes:
        return self._wfile.getvalue()


class _BytesSocket:
    def __init__(self, data: bytes):
        self._buf = io.BytesIO(data)

    def makefile(self, mode, *args, **kwargs):
        return self._buf


class TestHttpTransportAndCopilotStudioCompat(unittest.TestCase):
    def _request(self, method, path, body=None, headers=None, raw_headers=None):
        req_headers = dict(headers or {})
        if body is None:
            body_bytes = b""
        elif isinstance(body, (bytes, bytearray)):
            body_bytes = bytes(body)
        else:
            body_bytes = json.dumps(body).encode("utf-8")
            req_headers.setdefault("Content-Type", "application/json")
        if raw_headers is None and body is not None:
            req_headers.setdefault("Content-Length", str(len(body_bytes)))
        header_lines = [f"{method} {path} HTTP/1.1", "Host: localhost"]
        for k, v in req_headers.items():
            header_lines.append(f"{k}: {v}")
        for k, v in (raw_headers or []):
            header_lines.append(f"{k}: {v}")
        wire = ("\r\n".join(header_lines) + "\r\n\r\n").encode("latin-1") + body_bytes

        class QuietHandler(server.Handler):
            def log_message(self, fmt, *args):
                pass

        sock = _FakeSocket(wire)
        QuietHandler(sock, ("127.0.0.1", 0), None)
        resp = http.client.HTTPResponse(_BytesSocket(sock.raw_response()))
        resp.begin()
        raw = resp.read()
        return resp.status, dict(resp.getheaders()), raw

    def test_health_and_non_post_methods_are_spec_compliant(self):
        status, _, raw = self._request("GET", "/health")
        self.assertEqual(status, 200)
        payload = json.loads(raw.decode("utf-8"))
        self.assertTrue(payload["ok"])
        self.assertEqual(payload["version"], server.SERVER_VERSION)

        for method in ("GET", "DELETE"):
            status, headers, _ = self._request(method, "/mcp")
            self.assertEqual(status, 405, f"{method} /mcp must return 405, not 501")
            self.assertIn("POST", headers.get("Allow", ""))

        status, headers, raw = self._request("OPTIONS", "/mcp")
        self.assertEqual(status, 204)
        self.assertEqual(raw, b"")
        self.assertIn("POST", headers.get("Allow", ""))

        status, _, _ = self._request("GET", "/unknown")
        self.assertEqual(status, 404)

    def test_notifications_return_202_with_empty_body_and_no_content_type(self):
        status, headers, raw = self._request(
            "POST",
            "/mcp",
            {"jsonrpc": "2.0", "method": "notifications/initialized"},
        )
        self.assertEqual(status, 202)
        self.assertEqual(raw, b"")
        self.assertNotIn("Content-Type", headers)

    def test_discovery_methods_and_trailing_slash(self):
        status, _, raw = self._request(
            "POST",
            "/mcp/",
            {
                "jsonrpc": "2.0",
                "id": 1,
                "method": "initialize",
                "params": {"protocolVersion": "2025-03-26"},
            },
        )
        self.assertEqual(status, 200)
        body = json.loads(raw.decode("utf-8"))
        self.assertEqual(body["result"]["protocolVersion"], "2025-03-26")

        for method, expected_key in (
            ("resources/list", "resources"),
            ("resources/templates/list", "resourceTemplates"),
            ("prompts/list", "prompts"),
        ):
            status, _, raw = self._request("POST", "/mcp", {"jsonrpc": "2.0", "id": 2, "method": method})
            self.assertEqual(status, 200)
            body = json.loads(raw.decode("utf-8"))
            self.assertEqual(body["result"], {expected_key: []})

    def test_auth_header_variants_and_fallback(self):
        spy = FakeLeantimeCall(return_value=[])
        with patch.object(server, "leantime_call", spy), contextlib.redirect_stdout(io.StringIO()):
            # X-API-Key header
            status, _, raw = self._request(
                "POST",
                "/mcp",
                {"jsonrpc": "2.0", "id": 10, "method": "tools/call", "params": {"name": "list_projects", "arguments": {}}},
                headers={"X-API-Key": "lt_user_key_1"},
            )
            self.assertEqual(status, 200)
            self.assertFalse(json.loads(raw.decode("utf-8"))["result"]["isError"])
            self.assertEqual(spy.calls[-1][0], "lt_user_key_1")

            # Authorization: Bearer header
            status, _, raw = self._request(
                "POST",
                "/mcp",
                {"jsonrpc": "2.0", "id": 11, "method": "tools/call", "params": {"name": "list_projects", "arguments": {}}},
                headers={"Authorization": "Bearer lt_user_key_2"},
            )
            self.assertEqual(status, 200)
            self.assertEqual(spy.calls[-1][0], "lt_user_key_2")

            # Blank Bearer token falls back cleanly to X-API-Key
            status, _, raw = self._request(
                "POST",
                "/mcp",
                {"jsonrpc": "2.0", "id": 12, "method": "tools/call", "params": {"name": "list_projects", "arguments": {}}},
                headers={"Authorization": "Bearer   ", "X-API-Key": "lt_fallback_key"},
            )
            self.assertEqual(status, 200)
            self.assertEqual(spy.calls[-1][0], "lt_fallback_key")

        # Missing both headers yields JSON-RPC -32001 error
        with contextlib.redirect_stdout(io.StringIO()):
            status, _, raw = self._request(
                "POST",
                "/mcp",
                {"jsonrpc": "2.0", "id": 13, "method": "tools/call", "params": {"name": "list_projects", "arguments": {}}},
            )
        self.assertEqual(status, 200)
        self.assertEqual(json.loads(raw.decode("utf-8"))["error"]["code"], -32001)

    def test_adversarial_http_and_jsonrpc_inputs(self):
        # Invalid JSON -> -32700
        status, _, raw = self._request("POST", "/mcp", b"{bad-json", headers={"Content-Type": "application/json"})
        self.assertEqual(status, 200)
        self.assertEqual(json.loads(raw.decode("utf-8"))["error"]["code"], -32700)

        # Invalid UTF-8 -> -32700
        status, _, raw = self._request("POST", "/mcp", b"\xff\xfe", headers={"Content-Type": "application/json"})
        self.assertEqual(status, 200)
        self.assertEqual(json.loads(raw.decode("utf-8"))["error"]["code"], -32700)

        # Non-object JSON -> -32600
        status, _, raw = self._request("POST", "/mcp", [1, 2, 3])
        self.assertEqual(status, 200)
        self.assertEqual(json.loads(raw.decode("utf-8"))["error"]["code"], -32600)

        # Missing method -> -32600
        status, _, raw = self._request("POST", "/mcp", {"jsonrpc": "2.0", "id": 1})
        self.assertEqual(status, 200)
        self.assertEqual(json.loads(raw.decode("utf-8"))["error"]["code"], -32600)

        # Non-object params -> -32602
        status, _, raw = self._request("POST", "/mcp", {"jsonrpc": "2.0", "id": 1, "method": "tools/list", "params": ["bad"]})
        self.assertEqual(status, 200)
        self.assertEqual(json.loads(raw.decode("utf-8"))["error"]["code"], -32602)

        # Oversized Content-Length -> 413
        status, _, _ = self._request("POST", "/mcp", raw_headers=[("Content-Length", str(server.MAX_BODY + 1))])
        self.assertEqual(status, 413)

        # Non-integer & negative Content-Length -> 400
        for bad_len in ("not-a-number", "-5"):
            status, _, _ = self._request("POST", "/mcp", raw_headers=[("Content-Length", bad_len)])
            self.assertEqual(status, 400, f"Content-Length={bad_len!r} should return 400")

    def test_structured_tool_logs_never_leak_api_key(self):
        secret_key = "lt_super_secret_do_not_log_999"
        buf = io.StringIO()
        spy = FakeLeantimeCall(return_value=[])
        with patch.object(server, "leantime_call", spy), contextlib.redirect_stdout(buf):
            status, _, _ = self._request(
                "POST",
                "/mcp",
                {"jsonrpc": "2.0", "id": 77, "method": "tools/call", "params": {"name": "list_projects", "arguments": {}}},
                headers={"X-API-Key": secret_key},
            )
            self.assertEqual(status, 200)
            # Trigger a validation failure too
            status2, _, _ = self._request(
                "POST",
                "/mcp",
                {"jsonrpc": "2.0", "id": 78, "method": "tools/call", "params": {"name": "list_sprints", "arguments": {"project_id": 0}}},
                headers={"Authorization": f"Bearer {secret_key}"},
            )
            self.assertEqual(status2, 200)

        output = buf.getvalue()
        self.assertNotIn(secret_key, output)
        lines = [json.loads(line) for line in output.strip().splitlines() if line.strip()]
        self.assertEqual(len(lines), 2)
        self.assertEqual(lines[0]["event"], "mcp_tool_call")
        self.assertEqual(lines[0]["tool"], "list_projects")
        self.assertTrue(lines[0]["ok"])
        self.assertIsInstance(lines[0]["duration_ms"], (int, float))
        self.assertEqual(lines[1]["tool"], "list_sprints")
        self.assertFalse(lines[1]["ok"])
        self.assertEqual(lines[1]["error_code"], -32602)


if __name__ == "__main__":
    unittest.main()
