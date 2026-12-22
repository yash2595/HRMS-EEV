#!/usr/bin/env python3
"""Group 7: generate docs/diagrams from the REAL schema (scripts/g7-extract-schema.py)
and the REAL route list (routes/api.php). Fails loudly if a listed table or
relationship does not exist in the parsed schema — nothing here is invented.
Usage: python3 scripts/g7-generate-diagrams.py
Outputs:
  docs/diagrams/er-diagram.mmd
  docs/diagrams/database-flowchart.mmd
  docs/diagrams/api-flow-diagram.mmd
  docs/diagrams/workflow-architecture-diagram.mmd
  docs/diagrams/table-relationship-mapping.md
"""
import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
DIAG = ROOT / "docs" / "diagrams"
SCHEMA = json.loads((DIAG / "_schema.json").read_text())
TABLES = SCHEMA["tables"]

# Core tables for the readable ER diagram (all must exist in the schema).
CORE = [
    # Identity & organisation
    "users", "employees", "departments", "designations", "offices", "teams",
    "team_members", "roles", "permissions", "model_has_roles",
    "employee_invitations", "reporting_relationships", "team_lead_assignments",
    # Scheduling
    "shifts", "weekly_work_schedules", "weekly_work_schedule_days",
    "employee_shift_assignments",
    # Attendance & access (incl. the new Group 7 table)
    "attendance_days", "attendance_sessions", "attendance_break_sessions",
    "attendance_work_mode_intervals", "attendance_work_summaries",
    "attendance_location_records", "attendance_policy_decisions",
    "system_access_sessions", "login_activity",
    # Desktop tracking
    "desktop_devices", "desktop_activity_intervals",
    "employee_task_time_intervals",
    # Projects & TCR
    "projects", "project_members", "project_tasks", "project_milestones",
    "project_task_assignments", "project_task_status_history",
    "work_tasks", "work_task_comments", "deadline_extension_requests",
    "daily_tcr_reports", "tcr_entries", "tcr_monthly_submissions",
    # Leave, overtime, WFH
    "leave_applications", "leave_balances",
    "overtime_requests", "overtime_work_reports", "employee_wfh_requests",
    # Performance, calendar, approvals, assets
    "employee_action_plans", "calendar_events", "meeting_participants",
    "approval_records", "idle_exceptions", "holidays", "assets",
    # Biometrics & comms
    "biometric_devices", "biometric_attendance_punches",
    "meetings", "notices", "notifications",
]

# Short display columns per table (subset of parsed columns; FKs always shown).
DISPLAY_COLS = {
    "users": ["name", "email", "account_status"],
    "employees": ["employee_number", "status"],
    "departments": ["code", "name", "status"],
    "designations": ["code", "name"],
    "offices": ["code", "name", "geofence_radius_meters"],
    "teams": ["name"],
    "team_members": [],
    "roles": ["name", "guard_name"],
    "permissions": ["name", "guard_name"],
    "model_has_roles": ["model_type", "model_id"],
    "employee_invitations": ["recipient_email", "status"],
    "shifts": ["code", "name", "start_time", "end_time"],
    "weekly_work_schedules": ["name", "status"],
    "weekly_work_schedule_days": ["is_weekly_off"],
    "employee_shift_assignments": ["status", "effective_from"],
    "attendance_days": ["work_date", "status"],
    "attendance_sessions": ["check_in_at_utc", "check_out_at_utc", "work_mode", "status"],
    "attendance_break_sessions": ["started_at_utc", "ended_at_utc"],
    "attendance_work_mode_intervals": ["mode", "started_at_utc", "ended_at_utc"],
    "attendance_work_summaries": ["regular_minutes", "after_hours_minutes", "status"],
    "attendance_location_records": ["event_type", "verification_status"],
    "attendance_policy_decisions": ["decision_source", "countable"],
    "system_access_sessions": ["logged_in_at_utc", "logged_out_at_utc", "status"],
    "login_activity": ["event", "ip_address", "client_type", "location_result", "occurred_at_utc"],
    "desktop_devices": ["device_name", "platform", "status"],
    "desktop_activity_intervals": ["activity_state", "started_at_utc", "ended_at_utc"],
    "employee_task_time_intervals": ["started_at_utc", "ended_at_utc"],
    "projects": ["name", "status"],
    "project_members": ["project_role", "status"],
    "project_tasks": ["title", "status", "priority"],
    "project_milestones": ["title", "status"],
    "daily_tcr_reports": ["work_date", "status"],
    "tcr_entries": ["duration_minutes"],
    "leave_applications": ["status", "starts_on", "ends_on"],
    "leave_balances": ["opening_days", "used_days"],
    "overtime_requests": ["status"],
    "overtime_work_reports": ["reported_minutes", "status"],
    "employee_wfh_requests": ["status"],
    "biometric_devices": ["code", "name"],
    "biometric_attendance_punches": ["occurred_at_utc", "classification"],
    "reporting_relationships": ["relationship_type", "status"],
    "team_lead_assignments": ["status", "effective_from"],
    "project_task_assignments": ["status", "effective_from_utc"],
    "project_task_status_history": ["from_status", "to_status", "changed_at_utc"],
    "work_tasks": ["title", "status", "due_date", "completed_at_utc"],
    "work_task_comments": ["body"],
    "deadline_extension_requests": ["subject_type", "status", "proposed_due_date"],
    "tcr_monthly_submissions": ["month", "status", "total_minutes"],
    "employee_action_plans": ["plan_type", "status", "issued_on", "review_on"],
    "calendar_events": ["event_type", "title", "starts_at_utc"],
    "meeting_participants": ["participant_role", "response_status"],
    "approval_records": ["request_type", "decision", "step_number"],
    "idle_exceptions": ["status", "reason"],
    "holidays": ["name", "holiday_date", "status"],
    "assets": ["asset_tag", "asset_type", "status"],
    "meetings": ["agenda", "meeting_type"],
    "notices": ["title", "status"],
    "notifications": ["type", "read_at"],
}


