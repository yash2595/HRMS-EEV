# Employee Profile API contract

Integration baseline: `c0af0f4` (`origin/main`). The module uses the shared Laravel
Fortify/Sanctum SPA session flow, account eligibility, workspace context and
`OrganizationAudit`. These routes are loaded by `routes/api.php` inside its
existing `v1` authentication group.

## Authentication and permissions

1. Request `/sanctum/csrf-cookie` and include credentials in subsequent requests.
2. Sign in through the shared `/login` endpoint. Its location, approved WFH,
   account eligibility and MFA requirements continue to apply.
3. Send the shared session cookie, `Accept: application/json`, and the XSRF header
   required by the existing SPA client for unsafe requests. Use only an allowed
   frontend origin from the shared CORS/Sanctum configuration.
4. Use the shared workspace endpoints to inspect or select an assigned workspace.
   `PUT /api/v1/me/workspace` accepts `{"workspace_id": <assigned role ID>}`.

Bearer tokens do not satisfy the shared `account.eligible` middleware. Profile
routes require an eligible authenticated SPA session and a valid active workspace.

| Operation | Permission on the active workspace | Resource restriction |
| --- | --- | --- |
| GET | `employees.profile.view-own` | Active employee owned by the authenticated user |
| POST, PATCH, DELETE | `employees.profile.manage-own` | Same mandatory owner restriction; applicable validation and lifecycle rules |

The shared role seeder grants both own-profile permissions to the existing
Employee, Team Leader, Manager, HR and Admin roles. This grants no access to
another employee's private profile. Custom workspaces need explicit permissions.
Permissions from other assigned workspaces are not combined with the active one.
An implicit Gate grant cannot bypass the module's direct owner/permission check.
Some record update requests also require the corresponding view authorization.

## Endpoints

All paths below begin with `/api/v1/employees/{employee}`. IDs are numeric. Every
child-record operation verifies membership of the employee in the parent URL.

| Method | Path suffix | Route name suffix after `api.v1.employees.` |
| --- | --- | --- |
| GET | `/profile` | `profile.show` |
| PATCH | `/profile` | `profile.update` |
| GET | `/addresses` | `addresses.index` |
| POST | `/addresses` | `addresses.store` |
| PATCH | `/addresses/{record}` | `addresses.update` |
| DELETE | `/addresses/{record}` | `addresses.destroy` |
| GET | `/emergency-contacts` | `emergency-contacts.index` |
| POST | `/emergency-contacts` | `emergency-contacts.store` |
| PATCH | `/emergency-contacts/{record}` | `emergency-contacts.update` |
| DELETE | `/emergency-contacts/{record}` | `emergency-contacts.destroy` |
| GET | `/education-records` | `education-records.index` |
| POST | `/education-records` | `education-records.store` |
| PATCH | `/education-records/{record}` | `education-records.update` |
| DELETE | `/education-records/{record}` | `education-records.destroy` |
| GET | `/employment-history` | `employment-history.index` |
| POST | `/employment-history` | `employment-history.store` |
| PATCH | `/employment-history/{record}` | `employment-history.update` |

No employment-history DELETE route is registered. Document uploads and salary
mutations are outside this contract.

## Request and response fields

Unknown self-service input fields are rejected. IDs, ownership, timestamps and
protected lifecycle/review fields are not client writable. PATCH requests must
contain at least one permitted field. The Form Requests remain the exact source
of field lengths, types and validation messages.

### Personal details

Writable fields: `personal_email` (nullable RFC email, maximum 254 characters),
`mobile_number` and `alternate_number` (nullable strings, maximum 32 characters).

Response: `father_name`, `mother_name`, `date_of_birth`, `gender`,
`personal_email`, `mobile_number`, `alternate_number`. The first four fields are
read-only. A missing details record is returned with null values. PATCH creates
that record when necessary.

### Addresses

Writable fields: `address_type` (`current` or `permanent`), `line_1`, `line_2`,
`locality`, `city`, `district`, `state`, `postal_code`, `country_code`.
Creation requires `address_type`, `line_1`, `city` and `state`. `country_code`
defaults to `IN`; an explicit value must be two uppercase letters.

Response includes `id`, the address content, `effective_from`, `effective_to`
and `verification_status`. Only active, unverified records may be changed or
closed. DELETE sets `effective_to`; it preserves the address row. Effective dates
and verification status are server controlled.

