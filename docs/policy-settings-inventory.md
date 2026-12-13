# HRMS — Business-Policy Inventory (Admin Policy Settings, Dec 2026)

Audit §7 rows #22/#23/#24/#26: the attendance-rules / admin-policies area was
0.5/3 = 17% because every business policy was an env/code constant. This
document is the full inventory behind `App\Services\Employees\PolicySettings`
(`policy.*` keys in `system_settings`, same pattern as `OfficeHoursSetting` /
`IdleControlSetting`, no new tables). Every value falls back to today's
config default when unset, so existing behaviour never breaks.

## A. Now admin-configurable (PolicySettings store)

| # | Policy (store key `policy.…`) | Default | Range | Read by (file:line) |
|---|---|---|---|---|
| 1 | `login.location_max_age_seconds` | 120s | 30–600 | `LoginLocationPolicy.php:83` (login freshness), via `timestampError()` |
| 2 | `login.location_max_accuracy_meters` | 500m (worktree `.env` overrides to 100m) | 50–5000 | `LoginLocationPolicy.php:32`, `OfficeGeofenceService.php:117`, `AttendanceLocationVerifier.php:149`, `LoginRequirementsController.php:48` (max-accuracy shown to the login page) |
| 3 | `login.location_future_skew_seconds` | 10s | 0–60 | `LoginLocationPolicy.php:84` |
| 4 | `login.geofence_max_office_radius_meters` | 5000m | 100–50000 | `OfficeGeofenceService.php:111`, `OrganizationCatalogController.php:185` (office create/update validation cap) |
| 5 | `login.geofence_hr_exemption_max_days` | 90d | 1–365 | `LoginGeofenceExemptionController.php:83` |
| 6 | `login.geofence_hr_exemption_min_reason_length` | 10 chars | 1–100 | `LoginGeofenceExemptionController.php:71,76,162,220,230` |
| 7 | `attendance.min_base_shift_percent` | 100% | 0–100 | `AttendancePolicyEngine.php:170` via `PolicySettings::policyConfig()` |
| 8 | `attendance.max_ot_per_day_minutes` | 180 | 0–1440 | `AttendancePolicyEngine.php:176` via `policyConfig()` (applies only when no per-standing cap is set; the resolver passes none) |
| 9 | `attendance.max_ot_per_week_minutes` | 900 | 0–10080 | `AttendancePolicyEngine.php:177` via `policyConfig()` |
| 10 | `attendance.ot_autoclose_minutes_before_next_shift` | 60 | 0–1440 | `AttendancePolicyContextResolver.php:42` (overtime cutoff = next shift start − this) |
| 11 | `attendance.pending_login_on_unverifiable` | false | bool | `AttendancePolicyEngine.php` via `policyConfig()` |
| 12 | `attendance.pending_login_on_missing_shift` | true | bool | `AttendancePolicyEngine.php` via `policyConfig()` |
| 13 | `attendance.missed_logout_grace_minutes` | 60 | 0–1440 | `AdminAttendanceVisibilityService.php:242` (missed-logout flag) |
| 14 | `attendance.location_max_age_seconds` | 120s | 30–600 | `DesktopActivitySyncService.php:410,432`, `DesktopDeviceService.php:694,772` (interval location verification) |
| 15 | `attendance.location_max_accuracy_meters` | 150m | 50–5000 | `DesktopDeviceService.php:702` |
| 16 | `attendance.outside_confirmation_samples` | 3 | 1–10 | `DesktopActivitySyncService.php:433`, `DesktopDeviceService.php:770` |
| 17 | `attendance.location_sample_interval_seconds` | 15s | 5–300 | `DesktopActivitySyncService.php:434`, `DesktopDeviceService.php:771` |
| 18 | `desktop.heartbeat_freshness_seconds` | 90s | 30–600 | `DesktopSessionHandoffService::heartbeatMaxAgeSeconds()` → `desktopReadinessStatus()` (`max_age_seconds`, clock-in readiness). Precedence: policy value → legacy key `desktop.system_work_required_heartbeat_max_age_seconds` (kept working, clamped 30–600) → config default |
| 19 | `desktop.mid_session_heartbeat_grace_seconds` | 180s | 0–3600 | `WorkModeService.php:170` (live-session staleness) |
| 20 | `desktop.count_grace_period_as_tracked` | false | bool | `WorkModeService.php:171` |
| 21 | `desktop.presence_online_seconds` | 45s | 15–600 | `DesktopPresenceService.php:67`, `LiveUpdatesService.php:53,105`, `WorkspaceDashboardService.php:327` |
| 22 | `desktop.clock_in_exemption_max_days` | 30d | 1–90 | `DesktopClockInExemptionController.php:78` |
| — | `attendance.idle_threshold_seconds` | 300s (60–3600) | — | Owned by `IdleControlSetting` (tracking build, audit #26); the store only surfaces it read-only in `all()` / `idleThresholdSeconds()` — no second threshold was built |

`policyConfig()` returns `config('attendance_policy')` with keys 7–12
overridden; the three engine call sites that passed `config('attendance_policy')`
verbatim (`AttendanceLocationVerifier`, `AttendancePolicyDecisionService`,
`AttendanceService`) now pass `policyConfig()`.

## B. Already DB-driven — no code constant to move (NOT in the store)

| Policy | Where the admin changes it today |
|---|---|
| Leave accrual (`monthly_accrual_days`), annual entitlement, carry-forward cap (`maximum_carry_forward_days`), half-day allowed | `leave_policy_rules` table via `LeaveManagementController` (policy publish endpoint); `LeaveBalanceService` reads the DB rule per leave type |
| Leave application rules: advance notice days, exclude weekly-offs/holidays, unpaid allowed, sandwich review, balance-shortfall behaviour, required documents | `leave_policies.application_rules` JSON, same publish endpoint; `LeaveApplicationService` reads them |
| Leave encashment | No rule exists anywhere (no code, no table) — nothing to make configurable; needs a product decision, not a store key |
| Break policy (`break_duration_minutes`) | Per-shift DB field `shifts.break_duration_minutes`; read in `AttendanceScheduleContextResolver.php:150`, `AttendanceSummaryCalculator.php:57`, `WorkScheduleResolver.php:145`. Breaks themselves are recorded break intervals, subtracted in `WorkModeSummaryCalculator` |
| Weekly-off | Per-day DB field `weekly_work_schedule_days.is_weekly_off` (schedule version publish API) |
| Shift arrival / departure grace | Per-shift DB fields `shifts.arrival_grace_minutes` / `departure_grace_minutes` (0–240, `WorkScheduleService`); read in `AttendanceSummaryCalculator`, `LoginLocationDecisionService`, `WorkScheduleResolver` |
| TCR late grace | Per-version DB field `attendance_reconciliation_rule_sets.tcr_late_grace_minutes` (default 30 when no active set), `AttendanceReconciliationReviewService::publishRules()` |
| Office hours | `OfficeHoursSetting` (`office.hours`, 09:00–18:00 default) — pre-existing |
| Idle threshold + manual idle adjustment | `IdleControlSetting` — pre-existing (tracking build) |
| Notification rules (events, delays, channels) | `AdminConfigurationService` rules — pre-existing |
| Finance monthly cost-basis hours | `finance.monthly_cost_basis_hours` system setting — pre-existing |

## C. Stays hardcoded in code (technical limits, not business policy)

| Constant | Value | Where | Why it stays in code |
|---|---|---|---|
| `desktop.maximum_interval_seconds` | 300s | `DesktopActivitySyncService.php:524`, `config/desktop.php` | Lease-bound integrity limit: an interval may not exceed one 5-min offline lease; raising it would accept overlapping/unsigned time |
| `desktop.maximum_idle_interval_seconds` | 3600s | `DesktopActivitySyncService.php:525` | Same lease/integrity bound for the retroactive-idle slice (desktop slices idle ≤240s anyway) |
| `desktop.maximum_batch_intervals` / `maximum_batch_bytes` | 50 / 65536 | `DesktopActivityController.php:14`, `config/desktop.php` | Request-size / abuse guard, not a business rule |
| `desktop.maximum_sync_age_hours` | 24h | `DesktopActivitySyncService.php:37` | Anti-replay bound: syncs older than a day are rejected |
| `desktop.maximum_future_skew_seconds` | 30s | `DesktopActivitySyncService.php:36`, `DesktopSessionHandoffService.php:908` | Clock-skew tolerance for interval timestamps (anti-replay) |
| `desktop.maximum_client_clock_skew_seconds` | 120s | `DesktopDeviceService.php:396,696` | Device-clock trust bound for leases/location samples |
| `desktop.offline_authorization_minutes` | 5 min | `DesktopActivitySyncService.php:35`, `DesktopDeviceService.php:413` | Offline lease length (security: how long a stolen lease is usable) |
| `desktop.enrollment_ttl_minutes` | 5 min | `DesktopDeviceService.php:108` | Pairing-code single-use TTL (security) |
| `desktop.credential_ttl_days` | 30d | `DesktopDeviceService.php:217,556` | Device credential rotation (security) |
| `desktop.session_handoff_ttl_seconds` | 90s | `DesktopSessionHandoffService.php:459` | Handoff single-use TTL (security) |
| `desktop.session_pulse_interval_seconds` | 60s | `DesktopSessionLifecycleController.php:57` | Browser session pulse cadence |
| `desktop.heartbeat_seconds` | 15s | `config/desktop.php` | Desktop heartbeat cadence (client behaviour) |
| `desktop.maximum_browser_session_hours` | 12h | `DesktopSessionHandoffService.php:939,957` | Session-lifetime safety cap |
| `desktop.clock_in_exemption_min_reason_length` | 10 chars | `DesktopClockInExemptionController.php:72,202` | Input-validation rule, not a policy value |
| `desktop.require_pairing_for_clock_in` | true | `config/desktop.php` | Product invariant (clock-in requires a paired desktop unless HR-exempt) |
| `auth.location.*_exemption_sources`, `non_office_bound_roles`, `login_geofence_exemptions_enabled` | env lists | `config/auth.php`, `LoginLocationDecisionService.php:48,59,396` | Security-affecting deployment config: which exemption sources exist at all. Changing the *set* of sources is a deployment decision; the durations/reasons for HR exemptions are in the store (§A #5–6) |
| `auth.location.timezone` | Asia/Kolkata | `LoginLocationDecisionService.php:149,164` | Deployment locale; office hours carry their own timezone |
| `auth.location.attendance_test_geofence_bypass_until` | env | `OfficeGeofenceService.php:146` | Test-only bypass with an expiry; must never be admin-editable |
| `overtime.eligible_categories` | `['after_shift']` | `config/overtime.php`, `OvertimeRequestService.php` | Category allowlist (which overtime kinds exist); minutes/caps are in the store (§A #8–10) |
| `attendance_policy.policy_version` | `location-shift-v1` | `config/attendance_policy.php` | Engine contract version, not a tunable |
| MFA challenge TTL, password-reset expiry/throttle, invitation expiry, login throttles, session encryption | various | `config/auth.php`, `config/fortify.php`, `config/sanctum.php` | Security parameters (token lifetimes, rate limits) |
| `official_duty.retrospective_days` | 0 | `config/official_duty.php` | Disabled-until-approved business flag; needs a policy decision to enable, not an admin toggle |
| Project finance tax rate / allocation methods, project task statuses/transitions, admin-dashboard pagination/chart limits, onboarding video settings | various | `config/project_finance.php`, `config/projects.php`, `config/admin_dashboard.php`, `config/onboarding.php` | Finance/product constants outside the attendance-policy area; tax rate is a finance setting, not an attendance policy (and KPI/payroll are out of scope by user decision) |

## D. What this changes for audit §7

- #24 (configurable policies: min working hours, allowed idle, break, grace) —
  PARTIAL→DONE for the code-constant half: min base-shift %, idle threshold
  (pre-existing), all grace timings (login, attendance, heartbeat, missed
  logout, TCR via DB, shift via DB) are now admin-configurable. Break stays
  per-shift DB (was already admin-configurable). No KPI/payroll rule was
  invented (out of scope — user to ask his sir).
- #22 (idle deductions) — NOT in this build: no payroll engine exists to
  deduct against; the policy values that would feed one (idle threshold,
  min base-shift %) are now configurable.
- #23 (payroll impact) — NOT DONE by design (PRD Phase 6, out of scope).
- #26 (admin idle controls) — threshold + manual adjustment were DONE in the
  tracking build; this build adds no duplicate.
