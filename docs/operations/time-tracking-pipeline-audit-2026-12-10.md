# Time-Tracking Pipeline Audit — 2026-12-10

## Scope and evidence boundary

This audit covers the current local worktree on `codex/fix-dashboard-photo-document-type`, HEAD `25dbe731e095f82dddfa2de5123b68db515a36b4`, plus its uncommitted changes. Nothing was committed, pushed, or deployed. Production data was not used for tests.

Evidence in this note is from source inspection, automated tests, and synthetic fixtures. There was no installed Windows device/test employee available for a stopwatch run, no staging Render service, and no authenticated live smoke test. Do not read local test results as proof of production behavior.

## Phase 0 — Current metric definitions

| Metric | Current definition / formula | Notes and evidence |
|---|---|---|
| Elapsed workday | Union of attendance-session intervals bounded by server check-in/check-out (or the server `asOf` time for an open session). The activity summary returns `gross_recorded_seconds`; attendance summary calculates the union in microseconds. | `app/Services/Attendance/WorkModeSummaryCalculator.php:18-84`; `app/Services/Attendance/AttendanceSummaryCalculator.php:18-44,101-124`. This is recorded session time, not scheduled time. |
| Active | Time inside an attendance session and `SYSTEM_WORK` mode where a connected Electron interval is `system_active`. | `WorkModeSummaryCalculator.php:94-108`; companion classifier at `desktop/src/activity-classifier.cjs:3-8`. |
| Idle | Electron reports OS idle time greater than or equal to the server-configured threshold; current default is 300 seconds. It counts only during connected `SYSTEM_WORK`. | `desktop/src/main.cjs:231-263`; `desktop/src/activity-classifier.cjs:3-8`; `config/desktop.php` (`idle_threshold_seconds`). The comparison is inclusive (`>=`). |
| “Productivity” | The companion’s local percentage is `activeSeconds / (activeSeconds + idleSeconds)`, rounded to an integer percent. It excludes offline/unverified time and is an active-input ratio, not a measure of output or work quality. | `desktop/src/activity-store.cjs:171-174`. Do not compare this ratio to a report that uses a different denominator. |
| Inactive | There is no single authoritative `inactive_seconds` metric. The server reports `offline_seconds` and `unknown_or_unverified_seconds`; the companion now shows `unverifiedSeconds`. Locked/suspended/unknown collection closes at the last trusted sample, so the ensuing gap is not fabricated as elapsed work. | `WorkModeSummaryCalculator.php:94-124`; `activity-engine.cjs:45-80`; `DesktopPresenceMetricsCalculator.php:14-50`. “Inactive” needs product definition. |
| Break | Union of break intervals intersected with attendance-session coverage; breaks are removed from net work and never counted as active/idle. | `AttendanceSummaryCalculator.php:46-71,129-143`; `WorkModeSummaryCalculator.php:39-88`. |
| Task time | Separate project/task intervals, started/stopped by server time. It is an allocation overlay within attendance coverage, not an additional disjoint workday bucket. | `app/Services/Projects/EmployeeTaskTimeTrackingService.php:31-63,86-120`; `DailyTcrEvidenceCalculator.php:69-85,164-178`. |
| System vs Non-System | Work-mode intervals label coverage as `SYSTEM_WORK` or declared `NON_SYSTEM_WORK`. System time is further split into active, idle, offline and unknown/unverified; non-system is self-declared and not input-verified. | `WorkModeSummaryCalculator.php:44-108,113-124`. |
| Overtime | Approved overtime minutes multiplied by 60. It is an approval/evidence overlay and is not added to session elapsed seconds. | `WorkModeSummaryCalculator.php:124`; `DailyTcrEvidenceCalculator.php:70-77,183-187`. |

For a complete, non-overlapping workday, the tested partition is:

`gross_recorded_seconds = active + idle + offline + declared_non_system + unknown_or_unverified + break`

Task allocation and approved overtime are overlays and must not be added to this equation. Durations are accumulated at microsecond precision and floored after aggregation; displayed output is integer seconds/minutes. Reported tolerance for real transitions is provisionally one sampler interval (default 2 seconds) per transition. That tolerance has **not** been validated on Windows hardware.

The companion and server do not expose identical summaries: the companion has a local active-input ratio and local sync counters, while `/desktop` presence adds server-side `today_unverified_seconds`; workday/TCR summaries are clipped to server attendance sessions and include mode/break allocations. Cross-surface equivalence is not yet established.

