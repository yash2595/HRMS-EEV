# K03.05B Employment duration — review before implementation

**Status: Revised three-column schema and calendar convention approved on 3 December 2026 and implemented/verified locally. Shared review and deployment remain pending.** The earlier "do as you feel right" was not treated as unrestricted schema approval.

## Sources and decisions

- Business sources: PRD.docx, version 1.1 revised, sections 3.4 and 3.5; EEV_Kush_Master_Development_Handover_Updated.docx, dated 2 December 2026, K03 onboarding rules and engineering standards.
- The PRD requires declared experience years/months, employer dates and employment duration. The handover requires calculation from dates, no double-counting overlaps, draft handling, preservation of history and approval of genuine schema gaps.
- Neither document defines a 30-day reporting month, endpoint inclusion, month-end rounding or aggregation of separated employment stints into years/months.
- The previous draft's 30-day/360-day conversion is withdrawn from the recommendation. It was a proposal only and never became executable code or an enforced rule.
- The previous draft listed four nullable fields. The revised minimum below proposes three. Confirmation time belongs in the existing audit history.

## Approved calculation convention

1. Preserve employee-entered declarations in employees.declared_experience_years and employees.declared_experience_months. Calculations never overwrite them.
2. Use validated date-only joining/last-working dates. The approved endpoint convention is inclusive: internally represent a stint as [joining date, day after last working date). Same-day employment is one day.
3. Count actual calendar days, including leap days. Sort and union valid overlapping or adjacent ranges; sum their actual days. Gaps contribute zero. Preserve every original row and flag overlapping record pairs separately.
4. Calculate per-employer durations dynamically. Re-employment remains separate stints even at the same named company; do not infer employer identity from a matching name.
5. Keep missing/invalid/reversed/future-dated periods visible as issues. Missing end dates remain incomplete drafts, not an assumed "today". Known valid days may be shown as partial; do not label that result complete.
6. Keep professional and internship ranges/totals separate. Do not guess the kind of old records. The sources do not establish a universal internship recognition rule; adding internship time to a company-recognized professional total needs HR approval. Internship documents remain optional unless relevant under approved rules.
7. Calendar presentation/comparison: for each merged continuous range, count complete calendar months using joining-date anniversaries, clamping an anniversary to the target month's final day when necessary. Count the remaining actual days separately. Sum the complete months of separated ranges, express them as years plus months (12 calendar months per year), and report the sum of remainder days separately. Never convert remainder days to 30-day months; the remainder sum may exceed 31 days across separated stints.
8. Compare employee-declared whole months with calculated complete calendar months under this approved convention. Report the signed difference and remainder days for review. Do not automatically reject overlaps/discrepancies or auto-verify documents.
9. Determine latest-employer candidates from complete validated end dates within the agreed record scope, with ties resolved by employee confirmation. Sorting forms cannot alter the candidate set. Confirmation is an employee attestation, not HR verification.

Approved examples:

- 1–28 February 2025: 28 actual days, one complete calendar month.
- 1–29 February 2024: 29 actual days, one complete calendar month.
- Ranges 1–20 January and 15–30 January: 30 unique days, not 36. Six shared days are flagged.
- Stints 1–10 January and 1–10 March: 20 actual days, no gap credit. Their remainder days do not silently become a month.

## Approved schema: three nullable columns

Implemented in one new additive migration on existing tables under the revised approval:

The earlier fourth proposal was employee_onboarding_records.employment_history_confirmed_at_utc, DATETIME(6) NULL DEFAULT NULL. It is now omitted: existing audit_logs.occurred_at_utc can record the confirmation time without another business-data column.

| Table | Column | SQL type | Default | Null | Purpose |
| --- | --- | --- | --- | --- | --- |
| employment_history | experience_kind | ENUM('professional','internship') | NULL | Yes | Distinguish each actual stint. NULL means unclassified, not inferred professional. |
| employee_onboarding_records | latest_employment_history_id | BIGINT UNSIGNED | NULL | Yes | Store the employee's confirmed latest employer for that onboarding version. |
| employee_onboarding_records | employment_history_confirmed_hash | CHAR(64), ASCII, ascii_bin | NULL | Yes | Store the fingerprint of the history/declaration/policy snapshot actually confirmed. |

Implemented constraints and indexes:

- Enum permits only the two named kinds or NULL.
- UNIQUE employment_history_identity_employee_unique on employment_history (id, employee_id). The primary ID already prevents duplicate records; this composite unique key supports the same-employee foreign key.
- INDEX onboarding_latest_employment_employee_index on employee_onboarding_records (latest_employment_history_id, employee_id).
- FOREIGN KEY onboarding_latest_employment_employee_fk from that pair to employment_history (id, employee_id), ON DELETE RESTRICT and ON UPDATE RESTRICT. A confirmation cannot reference another employee's stint.
- CHECK onboarding_employment_confirmation_check: both confirmation columns must be NULL together or present together; a present hash must contain exactly 64 lowercase hexadecimal characters. The application still validates candidate eligibility and current snapshot under locks.
- No database default selecting a latest employer or creating a confirmation.

## Existing-column reuse and dynamic alternatives

