# Admin manual — EEV Workforce (HRMS)

For Admin and HR users. Every screen below exists in the React SPA
(`frontend/src/`); every action maps to an API endpoint in
`docs/api-reference.md`. If a value is not listed here, it is not
admin-configurable in this build — do not assume it.

> **KPI & payroll:** KPI scoring rules and payroll rules are **not**
> configured in this build. Yash has asked Director Sir for the company KPI
> rules (KPI list, weightage, scoring formula, appraisal cycle) and payroll
> rules (salary structure, deductions, loss-of-pay rules), and they are
> **excluded from the Sunday demo until he replies**. Do not invent them.
> The Performance pages (`/api/v1/performance/*`) hold KPI *templates* and
> review records, but no company scoring formula is wired in.

## 1. Roles and workspaces

Five role portals: **Admin, Manager, Team Leader, HR, Employee**. A user
signs in once and switches between the workspaces they are assigned
(`PUT /api/v1/me/workspace`). Rules enforced server-side:

- Manager can switch to Team Leader and Employee workspaces.
- Team Leader can switch to Team Leader and Employee workspaces.
- Admin and HR can never switch down to a lower workspace.
- A workspace switch is refused (404) if the target role is not separately
  assigned to the user.

## 2. Office hours

- Default: **09:00–18:00, Asia/Kolkata** (`OfficeHoursSetting::DEFAULT_START/END`).
- Change it in Admin → Policy Settings → Office Time, or
  `PATCH /api/v1/admin/office-hours` with `start`, `end` (`H:i`) and optional
  `timezone`. A `reason` is required; the change is audited.
- Office hours decide the login geofence rule (§3) and what counts as
  after-hours overtime (§7).

## 3. Login geofence

Inside office hours, an employee **without an approved WFH** can log in
**only inside the assigned office geofence**. Outside the geofence the login
is blocked entirely (HTTP 422, code `location_outside_boundary`). After
office hours, employees can log in from anywhere.

- Offices and their geofence radius are managed under Organization →
  Offices (`/api/v1/organization/offices`). Employees are assigned to an
  office (`/api/v1/employees/{employee}/office-assignments`).
- **Exemptions** (HR grants, Admin approves): Login Geofence Exemptions
  (`GET/POST /api/v1/admin/login-geofence-exemptions`, approve/reject/revoke).
  An HR exemption covers a limited number of days
  (`loginGeofenceHrExemptionMaxDays` in Policy Settings) and needs a reason.
- **Weekend rule:** login location is not enforced on weekly off days —
  weekend logins are exempt by design. The geofence block therefore cannot
  be demonstrated live on a Sunday; use the captured 422 login-gate test
  evidence instead.
- **Login activity (new):** Admin → Organization Attendance Visibility →
  **Login Activity** tab, or `GET /api/v1/admin/login-activity`. Every
  login/logout event is recorded in the `login_activity` table with user,
  IP address, client (`web` / `desktop`), location result (`verified`,
  `not_provided`, `outside_geofence`, `inaccurate`, `unavailable`,
  `replaced_by_new_login`) and coordinates when provided. Events are
  recorded from now on — there is **no backfill** of older logins.
  Employees can see their own events at `GET /api/v1/me/login-activity`.

## 4. Work from home (WFH)

- Employee requests WFH (`POST /api/v1/wfh-requests`); Manager/Team Lead
  approves or rejects (`POST /api/v1/wfh-requests/{id}/approve|reject`).
- An **approved** WFH exempts the employee from the office geofence for
  that period. Without approval, the geofence rule in §3 applies.
- WFH requests are also visible in the central approvals queue
  (`GET /api/v1/approvals`).

## 5. Desktop pairing and clock-in

- The EEV Electron installer **auto-pairs** with the employee portal on
  login/install (`POST /api/v1/desktop/enrollments/auto-pair`) — there is no
  manual pairing step.
- **Clock-in requires a connected desktop.** If the desktop is not
  connected, clock-in is blocked (409 `DESKTOP_NOT_CONNECTED`) and the
  portal shows the reason. Tracking is tied to clock-in / clock-out (work
  session) only — it never auto-starts on portal login alone.
- **Desktop clock-in exemptions** (for employees who cannot run the
  desktop): HR requests, Admin approves
  (`/api/v1/admin/desktop-clock-in-exemptions`, approve/reject/revoke).

## 6. Idle controls

- **Idle threshold** (default **300 seconds**): Admin → Policy Settings →
  Idle & Tracking, or `PATCH /api/v1/admin/idle-threshold`
  (`idle_threshold_seconds`, 60–3600, `reason` required).
- **Idle rule is retroactive:** once there is no keyboard/mouse input for
  301 seconds, the **full 301 seconds** count as idle — not 300s active +
  1s idle.
- **Manual idle adjustment:** Admin can correct one employee-day
  (`GET/PUT /api/v1/admin/attendance/employees/{employee}/days/{date}/idle-adjustment`,
  ±43200 seconds, `reason` required, audited).
- **No screenshot/screen tracker exists** in this product — only CPU/mouse
  idle, with the threshold above.

## 7. Overtime (after hours)

- Work after office hours counts as **overtime**. At overtime logout the
  employee files a logout report stating the work done
  (`POST /api/v1/overtime/requests/logout-report`).
