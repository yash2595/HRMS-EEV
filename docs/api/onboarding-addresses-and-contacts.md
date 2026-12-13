# K03.02 Address and emergency contacts

## Implemented scope

GET /api/v1/onboarding/addresses-and-contacts returns current_address,
permanent_address, active emergency_contacts (primary first), and address_proofs.
Existing address/phone values prefill the onboarding view. The response uses no-store.
Proof inventory is owner-scoped. Each address now returns its own nullable proof_document_id.

PATCH the same URL saves two addresses atomically. Supply:
- current_address: line_1 (house/flat), line_2 (street), locality, city, district,
  state, postal_code, country_code, and optional proof_document_id.
- same_as_current_address: boolean.
- permanent_address: the same fields, required only when the flag is false.
  Omit it when copying to avoid conflicting inputs.

line_1, city, state, postal_code and country_code are required. Optional fields may be
omitted and are saved as null. India uses a six-digit PIN beginning 1ÃƒÂ¢Ã¢â€šÂ¬Ã¢â‚¬Å“9; other countries
accept a postal code of at most 24 characters. Country is an uppercase two-letter code.
Unknown fields and verification/ownership/effective-date fields are rejected.

The copy flag saves a snapshot. Later changes to the current address do not silently
change the permanent address. Existing active rows are updated, not recreated.
Only an active owner with scoped permissions and editable onboarding
(draft/in_progress/correction_required) can use the combined save. Existing verification
and lifecycle policies still apply: verified, pending-review and closed addresses cannot
be modified by this route. A failure on either address rolls back both and their audits.
History remains intact and duplicate effective-period conflicts return a safe 409.

This combined save's stage restriction is not a replacement for the future final HR
submission lock: existing self-service routes preserve their previously approved
owner-only/lifecycle rules for backward compatibility.

## Emergency contacts

Reuse existing routes under /api/v1/employees/{employee}/emergency-contacts:
GET list, POST create, PATCH /{record}, DELETE /{record}.
Fields: contact_name, relationship, phone_number, alternate_phone_number, is_primary.
Alternate numbers were already approved and supported; no new column or duplicate
service was added. Existing row-locking primary-contact switching, owner-only access,
foreign-child protection and closure/history behavior are retained.

## Address proof linking

The reviewed nullable proof field was authorized for the remaining K03.02 work.
Active migration: database/migrations/2026_12_03_150000_add_address_proof_document_link.php.
It adds employee_addresses.proof_document_id and a composite FK
(proof_document_id, employee_id) to employee_documents(id, employee_id), RESTRICT delete.
No old migration was modified and no new table was added. Existing addresses start null.
The schema is applied/tested only on the isolated local test database, not production.

Upload with document_type=address_proof through the existing private document API.
Then provide proof_document_id inside current_address/permanent_address in the
combined onboarding PATCH request. It must reference the same employee's private
address-proof document in pending/verified state. Existing document-download permission
is also required. Missing, rejected, wrong-type, foreign and tampered proofs fail closed.
The stored blob is size/hash checked before linking. Linking releases no content;
scanning remains required at upload and actual download, using the existing system.

Explicit null removes a link without deleting the document version. Omission preserves
an unchanged address's link. Changing address fields clears the old link unless a valid
proof is explicitly supplied again. This invalidation also applies through the existing
normal profile PATCH route. Closed address history is preserved.
Same-as-current copies an explicitly supplied proof ID with the matching address.
Linking a verified document does not verify the address itself.

The model exposes a proofDocument relationship but does not make proof_document_id
generally mass assignable. Normal self-service requests still cannot assign this field.
Link creation/clearing is audited with IDs/field names, without sensitive content.

The former proposal is kept as historical review material and must not be executed
separately. Deployment still requires normal shared review and a controlled migration
rollout. K03.03 and later stages are outside this task.

## Simple explanation

The app asks where the employee lives now and their permanent address. Selecting
same-as-current copies the address once. Emergency contacts list the people to call,
and only one active person can be the primary contact. Uploaded proofs stay private,
and each address can now point to its own valid private proof document ID.

## Verification

Final actual combined run: 362 tests passed, 4,782 assertions, 0 failures, 0 skipped.
PHP 8.3.37 / PHPUnit 12.5.45; duration 4m 22.473s.
Real ClamAV enabled for live document/photo tests; synthetic data only.
MySQL identity and restricted grants verified: 8.4.13, 127.0.0.1:13318,
eev_workforce_test, eev_test_runner@127.0.0.1, verified TLS, DML-only runner.
The separate isolated bootstrap account applied the new additive migration.
No Aiven or production database was contacted. The isolated instance was shut down
and its temporary database cleaned after successful testing.

Schema checks passed: 128 tables, 52 migrations.
Direct MySQL tests prove cross-employee proof references fail with FK error 1452
and referenced document deletion fails with FK error 1451.
Additional tests cover attach/copy, unchanged-link retention, stale-link clearing through
both onboarding and legacy profile APIs, foreign-proof rollback, rejected/wrong-type
documents, missing/tampered blobs, revoked workspace document permissions and unlinking
without deleting versions. Earlier address/contact and full shared regression cases passed.

Pint, PHP syntax, Composer validation/platform compatibility and Git diff checks passed.
The legacy address resource's additive nullable field expectation and shared migration-count
expectation were updated. Old migrations and Composer dependencies are unchanged.

The preceding 356-test run covered only the pre-link phase; the 362-test run above includes
the approved migration and actual linkage. Results are not added across separate runs.

## Proof-link follow-up changed files

- database/migrations/2026_12_03_150000_add_address_proof_document_link.php
- app/Models/EmployeeAddress.php
- app/Http/Resources/Employees/EmployeeAddressResource.php
- app/Http/Controllers/Employees/EmployeeAddressController.php
- app/Services/Employees/OnboardingAddressService.php
- app/Services/Employees/EmployeeDocumentService.php
- tests/Feature/EmployeeDocumentStorageTest.php
- tests/Unit/EmployeeAddressApiTest.php
- tests/Feature/AttendanceFoundationTest.php
- docs/proposals/address-proof-link-migration.php (historical copy only)
- docs/api/onboarding-addresses-and-contacts.md

K03.02 is complete locally for review. Branch: feature/k03-private-documents,
based on reviewed main 4a45440. No commit/push/merge or production migration performed.
K03.03 and later tasks have not been started. The overall onboarding completeness/review
gate, Developer 1 joining-date/effective-office decisions, and production signature-update
monitoring remain separate work as recorded in previous handovers.