### Emergency contacts

Writable fields: `contact_name`, `relationship`, `phone_number`,
`alternate_phone_number`, `is_primary`. Creation requires the first three.

Response includes `id`, these contact fields, `effective_from` and `effective_to`.
Primary selection is transactional and permits at most one active primary.
DELETE closes the contact with `effective_to`; it preserves the row. A closed
contact cannot be changed through this API.

### Education records

Writable fields: `qualification`, `course`, `institution`, `board_or_university`,
`passing_year`, `score_type`, `score_value`. Creation requires `qualification`
and `institution`. Score type and value must be supplied together; supported
types are `percentage`, `cgpa`, `other`. Percentage cannot exceed 100.

Response includes `id`, the academic fields and `verification_status`; it excludes
the certificate document identifier. Pending/rejected records are editable.
Editing a rejected record resets it to pending. Verified records are locked.
DELETE removes only a pending record without a linked certificate. Clients cannot
set review status or certificate links.

### Employment history

Writable fields: `company_name`, `company_address`, `joined_on`, `left_on`,
`designation`, `department`, `reporting_manager_name`, `reporting_manager_email`,
`reporting_manager_phone`. Creation requires `company_name` and `joined_on`.
Dates use `YYYY-MM-DD`; `left_on` is nullable and cannot precede `joined_on`.
PATCH validates the resulting date pair against the latest locked stored record.

Response includes `id`, these employment fields, and read-only
`last_drawn_annual_ctc`, `last_drawn_monthly_ctc`, `last_drawn_in_hand_salary`,
`currency`. Decimal salaries are represented by the model's decimal-string casts
or null. A new record uses the server-controlled `INR` default.

## Responses and pagination

Single resources use the existing Laravel JSON Resource envelope: `{"data": ...}`.
Collection resources use `data`, `links` and `meta`, with 15 rows per page. Address
and contact lists order by descending effective start date and ID; education uses
passing year and ID; employment uses joining date and ID. Personal details are a
single resource rather than a paginated collection.

| Status | Meaning |
| --- | --- |
| 200 | Successful read or update of an existing record |
| 201 | Successful creation, including the first personal-details PATCH |
| 204 | Successful address/contact closure or eligible education deletion |
| 401 | Missing/ineligible session, invalidated account/MFA proof, or unsupported bearer authentication |
| 403 | Missing workspace/permission, foreign employee access, or prohibited record lifecycle operation |
| 404 | Missing resource or child record outside the parent employee |
| 409 | Shared workspace invalidation, a recognized database identity conflict, or a record becoming ineligible during a write |
| 419 | Missing/invalid CSRF protection on an unsafe SPA request |
| 422 | Invalid, unknown or protected input fields or an invalid final date range |
| 429 | Rate limit exceeded |

The module uses the shared JSON error handling. A removed active workspace returns
the shared `workspace_invalidated` code and requires explicit reselection. The
module throttle is 60 requests per minute under the existing authenticated-user
rate-limit behavior.

## Audit and consistency

Successful operations record their route name as the common audit action, with
`entity_type=employee_profile` and the target employee ID. Profile/contact/salary
values are excluded from audit snapshots. Writes and their audit event share one
transaction; an audit failure rolls back the mutation. Existing shared login,
workspace and authentication auditing continues to apply.

## Verification and deployment dependencies

`EmployeeProfileRoutesTest` exercises the registered shared routes through real
Fortify login, eligible sessions, enforced web/API CSRF middleware, workspace
selection and the actual isolated MySQL schema. It covers owner restrictions,
workspace permission separation, record lifecycle rules, privacy, audit rollback
and bounded history pagination queries. Integrity and concurrency coverage remains
in `EmployeeProfileMySqlTest` and the existing combined regression suite.

The isolated runner follows the unchanged shared `tests/TestCase.php` guard:
loopback port 13318, `eev_workforce_test`, the DML-only `eev_test_runner` account,
and the dedicated CA under `LOCALAPPDATA/EEV-Workforce-MySQL-8.4.13.1/tls`.
The Windows 8.4.13.1 package reports server version 8.4.13.

Before deployment, apply the reviewed shared baseline and seed the two new
permissions using the established deployment process. No schema changes are
introduced by this module integration. Frontend screens, representative load
testing and production operational verification remain separate work.