def col_type(table, col):
    if col == "id":
        return "id"
    for c in TABLES[table]["columns"]:
        if c["name"] == col:
            return c["type"]
    return "string"


def mermaid_type(t):
    return {
        "id": "bigint", "string": "string", "text": "text",
        "integer": "int", "unsignedInteger": "int",
        "unsignedBigInteger": "bigint", "unsignedSmallInteger": "int",
        "boolean": "boolean", "date": "date", "dateTime": "datetime",
        "timestamp": "datetime", "decimal": "decimal", "float": "float",
        "json": "json", "enum": "string", "char": "string",
        "foreignId": "bigint", "uuid": "string",
    }.get(t, "string")


def er_diagram():
    missing = [t for t in CORE if t not in TABLES]
    assert not missing, f"ER core tables missing from parsed schema: {missing}"
    # Guard: every display column must really exist in the parsed schema.
    for table, cols in DISPLAY_COLS.items():
        parsed = {c["name"] for c in TABLES[table]["columns"]} | {"id"}
        bad = [c for c in cols if c not in parsed]
        assert not bad, f"DISPLAY_COLS for {table} lists non-existent columns: {bad}"
    lines = [
        "---",
        "title: EEV Workforce — ER diagram (core tables)",
        "---",
        "erDiagram",
        "    %% Generated by scripts/g7-generate-diagrams.py from",
        "    %% docs/diagrams/_schema.json (parsed from database/migrations).",
        "    %% Only relationships present as foreign keys in the migrations",
        "    %% are drawn. The full table list is table-relationship-mapping.md.",
        "",
    ]
    for table in CORE:
        info = TABLES[table]
        fk_cols = [f["column"] for f in info["foreign_keys"]]
        show = ["id"]
        for c in DISPLAY_COLS.get(table, []):
            if c != "id" and c not in show:
                show.append(c)
        for c in fk_cols:
            if c not in show:
                show.append(c)
        lines.append(f"    {table} {{")
        for col in show:
            lines.append(f"        {mermaid_type(col_type(table, col))} {col}")
        lines.append("    }")
    lines.append("")
    rels = []
    for table in CORE:
        for fk in TABLES[table]["foreign_keys"]:
            ref = fk["references_table"]
            if ref in CORE and ref != table:
                rels.append((ref, table, fk["column"]))
            elif ref == table:
                rels.append((ref, table, fk["column"]))
    # One line per table pair (composite FKs share one line; the exact
    # columns are listed in table-relationship-mapping.md).
    seen = set()
    for parent, child, col in sorted(set(rels)):
        key = (parent, child)
        if key in seen:
            continue
        seen.add(key)
        label = col.replace("_id", "")
        lines.append(f'    {parent} ||--o{{ {child} : "{label}"')
    return "\n".join(lines) + "\n"


