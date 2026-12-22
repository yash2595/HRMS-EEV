# End-to-End QA Audit Report (`qa/e2e-audit`)

> **SUPERSEDED (2026-12-17):** Historical report dated 2026-12-10. Do not use as current QA status; see the v41/v42 release-gate audit.


**Audit Date:** 2026-12-10
**Audited Branch / HEAD:** `qa/e2e-audit` (clean working tree at `2539763` prior to adding this report)
**Environment Used:** Isolated Docker MySQL `8.4` (`eev-qa-mysql` on `127.0.0.1:13319`, database `eev_qa_test`, TLS CA verified), PHP `8.3.37` CLI server (`eev-qa-app` on `127.0.0.1:18000`), Vite `7.3.8` (`http://127.0.0.1:5173`), local in-network mock SMTP sink (`eev-qa-smtp:1025`, zero external mail/network), and Playwright Chromium headless browser.

---

## Phase 1: Architecture, Inventory & Feature Mapping

### Tech Stack
- **Backend (`app/`, `routes/`):** Laravel `^13.0` (`PHP ^8.3`, `ext-bcmath`), Laravel Fortify (Auth + TOTP MFA), Laravel Sanctum (cookie SPA + Bearer desktop tokens), Spatie Laravel Permission (role & permission scoping), `smalot/pdfparser`, Laravel Pint, PHPUnit `12.5.45`.
- **Frontend (`frontend/`):** React `19`, TypeScript `~5.9`, Vite `7.3.8`, TanStack React Query `v5`, React Router `v7`, `pdfjs-dist`, Vitest `4.1.12`, ESLint `9`.
- **Desktop Companion (`desktop/`):** Electron `45` (Node `22.20.0`), local SQLite WAL evidence store (`node:sqlite`), deep-link protocol handler, offline batch sync.
- **Database:** MySQL `8.4` (`150` tables verified in `eev_qa_test`); `phpunit.xml` defaults unit/SQLite runs to `sqlite` `:memory:` while 302 MySQL integration assertions require `ORG_TEST_DB_*` pinned to `127.0.0.1:13318` / `eev_workforce_test` (`tests/TestCase.php`).

### Setup & Run Steps (Clean QA State)
1. Configure `.env` (refer `.env.example` keys: `APP_KEY`, `APP_ENV`, `APP_URL`, `WORKFORCE_BUSINESS_TIMEZONE`, `DB_*`, `MYSQL_ATTR_SSL_CA`, `MAIL_*`, `INVITATION_URL`, `PASSWORD_RECOVERY_URL`, `EEV_DESKTOP_ALLOW_LOOPBACK_HTTP`, `EEV_BOOTSTRAP_ADMIN_*`).
2. `php artisan migrate:fresh --force` (note **BUG-01** on clean MySQL 8.4) and `php artisan db:seed --force`.
3. `php artisan eev:bootstrap-admin` (creates active Admin user, linked `EEV-001` employee, active office/department/designation).
4. Start backend (`php artisan serve --host=0.0.0.0 --port=8000`) and frontend (`cd frontend && EEV_LARAVEL_PROXY_URL=http://127.0.0.1:18000 npm run dev`).

### Roles, Pages & API Scope
- **Roles (`roles` table, 5 total):** `Employee`, `Team Leader`, `Manager`, `HR`, `Admin`.
- **Public UI Routes (`frontend/src/App.tsx`):** `/`, `/activate-invitation`, `/forgot-password`, `/reset-password`.
- **Workspace UI Routes by Role (`frontend/src/App.tsx`):**
  - **Admin:** `/`, `/employees`, `/onboarding`, `/organization`, `/projects`, `/tasks`, `/attendance`, `/finance`, `/approvals`, `/offices`, `/devices`, `/shifts`, `/attendance-reconciliation`, `/permissions`, `/policies`, `/reports`, `/automations`, `/settings`, `/notifications`, `/assistant`
  - **HR:** `/`, `/employees`, `/onboarding`, `/directory`, `/attendance`, `/attendance-reconciliation`, `/leave`, `/performance`, `/salary`, `/assets`, `/exit`, `/import`, `/policies`, `/notices`, `/reports`, `/notifications`, `/assistant`
  - **Manager / Team Leader:** `/`, `/team`, `/projects`, `/tasks`, `/attendance`, `/work-summary`, `/tcr`, `/finance`, `/approvals`, `/leave`, `/wfh`, `/overtime`, `/on-duty`, `/meetings`, `/performance`, `/notifications`, `/assistant`
  - **Employee:** `/`, `/attendance`, `/projects`, `/tasks`, `/meetings`, `/leave`, `/wfh`, `/overtime`, `/on-duty`, `/work-summary`, `/tcr`, `/leave-calendar`, `/policies`, `/assets`, `/salary`, `/profile`, `/security`, `/notifications`, `/assistant`
