# K03.05A/B Previous Employer Forms and Experience

## Endpoints

- `GET /api/v1/onboarding/employment-history`
- `POST /api/v1/onboarding/employment-history`
- `PATCH /api/v1/onboarding/employment-history/{record}`
- `DELETE /api/v1/onboarding/employment-history/{record}`
- `PUT /api/v1/onboarding/employment-history/order`
- `PUT /api/v1/onboarding/employment-history/latest-employer`

These endpoints use the existing Sanctum SPA session, CSRF protection, MFA, account-eligibility and active-workspace middleware. They resolve the employee from the signed-in user and use the shared owner-only profile policy. HR or a manager cannot pass another employee ID to read or edit their history. Responses containing compensation use `Cache-Control: no-store`.

## Creating and editing an employer

An employee must select `experienced` and declare between 1 and 100 previous employers first. The UI label for `previous_employer_count` is **Total Number of Previous Employers**. Each saved record uses the existing `employment_history` row and stable ID. The API accepts only these fields:

`company_name`, `company_address`, `joined_on`, `left_on`, `designation`, `department`, `reporting_manager_name`, `reporting_manager_email`, `reporting_manager_phone`, `last_drawn_annual_ctc`, `last_drawn_monthly_ctc`, and `last_drawn_in_hand_salary`.

For example:

```json
{
  "company_name": "Example Ltd",
  "company_address": "Example address",
  "joined_on": "2020-04-01",
  "left_on": "2023-08-31",
  "designation": "Engineer",
  "department": "Operations",
  "reporting_manager_name": "Example Manager",
  "reporting_manager_email": "manager@example.test",
  "reporting_manager_phone": "+91 9876543210",
  "last_drawn_annual_ctc": 1200000,
  "last_drawn_monthly_ctc": 100000,
  "last_drawn_in_hand_salary": 80000
}
```

`company_name` and `joined_on` are required when creating. Updates accept one or more of the approved fields. K03.05B additionally accepts nullable `experience_kind` (`professional` or `internship`). Drafts may omit kind/end date; final experienced onboarding requires a complete classified timeline. Future dates, unknown fields, invalid date ranges, malformed contacts, negative compensation and values beyond the existing database precision are rejected. The API does not accept prior employee ID, job-arrangement employment type, gross monthly salary, responsibilities, reason for leaving, website, or previous HR contacts.

The list returns all the current employee's rows with `declared_employer_count`, `record_count`, `remaining_slots` and `count_matches`. New rows stop at the declared count. `onboarding_sort_order` is stored in one nullable column on the existing table, protected by a unique employee/order key. Reordering requires a JSON list containing every current record ID exactly once; IDs never change. Deletion and reordering are blocked after any onboarding version has been submitted, including when a later draft exists. Updates remain available in onboarding correction states, consistent with existing profile correction behavior.

Example reorder request:

```json
{ "record_ids": [103, 101, 102] }
```

Validation failures return 422, unauthorized profile/state access returns 403, and foreign or missing child records return 404. Referenced-record deletion conflicts return 409. All writes use the employee row lock and one transaction; audit failure rolls back the write.

## Final submit and HR review

Profile-stage submission checks that the employee selected a valid category but allows the employer forms to be completed afterward. Final onboarding submission and HR approval both lock the employee and history rows in the existing transaction and require the saved row count to equal `previous_employer_count`. Fresher rules continue to preserve existing history and cannot bypass prior employment records.

Audit events record row IDs and changed field names, never company compensation values or document content. The API is owner-only; no manager or general HR compensation endpoint was added. Later K03.06 work still needs to associate and verify employer documents before HR approval.

## Migration

The approved additive migration adds only `onboarding_sort_order` and a unique (`employee_id`, `onboarding_sort_order`) constraint to the existing `employment_history` table. There is no new table, no applied migration edit and no historical data backfill. Migration ownership must be reconciled with the shared branch before deployment.

## Handover and next task

- Local branch: `feature/k03-private-documents`.
- Verified base and fetched `origin/main`: `4a454409c9946b84ee32e18b29312c372c5da745`.
- Canonical remote: `https://github.com/kushB645/Employee-Workflow.git`.
- K03.01–K03.04 work remains preserved in the working tree together with K03.05A. No commit, push or merge was performed for this step.
- K03.05A is backend only. React forms and browser E2E acceptance remain pending.
- K03.05B is implemented under the reviewed schema/convention approval; verification results are recorded below. The next pending employer-document work is K03.06B, subject to review.
- Employer-specific documents and verification remain in K03.06. The existing secure private storage foundation is reused; this step adds no document-link schema.
- Developer 1 joining-date and effective office-assignment coordination items remain in `employee-documents.md`.
- Production deployment still needs its host-specific private storage/scanner setup, definition updates and migration/permission review. Local verification does not deploy those controls.