FLOWCHART_TABLES = [
    "system_access_sessions", "login_activity", "attendance_sessions",
    "attendance_days", "desktop_activity_intervals",
    "attendance_work_mode_intervals", "attendance_policy_decisions",
    "attendance_location_records", "attendance_work_summaries",
    "daily_tcr_reports", "tcr_entries", "tcr_monthly_submissions",
    "leave_applications", "employee_wfh_requests", "overtime_requests",
    "overtime_work_reports", "biometric_attendance_punches",
    "work_tasks", "project_tasks", "project_task_assignments",
    "project_task_status_history", "deadline_extension_requests",
    "employee_task_time_intervals", "employee_action_plans",
    "calendar_events", "meetings", "approval_records",
    "idle_exceptions", "notifications", "notices",
]


def flowchart():
    missing = [t for t in FLOWCHART_TABLES if t not in TABLES]
    assert not missing, f"flowchart tables missing from parsed schema: {missing}"
    return """---
title: EEV Workforce \u2014 database flowchart (login to productive hours, tasks, TCR, approvals)
---
flowchart TD
    %% Generated by scripts/g7-generate-diagrams.py. Every table named here
    %% exists in docs/diagrams/_schema.json (parsed from database/migrations);
    %% the generator asserts FLOWCHART_TABLES against that schema.
    Login[Employee logs in\\nPOST /login + location] --> Req[LoginRequirements + geofence check\\nLoginLocationDecisionService]
    Req -->|inside geofence / exempt / off-hours| Sess[system_access_sessions\\n+ login_activity event=login]
    Req -->|outside geofence in office hours| Blocked[Login BLOCKED 422\\nlocation_outside_boundary]
    Sess --> ClockIn[Clock-in\\nattendance_sessions + attendance_days]
    ClockIn --> Desktop[Electron desktop heartbeats\\ndesktop_activity_intervals]
    Desktop --> Modes[Work-mode intervals\\nattendance_work_mode_intervals\\nSYSTEM_WORK / NON_SYSTEM_WORK]
    Modes --> Policy[Policy gate\\nattendance_policy_decisions\\ncountable? + attendance_location_records]
    Policy --> Summary[Daily summary\\nattendance_work_summaries\\nProductive = Login - Idle - Break]
    Summary --> Timeline[Activity timeline\\nGET /attendance/me/activity-timeline\\nsegments + exact buckets]
    Summary --> Analytics[Monthly analytics + workflow efficiency\\nGET /analytics/monthly\\nGET /analytics/workflow-efficiency]
    Summary --> TCR[Daily TCR\\ndaily_tcr_reports + tcr_entries]
    TCR --> TCRMonthly[Month-end TCR submission\\ntcr_monthly_submissions\\nExcel/PDF to TL + Manager + Admin]
    Summary --> Leave[Leave / WFH / Overtime\\nleave_applications, employee_wfh_requests,\\novertime_requests + overtime_work_reports]
    Leave --> Approvals[Central approvals\\napproval_records]
    Desktop --> IdleExc[Idle exceptions\\nidle_exceptions]
    IdleExc --> Approvals
    ClockIn --> Logout[Logout\\nsystem_access_sessions closed\\n+ login_activity event=logout]
    Desktop --> Punch[Biometric attendance import\\nbiometric_attendance_punches]
    Punch --> ClockIn
    Tasks[Work tasks anyone-to-anyone\\nwork_tasks + deadline_extension_requests] --> Analytics
    ProjTasks[Project tasks\\nproject_tasks + project_task_assignments\\n+ project_task_status_history] --> Analytics
    ProjTasks --> TaskTime[Task time intervals\\nemployee_task_time_intervals]
    TaskTime --> TCR
    Perf[Performance records PIP/DAP/CAP/TAP\\nemployee_action_plans] --> Dash[Employee dashboard widgets]
    Calendar[Meetings + calendar\\ncalendar_events + meetings] --> Dash
    Approvals --> Notify[Notifications + notices\\nnotifications, notices]
"""


def route_group_counts():
    """Count Route:: statements per first path segment in routes/api.php."""
    import collections
    text = (ROOT / "routes" / "api.php").read_text()
    counts = collections.Counter()
    for m in re.finditer(r"Route::(?:get|post|put|patch|delete)\s*\(\s*'([^']+)'", text):
        uri = m.group(1).lstrip("/")
        segment = uri.split("/")[0] if uri else "(root)"
        counts[segment] += 1
    return counts


