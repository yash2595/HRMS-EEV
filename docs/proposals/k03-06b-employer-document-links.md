# K03.06B Employer document links — approved implementation record

Status: Two-column additive schema approved by the user and implemented locally on
feature/k03-private-documents. Full K03.06B verification is recorded in
docs/api/employee-documents.md after completion. No commit, push, merge or production
migration has been performed.

## Sources and scope

Use PRD v1.1 section 3.5, the approved updated Master Development Handover K03 evidence rules, and the K03.06B assignment. Link each employment document version to its actual employee and stable employment-history record. Reuse the existing private storage/scanner, document model/service/policy, onboarding edit gates and audit infrastructure.

Support experience, service, relieving, combined experience-cum-relieving and alternative employment evidence. A combined certificate covers the experience and relieving checklist items for the same employer using one physical file/document ID. Do not implement the latest-employer salary/LOR checklist, HR exception workflow, policy acceptance or orientation here.

## Inspected gap

employee_documents currently has employee_id and a broad document_type, but no employment-history foreign key. Each upload has its own stable document ID/blob, yet its previous_document_id is recorded only in audit metadata and currently selected by employee/type. That selection cannot isolate different employers' version chains.

employment_history has stable id/employee_id and the composite unique key added in K03.05B. employee_documents already has the unique (id, employee_id) key. Existing review fields, upload timestamps and private storage metadata remain usable.

## Proposed minimum: two columns, one additive migration

| Table.column | SQL type | Default | Nullable | Purpose |
| --- | --- | --- | --- | --- |
| employee_documents.employment_history_id | BIGINT UNSIGNED | NULL | Yes | Bind this exact document version to one saved employer/stint belonging to the same employee. |
| employee_documents.supersedes_document_id | BIGINT UNSIGNED | NULL | Yes | Persist the immediately preceding version for this employee/employer/document-type chain. NULL identifies the first linked version. |

Proposed keys/checks:

- Composite FK (employment_history_id, employee_id) to employment_history (id, employee_id), ON DELETE RESTRICT and ON UPDATE RESTRICT.
- UNIQUE (id, employee_id, employment_history_id, document_type) on employee_documents to support the exact version-parent FK.
- Composite self-FK (supersedes_document_id, employee_id, employment_history_id, document_type) to that key, ON DELETE RESTRICT and ON UPDATE RESTRICT. A replacement cannot point to a different employee, employer or evidence kind.
- Nullable UNIQUE (supersedes_document_id) to prevent two competing replacement versions for the same predecessor.
- CHECK: any non-null supersedes_document_id requires a non-null employment_history_id; any non-null employment_history_id requires an allowed employment document_type.
- Child index employment_document_history_type_index on (employment_history_id, employee_id, document_type, id), shared by the employer FK and the employer/type/version listing.
- Child index employment_document_version_parent_index on (supersedes_document_id, employee_id, employment_history_id, document_type), required by the composite self-FK. The two unique keys above are employee_document_version_identity_unique (four-column parent key) and employee_document_successor_unique (nullable predecessor key). No extra list index is planned; verify the actual lookup with EXPLAIN.
- Parent IDs are assigned server-side at creation under the employee/history lock and cannot subsequently be edited. The application rejects cycles, non-head replacements and inconsistent ownership.

No table, per-employer table, document-type column, checklist booleans, stored version counter, timestamp column or new dependency is proposed.

## Reuse and dynamic values

- Use existing employee_documents.id as immutable document-version identity.
- Use existing document_type VARCHAR(64) for precise allowlisted employment evidence kinds. Retain employment_proof as the generic alternative type; add precise experience/service/relieving/combined/alternative kinds without changing the physical type column.
- Derive checklist coverage from the precise type. Combined evidence maps to both experience and relieving requirements; do not duplicate the physical blob.
- Derive version order/head from the persisted parent chain and ID. Audit logs retain actor/timestamp/history but do not substitute for a foreign-key-protected document-parent reference.
- Reuse verification_status, reviewed_by_user_id, reviewed_at_utc and uploaded_at_utc. New uploads remain pending and never auto-verify.
- Document hashes identify content, not an employer or an approval decision; matching hashes alone must not bind documents automatically.

## Existing data/API effects

- Existing rows receive NULL only. Preserve blobs, document IDs, review states, audit records and all history. Do not guess which employer old unlinked employment evidence belongs to.
- New employment-document uploads require a valid owned employment_history_id. Identity, address, education and photo uploads keep their existing contracts.
- Existing unlinked employment documents remain preserved under the existing authorized-download rules but are explicitly unassigned and cannot satisfy a per-employer checklist.
- An existing unassigned pending employment document may be linked once through the authenticated owner-only assignment route after ownership, file-integrity and malware checks. It keeps its existing document ID, blob and pending status. Reviewed legacy documents and ambiguous chains stay unchanged and need an authorized HR reconciliation decision; no re-upload or guessed employer is performed.
- Extend the existing upload service/controller; resolve the exact employer before storage and recheck it under lock before committing metadata. Employment uploads include an expected current document ID (explicit null for the first version) as a compare-and-swap value. A failed scan/transaction/audit continues to remove an unreferenced new blob through the existing compensation mechanism.
- Version replacement creates a new document ID/blob and retains the older version. A client may provide an expected current document ID as a concurrency precondition; it cannot choose an arbitrary predecessor.
- Reuse authenticated private download and document-level authorization. A new employer-document listing is scoped to the actor's own history; cross-employee HR access continues to require the existing explicit HR/Admin document permissions and an approved review contract.
- No new mandatory evidence/applicability rule or onboarding activation bypass is introduced. Checklist coverage is not document authenticity, HR verification or approval.

This minimal design binds one document version to one employer/stint. A future request to use a single certificate across several distinct employment-history rows would require a separately reviewed association design; it is not silently represented as several uploads.

## Security, privacy and performance

Reject foreign employee/employer IDs and protected storage/version/review attributes. Derive the employee from the authenticated context; reuse active workspace, MFA/account eligibility, owner profile rules and document policy. Keep mutations within editable onboarding states and preserve submitted/verified evidence.

Scan synthetic/real uploads through the existing fail-closed ClamAV pipeline, random private storage keys, MIME/signature/size validation and authenticated downloads. Log safe IDs/actions only. Do not expose file paths, filenames, content, compensation or credentials.

Serialize writes using existing employee/user/history locks and one metadata/audit transaction. The same-owner composite keys and unique predecessor constraint protect concurrent replacements. Lists remain bounded and indexed; inspect actual query plans in isolated verification.

## Migration, testing and rollback

Create one new Artisan-timestamped additive migration only after the approval recorded above. Do not modify an applied migration. Verify identity/TLS/grants before database commands and use only fresh isolated loopback MySQL; never Aiven.

Test nullable legacy compatibility, same-owner FKs, exact-employer version lineage, competing replacements, combined-document reuse, private download, foreign IDs, missing/tampered blobs, scanner failures, audit/metadata rollback and submitted-state protection. Run migration down/up checks on expendable synthetic fixtures and the actual combined regression suite with real local ClamAV.

Rollback code first while retaining additive data where compatible; pause affected mutations if older code cannot enforce the new ownership/version rules. A physical down removes only this migration's self-FK/checks/indexes/columns in dependency order after a reviewed export/backup and authorization, because it loses newly created associations. Never delete employment history or stored documents as a rollback shortcut.

Last verified baseline: 128 tables, 56 migrations; 430 tests / 5,374 assertions. These are K03.05B results, not K03.06B verification.
