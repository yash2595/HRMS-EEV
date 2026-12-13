# K03.03 Educational qualifications

## Current scope

Reuse educational_records, EmployeeEducationRecord, the existing create/update service
and owner/review-state policies. The approved additive migration is:
database/migrations/2026_12_03_160000_extend_education_onboarding_fields.php.
It adds nullable specialization, qualification_status, score_max and marksheet_document_id.
The marksheet uses a same-employee composite FK to employee_documents, RESTRICT delete.
No old migration was edited, no new table or Composer dependency was added.
Schema: 128 tables / 53 migrations. Applied only to the isolated local test database.

## API

GET /api/v1/onboarding/education-records: owner's records, 15 per page.
POST the same URL: create an individual qualification.
PATCH /api/v1/onboarding/education-records/{record}: update an owned editable record.
POST /api/v1/onboarding/education-records/{record}/validate: verify this record's
metadata and current required evidence; returns data.record_id and ready_for_submission.

Shared Sanctum SPA session, CSRF, MFA, account eligibility, WFH rules and selected
workspace authorization apply. Mutating operations are throttled. Responses use no-store.
No alternate authentication, token flow or cross-employee profile API was introduced.
Onboarding must be draft/in_progress/correction_required for owner mutations/validation.
Verified records remain immutable. Rejected records return to pending on correction.

Fields:
- qualification: required level/title at creation.
- course: degree/course name, optional.
- specialization: optional, up to 160 characters.
- institution: required school/college/institution at creation.
- board_or_university: optional, up to 190 characters.
- qualification_status: completed, pursuing or discontinued.
- passing_year: 1900 through current year; required when completed, empty for
  pursuing/discontinued. Expected graduation year/admission year are not collected.
- score_type and score_value: provide/clear together; percentage or CGPA.
- score_max: percentage uses 100; CGPA requires an approved scale, initially 4 or 10.
  Value must be at least zero and no greater than its maximum; up to 3 decimal places.
  A partial scale change checks the existing score too, preventing invalid merged data.
- marksheet_document_id and certificate_document_id: nullable private evidence links.

Draft save can omit status/evidence. The validation endpoint/final submission require
the applicable metadata and evidence. There is no assumption that an unvalidated draft
is a completed qualification. No minimum degree level or number of qualifications was
introduced without HR policy; final checks validate every saved qualification record.

Existing rows keep nullable new metadata. They are not automatically classified or
backfilled as completed. Records missing status/scale must be completed before passing
new submission checks. Verified legacy records requiring extra metadata need HR data
review; owner APIs do not bypass their verification lock. Test rollout before deployment.

## Evidence and professional certifications

Upload through the existing private document API:
- document_type=education_marksheet for a marksheet.
- document_type=education_certificate for a degree/diploma/professional certificate.

Each reference must be owned by the same employee, of the matching document type, in
pending/verified document status, accessible in the current workspace, with a valid
private storage key and matching size/hash. Foreign children/documents, rejected files,
wrong types, missing or tampered blobs fail closed. Upload and actual download continue
to require ClamAV; linking checks integrity without releasing content.

Required evidence:
- Completed academic qualification: marksheet and certificate.
- Completed professional certification: certificate.
- Pursuing/discontinued: no final graduation evidence required.

Use Professional Certification or Professional Certification: <title> to distinguish
professional records. Distinct titles permit separate certifications from one issuer
in the same year while preserving the existing qualification/institution/year uniqueness.
Repeated identical identities retain the existing safe 409 conflict response.

GET exposes required_evidence as applicability information, not a claim of validity.
Use the validation endpoint for a current readiness result.
Changing academic details/specialization/status/scale clears stale evidence unless valid
references are explicitly supplied again. Legacy profile academic updates also clear
both stale links, and grade changes clear a stale scale. Linked records cannot be
deleted under the existing pending-only deletion rules. Unlinking keeps document versions.

## Actual submission and HR approval

The existing onboarding submit operation now validates all saved education records
inside its transaction before changing the onboarding state to submitted. Calling the
per-record validation endpoint first is optional; skipping it cannot bypass validation.

