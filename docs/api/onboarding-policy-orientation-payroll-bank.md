# K03 policy, orientation and payroll bank APIs

All routes use the existing API v1 Sanctum SPA session, CSRF protection, MFA, account eligibility and active-workspace middleware. No bearer-token or parallel authentication flow is added. Employee self-service resolves the employee from the authenticated owner; an employee ID is never accepted for those operations.

## Policy versions

| Method and URL | Access and result |
| --- | --- |
| GET `/api/v1/onboarding/policies` | Employee reads current published policy metadata and acceptance status. The response never includes a storage key. |
| GET `/api/v1/onboarding/policies/{policy}/content` | Employee streams the current published PDF from the private disk. Old, draft and retired versions return 404. |
| POST `/api/v1/onboarding/policies/{policy}/accept` | Employee sends `{"scroll_acknowledged":true}`. The server records the policy ID, immutable version/hash and UTC acceptance time. Repeating the same acceptance is idempotent. |
| POST `/api/v1/onboarding/policies` | HR/Admin with `employees.provision` uploads a PDF as a draft. Multipart fields: `policy_type`, `version`, `title`, `mandatory`, `file`. Allowed types follow K03: offer letter, NDA, privacy, handbook, conduct, leave, attendance/TCR, IT/assets and discipline. |
| POST `/api/v1/onboarding/policies/{policy}/publish` | HR/Admin publishes an uploaded draft. Publishing retires the previous published version of that policy type and preserves its employee acceptance history. |

Policy PDFs are limited to the existing 5 MiB document limit, validated, malware-scanned, stored under random private keys, hash-checked on upload and retrieval, and served with `nosniff`, `no-store` and sandbox headers. Failed database writes remove the newly stored file. A failure to remove a file is not exposed in the API response; it requires private-storage reconciliation.

The acceptance record stores a client scroll acknowledgement. It is evidence of the authenticated action, not proof that a human read or understood the document, and the current repository has no React reader to enforce a browser scroll interaction. No company policy content is created by this implementation. Until HR uploads and publishes the real materials, required policies remain incomplete and onboarding stays blocked.

## Orientation

| Method and URL | Access and result |
| --- | --- |
| GET `/api/v1/onboarding/orientation` | Employee receives configured content version, duration, saved position, verified position and current playback session, if present. Missing real media returns `configured:false`. |
| GET `/api/v1/onboarding/orientation/content` | Streams the configured media only after profile submission and current mandatory policy acceptance. Content must be on the private disk and match its configured SHA-256. |
| POST `/api/v1/onboarding/orientation/progress` | Records one ordered event. Initial request: `position_seconds:0`, `sequence:1`, a UUID `event_id`, with no `session_id`. Response returns the server-created session ID. Later events include that session ID, a new UUID event ID, the next sequence and current position. |

Example follow-up event:

```json
{
  "session_id": "server-returned-uuid",
  "event_id": "new-client-event-uuid",
  "sequence": 2,
  "position_seconds": 12
}
```

The server locks the existing progress row, checks the version/duration, session ID, ordered sequence, duplicate last event and position movement against server elapsed time, and keeps the furthest verified position. Stale or competing events do not add progress. The existing progress table was extended with a session ID, last event ID, sequence and `legacy/server_tracked` marker. Existing rows are retained as legacy but do not satisfy the new stage gate; employees must rewatch under the verified flow.

The accepted tracking is a practical time/progress check. Browser playback signals cannot prove human attention or guarantee tamper-proof viewing. Maximum forward rate is 1.0x until HR approves a faster playback rule. Pauses are not proof of viewing.

Set these deployment values only after HR supplies the real approved video and its duration:

```dotenv
ONBOARDING_ORIENTATION_VERSION=
ONBOARDING_ORIENTATION_DURATION_SECONDS=0
ONBOARDING_ORIENTATION_STORAGE_DISK=private
ONBOARDING_ORIENTATION_STORAGE_KEY=orientation/<random-approved-filename>.mp4
ONBOARDING_ORIENTATION_SHA256=
```