- **API Route Groups (`routes/api.php`, `routes/web.php`):** Auth/MFA/Recovery (`web.php`), Desktop Companion (`/v1/desktop/*`), AI Assistant (`/v1/ai/*`), Admin Automations & Settings (`/v1/admin/*`), Onboarding & Employee Documents (`/v1/onboarding/*`, `/v1/employees/{id}/documents`), Employees & Lifecycle (`/v1/employees/*`), Attendance / Work-Mode / Corrections / Reconciliation (`/v1/attendance/*`), Shifts & Schedules (`/v1/shifts`, `/v1/work-schedules`), WFH / Official Duty / Overtime (`/v1/wfh-requests`, `/v1/official-duty-requests`, `/v1/overtime/*`), Leave Management (`/v1/leave/*`), Meetings & Calendar, Performance & KPIs, Salary/Incentives/Assets/Exits/Imports/Notices/Holidays, Organization & Projects/Tasks/Finance (`/v1/projects/*`, `/v1/finance/*`, `/v1/project-dashboard/*`).

### Partial / Unimplemented Areas Noted in Repo Docs
As explicitly recorded in `docs/location-shift-policy.md` (`lines 1-3, 13, 44, 74-76`):
- Location/shift/overtime enforcement is marked **partial implementation, not production-ready**: partial interval splitting at shift boundaries (`POLICY_BOUNDARY_CROSSED`), BSSID/SSID & IP/CIDR office evidence, automated 90-day GPS coordinate purge/aggregation, overtime bulk manager review, and administrator-managed versioned policy UI are not implemented.

---

## Phase 2: Build, Lint & Automated Suite Baseline

| Check | Command | Outcome | Evidence Summary |
| --- | --- | --- | --- |
| Backend MySQL Migration | `php artisan migrate:fresh --force` (MySQL 8.4) | **FAIL** | Crashes at `2026_12_08_160000_create_employee_onboarding_submission_history.php:21` with SQLSTATE `42000` (`1059 Identifier name ... is too long`) |
| Backend Pint Lint | `php vendor/bin/pint --test -v` | **FAIL** (`exit 1`) | 542 files scanned, **39 style issues** |
| Backend PHPUnit Suite | `php vendor/bin/phpunit --no-progress` | **FAIL** (`exit 2`) | `Tests: 660, Assertions: 1782, Errors: 3, Failures: 46, Skipped: 302, Risky: 1` (302 MySQL integration tests skipped; 49 failures/errors across SQLite/Unit suites) |
| Frontend ESLint | `cd frontend && npm run lint` | **FAIL** (`exit 1`) | **3 errors, 1 warning** (`AdminAttendancePanel.tsx:69`, `onboarding.ts:703`, `App.tsx:565`) |
| Frontend Typecheck | `cd frontend && npm run typecheck` | **PASS** (`exit 0`) | Zero `tsc --noEmit` errors |
| Frontend Unit Tests | `cd frontend && npm run test` | **PASS** (`exit 0`) | `14` test files passed, `95` tests passed |
| Frontend Prod Build | `cd frontend && npm run build` | **PASS** (`exit 0`) | Built cleanly in `8.54s` (`vite build`) |
| Desktop Companion Suite | `cd desktop && node --test test/*.test.cjs` | **PASS** (`exit 0`) | `61 passed, 0 failed` |

---

## Phase 3: End-to-End Verification Matrix (`Playwright + API + MySQL`)