The existing HR approval operation rechecks current education metadata and evidence
integrity before approving. It requires the existing provision permission in the selected
HR/Admin workspace. Required document inspection separately requires explicit document
download permissions. No management-role-only bypass or cross-employee mutation was added.
A failed check rolls back the attempted approval, leaving submitted state intact.

Readiness checks never mark a qualification/document HR-verified. Employee requests
cannot write verification_status. Existing policy/orientation gates are preserved;
their content/player implementations and later K03 modules are outside this task.
The overall stage label remains the existing coarse K02 status; submit/review enforce
the live education checks even if a previous stage response said ready_for_review.

## Audit and consistency

Employee/user/onboarding/education rows and document references are locked as appropriate.
Changes, links and audit metadata commit atomically. Audits include IDs and changed field
names, not private field values, file contents, paths or credentials.
The legacy education JSON shape is preserved. Only the onboarding resource exposes
the new fields and selected evidence IDs. New fields/document links remain protected
from unrestricted mass assignment in the legacy APIs.
The former schema proposal is retained only as historical review material.

## Simple explanation

An employee adds one card per qualification. They choose whether the course is completed
or still ongoing, enter the score with its correct maximum, and upload the applicable
evidence. The app checks ownership and private file integrity. If the course details
change, the old evidence needs confirmation again. Final submission and HR approval
repeat the checks against current data.

## Verification

Final actual combined regression: 380 tests passed, 4,957 assertions,
0 failures, 0 errors, 0 risky tests, 0 skipped.
PHP 8.3.37 / PHPUnit 12.5.45; duration 6m 1.149s.
Real ClamAV enabled for live document/photo regressions; synthetic people/files only.

The earlier core run passed 378 tests / 4,933 assertions. The final 380-test run was
executed after adding the actual submit/review hooks and their two integration cases;
totals are not added across separate runs.

Verified local MySQL 8.4.13, host 127.0.0.1, port 13318, database eev_workforce_test,
restricted eev_test_runner@127.0.0.1 account, verified TLS and DML-only grants.
The separate isolated bootstrap account applied the approved nullable migration.
Schema assertions passed: 128 tables / 53 migrations.
No Aiven or production database was contacted. The runner shut down and cleaned its
temporary database after success.

Coverage includes CGPA 4/10 bounds and partial updates, percentage maximum and clearing,
status/year consistency, professional/pursuing/discontinued evidence applicability,
separate marksheet/certificate ownership and type checks, stale-evidence clearing,
linked-record deletion protection, direct marksheet FK ownership/delete restrictions,
tampered files, final-submission bypass prevention and HR permission/integrity rechecks.
Existing authentication, profile, organization, shifts, biometric, attendance, desktop,
overtime and work-mode backend regressions passed.

Pint, PHP syntax, Composer validation/platform compatibility, all four education route
registrations and Git diff checks passed. No old migration or dependency was modified.

## K03.03 completion changes

- database/migrations/2026_12_03_160000_extend_education_onboarding_fields.php
- config/education.php
- config/employee-documents.php
- app/Models/EmployeeEducationRecord.php
- app/Policies/EmployeePolicy.php
- app/Services/Employees/EducationEvidenceRequirements.php
- app/Services/Employees/OnboardingEducationService.php
- app/Services/Employees/EmployeeEducationRecordService.php
- app/Services/Employees/EmployeeOnboardingService.php
- app/Http/Controllers/Employees/OnboardingEducationController.php
- app/Http/Resources/Employees/OnboardingEducationRecordResource.php
- app/Http/Middleware/EnsureAccountIsEligible.php
- routes/api.php
- tests/Feature/AttendanceFoundationTest.php
- tests/Feature/EmployeeDocumentStorageTest.php
- tests/Unit/EducationEvidenceRequirementsTest.php
- docs/proposals/education-onboarding-fields.php (historical copy)
- docs/api/onboarding-education.md

K03.03 is complete locally for review on feature/k03-private-documents, based on
reviewed main 4a45440. No commit/push/merge or production migration was performed.
K03.04 and later modules were not started.

Production/shared rollout still requires reviewed deployment, handling missing legacy
metadata, regular ClamAV definition updates/monitoring and the previously documented
Developer 1 joining-date/effective-office decisions. Completing this step does not mean
all K03 modules or the whole portal are complete.