## K03.05A verification checkpoint

- Final combined isolated MySQL 8.4.13 suite with real ClamAV enabled: **404 tests passed, 5,155 assertions, 0 failures, 0 errors, 0 skips**, in **6m 24.362s**, on PHP 8.3.37 / PHPUnit 12.5.45.
- Separate targeted run with real local ClamAV enabled: 3 tests, 83 assertions, passed (two scanner test cases plus employer ordering). It covered a clean synthetic PDF upload/download, flagged synthetic-file rejection and a synthetic passport photo.
- The schema regression asserted 128 tables and 55 migrations. The migration adds a column/index only; it does not add a table.
- PHP syntax, Pint, route registration, Composer validation and `git diff --check` passed.
- Test database identity: fresh local `eev_workforce_test` on loopback, TLS verified, restricted test grants. No Aiven or production database was contacted.
- These checks used synthetic data. The actual two-process race test passed independently (1 test, 12 assertions) and in the final combined run: two create requests competing for one declared slot produced exactly one saved row and one validation rejection.
- The final run includes malformed order-list rejection and protection of previously submitted history when a later draft version exists.
- Earlier runs exposed order persistence and legacy salary-read-only regressions; both were corrected. The new multi-version test fixture was corrected to respect the existing one-active-onboarding constraint. An earlier scanner-enabled full run returned 503 in two cases; the focused rerun and final scanner-enabled combined run passed. Scanner timeout and fail-closed controls were not relaxed.

## Changed files in this step

- New HTTP controller/resource: `OnboardingEmploymentHistoryController` and `OnboardingEmployeeEmploymentHistoryResource`; they expose the five owner-only endpoints and reuse the existing history response fields.
- New service/validator: `OnboardingEmploymentHistoryService` and `OnboardingEmploymentHistoryValidator`; they coordinate count/state/ownership/order/audit checks and the approved payload.
- Existing `EmployeeEmploymentHistory` model and `EmployeeEmploymentHistoryService`: add the order cast and onboarding-only compensation writes while retaining legacy salary read-only behavior.
- Existing `OnboardingEmploymentClassificationService` and `EmployeeOnboardingService`: enforce declared/saved count equality at final submission and HR approval, while allowing employer forms to follow the early profile step.
- Existing `routes/api.php` and `EnsureAccountIsEligible`: register and allow only the five required onboarding endpoints through the shared middleware.
- New migration `2026_12_03_180000_add_onboarding_sort_order_to_employment_history.php`: approved nullable column plus unique employee/order key.
- New `OnboardingEmploymentHistoryValidatorTest`; extended `EmployeeDocumentStorageTest` and the schema expectation in `AttendanceFoundationTest`.
- Updated this API contract, the employment-classification compatibility notes, and the approved ordering proposal. Earlier K03.01–K03.04 working-tree changes remain preserved.

## K03.05B calculation contract

The existing GET response adds `data.experience`. Existing records/metadata remain available. Each onboarding employer resource additionally returns `experience_kind`.

The versioned convention is `inclusive_calendar_anniversary_v1`, explicitly approved after the PRD/handover review. PRD v1.1 does not itself define a fixed-day month. Joining and last-working dates are inclusive and calculated as UTC date-only ranges with an exclusive end on the following day. The cutoff is the server application's local date, returned as `as_of`.

- `record_durations`: stable row ID, kind, date status, issues and a calculated duration.
- `professional` and `internship`: separate actual days, complete calendar months, years/months, residual days, removed duplicate days and excluded gap days.
- `overlaps`: affected row-ID pairs and shared calendar days; review flags only.
- `is_complete` / `totals_are_partial`: invalid, future, incomplete or unclassified records cannot masquerade as a complete total.
- `declared`: employee-entered years/months, unchanged by calculations.
- `discrepancy`: declared minus calculated complete professional calendar months and the residual-day sum. A whole-month match is labelled `matches_whole_months`, not a claim of exact day-level equivalence.
- `latest_employer_candidates`: greatest validated end date across all saved stints; ties remain candidates. `latest_professional_employer_candidates` reports the professional-only subset independently.
- `snapshot_hash` and `confirmation`: current source fingerprint and `missing`, `current`, `stale` or `not_required` status.

For each merged continuous range, complete calendar months use anniversaries of its first day, clamped to the target month's last day when needed. Actual leftover days are summed separately across gaps; they are never converted to a fixed-length month. Thus 1–28 February 2025 is 28 days/one calendar month, while 1–30 January is 30 residual days/zero complete calendar months. Adjacent ranges merge; gap days never count. Re-employment rows retain their own IDs and are not merged by company name.