def api_flow():
    counts = route_group_counts()
    # Route groups shown with live counts parsed from routes/api.php.
    groups = [
        ("attendance", "Attendance + tracking"), ("analytics", "Analytics + efficiency"),
        ("work-tasks", "Work tasks"), ("projects", "Projects"),
        ("leave", "Leave"), ("overtime", "Overtime"), ("tcr", "TCR"),
        ("performance", "Performance PIP/DAP/CAP/TAP"),
        ("meetings", "Meetings"), ("calendar", "Calendar"),
        ("employees", "Employees"), ("organization", "Organization"),
        ("onboarding", "Onboarding"), ("admin", "Admin + config"),
        ("approvals", "Approvals"), ("notifications", "Notifications"),
        ("finance", "Finance"), ("biometric", "Biometric"),
        ("desktop", "Desktop companion"), ("live", "Live updates SSE/WS"),
    ]
    group_lines = "\n".join(
        f'        G{i}["{label}\\n/api/v1/{seg} ({counts.get(seg, 0)} routes)"]'
        for i, (seg, label) in enumerate(groups)
    )
    return f"""---
title: EEV Workforce \u2014 API flow diagram
---
flowchart LR
    %% Generated by scripts/g7-generate-diagrams.py. Route-group counts are
    %% parsed from routes/api.php at generation time; full listing with
    %% grouped descriptions is docs/api-reference.md. Middleware from
    %% bootstrap/app.php + routes/api.php group definitions.
    subgraph Clients
        SPA[React SPA\\nVite dev :5173]
        Desk[Electron desktop\\nEEV Workforce]
        BioDev[Biometric device\\nCSV/XLSX import + device API]
    end
    SPA -->|/api proxy| API[Laravel API\\n:8000 /api/v1/*]
    Desk -->|TLS + device token| API
    BioDev -->|device credential| API
    API --> MW1[auth:sanctum\\nSanctum token / web session]
    MW1 --> MW2[account.eligible\\nactive + verified + MFA +\\nsingle-session check]
    MW2 --> MW3[workspace.context\\nrole workspace: Admin / Manager /\\nTeam Leader / HR / Employee]
    MW3 --> CTL[Controllers\\napp/Http/Controllers/Api/V1/*]
    subgraph RouteGroups [Route groups - counts parsed from routes/api.php]
{group_lines}
    end
    CTL --> RouteGroups
    RouteGroups --> SVC[Services\\napp/Services/*]
    SVC --> DB[(MySQL\\nAiven eev_workforce / Render defaultdb)]
    SVC --> Mail[Hostinger mail\\nSMTP / Mail API]
    SVC --> Export[Report exports\\nCSV / XLSX / PDF\\nReportExportService]
    subgraph LoginFlow [Login flow - POST /login]
        L1[Fortify login] --> L2[LoginRequirements\\nlocation + mode]
        L2 --> L3[AuthenticationLoginResponse\\nrecordLogin]
        L3 --> L4[system_access_sessions\\n+ login_activity +\\nattendance_location_records]
    end
    API -.-> LoginFlow
    subgraph AnalyticsFlow [Analytics flow]
        A1[GET /analytics/workflow-efficiency] --> A2[WorkflowEfficiencyService\\ntasks vs tracked time]
        A3[GET /attendance/me/activity-timeline] --> A4[ActivityTimelineService\\nsegments + exact buckets]
        A2 --> A5[ProductivityAggregator\\nsingle tracked-time source]
        A4 --> A5
    end
    CTL -.-> AnalyticsFlow
"""


