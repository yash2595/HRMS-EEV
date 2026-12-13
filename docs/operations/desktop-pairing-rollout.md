# Desktop pairing rollout and rollback runbook

**Status:** prepared only. No production deployment or environment change was performed.

## Preconditions and evidence to capture

1. Confirm the production database engine and exact version from the Render database/service settings. The final isolated test instance used here is MySQL 8.4.13 over verified TLS; that does **not** establish the Render version or prove engine parity.
2. Confirm the active migration head and deployed web, queue-worker, scheduler, and companion versions. Pairing is currently enforced in code for every new check-in; there is no runtime flag to turn that guard off.
3. The Render deployment list screenshot shows commit `f06267b` failed after 53.7 seconds while `70f2327` was Live. The Render build log itself was not accessible during this review, so the cause and a Render-specific fix remain **UNVERIFIED**. The isolated MySQL migration run independently found (a) a 1059 identifier-too-long failure in the onboarding-history foreign key, and (b) a 1059 failure in the split-shift foreign key. The branch now names those constraints explicitly (`eosh_*` and `wwsds_*`) and a rerun completed those migrations. Do not claim these explain Render's failed build until its log confirms it.
4. Before applying migrations, check `SELECT @@version, @@log_bin, @@log_bin_trust_function_creators`. The isolated MySQL instance with binary logging and `log_bin_trust_function_creators=0` rejected the append-only trigger migration with error 1419 (the test instance was then restarted with this setting enabled). Confirm Render's configured value/privileges before rollout; this local setting change is not applied to Render.

## 1. Back up production data

1. Pause release automation and record the current Render service commit, environment-variable values (in the secret manager only), worker count, and scheduler configuration.
2. Take a Render-managed database backup/snapshot and verify that it is marked complete and restorable.
3. If a logical backup is required for the confirmed MySQL deployment, run `mysqldump --single-transaction --routines --triggers --hex-blob --databases <database>` using the approved secret manager/login path; do not place passwords in shell history. Store the dump encrypted and record its checksum.
4. Restore the backup into an isolated staging database. Never test migration rollback on the only production copy.

## 2. Stage the migration against a copy

1. Do not rely on `DESKTOP_REQUIRE_PAIRING_FOR_CLOCK_IN`; the application ignores that variable and enforces pairing on every new clock-in. Stage with test accounts and valid paired devices before any release.
2. Before migration, export/count `attendance_sessions` and the Section 5.5 reconciliation records. Record row counts, IDs, check-in/check-out timestamps, sources, work mode, statuses, and the existing reconciliation result/status fields. Also record attendance aggregate totals for the relevant date range.
3. Run `php artisan migrate --force` against the isolated restored copy, then repeat the exact exports and aggregate queries. Compare by primary key and fail the release if a source session, reconciliation row, or total changed. Review the new read-only endpoint `/api/v1/attendance/admin/legacy-unpaired-sessions` with an HR/Admin account; confirm employee, check-in time, mode, and `no paired device` are present and that a normal employee receives 403.
4. Exercise `down()` only against a disposable clone with no legacy flags, exemption records/audit records, desktop-bound attendance sessions, or heartbeat-loss data. The migration deliberately refuses rollback when such evidence exists; preserve the tables and roll back application code instead of deleting these records.

## 3. Deploy in compatibility order

1. Confirm the production backup and staging comparison are green. Before release, confirm affected employees have paired devices or approved HR exemptions. `DESKTOP_PAIRING_ENFORCED_AFTER_UTC` and `DESKTOP_PAIRING_EMPLOYEE_ALLOWLIST` scope heartbeat-loss closure; they do not disable clock-in pairing.
2. Apply the migration once through the release command (`php artisan migrate --force`) and verify `php artisan migrate:status` before shifting web traffic.
3. Deploy the web/API code only after staged pairing checks pass. Verify login, paired and unpaired clock-in behavior, the legacy review API authorization, and dashboard endpoints.
4. Restart/roll out queue workers on the same release (`php artisan queue:restart` or the Render worker restart procedure). Verify queue health and notifications.
5. Confirm the scheduler is running the `attendance:close-stale-system-work` command at its configured cadence. Before the configured cutoff or without an enforced session marker, it must leave legacy sessions unchanged.
6. Build/sign and publish the companion only after the API release is healthy. Pair a test machine and verify a fresh heartbeat and the server's `/api/v1/desktop/status` response before enabling enforcement.

## 4. Pairing readiness

There is no supported OFF → test accounts → everyone pairing-guard flag sequence in this revision: `DesktopSessionHandoffService::pairingRequiredForClockIn()` returns `true`. The `DESKTOP_REQUIRE_PAIRING_FOR_CLOCK_IN` variable previously shown in this runbook and `.env.example` was not consumed by the guard and has been removed from the example. Use a staging service and test employees to verify the always-on behavior. Do not treat the heartbeat-closure allowlist as a clock-in allowlist.

## 5. Smoke tests and expected results

1. An unpaired employee is rejected with 409 for **both** work modes and no attendance day/session rows are created.
2. A paired device with stale heartbeat, revoked device, mismatched user, or no active browser session is rejected with the documented code; a paired device with a fresh heartbeat is accepted.
3. A valid approved exemption allows the configured source-specific path; pending, rejected, expired, or revoked exemptions do not.
4. A pre-cutoff or unmarked legacy session remains unchanged by scheduled and on-demand heartbeat-loss checks. Its HR review row is read-only and does not change 5.5 reconciliation or totals.
5. A post-cutoff paired session with a stale heartbeat is closed only after configured max-age plus grace; verify one closure, correct interval boundaries, audit entry, and notification; repeated scheduler runs must not double-close it.
6. Check a user with no manager. Dashboard returns available sections and an unavailable widget notice rather than a blank page; capture server logs if a metrics widget fails.

