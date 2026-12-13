# K03.05A Previous Employer Forms — Schema Proposal

**Status:** Approved and implemented in K03.05A

## Existing schema reviewed

The existing `employment_history` table already stores the approved K03.05A fields: company name/address, dates, designation, department, reporting-manager contacts, annual CTC, monthly CTC and monthly in-hand salary. Each row has a stable primary-key ID, which future employer documents can reference. No extra proposed fields from the K03 assignment are included.

The existing table has no durable form-order field. Ordering by dates is not equivalent to letting the employee reorder draft forms, and re-creating rows to change their IDs could break future document links.

## Proposed minimal additive change

Add one nullable column to the existing `employment_history` table in one new migration:

| Column | Type | Purpose |
| --- | --- | --- |
| `onboarding_sort_order` | Nullable unsigned small integer | Stores each employer form's display order. |

Add a unique constraint on (`employee_id`, `onboarding_sort_order`). MySQL permits multiple null values, so existing rows remain valid and unchanged. Do not create another table, edit an applied migration, replace stable row IDs, or backfill existing employer data.

## Backend behavior after approval

- Add owner-only onboarding APIs to list, add, update, remove and reorder employer records in `employment_history`.
- Use the existing fields only. Keep the currency as the existing INR default. Do not add unapproved prior employee ID, employment type, gross monthly salary, responsibilities, reason for leaving, website or previous HR contact fields.
- Return all records, the declared employer count and remaining slots. Reject a new record once the declared count is reached; final submission and HR approval require the saved row count to equal the declared count.
- Reorder by stable record IDs. Require the submitted IDs to exactly match the authenticated employee's current rows, with no duplicates or foreign IDs. Lock the employee and rows in one transaction, temporarily clear positions, then write consecutive positions. This changes only order and never recreates rows.
- Allow removal and reordering only before the first onboarding submission. After `submitted_at_utc` is set, preserve row identity and order even if HR requests corrections. Future document foreign keys will also prevent deletion of a linked record.
- Keep compensation visible only through the authenticated employee's owner-only onboarding API. Do not add a manager or general HR compensation endpoint.
- Audit field names and record IDs only; do not place salary values or private document details in audit logs.
- Call `OnboardingEmploymentClassificationService::assertDeclaredEmployerCountMatchesRecords()` from both final submission and HR approval. K03.06 must later add its employer-document verification checks to those same gates.

## Verification completed

- Final combined isolated MySQL 8.4.13 suite with real ClamAV enabled: 404 tests passed, 5,155 assertions, 0 failures, 0 errors, 0 skips, in 6m 24.362s.
- Separate targeted run with real local ClamAV enabled: 3 tests, 83 assertions, passed using synthetic files (two scanner test cases plus employer ordering).
- Tests covered count limits and final-submit/HR-review gates, stable IDs, order swaps, duplicate/foreign/missing IDs, draft deletion, post-submission locks, owner-only compensation, strict payload validation and legacy salary read-only behavior.
- Schema regression: 128 tables and 55 migrations; this additive migration creates neither a table nor historical-row updates.
- PHP syntax, Pint, route registration, Composer validation and `git diff --check` passed.
- The MySQL test database was fresh local `eev_workforce_test` with verified TLS and restricted runner grants. No Aiven or production DB was contacted.
- The dedicated two-process concurrency test passed independently (1 test, 12 assertions) and in the final combined run. Competing creates for one declared slot save exactly one row.
- Ordered IDs must be a JSON list. Deletion/reordering remains blocked after any prior submission, even when a later draft version exists.