## Pipeline map

1. **Windows sampling:** `desktop/src/main.cjs:231-263` reads Electron `powerMonitor.getSystemIdleTime()` and lock state every 2 seconds by default. The idle threshold is supplied from backend heartbeat config. The value is OS aggregate idle time; the app does not capture key content, screenshots, or file content.
2. **Classification / boundaries:** `desktop/src/activity-classifier.cjs:3-8` classifies `idleSeconds >= threshold` as idle. `desktop/src/activity-engine.cjs:45-130` closes intervals on state changes, screen lock, suspend, unavailable telemetry, authorization expiry, and wall/monotonic clock divergence. Clock changes beyond the configured drift stop at the last trusted sample.
3. **Local durability:** `desktop/src/activity-store.cjs:7-46,54-128` stores local intervals in SQLite with WAL/FULL synchronous commits and a unique client sync id. Restart recovery closes an open interval at the last sampled time, not at restart time.
4. **Offline queue / retries:** `activity-store.cjs:177-238` selects completed pending batches in order and marks accepted rows only after server acknowledgement. `desktop/src/main.cjs:478-520,616-632` caps a submitted batch, retries with bounded backoff, and retains rejected rows for diagnosis.
5. **Server sync:** `routes/api.php:91` exposes only `POST /api/v1/desktop/activity-batches` for activity ingestion. `app/Services/Desktop/DesktopActivitySyncService.php:23-52,54-212,219-275` checks a signed offline authorization lease, employee/device/session/mode ownership, lease and maximum-age boundaries, duplicate UUIDs, payload consistency, and interval overlap before inserting.
6. **Storage / idempotency:** the server stores one row per `(device, client_event_uuid)` with canonical payload hash; conflicting duplicate content is rejected. See `DesktopActivitySyncService.php:111-132,181-207` and the desktop activity table migrations under `database/migrations/`.
7. **Aggregation / display:** attendance and work-mode/TCR paths use `AttendanceSummaryCalculator`, `WorkModeSummaryCalculator`, and `DailyTcrEvidenceCalculator`; desktop presence uses `DesktopPresenceMetricsCalculator` and `DesktopPresenceService`; employee task allocations are read separately. No all-surface raw-SQL comparison was run.

### Time sources, window clipping, and connectivity

Attendance/session start and end are assigned by backend services. The sampler records client wall-clock timestamps and a monotonic sample clock; wall/monotonic divergence stops collection. The server validates client intervals against the signed lease, attendance session, mode, max age and clock-skew limits. It does not independently observe when Windows received input. A changed client clock or locally modified database remains a residual trust risk even though lease bounds and server sessions limit the accepted window.

Wi-Fi/offline, unknown telemetry, lock/suspend, clock-jump, and authorization-expiry paths have local unit coverage, but the real Windows variants have not been run. The server classifies offline and unknown separately rather than counting them as active or idle.

## Proven defects changed in this worktree