## 6. Rollback

1. The pairing guard has no runtime-off switch. If paired clock-in blocks legitimate users, roll the web/API, worker, scheduler, and companion services back to their recorded previous compatible versions; do not change migration data or try to disable it with `DESKTOP_REQUIRE_PAIRING_FOR_CLOCK_IN`.
2. Keep the additive migration and its legacy/audit evidence in place; do **not** delete review/audit rows to force a down migration.
3. If the migration failed partway, stop rollout, preserve logs and the backup, inspect `php artisan migrate:status` and schema differences on the staging clone, and restore the backup or apply a reviewed forward repair. Do not blindly rerun DDL on production.
4. Reconcile attendance totals and Section 5.5 against the pre-release export. Re-enable traffic only after the previous release and data comparison are confirmed.

## Synthetic legacy-review response sample

This is a fabricated example, not a production employee or record:

```json
{
  "data": [
    {
      "employee_id": 4102,
      "employee": "Sample Employee",
      "attendance_session_id": 88017,
      "check_in_at_utc": "2026-12-08 03:30:00.000000",
      "mode": "office",
      "reason": "no paired device"
    }
  ],
  "meta": { "current_page": 1, "last_page": 1, "per_page": 50, "total": 1 }
}
```

## Verification run record

- Full application migration command on the isolated loopback MySQL 8.0.46 database completed after enabling `log_bin_trust_function_creators` for that test instance. The split-shift migration completed in about 140 ms after its FK names were shortened. An explicit alias was added to the trigger catalog lookup after the MySQL repeat-`up()` check exposed case-sensitive result-column naming. The final MySQL migration check exercised empty-schema `down()`/`up()`, repeated `up()`, and synthetic source-row/reconciliation comparison; it reported one session before/after, one attendance day before/after, `review_required` before/after, an unchanged session row, and a single `no paired device` review flag. This is synthetic data, not a restored production-like copy.
- SQLite suite after branch fixes: `php vendor/bin/phpunit --no-progress` — `Tests: 661, Assertions: 2403, Skipped: 298`, zero errors/failures. The 298 skips are mostly opt-in MySQL integration cases (including tests requiring the repository's separate MySQL 8.4.13.1 fixture) and real ClamAV integrations.
- **Base comparison (2026-12-10):** detached checkout `25dbe73` was run with its independent Composer autoloader (`php vendor_baseline/bin/phpunit --bootstrap vendor_baseline/autoload.php --no-progress`); reflection confirmed the application and test classes resolved inside that baseline checkout. SQLite result: `646 tests, 1,892 assertions, 1 error, 19 failures, 298 skipped`. This establishes the base-commit SQLite result only; it does not establish a base-commit MySQL result or prove parity with the MySQL 8.4.13 branch run.
- Full suite rerun against the isolated MySQL 8.0.46 database after a narrowly guarded opt-in and fresh migrations. It did not pass: `661 tests, 904 assertions, 100 errors, 1 failure, 294 skipped, 1 risky` (log: `C:\Users\hp\.codex\worktrees\hrms-mysql-test\mysql-full-final-phpunit.log`). Representative errors are MySQL refusing to drop `offices` while `teams` references it and duplicate custom fixture tables such as `employee_onboarding_submission_history`, `policy_documents`, and `users`; these tests rely on SQLite's in-memory/DDL cleanup behavior. A permission seed test also observed a persistent extra `reports.read` permission. This is not valid green MySQL coverage; the test isolation and seed assertions must be made engine-aware before the requested zero-skip/zero-fail target is met.
- **Latest full-MySQL verification status: UNVERIFIED.** The earlier note claiming `662 tests, 8,912 assertions, 0 skips` has no corresponding saved raw log in the available MySQL test workspace, so it is not accepted as evidence. The latest retained MySQL 8.0.46 log is `C:\Users\hp\.codex\worktrees\hrms-mysql-test\mysql-full-final-phpunit.log`; its tail reports `661 tests, 904 assertions, 100 errors, 1 failure, 294 skipped, 1 risky`. It is a failing run and does not meet the acceptance target. The current Aiven app account was also observed without CREATE DATABASE/schema permission, so the production schema was not used for tests.
- **Latest read-only production HTTP check (2026-12-10, Asia/Kolkata):** `GET /` returned `200` at `05:37:46.5046653+05:30`; `GET /api/v1/attendance/admin/legacy-unpaired-sessions` returned `404` at `05:37:48.5135739+05:30`; unauthenticated `GET /api/v1/desktop/status` returned `401` at `05:37:48.8937789+05:30`. The `404` is evidence that the legacy review route from this worktree is not live. Render build logs, authenticated service state, and the exact current live commit remain unverified because the Render dashboard is signed out.

## Current verification limits

- Migration `up()`/`down()` and source-row/reconciliation invariance passed on isolated MySQL 8.0.46 using one synthetic legacy record. There is no production-like restored-copy comparison yet, so production attendance totals and Section 5.5 invariance remain unverified.
- Render's exact database engine/version and trigger privileges have not been verified. The local test server's trigger trust flag was changed only for that isolated instance.
- The previous Render build log was not accessible, so its failed build's root cause is not established. The local FK-name fixes are verified against MySQL 8.0.46 but cannot be attributed to that Render failure without the build log.
- No production migration, queue/scheduler restart, deployment, commit, or push was performed. The branch remains uncommitted at `25dbe731e095f82dddfa2de5123b68db515a36b4`; the user's earlier no-deploy/no-push instruction is being preserved.
- The role dashboard currently reports a top-level retry notice and keeps the page rendered; the dashboard API still returns a monolithic summary payload, so independent server-side retry per metric widget is not yet implemented.