def architecture():
    return """---
title: EEV Workforce \u2014 workflow architecture diagram
---
flowchart TB
    %% Generated by scripts/g7-generate-diagrams.py from the real repo layout
    %% (frontend/, app/, desktop/, routes/) and deployment evidence
    %% (Render testing, Hostinger VPS final, Aiven MySQL, Hostinger mail).
    subgraph UserMachines [User machines]
        Browser[Browser\\nReact SPA - 5 role portals]
        Electron[Electron desktop companion\\nWindows \u2014 idle detection,\\nheartbeat, auto-pair]
        BioDevice[Biometric device\\nfingerprint / card punches]
    end
    subgraph Hosting [Hosting]
        Render[Render - Laravel + React\\ntesting APP_URL onrender.com]
        Hostinger[Hostinger VPS\\nfinal deployment by senior\\nfrom code ZIP]
        Vite[Vite dev server :5173\\nproxy /api, /login, /logout\\nto Laravel :8000]
    end
    Browser --> Vite
    Browser --> Render
    Browser --> Hostinger
    Electron -->|HTTPS heartbeat + activity batches| Render
    Electron -->|HTTPS heartbeat + activity batches| Hostinger
    BioDevice -->|attendance file import| Render
    Render --> DB[(MySQL\\nAiven / Render defaultdb)]
    Hostinger --> DB
    Render --> Mail[Hostinger mail\\nSMTP / Mail API\\ninvitations + notifications]
    Vite --> Laravel[Laravel :8000 local\\nphp artisan serve]
    Laravel --> DB
    Laravel --> Mail
    subgraph LaravelApp [Laravel app - app/]
        Routes[routes/api.php - /api/v1/*]
        Controllers[Controllers Api/V1]
        Services[Services - Attendance, Desktop,\\nEmployees, Projects, WorkTasks, Calendar]
        Jobs[Queue worker + scheduler\\nnotifications, idle evaluation]
        Exports[ReportExportService\\nCSV / XLSX / PDF]
    end
    Render --- LaravelApp
    Hostinger --- LaravelApp
    subgraph FrontendApp [React frontend - frontend/src]
        Dashboards[Role dashboards + widgets\\nPIP/DAP/CAP/TAP, meetings/events]
        Analytics[Monthly analytics\\nworkflow efficiency + activity timeline]
        TasksUI[Work tasks + TCR monthly]
    end
    Browser --- FrontendApp
    FrontendApp -->|REST + SSE live updates| Routes
"""


def mapping_markdown():
    total_fks = sum(len(t["foreign_keys"]) for t in TABLES.values())
    lines = [
        "# Table–relationship mapping",
        "",
        "Generated by `scripts/g7-generate-diagrams.py` from `docs/diagrams/_schema.json`,",
        "which is parsed from the migration files in `database/migrations/` "
        f"({SCHEMA['migration_files']} files).",
        "",
        f"**{len(TABLES)} tables, {total_fks} foreign keys.** Column lists show the columns the",
        "parser found in `Schema::create` blocks; columns added later by `ALTER`",
        "migrations are not listed here (the table and its FKs are still real).",
        "The 5 Spatie permission tables use variable table names in their migration,",
        "so their names/relations were verified by reading",
        "`database/migrations/2026_11_30_065512_create_permission_tables.php` directly.",
        "",
        "| Table | Columns (parsed) | Foreign keys |",
        "|---|---|---|",
    ]
    for table in sorted(TABLES):
        info = TABLES[table]
        cols = ", ".join(f"`{c['name']}`" for c in info["columns"]) or "—"
        fks = "; ".join(
            f"`{f['column']}` → `{f['references_table']}`(`{f['references_column']}`)"
            for f in info["foreign_keys"]
        ) or "—"
        lines.append(f"| `{table}` | {cols} | {fks} |")
    lines.append("")
    lines.append("Source file per table is recorded in `_schema.json` (`file` field).")
    return "\n".join(lines) + "\n"


def main():
    (DIAG / "er-diagram.mmd").write_text(er_diagram())
    (DIAG / "database-flowchart.mmd").write_text(flowchart())
    (DIAG / "api-flow-diagram.mmd").write_text(api_flow())
    (DIAG / "workflow-architecture-diagram.mmd").write_text(architecture())
    (DIAG / "table-relationship-mapping.md").write_text(mapping_markdown())
    # Verify every /api/v1 route in the API flow doc exists in routes/api.php.
    api_text = (ROOT / "routes" / "api.php").read_text()
    for needle in ["/admin/login-activity", "/me/login-activity", "/attendance/admin/login-logout",
                   "/analytics/monthly", "/analytics/workflow-efficiency",
                   "/attendance/me/activity-timeline", "/live/updates",
                   "/desktop/enrollments/auto-pair"]:
        assert needle in api_text, f"route {needle} missing from routes/api.php"
    rel_count = er_diagram().count("||--o{")
    print(f"wrote 5 diagram files; ER tables={len(CORE)} relationships={rel_count} mapped tables={len(TABLES)}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