| Defect | Evidence and impact | Change | Verification |
|---|---|---|---|
| Local companion summary treated offline/unknown intervals as active or idle. | Four fixture intervals: connected active 30s, connected idle 30s, offline active 60s, unknown idle 60s. Old result: active 90s / idle 90s / unverified 0s. | `desktop/src/activity-store.cjs:142-174` now classifies non-connected time as unverified. Added the Offline / Unverified KPI in `desktop/src/index.html` and `desktop/src/renderer.js`. | `desktop/test/security-and-sync.test.cjs:161-189`; `npm test`: 61 passed, 0 failed, 0 skipped. New expected: active 30s / idle 30s / unverified 120s. |
| Companion rounded every short segment before aggregation. | Three connected active intervals of 1.5s each produced 3s with per-segment flooring. | Sum milliseconds first and floor once per bucket. | `desktop/src/activity-store.cjs:154-174`; test at `desktop/test/security-and-sync.test.cjs:191-210`; new active result 4s. |
| Server presence counted offline activity as idle and had no unverified bucket. | Fixture: connected active 3s, offline idle 10s, connected idle 5s. Old calculation counted 3s active / 15s idle (17% active ratio). | Added `DesktopPresenceMetricsCalculator`; presence now reports 3s active / 5s idle / 10s unverified and active share 38% if calculated over active+idle. | `app/Services/Desktop/DesktopPresenceMetricsCalculator.php:14-50`; `DesktopPresenceService.php:43-99`; `tests/Unit/DesktopPresenceMetricsCalculatorTest.php:10-43`. |
| Attendance summary truncated each interval endpoint to whole seconds before summing, then deducted rounded break minutes. | Sixty separate 0.2s sessions at fractional-second boundaries were previously represented as 60 seconds (1 whole minute); exact sum is 12 seconds (0 whole minutes). A 120s session with a 60.1s break previously left 60s (1 minute); exact remaining work is 59.9s (0 whole minutes). Late arrival 0.9s beyond grace was previously rounded to the grace boundary (0 min); corrected result is 1 minute under the existing ceil-to-minute policy. | `AttendanceSummaryCalculator` now unions intervals and intersects breaks in microseconds, subtracts before flooring, and computes schedule deltas at microsecond precision. | `app/Services/Attendance/AttendanceSummaryCalculator.php:39-81,101-143`; `tests/Unit/AttendanceSummaryCalculatorTest.php:12-78`; targeted test output: 5 passed, 17 assertions. |
| Historical login-location feature fixtures created an employee starting Dec 10 but asked the resolver about Dec 9, so valid historical schedule checks were outside employment. | Full suite initially showed 5 failures and 1 error in six login-location scenarios; the resolver correctly returned off-hours/null for dates before employment. | Corrected only fixture employment dates (and split-test assignment effective date) in `tests/Feature/AuthenticationApiTest.php`; no product policy was loosened. | The six scenarios now pass: 6 tests, 70 assertions. |

## Route / backend guard coverage

| Entry point | Backend guard | Evidence / status |
|---|---|---|
| `POST /api/v1/attendance/work-sessions` (clock-in, both activity modes) | `assertWorkStartAllowed` before and inside the transaction. | `AttendanceService.php:35-59`; `DesktopSessionHandoffService.php:175-225`; `SystemWorkDesktopEnforcementTest.php:622+`. Local feature suite covers denied and allowed cases. |
| `POST /api/v1/attendance/work-sessions/{session}/breaks` | Same device-or-approved-HR-exemption check before and inside transaction. | `AttendanceService.php:254-268`. |
| `POST /api/v1/attendance/work-sessions/{session}/work-mode` | Same guard for both `SYSTEM_WORK` and `NON_SYSTEM_WORK`; server validates requested mode and ignores client status claims. | `WorkModeService.php:44-68`; routes `api.php:389-393`. |
| Task timer start / resume / switch | Controller rejects spoofed desktop fields and checks active browser-bound desktop before calling timer service. Pause/stop do not create new time. | `TaskTimeController.php:31-115`; routes `api.php:94-105,439-454`; `TaskTimerDesktopGuardTest` and enforcement tests. |
| Break end / task pause / task stop | Ends an existing interval; does not create a new attendance/work-mode/task interval. Break resume can create a new mode interval and calls the same backend guard. | `AttendanceService.php:254+`; `WorkModeService.php:385-410`; `TaskTimeController.php:56-83`. |
| WFH / official-duty / overtime endpoints | These create or review requests/approvals, not active attendance or task intervals. Actual work-time creation remains through guarded clock-in/work-mode endpoints. Approved WFH/on-duty must not bypass desktop pairing; only `desktop_clock_in_exemptions` is read by `assertWorkStartAllowed`. | Routes `api.php:292-307,482-490,568-581`; `DesktopSessionHandoffService.php:194-225`. Separate request-creation gating is not applicable to a timer start; confirm if the product intends to prohibit requests until pairing. |
| HR attendance corrections / biometric import | Corrections are reasoned and reviewed; an open check-in correction requires a fresh paired device or approved HR desktop exemption. Biometric ingestion creates a session only with a fresh paired desktop or approved HR exemption. However, an approved correction mutates attendance-session boundaries in place, and biometric punches can close an open session. | Routes `api.php:77,471-477,520-522`; `AttendanceCorrectionService.php:135-229,256-285`; `BiometricAttendanceSessionSyncService.php:27-47,59-86,99-145`; ingestion calls it at `BiometricIngestionService.php:464`. **Pairing is checked for new starts; immutable adjustment/event semantics are not complete.** |

Local direct API-style Laravel feature tests cover unpaired System/Non-System clock-in, stale/revoked/mismatched device conditions, spoofed desktop fields, and zero-row rejection paths. They are not `curl` against a running live service. No live endpoint response is claimed.