The filename must use the `orientation/` private key format accepted by configuration. Uploading or inventing orientation media is not part of this change. No orientation progress is accepted until the file, checksum, version and duration are configured.

## Payroll bank details

| Method and URL | Access and result |
| --- | --- |
| GET `/api/v1/onboarding/payroll-bank-details` | Employee reads their own bank details, always masked to the final four digits. |
| PUT `/api/v1/onboarding/payroll-bank-details` | Employee submits account holder, bank, account number plus confirmation, IFSC and an owned `bank_account_proof` document ID while onboarding is editable. Confirmation is never stored. |
| GET `/api/v1/employees/{employee}/onboarding/payroll-bank-details/review` | HR/Admin with organization-scoped salary-management permission sees the full details only while a linked bank proof is verified and the account is pending review. The access is audited without recording the account number. Self-review is forbidden; the response is `no-store`. |
| PUT `/api/v1/employees/{employee}/onboarding/payroll-bank-details/review` | HR/Admin with the current workspace's organization-scoped `employees.documents.salary.manage` permission reviews the account against its already-reviewed proof using a controlled reason code. The response remains masked. |

The one-to-one `employee_payroll_bank_details` table encrypts the account number using the existing Laravel application key. API output, audit rows and document-review queue do not include the full account number. The linked proof remains in `employee_documents` and its existing salary-document authorization. Bank details do not block onboarding by default because no approved company payroll applicability rule is configured. Automated payment is not implemented. Changing the application encryption key without a planned re-encryption process would make stored account numbers unreadable.

## Review queues

| Method and URL | Access and result |
| --- | --- |
| GET `/api/v1/onboarding/review-queue?per_page=20` | HR/Admin with `employees.provision` receives a bounded, organization-scoped page of submitted onboarding records. |
| GET `/api/v1/onboarding/document-review-queue?per_page=20` | HR/Admin with document-review permission receives pending document metadata only. Salary evidence is included only when the active workspace also has salary-management permission. Storage keys, original filenames, hashes and file contents are omitted. |
| POST `/api/v1/employees/{employee}/onboarding/review` | Existing final review endpoint supports approval, correction request or rejection. Approval rechecks live stage, education, employment and document requirements. Correction notes identify the requested field/document; employees can update only editable onboarding data and resubmit. |

The review queue is paginated to at most 100 rows. Final submission sends a generic, idempotent in-app notification through the existing notification publisher to active HR/Admin reviewers with `employees.provision`; the notice contains no profile or bank values. HR/Admin cannot review their own onboarding. Ordinary managers do not inherit HR review access. Joining-date and effective office-assignment activation rules remain owned by Developer 1 and are not recreated here.

## Current remaining inputs and acceptance

- HR must provide the real policy PDFs/offer documents and orientation media before those stages can complete.
- PRD-only rules are used. Current statutory forms/applicability, retention periods and payroll access beyond masked HR review remain unconfigured; no outdated legal form or assumed blocker is added.
- This repository has no React package or onboarding screens. These are backend contracts; browser controls, scroll UI, captions/accessibility UI and end-to-end React testing remain pending.
- Final deployment must reconcile these additive migrations with the shared migration owner and run the approved full regression suite. No production or Aiven database is used here.

## Local verification checkpoint

- Full combined suite: 447 tests, 5,740 assertions, 0 failures, 0 errors and 0 skips. The run explicitly enabled the installed ClamAV 1.5.5 integration checks and used synthetic files.
- Isolated database: MySQL 8.4.13.1, `eev_workforce_test` on `127.0.0.1:13318`, TLS verified, restricted test account; 130 tables and 60 migrations after the K03 additions.
- Runtime and tooling: PHP 8.3.37, PHPUnit 12.5.45, all 74 changed PHP files passed syntax checks, Pint passed, Composer validation and platform requirements passed, and 40 onboarding-related routes registered.
- `git diff --check` passed. Changes remain local on `feature/k03-private-documents`; no commit, push, merge, Aiven or production access occurred.
- React/browser tests and the real company materials are not part of this backend-only verification.