Internship duration is reported separately. This does not invent an HR rule granting or refusing internship credit for company-recognized experience or impose internship evidence on freshers.

## K03.05B latest-employer confirmation

Read the latest GET response, then send:

```json
{
  "record_id": 103,
  "snapshot_hash": "<the current 64-character snapshot_hash>"
}
```

Send this to `PUT /api/v1/onboarding/employment-history/latest-employer`. It reuses shared session/CSRF/account/MFA/WFH/workspace checks, owner-only policy and editable onboarding states. It is throttled to 20 requests/minute. A successful response contains the updated experience summary with `confirmation.status=current`.

The server checks the owned row, candidate set, declared record count and complete dates/kinds after locking. Foreign row IDs return 404, malformed/ineligible input returns 422, changed snapshots return 409, and forbidden onboarding states return 403. An invalid selected workspace uses the shared middleware's 409 contract.

The fingerprint includes the convention, employee/onboarding version, declaration, stable IDs, employer names, dates and kinds. Display ordering is excluded. Changes made through any shared write path make the old fingerprint stale when the source values differ. Reconfirming the same ID/hash is idempotent; selecting a different tied candidate creates an audit event.

Final submission and HR approval recheck the live timeline and confirmation in the existing transaction. Overlaps and declared/calculated differences are review flags and do not automatically reject a complete confirmed submission. Confirmation does not verify document authenticity or replace HR review.

No confirmation-time column is added: the existing audit event records its server UTC timestamp. Deleting a never-submitted draft's currently confirmed row withdraws that draft confirmation and deletes the row in one transaction with audit. Submitted history remains protected; other historical references retain restrictive foreign keys.

## K03.05B migration and verification

The approved migration `2026_12_03_154744_add_employment_experience_confirmation_fields.php` adds only the nullable history kind, confirmed latest row ID and confirmed snapshot hash. Existing rows remain NULL. A composite foreign key enforces the same employee; an all-or-none/hash-format check protects confirmation metadata.

Synthetic down/up/down/up verification runs in the guarded provisioning phase of the isolated harness, before the DML-only test runner starts. The harness requires an explicit successful provisioning marker before running tests. No shared/production rollback is performed. Physical rollback of populated new columns loses new classification/confirmation data and requires a reviewed export/backup.

Focused K03.05B verification passed: 28 tests, 247 assertions. It includes actual two-process create-cap and confirmation/date-update races, stale HR approval, foreign IDs, audit rollback and the calculator edge cases. Synthetic migration down/up/down/up checks also passed before the restricted runner started.

PHP syntax for changed files, Pint, PowerShell harness syntax, Composer manifest/platform checks, six registered history routes and Git diff checks passed. No dependencies changed.

Final combined isolated run with real ClamAV enabled: **430 tests passed, 5,374 assertions, 0 failures, 0 errors, 0 skips**, in **5m 48.915s**, on PHP 8.3.37 / PHPUnit 12.5.45. Schema verification passed with **128 tables and 56 migrations**. The earlier 404-test K03.05A checkpoint remains a historical result; independent test totals are not added as integration proof.

The run used fresh local MySQL 8.4.13 at 127.0.0.1:13318, schema eev_workforce_test, verified TLS and restricted eev_test_runner@127.0.0.1 grants. The separately guarded provisioning account performed the synthetic migration round-trip before its credential was removed from the test process. No Aiven or production database was contacted.

An initial synthetic provisioning fixture had a hash-configuration mismatch; it was corrected, and the harness was hardened to require a successful completion marker. A shared-workspace test expectation was aligned to the existing 409 response. The first full run exposed the old model-fillable contract's missing approved kind field; that expectation was updated, passed its six-test unit class, and the final combined run above passed.

K03.05B changes add the calculator, its unit test and the approved migration; extend the existing history service/controller/validator/resource/model, classification gates, shared route allowlist and schema test; and harden the existing isolated-test scripts. No new HR review queue or cross-employee profile API is introduced. Employer-document linkage and K03.06C salary/LOR checklist integration are documented in `docs/api/employee-documents.md`. Browser-based HR review UI and shared migration deployment remain release work.

Local branch remains feature/k03-private-documents, on verified canonical origin/main base 4a454409c9946b84ee32e18b29312c372c5da745. Earlier work remains preserved; no commit, push, merge or production migration was performed. React/browser acceptance, downstream HR review UI, internship recognition policy and reviewed shared migration deployment remain outstanding integration/release items.
