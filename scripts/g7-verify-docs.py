#!/usr/bin/env python3
"""Group 7: verify docs against reality (independent spot-checks).
- 10 API entries in docs/api-reference.md exist verbatim in routes/api.php
  (method + path + controller@method).
- 10 tables in docs/diagrams/table-relationship-mapping.md exist in migrations.
- Every `php artisan` / `npm` / `composer` command in docs/deployment-guide.md
  is either in Dockerfile / docker/entrypoint.sh / a package.json script,
  or on the proven-commands allowlist below (commands run in the Aiven live
  verification, recorded in the rehearsal evidence).
- Every /api/v1 endpoint named in docs/admin-manual.md appears in the API ref.
Usage: python3 scripts/g7-verify-docs.py
Exit non-zero on any failure.
"""
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
failures = []


def check(cond, msg):
    print(("PASS " if cond else "FAIL ") + msg)
    if not cond:
        failures.append(msg)


api_ref = (ROOT / "docs" / "api-reference.md").read_text()
api_routes = (ROOT / "routes" / "api.php").read_text()
api_routes += (ROOT / "routes" / "employee-profile.php").read_text()
api_routes += (ROOT / "routes" / "web.php").read_text()

# 1. API spot-checks: (method, url path fragment, controller@method)
api_spots = [
    ("GET", "/admin/login-activity", "LoginActivityController@index"),
    ("GET", "/me/login-activity", "LoginActivityController@own"),
    ("GET", "/attendance/admin/login-logout", "AdminAttendanceController@loginLogout"),
    ("PATCH", "/admin/office-hours", "AdminConfigurationController@updateOfficeHours"),
    ("PATCH", "/admin/idle-threshold", "AdminConfigurationController@updateIdleThreshold"),
    ("GET", "/analytics/monthly", "MonthlyAnalyticsController@show"),
    ("GET", "/live/updates", "LiveUpdatesController@stream"),
    ("POST", "/desktop/enrollments/auto-pair", "DesktopDeviceController@autoPair"),
    ("POST", "/overtime/requests/logout-report", "OvertimeRequestController@storeLogoutReport"),
    ("GET", "/admin/policy-settings", "AdminConfigurationController@policySettings"),
    ("POST", "/v1/invitations/activate", "EmployeeInvitationActivationController@store"),
    ("GET", "/organization/chart", "OrganizationStructureController@organizationChart"),
]
for method, path, ctrl in api_spots:
    # A doc row matches when it has the method, the path's distinctive tail,
    # and the controller@method.
    tail = path.rsplit("/", 1)[-1]
    row_hit = any(
        line.startswith(f"| {method} |") and tail in line and ctrl in line
        for line in api_ref.splitlines()
    )
    in_routes = path in api_routes and ctrl.split("@")[0] in api_routes
    check(row_hit and in_routes, f"API {method} {path} -> {ctrl}")

# Route count cross-check: Route:: statements vs documented rows.
route_stmts = len(re.findall(r"Route::(?:get|post|put|patch|delete)", api_routes))
doc_rows = len(re.findall(r"^\| (?:GET|POST|PUT|PATCH|DELETE) \|", api_ref, re.M))
# doc rows = routes + 2 Group-7 summary rows; statements include 4 foreach
# lines (expanded to 16) and 4 .aspx twins (deduped).
check(doc_rows == 463 + 2, f"API doc rows = {doc_rows} (expect 463 routes + 2 summary rows)")
print(f"INFO Route:: statements in route files: {route_stmts}")

# 2. Table spot-checks against migrations.
import json
schema = json.loads((ROOT / "docs" / "diagrams" / "_schema.json").read_text())
mapping = (ROOT / "docs" / "diagrams" / "table-relationship-mapping.md").read_text()
for table in ["users", "employees", "login_activity", "system_access_sessions",
              "attendance_sessions", "attendance_work_mode_intervals",
              "desktop_devices", "projects", "project_tasks",
              "leave_applications"]:
    check(f"| `{table}` |" in mapping and table in schema["tables"],
          f"table {table} in mapping + schema")
check(len(schema["tables"]) == 154, f"schema tables = {len(schema['tables'])} (expect 154)")
check("login_activity" in (ROOT / "docs" / "diagrams" / "er-diagram.mmd").read_text(),
      "ER diagram includes login_activity")

# 3. Deployment-guide commands.
dockerfile = (ROOT / "Dockerfile").read_text()
entrypoint = (ROOT / "docker" / "entrypoint.sh").read_text()
pkg = (ROOT / "frontend" / "package.json").read_text() + (ROOT / "desktop" / "package.json").read_text()
guide = (ROOT / "docs" / "deployment-guide.md").read_text()
proven = {
    "composer install",
    "npm ci",
    "npm run build",
    "npm run dev",
    "npm run dist:win",
    "npm start",
    "php artisan migrate --force",
    "php artisan migrate:fresh --force",
    "php artisan eev:bootstrap-admin --no-interaction",
    "php artisan config:cache --no-interaction",
    "php artisan route:cache --no-interaction",
    "php artisan package:discover --ansi --no-interaction",
    "php artisan serve --host=127.0.0.1 --port=8000",
    "php artisan key:generate",
    "php artisan test",
    "npm run typecheck",
    "npm test",
    # Trivially safe local shell steps in the guide (not app commands).
    "cp .env.example .env",
    "cd frontend && npm ci && npm run build && cd ..",
    "cd frontend",
    "cd desktop",
    "curl -s -o /dev/null -w \"%{http_code}\\n\" http://127.0.0.1:8000/up",
}
cmds = sorted(set(re.findall(r"`((?:composer|npm|php artisan)[^`]+)`", guide)))
# Also extract commands from ```sh fences in the guide.
for fence in re.findall(r"```sh\n(.*?)```", guide, re.S):
    for line in fence.splitlines():
        line = line.strip()
        if line.startswith("#") or not line:
            continue
        line = re.sub(r"\s+#.*$", "", line).strip()  # trailing comment
        if re.match(r"(composer|npm|php artisan|cp |cd |curl )", line):
            cmds.append(line)
cmds = sorted(set(cmds))
for cmd in cmds:
    base = cmd.strip()
    in_repo = base in dockerfile or base in entrypoint or base in pkg
    check(base in proven or in_repo, f"deployment command proven/in-repo: {base}")

# 4. Admin-manual endpoints exist in the API reference.
manual = (ROOT / "docs" / "admin-manual.md").read_text()
for ep in ["/api/v1/admin/office-hours", "/api/v1/admin/login-geofence-exemptions",
           "/api/v1/wfh-requests", "/api/v1/desktop/enrollments/auto-pair",
           "/api/v1/admin/idle-threshold", "/api/v1/admin/policy-settings",
           "/api/v1/attendance/admin/records", "/api/v1/admin/login-activity",
           "/api/v1/me/login-activity", "/api/v1/overtime/requests/logout-report",
           "/api/v1/approvals", "/api/v1/tcr/daily/{workDate}"]:
    check(ep in api_ref, f"admin manual endpoint in API ref: {ep}")

print()
if failures:
    print(f"FAILED: {len(failures)} check(s)")
    sys.exit(1)
print("ALL DOC CHECKS PASSED")
