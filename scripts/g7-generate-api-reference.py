#!/usr/bin/env python3
"""Group 7: generate docs/api-reference.md from the REAL route files.

Parses routes/api.php, routes/employee-profile.php and routes/web.php.
Every row comes from a Route:: statement in those files — method, path,
controller@method, route name, middleware/throttle. Path params come from
the URL itself; query/body fields are validated inside the listed
controller (or its FormRequest) and are NOT duplicated here, so this
document cannot drift from the code on field lists.
Usage: python3 scripts/g7-generate-api-reference.py
"""
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
OUT = ROOT / "docs" / "api-reference.md"

STATEMENT_RE = re.compile(r"Route::(get|post|put|patch|delete|options)\s*\(")
CTRL_RE = re.compile(
    r"(?:\[([A-Za-z0-9_\\\\]+)::class,\s*'([A-Za-z0-9_]+)'\]|([A-Za-z0-9_\\\\]+)::class)"
)
NAME_RE = re.compile(r"->name\(\s*'([^']+)'\s*\)")
THROTTLE_RE = re.compile(r"throttle:([0-9]+,[0-9]+(?:,[^'\"\)\]]+)?)")
URI_RE = re.compile(r"^\s*'([^']+)'")


def short_controller(fqn):
    return fqn.split("\\")[-1] if fqn else "—"


def statements(text):
    """Yield complete Route::...; statements (balanced parens + chains)."""
    for m in STATEMENT_RE.finditer(text):
        start = m.start()
        i = m.end() - 1  # at '('
        depth = 0
        j = i
        while j < len(text):
            ch = text[j]
            if ch == "(":
                depth += 1
            elif ch == ")":
                depth -= 1
                if depth == 0:
                    break
            j += 1
        # Continue through the ->method() chain until the terminating ';'.
        k = text.find(";", j)
        if k == -1:
            continue
        yield text[start:k + 1]


def parse_block(text, path_prefix, group_auth, name_prefix=""):
    routes = []
    for stmt in statements(text):
        m = URI_RE.search(stmt[stmt.index("(") + 1:])
        if not m:
            continue
        uri = m.group(1)
        if "'.$" in stmt:
            # Dynamic path built by a loop (the organization catalog
            # foreach); those rows are added explicitly in main().
            continue
        c = CTRL_RE.search(stmt)
        if not c:
            # Closure route (e.g. GET /activate-invitation serves a Blade
            # view; GET / serves the welcome view). Keep it, marked Closure.
            name = NAME_RE.search(stmt)
            throttle = THROTTLE_RE.search(stmt)
            full = (path_prefix + uri) if path_prefix else uri
            full = "/" + full.lstrip("/")
            params = re.findall(r"\{([A-Za-z0-9_]+)\}", uri)
            routes.append({
                "method": stmt[len("Route::"):stmt.index("(")].upper(),
                "path": full,
                "controller": "Closure (Blade view)",
                "name": name_prefix + (name.group(1) if name else "—"),
                "auth": group_auth,
                "throttle": throttle.group(1) if throttle else "—",
                "params": ", ".join(f"`{p}`" for p in params) or "—",
            })
            continue
        ctrl = c.group(1) or c.group(3) or ""
        action = c.group(2) or "__invoke"
        name = NAME_RE.search(stmt)
        throttle = THROTTLE_RE.search(stmt)
        # First ->middleware(...) in the statement, if any.
        mw = re.search(r"->middleware\(\s*(\[[^\]]*\]|'[^']*'|[A-Za-z0-9_\\\\:]+::class)\s*\)", stmt)
        full = (path_prefix + uri) if path_prefix else uri
        full = "/" + full.lstrip("/")
        params = re.findall(r"\{([A-Za-z0-9_]+)\}", uri)
        routes.append({
            "method": stmt[len("Route::"):stmt.index("(")].upper(),
            "path": full,
            "controller": f"{short_controller(ctrl)}@{action}" if ctrl else "Closure",
            "name": name_prefix + (name.group(1) if name else "—"),
            "auth": group_auth + (f" + {mw.group(1).strip()[:120]}" if mw else ""),
            "throttle": throttle.group(1) if throttle else "—",
            "params": ", ".join(f"`{p}`" for p in params) or "—",
        })
    return routes


