# Employee Dashboard (PRD §4) — Architecture, Widget Catalogue & Runbook

## 1. Findings Report (Pre-Fix Gaps & Privacy Fixes)
1. **Profile gaps (`WorkspaceDashboardService.php:117-122`):** `sections.profile` previously omitted `full_name`, `joining_date`, `probation_status` / `probation_days_left`, `reporting_manager` (name/designation/email), and `photo_url`, as well as `first_login_at_utc` / `last_logout_at_utc` from `system_access_sessions`.
2. **PIP/CAP/DAP/TAP privacy & authz (`PerformanceRecordService.php:21-55`):**
   - Employees calling `GET /api/v1/performance/records` without `?employee_id` received `403` instead of defaulting to their own records.
   - `draft` / unreleased records (`released_to_employee = false`) were not filtered out for self-views, and self-views did not write an audit log entry.
   - Both are now fixed and verified by `EmployeeDashboardComplianceTest`.
3. **Failure isolation & UI state (`EmployeeWorkspace.tsx`):** Added inline Retry controls, `"Last updated"` timestamp, safe object/string handling for `reporting_manager`, `"Awaiting evaluation"` KPI state, and hidden PIP/CAP/DAP/TAP tiles when none are released.

## 2. Widget Catalogue (Source of Truth, Refresh, Authz)
| Widget | Authoritative Endpoint | Refresh Rule | Authorization |
|---|---|---|---|
| Profile & Probation Header | `GET /api/v1/dashboard` (`sections.profile`) | 120s staleTime | `attendance.history.view-own` (`['self']`) |
| Today's Attendance, First/Last Login, Timer | `GET /api/v1/dashboard`, `/api/v1/attendance/me/days`, `/api/v1/attendance/me/task-time/current` | 30–45s while open | `['self']` derived from session |
| Desktop Agent Health & Presence | `GET /api/v1/desktop/presence?per_page=5` | 15s polling | `desktop.presence.view-own` |
| Assigned Projects & Pending Tasks | `GET /api/v1/project-dashboard/employee` | 120s | `projects.view.own` (no budget/cost leaked) |
| Leave Balance | `GET /api/v1/leave/balances` | 120s | Own employee only |
| Upcoming Holidays | `GET /api/v1/hr/holidays?per_page=10` | 300s | Authenticated workspace |
| Notices & Deadlines | `GET /api/v1/notices?per_page=5` | 120s | Authenticated workspace |
| PIP/CAP/DAP/TAP Records | `GET /api/v1/performance/records?per_page=5` | 120s | `['self']`, `released_to_employee = true`, `status != 'draft'`, audited |
| Meetings & Appraisals | `GET /api/v1/meetings` | 120s | Own participant/organizer scope |

## 3. Runbook: Tracing a Dashboard Number
1. **Total Working Hours / Timer:** Compare `sections.task_time_day` + `/api/v1/attendance/me/days` sessions/breaks (IST day boundary).
2. **Probation Status:** Derived from `employees.probation_extended_to ?? employees.probation_ends_on ?? joining_date + 90 days` in `Asia/Kolkata`.
3. **Disciplinary Records Missing:** Confirm `employee_action_plans.status != 'draft'` and `released_to_employee = true`. Check `audit_logs` for `action = 'performance.records_viewed'`.

## 4. PRD §4 Addendum
- **Total Working Hours:** Countable work time from attendance/timer services (excluding breaks and uncredited periods).
- **Probation Status:** Computed as `On probation (N days left)`, `Extended`, or `Confirmed` in IST.
- **Disciplinary Records:** Released-only (`released_to_employee = true`), neutral tone, read-audited, hidden when count is zero.

## 5. Open Decisions (with Recommended Defaults)
1. **Photo updates:** Employee upload with HR approval (recommended).
2. **Working hours tooltip:** Show countable time primary + approved overtime secondary.
3. **PIP/CAP/DAP/TAP release:** Explicit HR release flag required before employee visibility; reads logged.
4. **Manager contact card:** Show official email & designation only (no personal phone).
5. **Probation extension reason:** HR-only by default.
6. **KPI visibility mid-cycle:** Show `"Awaiting evaluation"` until cycle closes.
7. **Live transport:** Polling (15–45s) with `"Last updated"` indicator; SSE/WebSocket optional later.

## 6. Verification Scope
- Automated PHPUnit (`EmployeeDashboardComplianceTest`, `OrientationSegmentValidatorTest`, `OrientationVideoComplianceTest`) and Frontend ESLint + Vitest + Vite production build verified.
- Cross-browser mobile/Safari checks, Lighthouse CI budgets, and 1,000-user load testing remain for staging QA.