Backend denial codes in this branch are `DESKTOP_NOT_PAIRED`, `DESKTOP_NOT_CONNECTED`, `DESKTOP_HEARTBEAT_STALE`, and `DESKTOP_USER_MISMATCH` (`DesktopSessionHandoffService.php:82-194,280-292`). The request’s `desktop_device_id` cannot select another employee’s device; connection readiness is resolved from server-owned device, credential, heartbeat and browser-session state.

## Phase 2 — Synthetic and ground-truth runs

### Synthetic one-hour and eight-hour replay

`tests/Unit/WorkModeSummaryCalculatorTest.php:12-55` builds identical segments per hour and asserts the partition against elapsed time. The test is part of the passing 257-test Unit suite.

| Replay | Elapsed | Active | Idle | Offline | Non-System | Unknown / unverified | Break | Sum | Difference |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| 1 hour | 3,600s | 900s | 480s | 300s | 1,200s | 420s | 300s | 3,600s | 0s |
| 8 hours | 28,800s | 7,200s | 3,840s | 2,400s | 9,600s | 3,360s | 2,400s | 28,800s | 0s |

This proves the synthetic calculator invariant only. It does not prove Windows sampling accuracy, service scheduling, or cross-surface equality.

### Windows stopwatch run — UNVERIFIED

Run on one clean Windows test laptop with a non-production employee and record timestamps from an independent stopwatch. Keep the companion open and paired. Use the backend/server session as the authorized window.

1. Clock in and record the server confirmation timestamp.
2. Perform ordinary mouse and keyboard activity for 5 minutes.
3. Leave keyboard/mouse untouched for at least 6 minutes (cross the configured 300s idle threshold).
4. Start a 2-minute break; end it and perform 1 minute of active work.
5. Run separate variants: lock screen 2 minutes; disconnect Wi-Fi 2 minutes; sleep 2 minutes; terminate companion 90 seconds; change wall clock +10 minutes (test machine only); keyboard-only activity; mouse-only activity; Non-System Work.
6. Clock out. Compare raw accepted intervals, employee dashboard, attendance summary, Work Summary, manager/admin views, exports, and API response. Mark the result outside tolerance if absolute difference is greater than 2 seconds per transition or if any time is counted after the server session ended.

| Variant / metric | Stopwatch expected | Server/local value | Delta | Surfaces checked | Result |
|---|---|---|---:|---|---|
| Active / idle / break baseline | Not run | Not collected | — | None | UNVERIFIED |
| Lock / suspend / Wi-Fi / companion stop | Not run | Not collected | — | None | UNVERIFIED |
| Clock change / keyboard-only / mouse-only | Not run | Not collected | — | None | UNVERIFIED |
| Non-System Work | Not run | Not collected | — | None | UNVERIFIED |

## Phase 3 — Integrity and tamper resistance

| Control | Current evidence | Status |
|---|---|---|
| No activity UPDATE/DELETE API route | Only the POST batch sync route exists for activity ingestion (`routes/api.php:91`). | PASS for HTTP routes inspected. |
| ORM mutation guard | `DesktopActivityInterval` throws on Eloquent update/delete (`app/Models/DesktopActivityInterval.php:25-35`). | PASS for Eloquent paths inspected; does not stop direct SQL/bulk query updates. |
| Idempotency | Device/event UUID unique identity; duplicate UUID with matching hash is acknowledged as duplicate, conflicting payload is rejected (`DesktopActivitySyncService.php:111-132,181-207`). | PASS in local tests; no live retry experiment. |
| Authorization lease | HMAC-SHA256 signs lease claims and binds employee/device/browser session/attendance session/mode interval and expiry (`OfflineAuthorizationLease.php:11-64`; sync validation `DesktopActivitySyncService.php:28-50,72-108`). | PASS for lease verification code/tests; lease signature does not sign each event. |
| Event tamper proof | Event `payload_hash` is plain SHA-256. No per-event HMAC, sequence number, or per-session hash chain/recompute command was found. | FAIL against requested standard. A changed row could be rehashed by a privileged DB actor. |
| Database append-only permissions | The observed Aiven app account has SELECT/INSERT/UPDATE/DELETE on `eev_workforce.*`; no table-scoped raw telemetry deny-update/delete grant or database immutability trigger was established. | FAIL against requested standard. Restrict privileges/trigger policy needs DBA-owned rollout. |
| Legitimate correction | Correction request records original/proposed value, actor/reason/review, and audit entry; approved review applies the new time to the attendance session. | PARTIAL: original and audit evidence exist, but a separate immutable adjustment ledger is not authoritative across every report. |
| User-supplied time fields | Employee task start/resume/switch validates event IDs and context server-side; activity sync validates interval bounds and lease. | PARTIAL: tests cover known spoofed fields, but the full direct-API matrix on MySQL/live was not run. |
| Input-simulator detection | Electron reads OS idle duration only; it does not record input content or application/screen. | NOT IMPLEMENTED: cannot detect a mouse jiggler or infer whether active input is meaningful without additional signals. Do not describe the active ratio as productivity. |
| Data-quality labels | Offline/unknown are separated in local/server summaries; a consistent per-session complete/clipped/adjusted quality indicator across every export was not verified. | UNVERIFIED. |