def split_api_groups(text):
    """Split routes/api.php into (prefix, auth, body) blocks."""
    first_desktop = text.index("Route::prefix('v1/desktop')")
    second_desktop = text.index("Route::prefix('v1/desktop')", first_desktop + 1)
    main_v1 = text.index("Route::prefix('v1')", second_desktop + 1)
    head = text[:first_desktop]
    tls = text[first_desktop:second_desktop]
    plain_desktop = text[second_desktop:main_v1]
    main = text[main_v1:]
    return [
        ("/api", "public (no auth group)", head),
        ("/api/v1/desktop", "RequireDesktopTls, auth:sanctum, AuthenticateDesktopDevice", tls),
        ("/api/v1/desktop", "auth:sanctum, account.eligible", plain_desktop),
        ("/api/v1", "auth:sanctum, account.eligible, workspace.context", main),
    ]


def main():
    routes = []
    api_text = (ROOT / "routes" / "api.php").read_text()
    for prefix, auth, body in split_api_groups(api_text):
        routes.extend(parse_block(body, prefix, auth))
    # The organization catalog is built by a foreach over 4 resources
    # (routes/api.php:809-818): 4 resources x GET/POST/PATCH/DELETE.
    for resource in ["departments", "designations", "offices", "teams"]:
        routes.extend([
            {"method": "GET", "path": f"/api/v1/organization/{resource}", "controller": "OrganizationCatalogController@index", "name": f"api.v1.organization.{resource}.index", "auth": "auth:sanctum, account.eligible, workspace.context", "throttle": "—", "params": "—"},
            {"method": "POST", "path": f"/api/v1/organization/{resource}", "controller": "OrganizationCatalogController@store", "name": f"api.v1.organization.{resource}.store", "auth": "auth:sanctum, account.eligible, workspace.context + throttle:30,1", "throttle": "30,1", "params": "—"},
            {"method": "PATCH", "path": f"/api/v1/organization/{resource}/{{id}}", "controller": "OrganizationCatalogController@update", "name": f"api.v1.organization.{resource}.update", "auth": "auth:sanctum, account.eligible, workspace.context + throttle:30,1", "throttle": "30,1", "params": "`id`"},
            {"method": "DELETE", "path": f"/api/v1/organization/{resource}/{{id}}", "controller": "OrganizationCatalogController@archive", "name": f"api.v1.organization.{resource}.archive", "auth": "auth:sanctum, account.eligible, workspace.context + throttle:10,1", "throttle": "10,1", "params": "`id`"},
        ])
    # Employee profile routes: loaded inside the /v1 group with prefix
    # employees/{employee} and name prefix api.v1.employees. (see header
    # comment in routes/employee-profile.php).
    prof = (ROOT / "routes" / "employee-profile.php").read_text()
    routes.extend(parse_block(
        prof, "/api/v1/employees/{employee}",
        "auth:sanctum, account.eligible, workspace.context + EnsureEmployeeProfileOwner, throttle:60,1",
        name_prefix="api.v1.employees.",
    ))
    # Web routes: auth + ADMS device routes.
    web = (ROOT / "routes" / "web.php").read_text()
    routes.extend(parse_block(web, "", "web (session)"))
    # Dedup identical (method, path, name) — e.g. the .aspx ADMS twins
    # collapse to one row each; the note below says so.
    seen, uniq = set(), []
    for r in routes:
        k = (r["method"], r["path"], r["name"])
        if k in seen:
            continue
        seen.add(k)
        uniq.append(r)
    routes = uniq
    by_method = {}
    for r in routes:
        by_method.setdefault(r["method"], []).append(r)
    lines = [
        "# API reference",
        "",
        "Generated by `scripts/g7-generate-api-reference.py` from `routes/api.php`,",
        "`routes/employee-profile.php` and `routes/web.php`.",
        "Every row below is a real `Route::` statement in those files (the 16",
        "organization-catalog rows come from the `foreach` at `routes/api.php:809-818`).",
        "ADMS `.aspx` twins (`/iclock/cdata` vs `/iclock/cdata.aspx`, etc.) are",
        "listed once — they map to the same controller method.",
        "",
        "## Conventions",
        "",
        "- Base URL (local rehearsal): `http://127.0.0.1:8000`. Production: the Render",
        "  `APP_URL` (HTTPS). In production the React SPA is served from the same",
        "  origin; in local dev Vite proxies `/api`, `/login`, `/logout`, `/sanctum`",
        "  to `EEV_LARAVEL_PROXY_URL` (default `http://127.0.0.1:8001` — set it to the",
        "  backend port for the demo).",
        "- **Auth** column: the route group's middleware. `auth:sanctum` = Sanctum",
        "  token or same-origin session cookie. `account.eligible` = active +",
        "  verified account, MFA state, single-session check",
        "  (`app/Http/Middleware/EnsureAccountIsEligible.php`). `workspace.context`",
        "  = an active role workspace (Admin / Manager / Team Leader / HR / Employee).",
        "- **Params** lists path params from the URL. Query/body fields are validated",
        "  inside the listed controller (or its FormRequest) and are not duplicated",
        "  here — read the controller for exact field lists.",
        "- `throttle:10,1` = 10 requests per minute.",
        f"- **Total routes documented: {len(routes)}** "
        f"({', '.join(f'{k}: {len(v)}' for k, v in sorted(by_method.items()))}).",
        "",
    ]
    # Ordered route groups with a description each. First match wins;
    # the final catch-all guarantees every parsed route is documented.
    def seg(*names):
        return lambda r: any(r["path"].startswith(f"/api/v1/{name}") for name in names)

    groups = [
        ("Authentication & invitations",
         "Sign-in (with office-hours geofence), MFA challenge, password recovery and invitation activation. Web routes use the session cookie; activation is public but code-gated.",
         lambda r: r["path"] in ("/login", "/logout", "/auth/login-requirements", "/two-factor-challenge", "/forgot-password", "/reset-password", "/activate-invitation") or r["path"].startswith(("/api/v1/invitations", "/api/v1/auth/"))),
        ("Desktop companion",
         "EEV Workforce Electron companion: enrollment/auto-pair, heartbeat, activity-batch sync, credential rotation and task-time control. Device routes require TLS + device token (AuthenticateDesktopDevice); portal-side status/handoff routes use the user session.",
         seg("desktop", "enrollment")),
        ("ADMS biometric device (iclock protocol)",
         "Biometric device push protocol endpoints (cdata/getrequest/devicecmd, .aspx twins deduped). Device-credential authenticated; punches land in biometric_attendance_punches.",
         lambda r: r["path"].startswith(("/iclock", "/cdata", "/getrequest", "/devicecmd"))),
        ("Employee profile (own record, owner-gated)",
         "Per-employee profile sections (personal, education, employment, documents, bank/payroll details) under employees/{employee}; owner-gated by EnsureEmployeeProfileOwner plus workspace context.",
         lambda r: r["path"].startswith("/api/v1/employees/{employee}/")),
        ("Attendance, tracking & work modes",
         "Clock-in/out, breaks, work-mode intervals, activity report + day activity timeline, weekly score, login activity, attendance corrections/reconciliation and admin attendance records. Tracked-time buckets come from WorkModeSummaryCalculator via ProductivityAggregator.",
         seg("attendance")),
        ("Analytics, dashboards & live updates",
         "Monthly/range analytics, team/department comparison, workflow efficiency report + CSV/XLSX/PDF export, admin dashboard (+export) and SSE/WebSocket live updates. Hierarchy-scoped: Admin/HR org, Manager subtree, TL team, Employee self.",
         seg("analytics", "admin-dashboard", "dashboard", "live", "reporting")),
        ("Work tasks & deadline extensions",
         "Asana-style anyone-to-anyone tasks: create/assign, decline rules, comments, progress, and deadline-extension requests (employee -> TL -> assigner/Director routing).",
         seg("work-tasks")),
        ("Projects & project tasks",
         "Project catalog, members, milestones, project tasks/assignments, task-time intervals, project dashboard and project finance (allocations, expenses, invoices, revenue).",
         seg("projects", "project-dashboard")),
        ("TCR (daily + monthly)",
         "Daily TCR reports/entries and the month-end flow: logout reports compile to Excel/PDF, employee submits to TL + Manager + Admin, then locked with TL-approved corrections.",
         seg("tcr")),
        ("Leave, WFH, overtime & official duty",
         "Leave applications/balances/calendar, WFH requests, after-hours overtime requests + logout work reports, official-duty requests and office-hours readout.",
         seg("leave", "wfh-requests", "overtime", "official-duty-requests", "office-hours", "hr")),
        ("Meetings & calendar",
         "Meetings CRUD and the smart calendar (meeting/custom/leave/holiday/task/attendance/overtime sources, personal/team/organization visibility).",
         seg("meetings", "calendar")),
        ("Performance (KPI config + PIP/DAP/CAP/TAP)",
         "KPI templates/cycles/records are configuration only until Director Sir approves KPI rules (no live scoring). Performance records are PIP/DAP/CAP/TAP plans: issue, acknowledge, transition; employees see only their released records.",
         seg("performance")),
        ("Employees, onboarding & lifecycle",
         "Employee directory, invitations, bulk import, onboarding workflow, exits and employee administration outside the owner-gated profile group.",
         seg("employees", "employee-directory", "employee-invitations", "employee-imports", "employee-exits", "onboarding")),
        ("Organization, shifts & schedules",
         "Departments/designations/offices/teams catalog (foreach-generated), org chart, reporting hierarchy, shifts, work schedules and shift assignments. Common shift equals Admin office hours.",
         seg("organization", "shifts", "shift-assignments", "work-schedules")),
        ("Approvals",
         "Central approval queues/decisions across request types (leave, WFH, overtime, corrections, extensions) with hierarchy visibility.",
         seg("approvals")),
        ("Notifications & notices",
         "In-app notifications (idle alerts, approvals, task assignment) and company notices/policies.",
         seg("notifications", "notices")),
        ("Finance, salary & incentives",
         "Finance reports/exports, salary documents and incentives. Finance KPI integration is out of scope until rules are approved.",
         seg("finance", "salary", "incentives")),
        ("Assets",
         "Asset catalog and assignments to employees/offices.",
         seg("assets", "asset-assignments")),
        ("Biometric management",
         "Biometric device registry, credential/ADMS-secret rotation, employee-device mappings and ingestion history (device push itself is the ADMS group above).",
         seg("biometric", "device-ingestion")),
        ("Admin & system configuration",
         "Admin-only configuration: policy settings, office hours, idle threshold, notification rules, location/desktop exemptions, login-activity and system settings. Permission-gated (system.configuration.manage etc.).",
         seg("admin", "login-geofence-exemptions", "desktop-clock-in-exemptions", "recovery-codes")),
        ("Workspace & own account (me)",
         "Signed-in user's workspaces/role switching, own profile/sessions and AI assistant endpoints.",
         seg("me", "ai", "colleagues")),
        ("API v1 \u2014 all other routes",
         "Anything not matched by the groups above (kept so no parsed route is ever dropped from this reference).",
         lambda r: True),
    ]
    used = set()
    for title, description, pred in groups:
        subset = [r for i, r in enumerate(routes) if pred(r) and i not in used]
        if not subset:
            continue
        for i, r in enumerate(routes):
            if pred(r):
                used.add(i)
        lines.append(f"## {title} ({len(subset)} routes)")
        lines.append("")
        lines.append(description)
        lines.append("")
        lines.append("| Method | Path | Controller@method | Route name | Auth / middleware | Throttle | Path params |")
        lines.append("|---|---|---|---|---|---|---|")
        for r in subset:
            lines.append(f"| {r['method']} | `{r['path']}` | `{r['controller']}` | `{r['name']}` | {r['auth']} | {r['throttle']} | {r['params']} |")
        lines.append("")
    lines.append("## New in this build (Group 7)")
    lines.append("")
    lines.append("| Method | Path | Purpose |")
    lines.append("|---|---|---|")
    lines.append("| GET | `/api/v1/admin/login-activity` | Admin/HR list of login/logout events (permission `attendance.history.view.all`). Filters: `from`, `to`, `employee_id`, `user_id`, `event`, `location_result`, `per_page`. |")
    lines.append("| GET | `/api/v1/me/login-activity` | The signed-in user's own login/logout events. Filters: `from`, `to`, `event`, `per_page`. |")
    lines.append("| GET | `/api/v1/analytics/workflow-efficiency` | Task completion (work + project tasks) vs tracked time per employee/team. Filters: `from`, `to` (max 31 days), `employee_id`, `team_id`. Hierarchy-scoped. |")
    lines.append("| GET | `/api/v1/analytics/workflow-efficiency/export` | Same report as CSV/XLSX/PDF (`format` query). |")
    lines.append("| GET | `/api/v1/attendance/me/activity-timeline` | Own day timeline: Gantt segments + exact activity-report bucket totals. Filter: `date`. |")
    lines.append("| GET | `/api/v1/attendance/employees/{employee}/activity-timeline` | Hierarchy-visible employee day timeline. Filter: `date`. |")
    lines.append("")
    OUT.write_text("\n".join(lines))
    print(f"routes: {len(routes)}  wrote {OUT}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