- The Team Lead approves or rejects it (`POST /api/v1/overtime/requests/{id}/decision`).
  Approved overtime counts; rejected overtime is declined.
- Caps (Policy Settings → Attendance & Overtime): **180 minutes per day,
  900 minutes per week** (`max_ot_per_day_minutes` /
  `max_ot_per_week_minutes`).
- **Sunday trap:** overtime on a Sunday is rejected unless a published
  weekly-schedule version makes Sunday a working day (`day_of_week=0`,
  `is_weekly_off=false`) and is assigned to the employee before the first
  Sunday clock-in.

## 8. Policy settings

Admin → **Policy Settings** (`/policy-settings`, `GET/PATCH
/api/v1/admin/policy-settings`) — 6 groups, 28 entries, all stored as
`policy.*` keys in `system_settings` (no restart needed; changes apply
immediately, e.g. heartbeat freshness 90→120 flows straight into
`GET /api/v1/desktop/status`):

| Group | Covers |
|---|---|
| Office Time | Office hours, login location freshness / accuracy / skew, geofence radius, HR exemption days |
| Leave | Leave rules (already DB-driven via `leave_policy_rules`; shown as managed elsewhere) |
| Grace Periods | Missed-logout grace (60 min), heartbeat grace (180 s), heartbeat freshness, clock-in-exemption max days |
| Breaks | Break duration (per-shift DB field) |
| Idle & Tracking | Idle threshold (read-only here — owned by the tracking controls in §6), min base-shift % (100), location sample rules |
| Attendance & Overtime | OT caps (180/900 min), OT autoclose |

Every change needs a `reason` and is audited (`policy.settings.configured`).
Policy documents can be uploaded for reference only
(`POST /api/v1/admin/policy-documents`) — the rules are never parsed from
them. **Leave encashment has no rule anywhere** — that needs a product
decision, not an admin setting.

## 9. Attendance administration

Admin → **Organization Attendance Visibility**:

- **Org Attendance** — records, filters, CSV export
  (`GET /api/v1/attendance/admin/records`).
- **3-Source Reconciliation** — biometric vs system-login vs TCR
  (`GET /api/v1/attendance/admin/reconciliation`).
- **Login / Logout** — session-level check-in/out
  (`GET /api/v1/attendance/admin/login-logout`).
- **Login Activity** — the new per-event audit table (§3).
- **Desktop Enforcement** — blocked clock-ins, heartbeat-loss closures,
  invalid check-ins.
- **Exceptions & TCR** — attendance exceptions and TCR review.
- **Override History** — final-status overrides (HR only when
  `allow_admin_override` is false).
- **Employee Profile** — per-employee attendance drill-down.

Attendance corrections: employees request, HR/Admin decide
(`POST /api/v1/attendance/corrections/{id}/decision`).
Reconciliation rules are versioned and published
(`PUT /api/v1/attendance/reconciliation-rules`).

## 10. Leave, TCR and projects

- **Leave:** types, policies and balances are DB-driven
  (`/api/v1/leave/*`). Live evidence: a 1-day leave moved a balance
  6.000 → 5.000.
- **TCR (daily time-card report):** employees file one per day
  (`PUT /api/v1/tcr/daily/{workDate}`), minimum **405 minutes**; Team Lead /
  Manager reviews. Approving TL must share a project team with the
  employee, otherwise the decision 404s.
- **Projects:** create, members, milestones, tasks, progress
  (`/api/v1/projects/*`). Task progress is a real percentage (live: 50%).
- **Finance:** project finance, expenses, invoices, revenue
  (`/api/v1/finance/*`, `/api/v1/projects/{id}/finance`). CSV export is
  available; there is no Excel/PDF export in this build.

## 11. Shifts and weekly schedules

- Shifts (`/api/v1/shifts/*`) and weekly work schedules
  (`/api/v1/work-schedules/*`) are versioned: create → publish → assign
  (`POST /api/v1/shift-assignments/bulk`, `POST /api/v1/employees/{id}/shift-assignments`).
- A schedule version's days set working days vs weekly offs
  (`PUT /api/v1/work-schedules/{id}/days/{dayOfWeek}`). Publish a new
  version to change Sundays (see §7).

## 12. Notifications and automations

- Notification rules (`GET/PUT /api/v1/admin/notification-rules/{event}`)
  and delivery history; automations
  (`GET/PUT /api/v1/admin/automations/{type}`, retry executions).
- Delivery is by email (Hostinger SMTP) and in-app notifications
  (`GET /api/v1/notifications`).

## 13. First-time setup

After `php artisan migrate`, run `php artisan eev:bootstrap-admin` (also
run automatically by the Render entrypoint). The first admin then completes
the restricted initial organization setup in the portal (offices, shifts,
first employees) before normal use.

## 14. What this manual does not cover

- **KPI scoring and payroll rules** — pending Director Sir's reply (§0).
- **Live ADMS hardware** — the ADMS server and CSV file import are built
  and verified (`POST /api/v1/biometric/devices/{id}/attendance-imports/*`);
  live device operation has not been proven on hardware.
- **Live Electron idle test** — the 6-minute no-input test must be run on a
  real Windows machine by the demo operator.