| Feature / Area | Result | Evidence |
| --- | --- | --- |
| Auth: Unauthenticated `/api/v1/me`, wrong password, SQLi payload | **PASS** | `401`, UI alert `"These credentials do not match our records."`, SQLi rejected (`401`) |
| Auth: Admin login, reload persistence, logout invalidation | **PASS** | Workspace loaded (`Organization overview, QA`), persisted on reload, `/api/v1/me` returned `401` after `.signout-button` |
| Auth: Employee provisioning & `/activate-invitation` UI | **FAIL** (env constraint) / **PASS** (with SMTP) | `APP_ENV=local` + `MAIL_MAILER=array` fails 503 (**BUG-17**); with mock SMTP (`eev-qa-smtp:1025`), 4 users provisioned (`201`) & `/activate-invitation` UI showed `"Account activated"` |
| Auth: `/forgot-password` & `/reset-password` token completion UI | **PASS** | Email token captured from mock SMTP, password reset succeeded (`200`), old password failed, new password logged in cleanly |
| Auth: MFA TOTP challenge UI & Session expiry timeout | **NOT TESTED** | MFA Secret setup/TOTP verification not automated in Playwright run; Login/Session code verified in unit tests |
| Admin Dashboard (`headcount`, `offices`, `attendance`, `projects`, `finance`) | **FAIL** | Headcount (`1 == 1`) & active offices (`2 == 2`) matched DB, **but** `attendance` widget failed silently (`ONLY_FULL_GROUP_BY`, **BUG-08**) and `projects`/`finance` failed once a project existed (`TypeError`, **BUG-02**) |
| Admin Dashboard Finance CSV Export (`/api/v1/admin-dashboard/export`) | **FAIL** | Returned **HTTP 500** (`Undefined array key "table"`, **BUG-03**) when no projects existed, and **503** after project creation due to **BUG-02** |
| Project Finance Reports (`/api/v1/finance/reports`, `/projects/{id}/finance`) | **FAIL** | Returned **HTTP 500** `TypeError` on live API & UI `/finance` page (**BUG-02**) |
| Projects & Member Allocation (`POST /projects`, `POST /projects/{id}/members`, `GET /project-dashboard/team`) | **FAIL** | Project create (`201`) & `/project-dashboard/team` (`200`) passed; allocating members crashed **HTTP 500** `Unknown column 'start_date'` (**BUG-04**); `/project-dashboard/employee` crashed **HTTP 500** `Unknown column 'e.full_name'` (**BUG-05**) |
| Rate Limiting across authenticated mutations | **FAIL** | Multiple unrelated routes returned false **HTTP 429** `Too Many Attempts.` after 10 combined hits (**BUG-07**) |
| Desktop Companion endpoints over Vite proxy (`APP_ENV=local`) | **FAIL** | Every route navigation fired `426 A verified HTTPS connection is required.` on `/api/v1/desktop/devices` & `/presence` (**BUG-10**) |
| Orientation Compliance Report (`/api/v1/onboarding/orientation/compliance`) | **FAIL** | Returned **HTTP 500** `Unknown column 'full_name'` (**BUG-06**) |
| Organization CRUD (Departments, Designations, Geofenced Offices, Teams) | **PASS** | All created (`201`) and persisted in `departments`, `designations`, `offices`, `teams` tables |
| Shifts & Weekly Schedules (Create, populate days 0..6, publish, assign) | **PASS** | Shift & schedule published (`200`) and assigned to employee (`201`) |
| Role Workspaces & RBAC (Admin, HR, Manager, Team Leader, Employee) | **PASS** | Employee blocked (`403`) on `/admin-dashboard`, `/admin/system-settings`, `POST /employees`, `/onboarding/review-queue` and blocked on direct `/settings` URL; Manager blocked (`404`) escalating to Admin workspace; Manager/TL workspace switches succeeded (`200`) |
| Onboarding Gate, Stages & Validation Boundaries | **PASS** | Candidate blocked (`403`) from `/api/v1/dashboard`; Onboarding UI rendered cleanly (desktop & 390px mobile, reload/back survived); Personal info (`200`), Addresses (`200`), 10th Education (`201`), Fresher (`200`), future year/`105%` rejected (`422`), Payroll bank requires `proof_document_id` (`422`) |
| HR Features: Dashboard (`200`), Notices + XSS test (`201`/`200`), Holidays (`201`), Assets register + issue (`201`/`201`), Directory search (`200`) | **PASS** | XSS strings escaped in browser (`window.__xss` stayed falsy across all role pages) |
| Leave Management: Policy check, Opening Balance (`opening-adjustments`), Apply, HR Approve, DB check | **PASS** | Applied (`201`), approved (`200`), MySQL `leave_applications.status = 'approved'` verified |
| WFH & Official Duty Requests | **PASS** | Employee WFH apply (`201`) + cancel (`200`) and Official Duty request (`201`) succeeded |
| Attendance Clock-in / Breaks / Clock-out / Work Summary | **FAIL / PARTIAL** | Clock-in blocked in browser QA with `409 EEV Workforce Desktop is required to clock in` (desktop pairing blocked by **BUG-10**); `/work-summary` triggered console `404` (**BUG-15**) |
| Responsive UI Layout (All 19 Admin, 15 HR, 17 Employee routes + Mobile 390px) | **PASS** | Zero uncaught JS `pageerror` exceptions; `overflow=false` on Admin & Candidate mobile checks |

