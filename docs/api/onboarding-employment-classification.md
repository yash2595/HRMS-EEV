# K03.04 Employment classification

## Endpoints

- `GET /api/v1/onboarding/employment-classification`
- `PATCH /api/v1/onboarding/employment-classification`

The response is `Cache-Control: no-store`. Both endpoints use the shared Sanctum SPA session, CSRF, MFA, account eligibility and active workspace middleware. They operate only on the authenticated employee's own record. Updates are throttled and allowed only while onboarding is draft, in progress or correction required.

Example response:

```json
{
  "data": {
    "employment_category": "experienced",
    "declared_experience_years": 3,
    "declared_experience_months": 2,
    "previous_employer_count": 1,
    "employment_history_count": 1
  }
}
```

## Saving a category

Experienced requires all three declaration fields in the same request:

```json
{
  "employment_category": "experienced",
  "declared_experience_years": 3,
  "declared_experience_months": 2,
  "previous_employer_count": 1
}
```

Years must be 0–100, months 0–11, and employer count 1–100. Years and months cannot both be zero. A Fresher request contains only the category:

```json
{ "employment_category": "fresher" }
```

Unknown or category-incompatible fields are rejected. Switching to Fresher sets the three declaration columns to null. It never deletes employment-history rows or documents. Employees with an existing employer record or pending/verified `employment_proof` cannot submit onboarding as Fresher; they must use Experienced so those items are not skipped. Category changes are locked after the first submission attempt, even if HR later requests corrections.

Existing employee rows remain nullable and are not classified from `employment_type`. That field still represents the job arrangement (such as full-time). Employees with onboarding records must choose a category before profile submission or final submission.

## Employment-history compatibility

The existing self-service employment-history API keeps its original behavior for unclassified employees, including read-only salary fields. After classification, mutations use the owner-only onboarding employer API so the declared count, onboarding state and stable ordering cannot be bypassed. Fresher cannot add or edit employer history; existing rows remain readable and retained. Employees can switch back to Experienced before first submission and continue editing through the onboarding API.

## Submission and verification boundaries

The saved category and conditional fields are rechecked at profile submission, final onboarding submission and HR approval. The database check also rejects partial Experienced values, zero total experience, invalid month values, and out-of-range employer counts.

Actual employer-count equality is enforced by K03.05A at final onboarding submission and HR approval. `OnboardingEmploymentClassificationService::assertDeclaredEmployerCountMatchesRecords()` locks the employee and its history rows, requires an active transaction, and rejects a mismatch. K03.06 still needs to integrate per-employer evidence and verification into these same gates.

K03.05B adds live date/kind completeness and current latest-employer confirmation checks at those final gates. The early profile step still allows employer drafts to be completed afterward. Declared years/months remain separate from calculated experience; overlaps and differences generate review flags rather than silently rewriting declarations or automatically rejecting a confirmed timeline.

Internship evidence is not required unless HR approves that rule. No new authentication or authorization path was introduced.

## K03.04 verification checkpoint

- Focused K03.04 and shared onboarding checks: 19 tests, 108 assertions, passed.
- Full isolated suite: 397 tests, 5,045 assertions, passed in 5m48s; no failures, errors, risky tests or skips were reported.
- Test database: local MySQL 8.4.13 on `127.0.0.1:13318`, schema `eev_workforce_test`, verified TLS and restricted runner grants. The schema contains 128 tables and 54 migrations. No Aiven or production database was contacted.
- Real local ClamAV-enabled document tests were included in the full run.
- PHP syntax, Pint, route registration, Composer manifest/platform checks and `git diff --check` passed.

The later K03.05A migration raises the local migration count to 55. Its current combined results and remaining dependencies are recorded in `onboarding-employment-history.md`.
