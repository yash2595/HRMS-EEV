# K03.01 Personal information

The employee can read their existing information and save onboarding details.
Shared API authentication, MFA, WFH eligibility and workspace checks apply.
No schema change. Existing profile API restrictions stay in force.

## Routes

GET /api/v1/onboarding/personal-information returns data with full_name,
father_name, mother_name, date_of_birth, gender, personal_email, mobile_number,
alternate_number and photo_document_id. Provisioned name/mobile are prefilled.

PATCH the same URL accepts only the text fields above (not photo_document_id).
Dates use YYYY-MM-DD and must be before today; gender supports male, female, other,
prefer_not_to_say. The response returns the updated data. Unknown fields are rejected.
Only the active owner can update, in draft, in_progress or correction_required.
This allows completion while the existing onboarding flow is in progress.
Submitted/approved/completed/rejected and employees without onboarding records deny
initial-entry changes. Employee/user/onboarding locks serialize lifecycle changes.
Audit contains changed field names, not personal information values.
All responses use no-store. Existing normal profile writes remain restricted.

POST /api/v1/employees/{employee}/documents with document_type=passport_photo
and file connects to existing private storage. Only that employee can upload during
editable onboarding. Even HR cannot substitute another employee's initial photo here.
JPEG/PNG only, max 2 MiB, minimum 300x400 pixels, width/height ratio 0.65â€“0.85.
These are configurable implementation defaults pending HR's visual-format review;
professional appearance is reviewed by HR, not inferred by image dimensions.
Each replacement is a new immutable document ID, discoverable from the GET response.
Download reuses the existing authenticated document route. Malware scanning, checksums,
private storage, version history and failure compensation are reused.

No nationality, marital status, blood group, policy acceptance, orientation or other
K03 subtasks added. Existing overall profile-submit completeness remains the K02
contract; the final onboarding requirements/review gate needs consolidation with the
remaining K03 stages. Joining-date/effective-office decisions remain with Developer 1.

## Simple explanation

The app shows the employee the name and phone number already provided by HR.
The employee fills in their details and adds a photo. Text is saved in the existing
profile tables. The photo is scanned and saved privately, using the document system.
After submission, these onboarding details are locked until HR requests corrections.

## Verification

Final full regression: 351 tests passed, 4,652 assertions, 0 failures, 0 skipped.
Duration 5m 32.845s, PHP 8.3.37, PHPUnit 12.5.45.
Real ClamAV was enabled, including the generated 300x400 portrait upload.
Synthetic people/images only. Local verified TLS MySQL 8.4.13 at
127.0.0.1:13318 / eev_workforce_test with restricted eev_test_runner grants.
Aiven was not contacted. Existing schema checks remain 128 tables/51 migrations.

The initial run had one cleanup foreign-key error, one resulting row-count failure,
and a risky-test warning because teardown stopped before restoring handlers.
Adding profile-child cleanup before employee cleanup resolved those issues;
the complete suite was rerun successfully.

Pint, PHP syntax, route registration and Git diff checks passed.
No migration/dependency changes. Changes remain local on feature/k03-private-documents.
No commit or push performed. K03.02 and later subtasks have not been started.

K03.01 changes:
- app/Services/Employees/OnboardingPersonalInformation.php
- app/Http/Controllers/Employees/OnboardingPersonalInformationController.php
- app/Services/Employees/EmployeeDocumentService.php (owner-only onboarding portrait rules)
- app/Http/Middleware/EnsureAccountIsEligible.php (two scoped onboarding routes)
- config/employee-documents.php (passport_photo type and configurable image limits)
- routes/api.php
- tests/Feature/EmployeeDocumentStorageTest.php (four new cases and child-row cleanup)
- docs/api/onboarding-personal-information.md