---

## Phase 4: Bug List (Prioritized by Severity — Review Before Phase 5 Fixes)

### Critical

#### BUG-01 — Fresh MySQL migration fails (`Identifier name too long`) and masks half-created table on re-run
- **Severity:** Critical
- **Steps to Reproduce:**
  1. Point `.env` to a clean MySQL 8.4 database.
  2. Run `php artisan migrate:fresh --force`.
- **Expected:** All migrations succeed cleanly with foreign keys and indexes intact.
- **Actual:** Throws `SQLSTATE[42000]: Syntax error or access violation: 1059 Identifier name 'employee_onboarding_submission_history_employee_onboarding_record_id_foreign' is too long` (76 chars > MySQL 64-char limit). Because MySQL commits `CREATE TABLE` before failing on the `ALTER TABLE` foreign key, `employee_onboarding_submission_history` is left behind without `employee_onboarding_record_id` FK, `reviewed_by_user_id` FK, or its unique/queue indexes; running `php artisan migrate` a second time hits `if (Schema::hasTable(...)) return;` and silently marks the broken table as migrated.
- **Root Cause:** Auto-generated constraint name exceeds 64 characters and `Schema::hasTable` short-circuits recovery on retry.
- **File & Line:** `database/migrations/2026_12_08_160000_create_employee_onboarding_submission_history.php:14-21`

#### BUG-02 — Project Finance Report & Admin Finance Widgets crash with HTTP 500 `TypeError`
- **Severity:** Critical
- **Steps to Reproduce:**
  1. Create a project (`POST /api/v1/projects`).
  2. Navigate to Admin `/finance` (`GET /api/v1/finance/reports`), `GET /api/v1/projects/{id}/finance`, or load `/api/v1/admin-dashboard`.
- **Expected:** Financial report data is returned with HTTP `200`.
- **Actual:** Returns **HTTP 500** (`TypeError: App\Services\Projects\ProjectFinanceService::outstandingReceivablesByProjects(): Return value must be of type array, none returned`) and breaks the Admin Dashboard `projects` / `finance` widgets.
- **Root Cause:** `outstandingReceivablesByProjects()` assigns `$value = DB::table(...)->all();` without a `return $value;` statement.
- **File & Line:** `app/Services/Projects/ProjectFinanceService.php:830-839`

#### BUG-03 — Admin Dashboard Finance CSV Export crashes with HTTP 500 `Undefined array key "table"`
- **Severity:** Critical
- **Steps to Reproduce:**
  1. Sign in as Admin when finance widget availability is `'available'`.
  2. Request `GET /api/v1/admin-dashboard/export`.