| Value | Existing support / reason a new column is or is not needed |
| --- | --- |
| Stint dates, employee identity and stable record IDs | Existing employment_history.joined_on, left_on, employee_id and id are reused. |
| Declared experience | Existing employees.declared_experience_years/months are reused unchanged. |
| Professional vs internship kind | Current history table has no kind. employees.employment_type describes the current job arrangement and cannot classify separate past stints. Company/role text is not reliable evidence. |
| Calculated days, calendar breakdown, overlap/gap/discrepancy flags, latest candidates | Compute dynamically. No totals, duration, overlap, gap or candidate columns. |
| Confirmed latest employer | A date-derived candidate is calculable; the employee's actual selection is not. Current form sort order and submitted_at_utc do not store that selection. |
| Confirmed snapshot hash | The current hash is calculable, but it cannot prove which past snapshot was confirmed unless that confirmed fingerprint is retained. Reuse updated_at is unsafe because review/other changes also update it. A stored hash catches changes made through other shared write paths as well. |
| Confirmation time | Drop the earlier proposed employment_history_confirmed_at_utc column. Existing audit_logs.occurred_at_utc records the confirmation event. Its entity timeline index already supports history retrieval. Submission/review timestamps retain their original meanings. |

Audit records provide history/timestamps; operational authorization and confirmation validity depend on the onboarding row, current database state and server checks, not on an unverified client value or an audit search.

## Existing-record and API impact

- Existing rows receive NULL only; no automatic classification, latest selection, confirmation, declared-total rewrite or historical backfill.
- Preserve employment history, linked evidence, onboarding versions and review decisions. A changed snapshot is reported stale rather than silently editing an earlier HR decision.
- Retain K03.05A route and response fields. Proposed additions are an optional kind input and read-only calculation summary. Add only a narrow owner-only latest-employer confirmation operation.
- Use a server-calculated snapshot in confirmation requests and recompute it after locking. Reject stale or foreign confirmations. Recheck at approved submission/review transitions; do not treat a stored ID alone as readiness.
- Do not retroactively deactivate existing employees or introduce an unapproved mandatory internship/document gate. HR applicability and enforcement rules still require review.
- Last verified baseline is 128 tables / 55 migrations. Approval would add one migration, no table; actual counts must be verified in isolated testing afterward.

## Security, privacy and performance

- Reuse Fortify/Sanctum SPA sessions, CSRF, MFA/account/WFH eligibility, workspace resolution, shared owner-only policies, onboarding service and OrganizationAudit.
- Derive the employee from the actor and scope child lookups. Management roles do not grant cross-employee compensation access.
- Confirmation and mutations lock employee, user, onboarding version and relevant history consistently in one transaction. Record the confirmation audit event in the same transaction.
- Server owns confirmation metadata. Hashes are stale-state checks, not access tokens or proof of genuine documents. Keep raw sensitive payloads and compensation out of audit/logs.
- Reuse indexed employee-history lookups and the existing audit entity timeline index. Union calculation is O(n log n); pairwise overlap reporting is bounded by the approved 100-record onboarding limit. Never truncate rows and claim a complete total.
- No new table, package, authentication flow, duplicate model or parallel approval service.

## Migration and rollback strategy

1. After explicit approval, generate one new Artisan-timestamped migration; never rename/edit applied migrations.
2. Add the nullable kind, parent identity index, nullable confirmation fields, child index, consistency check and same-owner foreign key. Use distinct names above so rollback can target only this change.
3. Verify resolved loopback host, port, schema, account, TLS and grants. Test only with the approved isolated MySQL harness and synthetic data; never Aiven/production.
4. Test existing-record compatibility, enum/check/FK enforcement, up/down/re-up on an expendable isolated schema, invalid dates, leap days, gaps, overlaps, stale confirmation, ownership, audit rollback, concurrent writes and the combined regression suite.
5. MySQL DDL is not assumed to be one transactional operation. Review partial-application recovery and deploy code/schema in a coordinated order.
6. A code rollback should retain the additive schema initially and pause affected submission/review operations if the old code cannot enforce the new requirements.
7. Physical down migration removes only this migration's FK/check/indexes/columns, in dependency order. Once new values exist, dropping those columns loses classification/confirmation evidence; require a reviewed backup/export and explicit authorization first. Do not drop tables or remove history rows.

## Implementation and verification

- Additive Artisan migration: 2026_12_03_154744_add_employment_experience_confirmation_fields.php. Three columns only; no confirmation-time column, totals column, new table or dependency.
- Pure EmploymentExperienceCalculator computes actual-day unions and the approved calendar breakdown.
- Existing onboarding history service/controller/validator/resource and shared submission/review gates are extended. The owner confirms through PUT /api/v1/onboarding/employment-history/latest-employer.
- Latest-employer candidates cover all explicitly classified saved stints; professional candidates are additionally reported separately. Internship recognition remains an HR policy decision; the API does not silently credit internship days to professional experience.
- Synthetic migration down/up/down/up checks succeeded on isolated local TLS MySQL and preserved the existing fixture rows. Normal tests retain restricted DML-only grants.
- Focused K03.05B tests: 28 tests, 247 assertions, passed. Final actual combined run with real ClamAV: 430 tests passed, 5,374 assertions, 0 failures/errors/skips, 5m 48.915s. The schema regression verified 128 tables / 56 migrations.
- PHP syntax, Pint, PowerShell syntax, Composer compatibility, route registration and Git diff checks passed. Exact results and corrected verification issues are recorded in the API handover.
- Earlier K03.01–K03.05A uncommitted work remains preserved on feature/k03-private-documents.
- No K03.06 implementation or production migration is performed here.
