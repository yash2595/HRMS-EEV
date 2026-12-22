# K03.06A-C: Private employee documents and employer evidence

> **Note (2026-12-17):** ClamAV was removed; uploads are validated for type/size/content. Any ClamAV setup below is historical — do not install it.


## Baseline and scope

Canonical: https://github.com/kushB645/Employee-Workflow
Fetched main: 4a454409c9946b84ee32e18b29312c372c5da745 (PR #4 merge).
K02 commit 6c29fb34b1245006f404fe97381a262415ca092a is an ancestor.
Branch: feature/k03-private-documents, created from that main.
Original K02 branch preserved. No commit, push or merge performed.

K03.06A established the private storage and scanner foundation. K03.06B added
employment-history links and immutable version chains to employee_documents. K03.06C
adds a pay-month field and an HR-controlled requirement table. No package is added.
Changes are local on feature/k03-private-documents for review. They have not been
committed, pushed, merged or applied to production. The policy acceptance and
server-tracked orientation APIs are documented separately in
`onboarding-policy-orientation-payroll-bank.md`. Company policy/video assets and
React playback controls remain pending. Passport-photo profile integration is also
still pending.

## API contract

All listed routes use the existing API v1 Sanctum SPA session, account eligibility,
MFA/WFH validation and active workspace middleware. SPA callers obtain the existing
CSRF cookie and send the CSRF header. Bearer tokens do not bypass eligibility.

| Method and URL | Contract |
| --- | --- |
| POST /api/v1/employees/{employee}/documents | Multipart document_type and file. For employment evidence, also send employment_history_id and expected_document_id (empty value for the first version). Salary slips additionally require employment_evidence_period as YYYY-MM-01. New versions return 201; an idempotent retry returns 200. |
| GET /api/v1/employees/{employee}/documents/{document}/download | Attachment as application/octet-stream with private/no-store, nosniff and sandbox headers. |
| GET /api/v1/onboarding/employment-history/{record}/documents | Signed-in employee's own employer evidence, current coverage and paginated immutable versions. |
| GET /api/v1/onboarding/document-review-queue | HR/Admin's bounded pending-document queue, with salary evidence filtered by the active workspace's salary permission. |
| PUT /api/v1/onboarding/employment-history/{record}/documents/{document}/assignment | One-time link of an eligible, existing unassigned pending employment document; preserves its ID, blob and review status. |
| PUT /api/v1/employees/{employee}/documents/{document}/review | HR/Admin verifies or rejects the current pending document version using a controlled decision reason. |
| GET /api/v1/onboarding/employment-history/{record}/document-requirements | Employee reads the latest employer's document checklist and safe status metadata. |
| POST /api/v1/onboarding/employment-history/{record}/document-requirements/{requirement}/exception | Employee requests an approved exception or reports that an employer document is pending issuance. A request alone does not unblock onboarding. |
| GET /api/v1/employees/{employee}/onboarding/employment-history/{record}/document-requirements | Authorized HR/Admin reads the scoped latest-employer checklist. |
| PUT /api/v1/employees/{employee}/onboarding/employment-history/{record}/document-requirements/{requirement} | Authorized HR/Admin sets applicability, blocking, evidence and exception decisions. |

Limits: one file, 5 MiB, PDF/PNG/JPG/JPEG. Allowed non-employment types include
identity, PAN, masked-Aadhaar/approved alternative identity evidence, address proof,
education certificate/marksheet, passport photo and bank-account proof. Identity-number
fields are not accepted; HR must inspect whether an uploaded identifier is appropriately
masked. Employment evidence types are
employment_proof (legacy generic alternative), employment_experience_certificate,
employment_service_certificate, employment_relieving_letter,
employment_combined_letter, employment_alternative_proof, employment_salary_slip,
employment_letter_of_recommendation, employment_professional_reference, and approved
prior-employer offer, appointment, contract, salary revision, promotion, resignation,
full-and-final, clearance, salary certificate and TDS evidence types. PHP and reverse-proxy
upload limits must permit 5 MiB. `passport_photo` uses its separate portrait-specific size, dimension
and ratio checks; it is not employment evidence. Names use a restricted single-extension
format; client names are not retained.

Employment uploads are permitted for an experienced employee while onboarding is
editable. The employee is derived from the authenticated account; the saved employer
row must belong to that employee. expected_document_id is a compare-and-swap value:
null means no version exists yet; otherwise it must match the current version ID.
Do not accept client-supplied storage keys, review status, predecessor IDs or file names.

Content MIME, signatures, terminal markers, image dimensions and common active-content
markers are checked. This is not a full PDF parser/content-disarm system and does not
claim to detect every malicious format. The malware scanner is always required.

Errors: 401 unauthenticated/ineligible/MFA incomplete; 403 authorization/onboarding;
404 missing file/invalid private key; 409 changed document identity;
422 invalid file/type or malware rejection; 429 throttle;
503 scanner, integrity, audit or storage failure.
Scanner output, paths and document content are not included in errors.

## Authorization

Existing seeder grants all roles employees.documents.upload-own and
employees.documents.download-own. Own operations require active owner/employee and a
valid selected workspace with the explicit permission. Shared scoped authorization is reused.

Cross-employee operations require selected role HR or Admin AND explicit
employees.documents.upload.all / employees.documents.download.all.
Other assigned roles and direct permissions cannot bypass the selected workspace.
Foreign child IDs and rejected document downloads are denied. Archived/inactive/ended
employees are excluded by shared scope. Authorization is rechecked with fresh locked
employee/user records after scanning. Salary evidence additionally requires
employees.documents.salary.manage. HR requirement access requires both the existing
organization scope and employees.documents.requirements.manage; salary checklist metadata
also requires employees.documents.salary.manage. Document review requires
employees.documents.review.all and salary.manage for salary-bearing evidence. Manager
roles do not receive these HR/Admin permissions.

Incomplete onboarding permits only own document routes. Pending HR onboarding
does not grant cross-employee operations. No auth or token flow is duplicated.

## Storage, versioning and audit

The private disk is local/private and not automatically served, rooted at
storage/app/employee-documents separately from existing local/public disks.
Deployment must restrict OS access and configure private encrypted storage/backups.

Server-generated UUID keys prevent client-selected paths. Each upload creates a new
immutable document ID, used as its version identifier. Non-employment audit retains
its existing employee/type history. Employment evidence instead links each version to
one exact employment-history row and evidence type; its supersedes_document_id points
to the previous version in that same chain. A row lock and expected ID prevent stale
or competing replacements. Old versions, blobs and review history remain intact.
Identical-content retries reuse the existing version and blob. No overwrite, delete
or review API is added. Storage keys, client filenames and content are not exposed.

The existing employee_documents table receives only two nullable fields:
employment_history_id and supersedes_document_id. Composite foreign keys enforce the
same employee, employer and evidence type. Existing documents stay unassigned (NULL);
the migration does not guess their employer. A one-time assignment route can link an
unassigned, pending employment document after authorization, integrity validation and
a fresh malware scan. Already-linked documents are idempotent. Reparenting, ambiguous
version history, and reviewed legacy documents are blocked for an authorized HR
reconciliation workflow; the original file and status remain unchanged.

Evidence coverage is derived from the document type. A combined experience/relieving
letter is one file and one document ID covering both items for that employer. Only the
current non-rejected version counts as uploaded coverage; HR-verified coverage is
reported separately. Uploading evidence never verifies it, establishes applicability,
approves the employer, or activates onboarding. A single document is linked to one
employment-history row; linking one physical certificate across multiple stints is not
supported by this schema. Latest-employer salary/LOR requirements are K03.06C scope.

The new employer-document list is owner-only. Existing HR/Admin upload/download paths
continue to require the shared explicit permission and selected workspace; they do not
grant HR a cross-employee listing through this endpoint.

Metadata and upload audit commit in one DB transaction after scanning.
Failures compensate unreferenced blobs. Compensation checks committed references first
to avoid deleting a blob after a lost commit acknowledgement. If DB/cleanup fails,
a generic critical alert with employee ID requests reconciliation; the private blob stays.
A process crash may also leave a private orphan: DB and filesystem are separate resources.
Operations must reconcile aged unreferenced UUID files with uploads paused or from a
consistent snapshot, rechecking references before removal and retaining backups.
Never remove a referenced version. Missing/corrupt blobs fail closed.

Download rescans, verifies size/SHA-256, rechecks authorization/current document identity,
and audits before releasing bytes. Only safe metadata is audited.

## Real ClamAV setup and deployment

Local setup on 3 December 2026:
- Official Windows x64 ClamAV 1.5.5 portable package installed outside the repository.
- Vendor GPG signature verified with the Cisco Talos key linked by official documentation.
- Signing fingerprint: 5BADCA2665EF59DCF8A23D8B707F0DB480836771.
- Package SHA-256: 90169F5E551010BFBD0208B50D9B2FA8988EF396CCCBD46B0CC8CAE03E22A4A4.
- FreshClam downloaded and tested official main/daily/bytecode definitions.
- Engine reports ClamAV 1.5.5 / daily 28200, dated 3 December 2026.
- A synthetic clean PDF passed a real scan with the application's strict scan options.
- The local ignored .env contains only the two scanner paths, with no credentials.
- Binaries, definitions, keys and download archives remain outside the repository.

Configure EMPLOYEE_DOCUMENT_SCANNER_BINARY and EMPLOYEE_DOCUMENT_SCANNER_DATABASE
with absolute paths on each host. The explicit database path is validated before use.
No credentials are required for official FreshClam updates. There is no scanner bypass.

Repeatable Windows update command (use your verified runtime/database paths):

    ./scripts/update-document-scanner.ps1 -RuntimeDirectory <runtime-path> -DatabaseDirectory <database-path>

The updater uses the official mirror, bounded retries/timeouts and database validation.
It has been executed successfully locally. Its configuration file contains no credentials.

Definition updates must run regularly under the deployment operator's scheduler, with
monitoring for failures. No new Windows scheduled task/background service was installed
by this change. Scans deny files when definitions are older than two days, missing,
unsupported or errored. The scanner also enforces size/recursion limits, encrypted-file
alerts and a 30-second timeout.

This is a local verified setup, not a production deployment. Before production, configure
host-specific paths, private storage permissions/backups, regular signature updates and
monitoring. Apply shared permission seeding after review. Database/employee lifecycle
integration decisions below still need Developer 1 review.

Official sources:
- https://www.clamav.net/downloads
- https://docs.clamav.net/manual/Installing.html
- https://github.com/Cisco-Talos/clamav/blob/main/docs/man/clamscan.1.in

## Simple explanation

The employee chooses a document. The app first checks who the employee is and whether
their current workspace allows this action. Then it checks the file format and size.
ClamAV checks the file using the downloaded virus definitions. Only a clean file gets
a private storage location and a document record. Every new upload gets a new ID.

When someone downloads a document, the app checks permission again, scans it again,
checks that its content has not changed, and records the action. A blocked or broken
scan means the file is not released. A harmless synthetic PDF with a test-only hash
signature checks the actual engine and API rejection/cleanup path. That signature is
loaded only into a temporary copy of the official database and is deleted after testing.
No actual malware or employee documents are used.

The standard antivirus test marker could not be read by ClamAV on this computer:
Windows security reported Win32 error 225 before the engine could open that file.
No endpoint protections were disabled. The official signatures' detection of that standard
marker is therefore not claimed. The live rejection check uses an explicit synthetic
test rule and proves engine/API orchestration, not detection of every real-world threat.

## Developer 1 integration gaps

These are review items, separate from the document foundation. No direct message has
been sent to Developer 1; this file is the coordination handover.

1. Onboarding: narrow owner-only document exception is implemented/tested. Future
   photo/profile/policy/orientation work must not treat storage as HR verification or approval.
2. Joining-date eligibility: shared User::canCompleteAuthentication checks lifecycle,
   verification and password setup, but not joining/pre-onboarding dates. Agree the
   pre-joining access window and attendance rules before changing shared eligibility.
3. Effective offices: provisioning sets employees.office_id and effective manager/team
   membership, but does not call EmployeeOfficeAssignmentService. Align effective office
   records with Developer 1's attendance/location rules; this task does not recreate them.
4. Invitations: existing acceptance sets the password, verifies email, clears forced setup
   and invalidates sessions/tokens. Document access retains that gate; no alternate login.
5. Roll out explicit document permissions via the existing seeder after shared review.

## Verification

Final full combined run with EEV_REAL_SCANNER_TESTS=1:
347 tests passed, 4,604 assertions, 0 failures, 0 skipped.
PHP 8.3.37 / PHPUnit 12.5.45; duration 4m 48.284s.

Includes existing authentication, organization, shift, biometric, attendance,
overtime, work-mode and profile regressions, plus 22 new document tests
(16 integration/security and 6 unit).
Existing schema checks passed: 128 tables, 51 migrations. No schema/dependency changes.

Real engine integration proved:
- Clean synthetic PDF upload and authenticated download using official definitions.
- Flagged synthetic PDF rejection through the real engine and API, using an isolated
  database copy with an explicit test-only hash rule.
- Rejection leaves no new document record or storage blob.
- Missing scanner database blocks downloads with a secure 503 response.

The real-engine test uses no scanner mock. Other focused tests use doubles to cover
timeouts, errors and malware-rejection compensation deterministically. The test-only
database files are removed in a finally block; the official database is unchanged.
The update script was executed successfully against the official mirror.

Pint, PHP syntax, Composer validation/platform compatibility and Git diff checks passed.
Both existing document routes remain registered. Review includes the public .env.example
template; the actual local .env is ignored and contains no credentials. Runtime packages,
definitions, signing keyring and test files are outside version control.

Validation history: the previous foundation run passed 345 tests / 4,577 assertions.
The first live-scanner full run passed 346 of 347 tests and failed the expectation that
embedding the standard antivirus marker inside a PDF would trigger detection.
A direct standard-marker attempt was then blocked by Windows security (Win32 225).
The final test uses the explicit synthetic fixture described above and the complete
suite was rerun successfully. No endpoint security was disabled. Official-signature
detection of the standard marker is not claimed on this host.

A dedicated multi-process document upload race was not added. Serialization uses the
employee row lock and existing concurrency regressions passed.
Production requires its own verified runtime, regular definition updates/monitoring and
storage permissions/backups. This completes the local private-document foundation
for review. Policy acceptance and server-side orientation progress are implemented
separately; approved company assets and browser playback integration remain pending.

Runner: local MySQL 8.4.13, host 127.0.0.1, port 13318, database eev_workforce_test,
account eev_test_runner@127.0.0.1, verified TLS and SELECT/INSERT/UPDATE/DELETE grants.
A separate local bootstrap account migrates only this isolated schema; its credential is
removed from the test process environment. Aiven was not contacted.
The runner shut down and cleaned its temporary database after the successful run.

## Changed files

- .env.example
- app/Http/Controllers/Employees/EmployeeDocumentController.php
- app/Http/Middleware/EnsureAccountIsEligible.php
- app/Models/Employee.php
- app/Models/EmployeeDocument.php
- app/Policies/EmployeeDocumentPolicy.php
- app/Services/Employees/DocumentMalwareScanner.php
- app/Services/Employees/EmployeeDocumentService.php
- app/Services/Employees/EmployeeDocumentValidator.php
- config/employee-documents.php
- config/filesystems.php
- database/seeders/DatabaseSeeder.php
- docs/api/employee-documents.md
- routes/api.php
- scripts/update-document-scanner.ps1
- tests/Feature/EmployeeDocumentStorageTest.php
- tests/Feature/RbacFoundationTest.php
- tests/Unit/DocumentMalwareScannerTest.php
- tests/Unit/EmployeeDocumentValidatorTest.php

## K03.06B implementation and verification

The approved migration is `2026_12_03_163103_add_employer_document_version_links.php`.
It adds only the two approved nullable columns to `employee_documents`, with same-owner
employer and same-owner/employer/type version-chain constraints. Schema assertions pass
at 128 tables and 57 migrations. Existing rows and files remain unassigned; no data is
backfilled or deleted. Synthetic down/up/down/up migration checks confirmed that legacy
rows and storage metadata survive, while new associations are cleared by rollback.

The full combined run passed **440 tests and 5,554 assertions, with 0 failures, 0
errors and 0 skipped**, in 5m 31.156s. It ran on PHP 8.3.37 / PHPUnit 12.5.45, with
EEV_REAL_SCANNER_TESTS=1 and local ClamAV 1.5.5. The real-scanner path uploads,
links and downloads a synthetic PDF. Tests cover employer isolation, foreign IDs,
version compare-and-swap and competing uploads, file tampering, scanner/audit failures,
onboarding-state gates, legacy assignment and database constraints. No employee files
or production database were used.

The first full attempt hit a 30-second timeout in the existing employee-provisioning
concurrency test; that worker also left a row that affected a later count assertion.
The two affected tests then passed independently (2 tests, 37 assertions), and a fresh
full run passed as reported above. The concurrency-test timeout was not changed. PHP
syntax and Pint passed for all 59 changed PHP files; Composer manifest validation and
platform requirements passed. The employer-document routes were registered, and
`git diff --check` passed. A route-list check first used an unsupported CLI display
option; rerunning with the supported command listed all four document routes and passed.

The isolated runner used local MySQL 8.4.13 at 127.0.0.1:13318, database
`eev_workforce_test`, verified TLS and the restricted `eev_test_runner` account.
No Aiven or production database was contacted. No dependencies were added. This is a
local feature-branch implementation only; it has not been committed, pushed, merged or
deployed.

Remaining review boundaries after K03.06C: unassigned legacy verified/rejected documents
need an authorized HR reconciliation path; one certificate can link to one employment
stint; browser/UI acceptance and production deployment remain release work. HR
applicability and authenticity are explicit review decisions and are never inferred from
upload coverage.

## K03.06C — latest-employer checklist, salary slips and recommendations

All K03.06C evidence belongs to the confirmed latest employer of an experienced employee.
Uploads fail if the employer pointer is missing, stale, belongs to another employee or is
not the confirmed latest employer. Salary periods must use the first of a month and that
month must overlap the employer's saved joining/last-working dates. Each employer, type and
pay month has its own compare-and-swap version chain. Replacing December's slip cannot
replace January's slip or cross-link the two months. Only the current verified version
counts. The checklist counts distinct verified pay months, so replacing one month does not
inflate the total.

The checklist distinguishes an experience/service certificate, relieving letter, Letter
of Recommendation, professional reference letter and an approved professional reference
contact. These are different evidence items. The last three available salary slips and
the final regular salary slip can point to the same document ID; no duplicate final slip
is requested. Salary declaration fields already stored on employment history remain the
declared salary source; the system does not invent a gross/net salary field on each file.
It does not contact a reference automatically.

Every requirement starts as `pending_review`, with `onboarding_blocking=false`. HR/Admin
must explicitly set `applicability_status=required` and choose whether it blocks onboarding.
`not_applicable` stays non-blocking. An employee exception request is recorded as
`exception_requested` and never removes a block by itself. HR/Admin can approve a
time-limited `pending_issuance` state with an expected date, or approve a documented
exception. A pending-issuance approval stops satisfying the gate after its due date.
Submission and HR approval both recheck the requirements inside their existing
transaction. Freshers and existing onboarding rows gain no new document requirements by
default.

Only HR/Admin with the active workspace and scoped permissions can review current document
versions or change requirement applicability/blocking. Sensitive salary evidence and its
checklist metadata require the additional `employees.documents.salary.manage` permission.
Review stores a controlled reason code and reviewer/time; logs do not include file content,
salary values, local paths or credentials. Private files remain blocked if ClamAV is not
installed, unavailable or using expired definitions.

The additive migration `2026_12_03_173954_add_latest_employer_document_requirements.php`
adds `employee_documents.employment_evidence_period DATE NULL DEFAULT NULL` and creates
`employee_employment_document_requirements`. The requirement table stores the employee and
employer IDs, requirement code, applicability/blocking and resolution states, optional due
date/evidence/reason, reviewer ID and UTC review time. Composite foreign keys tie the row
to the same employee, employer and evidence document. Existing documents receive no
guessed pay month, and no prior onboarding row gets a requirement. Rollback refuses while
requirement decisions, new document types or salary periods remain; review/export is
required before retrying rollback.

Final combined local verification: **442 tests, 5,620 assertions, 0 failures, 0 errors,
0 skipped** on PHP 8.3.37 / PHPUnit 12.5.45. The run enabled real ClamAV 1.5.5 using local
signatures updated on 2026-12-03 and a temporary TLS-verified MySQL 8.4.13 database
(`127.0.0.1:13318`, `eev_workforce_test`, restricted DML runner). Schema checks passed at
129 tables / 58 migrations. Three synthetic migration down/up checks passed, including
same-month version foreign-key enforcement and rollback refusal when new evidence exists.
No Aiven or production database was contacted. The isolated database and temporary TLS
files were removed after the run.

Developer 1 integration handover remains separate: joining-date eligibility and effective
office assignment should be checked against their shared baseline before deployment.
K03.06C is local feature-branch work only: no commit, push, merge or production migration
was done.