- **Expected:** Returns `200` with `text/csv` attachment.
- **Actual:** Throws **HTTP 500** `ErrorException: Undefined array key "table"` (when projects widget wasn't broken by BUG-02; `503` otherwise). Also `AdminDashboardService::dashboard()` attempts `unset($projectData['finance_rows'])` on the outer widget wrapper instead of `$projectData['data']['finance_rows']`.
- **Root Cause:** `AdminDashboardService::widget('finance', ...)` wraps the payload in `['availability' => 'available', 'data' => [...]]`, but `AdminDashboardController::export()` reads `$finance['table']`, `$finance['totals']`, and `$finance['reporting_currency']` instead of `$finance['data'][...]`.
- **File & Line:** `app/Http/Controllers/Api/V1/AdminDashboardController.php:40-44, 53-55, 72-73` and `app/Services/Employees/AdminDashboardService.php:99-100`

#### BUG-04 — Project member allocation crashes with HTTP 500 (`Unknown column 'start_date'`)
- **Severity:** Critical
- **Steps to Reproduce:**
  1. Sign in as Admin/Manager.
  2. Call `POST /api/v1/projects/{project}/members` with a valid `employee_id`, `team_id`, `project_role`, and `effective_from_utc`.
- **Expected:** Member is assigned to the project (`201 Created`).
- **Actual:** Rolls back and returns **HTTP 500** (`SQLSTATE[42S22]: Column not found: 1054 Unknown column 'start_date' in 'where clause'`), completely blocking project member allocation and downstream task assignment.
- **Root Cause:** Queries `leave_applications` using nonexistent columns `start_date` and `end_date` instead of `starts_on` and `ends_on`.
- **File & Line:** `app/Services/Projects/ProjectMembershipService.php:137-142`

#### BUG-05 — Employee Project Dashboard crashes with HTTP 500 (`Unknown column 'e.full_name'`)
- **Severity:** Critical
- **Steps to Reproduce:**
  1. Sign in as an Employee who has a reporting manager or active project membership.
  2. Call `GET /api/v1/project-dashboard/employee` (triggered automatically when visiting Employee `/projects`).
- **Expected:** Returns employee project dashboard JSON (`200`).
- **Actual:** Returns **HTTP 500** (`SQLSTATE[42S22]: Column not found: 1054 Unknown column 'e.full_name' in 'field list'`).
- **Root Cause:** Selects `e.full_name` and `e.official_email` directly from `employees` (`e`) instead of joining `users` (`u.name`, `u.email`).
- **File & Line:** `app/Http/Controllers/Api/V1/ProjectDashboardController.php:75-79, 96-98`

#### BUG-06 — Orientation Compliance Report crashes with HTTP 500 (`Unknown column 'full_name'`)
- **Severity:** Critical
- **Steps to Reproduce:**
  1. Sign in as Admin/HR.
  2. Request `GET /api/v1/onboarding/orientation/compliance`.
- **Expected:** Returns employee orientation completion compliance list (`200`).
- **Actual:** Returns **HTTP 500** (`SQLSTATE[42S22]: Column not found: 1054 Unknown column 'full_name' in 'field list'`).
- **Root Cause:** `Employee::query()->get(['id', 'employee_number', 'full_name', 'official_email'])` selects columns belonging to `users`, not `employees`.
- **File & Line:** `app/Services/Employees/OnboardingOrientationService.php:1098, 1115-1116`

#### BUG-07 — Unprefixed `throttle:X,1` middleware shares one per-user counter across all API endpoints, causing false HTTP 429 lockouts
- **Severity:** Critical
- **Steps to Reproduce:**
  1. Sign in as any user (e.g., Admin provisioning 3 employees, or Employee loading multiple pages calling `/desktop/status` and `/desktop/session-handoffs` within 60 seconds, then clocking in via `POST /api/v1/attendance/work-sessions`).
- **Expected:** Per-endpoint rate limits apply per endpoint without exhausting unrelated mutations.
- **Actual:** First hit to `POST /api/v1/attendance/work-sessions` or 3rd `POST /api/v1/employees` immediately fails with **HTTP 429** (`Too Many Attempts.`).
- **Root Cause:** Almost all routes in `routes/api.php` apply `throttle:10,1`, `throttle:5,1`, `throttle:20,1`, `throttle:30,1`, or `throttle:120,1` without a 3rd parameter `$prefix` or named `RateLimiter`. `ThrottleRequests::resolveRequestSignature()` computes `sha1($user->getAuthIdentifier())` without route URI, HTTP method, or limit value — so every throttled request increments the same global cache key per user, locking out all `throttle:5,1` / `throttle:10,1` endpoints after any 5–10 mixed requests.
- **File & Line:** `routes/api.php:72-820` (specifically lines `72, 110, 140, 241, 347-354, 460-818`); `vendor/laravel/framework/src/Illuminate/Routing/Middleware/ThrottleRequests.php:98, 224-228`

---

### High

#### BUG-08 — Admin Dashboard Attendance Widget fails on MySQL 8.4 (`ONLY_FULL_GROUP_BY`)
- **Severity:** High
- **Steps to Reproduce:**
  1. Sign in as Admin on MySQL 8.4 (`strict => true`).
  2. Request `GET /api/v1/admin-dashboard` (default dashboard load).
- **Expected:** `overview.attendance` returns attendance reconciliation summary counts.
- **Actual:** Query throws `SQLSTATE[42000]: 1055 Expression #1 of SELECT list is not in GROUP BY clause`; `AdminDashboardService::widget()` catches the exception, logs `Admin dashboard widget failed to load. {"widget":"attendance"}`, and returns `availability: "unavailable"`.
- **Root Cause:** `selectRaw("COALESCE(reconciliations.system_status, reconciliations.result_status, 'unreconciled') AS status")->groupBy('status')` violates MySQL 8.4 `ONLY_FULL_GROUP_BY`.
- **File & Line:** `app/Services/Employees/AdminDashboardService.php:159-160`

#### BUG-09 — `AuthenticationApiTest` fails (~40 tests returning HTTP 503) & bypasses `WfhEligibilityResolver`
- **Severity:** High
- **Steps to Reproduce:**
  1. Run `php vendor/bin/phpunit tests/Feature/AuthenticationApiTest.php`.
- **Expected:** Login policy & WFH eligibility tests pass with `200`/`422`/`428`.
- **Actual:** `AuthenticationServiceProvider` catches `QueryException` (`no such table: holidays` / `attendance_policy_decisions` in minimal test schema) inside `try { ... } catch (\Throwable) { abort(503, 'Authentication is temporarily unavailable.'); }`, causing ~40 HTTP `503` failures and 1 Mockery error (`WfhEligibilityResolver::isEligible` called 0 times, plus Risky error/exception handler leak).
- **Root Cause:** Login flow delegates WFH/location/shift check into `AttendancePolicyContextResolver::forLogin()` which queries tables not yet present in `AuthenticationApiTest`'s minimal schema, swallowing all `\Throwable` into HTTP `503`.
- **File & Line:** `app/Providers/AuthenticationServiceProvider.php:155-162`, `app/Services/Attendance/AttendancePolicyContextResolver.php:1-146`

#### BUG-10 — `RequireDesktopTls` rejects proxied/Docker local dev requests with HTTP `426` even when loopback HTTP bypass is enabled
- **Severity:** High
- **Steps to Reproduce:**
  1. Run Laravel backend in Docker (`eev-qa-app`) behind Vite dev proxy (`http://127.0.0.1:5173`) with `APP_ENV=local` and `EEV_DESKTOP_ALLOW_LOOPBACK_HTTP=true`.
  2. Navigate any Admin/HR/Employee page in browser.
- **Expected:** Local loopback dev requests are permitted on `/api/v1/desktop/devices` and `/presence`.
- **Actual:** Every navigation fails with **HTTP 426** (`A verified HTTPS connection is required.`) and blocks desktop pairing / attendance check-in.
- **Root Cause:** `isExplicitLocalLoopbackReviewRequest()` inspects raw `REMOTE_ADDR`, which inside Docker container bridge networking is the container gateway (`172.x.x.x`), not `127.0.0.1`.
- **File & Line:** `app/Http/Middleware/RequireDesktopTls.php:21-40`

#### BUG-11 — `TcrAttendanceEvidenceReader` selects missing column (`submitted_at_utc`) on minimal schema & `AttendanceReconciliationService` lacks schema guards
- **Severity:** High
- **Steps to Reproduce:**
  1. Run `php vendor/bin/phpunit tests/Feature/SystemWorkDesktopEnforcementTest.php tests/Feature/AdminAttendanceVisibilityTest.php`.
- **Expected:** Tests pass cleanly.
- **Actual:** `SystemWorkDesktopEnforcementTest` fails with `ErrorException: Undefined property: stdClass::$submitted_at_utc` (`TcrAttendanceEvidenceReader.php:37`) when test/legacy `daily_tcr_reports` rows omit `submitted_at_utc`, plus `SQLSTATE[HY000]: no such table: holidays` (line `534`) and `no such table: attendance_reconciliation_rule_sets` (`AdminAttendanceVisibilityTest`, `AttendanceReconciliationService.php:159`).
- **Root Cause:** Direct property read `$report->submitted_at_utc` without null-safe fallback / schema alignment, and reconciliation queries assuming tables missing in feature test harnesses.
- **File & Line:** `app/Services/Attendance/TcrAttendanceEvidenceReader.php:23, 37`, `app/Services/Attendance/AttendanceReconciliationService.php:158-159`

#### BUG-12 — `EmployeeEducationRecordResource` leaks internal document IDs and breaks API contract test
- **Severity:** High
- **Steps to Reproduce:**
  1. Run `php vendor/bin/phpunit tests/Unit/EmployeeEducationRecordApiTest.php`.
- **Expected:** Resource excludes `certificate_document_id` and `marksheet_document_id` per contract (`test_resource_excludes_document_and_owner_identifiers`).
- **Actual:** Unit test fails at `EmployeeEducationRecordApiTest.php:147`; resource outputs `'certificate_document_id'`, `'marksheet_document_id'`, `'score_max'`, `'specialization'`, `'qualification_status'`.
- **Root Cause:** Resource was updated with extra fields and raw internal document IDs without updating the contract/test or separating employee-safe metadata from internal IDs.
- **File & Line:** `app/Http/Resources/Employees/EmployeeEducationRecordResource.php:24-29`, `tests/Unit/EmployeeEducationRecordApiTest.php:147`

---

### Medium

#### BUG-13 — `DailyTcrEvidenceCalculator` defaults missing `policy_countable` to `false`, zeroing out `system_active_seconds`
- **Severity:** Medium
- **Steps to Reproduce:**
  1. Run `php vendor/bin/phpunit tests/Unit/DailyTcrEvidenceCalculatorTest.php`.
- **Expected:** `system_active_seconds` equals `900`.
- **Actual:** Fails asserting `0 === 900` (`DailyTcrEvidenceCalculatorTest.php:52`).
- **Root Cause:** `activityRows()` sets `'policy_countable' => ($row['policy_countable'] ?? false)` and `WorkModeSummaryCalculator` skips intervals where `policy_countable !== true`, breaking callers/tests where desktop rows predate the `policy_countable` key (or requiring unit fixture update).
- **File & Line:** `app/Services/Attendance/DailyTcrEvidenceCalculator.php:269`, `app/Services/Attendance/WorkModeSummaryCalculator.php:43-46, 99`, `tests/Unit/DailyTcrEvidenceCalculatorTest.php:52`

#### BUG-14 — `AttendancePolicyEngineTest` has 2 unit failures (`OUTSIDE_OFFICE` vs `IN_SHIFT_NO_WFH` and `NO_SHIFT_ASSIGNED`)
- **Severity:** Medium
- **Steps to Reproduce:**
  1. Run `php vendor/bin/phpunit tests/Unit/AttendancePolicyEngineTest.php`.
- **Expected:** All policy engine cases pass.
- **Actual:** Line 42 receives `'IN_SHIFT_NO_WFH'` instead of `'OUTSIDE_OFFICE'`; line 95 receives `allowed=true` instead of `false` (`NO_SHIFT_ASSIGNED`).
- **Root Cause:** (a) Test case at line 29 passes `$sessionActive = false` with `$outsideConfirmed = true`, whereas `AttendancePolicyEngine` line 130 requires `$sessionActive === true` to treat outside state as an in-session walk-out; (b) `input()` at line 132 uses `array_replace_recursive()`, so `['shift_instance' => []]` at line 93 retains all default shift keys instead of clearing `shift_instance`.
- **File & Line:** `app/Services/Attendance/AttendancePolicyEngine.php:130-143`, `tests/Unit/AttendancePolicyEngineTest.php:29, 92-95, 132`

#### BUG-15 — Employee `/work-summary` page triggers uncaught HTTP 404 console error before daily attendance record exists
- **Severity:** Medium
- **Steps to Reproduce:**
  1. Log in as an Employee who has not clocked in today.
  2. Navigate to `/work-summary`.
- **Expected:** Clean empty state without unhandled `404 Not FoundHttpException`.
- **Actual:** `GET /api/v1/attendance/me/days/{today}/work-summary` returns HTTP `404` (`No query results for model [App\Models\AttendanceDay]`), producing browser console/network error noise.
- **Root Cause:** Endpoint uses `firstOrFail()` on `AttendanceDay` instead of returning an empty/not-started payload when no day record exists yet.
- **File & Line:** `app/Http/Controllers/Api/V1/AttendanceWorkSummaryController.php:13-18` (and `AttendanceWorkSummaryService::own`)

#### BUG-16 — Frontend ESLint fails with 3 errors and 1 hook warning
- **Severity:** Medium
- **Steps to Reproduce:**
  1. Run `cd frontend && npm run lint`.
- **Expected:** Zero ESLint errors.
- **Actual:** Exits `1` with `react-hooks/set-state-in-effect` error (`setTab(urlTab)` inside `useEffect`), 2 `@typescript-eslint/no-unused-vars` errors (`_personal`, `_documents`), and 1 `react-hooks/exhaustive-deps` warning (missing `user`).
- **Root Cause:** Synchronous `setState` in effect body, unused stub parameters (`onboardingDocumentsComplete` always returns `true`), and incomplete `useEffect` deps.
- **File & Line:** `frontend/src/AdminAttendancePanel.tsx:69`, `frontend/src/onboarding.ts:703`, `frontend/src/App.tsx:565`

#### BUG-17 — `EmployeeInvitationDelivery` blocks `MAIL_MAILER=array` in `APP_ENV=local`, conflicting with `RequireDesktopTls`, and `RbacFoundationTest` expected permission list is stale
- **Severity:** Medium
- **Steps to Reproduce:**
  1. Run app with `APP_ENV=local`, `MAIL_MAILER=array`, and provision an employee (`POST /api/v1/employees`).
  2. Run `php vendor/bin/phpunit tests/Feature/RbacFoundationTest.php`.
- **Expected:** Local/QA provisioning uses configured mail or explicit test override without blocking local workflow; `RbacFoundationTest` matches `DatabaseSeeder`.
- **Actual:** Employee provisioning fails `503` in `APP_ENV=local` when `MAIL_MAILER=array` (`EmployeeInvitationDelivery` allows `array` only when `app()->environment('testing')`), while `RequireDesktopTls` allows loopback HTTP only when `app()->environment('local')`. Separately, `RbacFoundationTest` fails at line 245 because `DatabaseSeeder` now seeds 160 permissions vs 151 in test assertion.
- **Root Cause:** Environment checks disagree between `local` and `testing`, and RBAC test assertion wasn't updated after new attendance/organization permissions were added.
- **File & Line:** `app/Services/Employees/EmployeeInvitationDelivery.php:44`, `app/Http/Middleware/RequireDesktopTls.php:23`, `tests/Feature/RbacFoundationTest.php:245`

---

### Low

#### BUG-18 — Laravel Pint style check fails (39 style issues across 542 files)
- **Severity:** Low
- **Steps to Reproduce:**
  1. Run `php vendor/bin/pint --test`.
- **Expected:** `PASS` with 0 formatting/import order violations.
- **Actual:** Exits `1` with 39 style issues across controllers, services, and tests (e.g., unordered `use` imports, redundant FQN references instead of imported symbols, redundant `()` on constructor calls).
- **Root Cause:** Recent PR changes were committed without running `vendor/bin/pint`.
- **File & Line:** `app/Http/Controllers/Api/V1/AttendanceReconciliationController.php:7-8`, `app/Http/Controllers/Api/V1/LeaveManagementController.php:193`, `app/Http/Controllers/Api/V1/MfaController.php:297-299`, `app/Http/Controllers/Api/V1/ProjectWorkController.php:63` (among 39 issues across 542 files).

---

*Awaiting your approval to begin **Phase 5: Fix & Retest** (fixing BUG-01 through BUG-18 in strict Critical -> High -> Medium -> Low order, one commit per fix, with regression tests).*