## Phase 4 — Test evidence

Commands and results from this worktree:

```text
php artisan test --filter=AttendanceSummaryCalculatorTest --compact
5 passed, 17 assertions, 0 skipped

php artisan test --testsuite=Unit --compact
257 passed, 850 assertions, 0 skipped (SQLite :memory:)

npm test  (desktop/)
61 passed, 0 failed, 0 skipped, 0 todo

php -d memory_limit=1G vendor/bin/phpunit --filter 'SystemWorkDesktopEnforcementTest|TaskTimerDesktopGuardTest|SafeDesktopPairingMigrationTest' --no-progress
15 passed, 272 assertions

php -d memory_limit=1G vendor/bin/phpunit --no-progress
672 tests, 2,508 assertions, 0 failures, 0 errors, 300 skipped (SQLite :memory:)
```

`phpunit.xml` configures `DB_CONNECTION=sqlite` and `DB_DATABASE=:memory:`. The full suite is therefore not the requested MySQL suite. The 300 skips include isolated-MySQL-only and optional real ClamAV checks (skip sites are in `tests/Feature/*`). A prior saved MySQL 8.0.46 full-suite run failed with `661 tests, 904 assertions, 100 errors, 1 failure, 294 skipped, 1 risky`; its log is `C:\Users\hp\.codex\worktrees\hrms-mysql-test\mysql-full-final-phpunit.log`. It is not acceptable green evidence or engine parity.

The observed Aiven MySQL version was 8.4.11. The app DB account is DML-only and cannot create a separate test schema (Aiven rejected `CREATE DATABASE` with access denied). The production schema was not run through tests. Whether Render uses the same version/connection is UNVERIFIED. Required: DBA provision a disposable isolated MySQL schema and test account with migration privileges, or provide an already isolated connection; never use `eev_workforce` for tests.

## Phase 5 — Surface consistency, live checks, and migration safety

| Acceptance check | Status | Evidence / next proof needed |
|---|---|---|
| Same raw SQL total across 5 employees × 3 dates and employee dashboard / attendance / manager / admin / exports / API | UNVERIFIED | No production-like fixture export or all-surface comparison was run. Prepare synthetic employees × date fixture, raw interval SQL, and exact API/export diffs on isolated MySQL. |
| Clock-out final totals stop and agree on every surface | UNVERIFIED | Unit/session paths exist, but no live clock-out smoke test. |
| Device lost closes after configured max-age + grace, excludes untracked time, records `heartbeat_lost` | PASS in local test harness only | `WorkModeService.php:159-315`; `SystemWorkDesktopEnforcementTest` passed as part of 15/272 targeted tests. Scheduler cadence/live worker not verified. |
| Legacy sessions remain untouched and are available read-only for HR/Admin | PARTIAL | Migration guard/report tests and synthetic local result are documented in `desktop-pairing-rollout.md:22-24,77,86`. No restored production-like copy comparison. Current live report route was previously observed returning 404; branch route is not proven live. |
| Migration `up()` / `down()` and attendance/5.5 totals | PARTIAL | Rollback guard and migration tests pass locally; prior synthetic MySQL 8.0.46 comparison was one fabricated session/day, not production-like. Production totals and Section 5.5 remain unverified. |
| Render build failure root cause and clean-clone build | UNVERIFIED | Render build log was inaccessible; dashboard evidence showed a failed deploy, but the exact root cause is not known. Local foreign-key name fixes passed an isolated MySQL run but cannot be attributed to Render without its log. See `desktop-pairing-rollout.md:7-9,88`. |
| Production queue worker / scheduler / current live commit / authenticated smoke | UNVERIFIED | No staging service; user instructed to keep live UNVERIFIED. No deploy was run. |

