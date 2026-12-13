# K03.04 Employment Classification — Schema Proposal

**Status:** Approved and implemented in `database/migrations/2026_12_03_170000_add_employment_classification_fields_to_employees.php`

## Why a database change is needed

The current `employees.employment_type` field is created by HR provisioning and represents the employee's job arrangement (for example, full-time). It cannot safely store whether someone is a fresher or experienced. The current `employment_history` table stores company-by-company history, but it has no place for the employee's declared total experience or employer count. The onboarding record has workflow status only and must not be used as a hidden profile-data store.

## Proposed minimal change

One additive migration was added to the existing `employees` table. No applied migration was edited and no table was added.

| Column | Type | Meaning |
| --- | --- | --- |
| `employment_category` | Nullable enum: `fresher`, `experienced` | The employee's onboarding category. |
| `declared_experience_years` | Nullable unsigned small integer | Employee-declared total completed years. |
| `declared_experience_months` | Nullable unsigned tiny integer | Remaining months; valid range 0–11. |
| `previous_employer_count` | Nullable unsigned small integer | Employee-declared number of previous employers. |

The database check also rejects partial Experienced profiles, zero total experience, invalid months, and counts outside the approved 1–100 range. All four columns remain nullable so existing employee rows are not guessed or silently backfilled. `employment_type` is unchanged.

## Implemented backend behavior

- Owner-only GET/PATCH endpoints use the existing Sanctum session, CSRF, MFA, account-eligibility, active-workspace and onboarding edit-state checks.
- Experienced requires years/months/employer count; zero total experience and invalid ranges fail. Fresher rejects experience fields, and switching to fresher clears stored declarations.
- Existing employment rows and all employee documents are preserved on category change. A fresher cannot create or update regular employment-history rows.
- Submission and HR approval recheck the saved classification. Fresher submission is blocked while employer records or pending/verified `employment_proof` documents exist, so changing the category cannot skip that review. After any submission, category changes are locked, including during correction.
- Audit stores category and changed field names only, never experience totals or private document details.
- Input limits are 0–100 years, 0–11 months and 1–100 employers for Experienced.

## Existing data and rollout

Existing employees keep null category/experience fields until they complete onboarding or HR reviews the record. No category will be inferred from `employment_type` or from possibly incomplete employment-history rows. Existing history rows remain untouched. The eventual deployment must apply the additive migration before deploying code that reads these columns.

## Remaining integration dependency

`assertDeclaredEmployerCountMatchesRecords()` is implemented as a transaction-only integration hook. K03.05A and K03.06 must call it from both final submission and HR approval after the per-employer record and verification workflows are ready. Count equality is intentionally not enforced before those modules exist.

See `docs/api/onboarding-employment-classification.md` for the API and current limits.