## Changes in this worktree

- `desktop/src/activity-store.cjs`, `desktop/src/index.html`, `desktop/src/renderer.js`, `desktop/src/styles.css`: separate offline/unknown duration from active/idle and round aggregate metrics once.
- `desktop/test/security-and-sync.test.cjs`: connectivity classification and fractional-second aggregation regression cases.
- `app/Services/Desktop/DesktopPresenceMetricsCalculator.php`, `app/Services/Desktop/DesktopPresenceService.php`: server presence now separates unverified seconds from active/idle.
- `tests/Unit/DesktopPresenceMetricsCalculatorTest.php`: server-side regression case.
- `app/Services/Attendance/AttendanceSummaryCalculator.php`: exact microsecond union/intersection and net-work subtraction before whole-minute flooring.
- `tests/Unit/AttendanceSummaryCalculatorTest.php`: fractional attendance/break/grace and aggregate-before-floor regression cases.
- `tests/Feature/AuthenticationApiTest.php`: fixtures now place historical employees and assignments within the dates they test; product behavior unchanged.
- Existing uncommitted branch changes also contain pairing enforcement, HR desktop exemptions, legacy-session review/report, activity end-reason persistence, and dashboard fallback work. This audit has not revalidated every unrelated diff in those files.

`git diff --check` passed on the worktree before final report authoring. No migration was added in this audit turn. The existing additive client-end-reason migration has a defensive `down()` that refuses to discard non-null event reasons; its migration test is included in the targeted SQLite suite. Do not roll back by deleting telemetry or audit evidence.

## Needs user / DBA input

1. Confirm the business meaning of “inactive”: recommended terms are **offline** (no verified desktop connectivity) and **unknown/unverified** (no trustworthy classification); neither should be labeled productive or idle.
2. Confirm the 300-second idle default and the 2-second-per-transition measurement tolerance after a Windows stopwatch test.
3. Confirm whether approved manual attendance correction should create a separate adjustment record without mutating the attendance session, even when that changes current downstream totals. Recommended: preserve source row and expose adjustments separately.
4. Define retention/legal archive period for raw telemetry and immutable audit data. Recommended: no destructive cleanup until HR/legal retention is decided.
5. DBA must provide a disposable MySQL test schema/account (same engine/version as production) with migration rights and table-level raw telemetry immutability; no credentials should be sent in chat.
6. To close live evidence: provide an existing staging Render service/URL and a Windows test laptop/test employee, or authorize creation of a staging service. Do not use production for synthetic test data.

## Final status

| Requirement | Status | Evidence |
|---|---|---|
| Metric formulas documented and synthetic 1h/8h partition reconciles | PASS (unit fixture only) | `WorkModeSummaryCalculatorTest.php:12-55`; output shown above. |
| Verified local companion/server/attendance rounding defects corrected | PASS (local tests) | Regression files and measured before/after table above; Unit 257/850 and Electron 61/61. |
| Local pairing guards on clock-in, break, mode, task starts | PASS (SQLite harness only) | Guard coverage table; targeted 15 tests / 272 assertions. |
| Full local SQLite suite has zero failures/errors | PASS | `vendor/bin/phpunit`: 672 tests / 2,508 assertions / 0 failures / 0 errors. |
| Full suite zero skips and production-engine MySQL | FAIL | 300 SQLite skips; prior MySQL 8.0.46 suite failed; isolated MySQL 8.4 test schema unavailable. |
| Live Windows stopwatch and variants | UNVERIFIED | No Windows ground-truth run performed. |
| All UI/API/export totals match raw SQL for 5 × 3 users/dates | UNVERIFIED | Comparison not run. |
| DB-level append-only telemetry and per-session tamper-evident chain | FAIL | DML grants include UPDATE/DELETE; no per-event signature/sequence/hash chain. |
| Separate immutable attendance adjustment ledger | PARTIAL | Current approval flow updates session boundary after retaining a correction/audit record. |
| Render deploy, worker, scheduler, migration/live smoke proof | UNVERIFIED | No staging service and no deploy; prior Render failure log unavailable. |

This worktree is **not production-acceptance complete**. The remaining status is explicit rather than inferred from local green tests.
