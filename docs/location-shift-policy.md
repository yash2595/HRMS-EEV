# Location, Shift and Overtime Policy — Engineering Status

**Status:** partial implementation, not production-ready. This document records the current code and the work that still needs review. Defaults below are engineering defaults, not approved HR policy.

## What the current code does

The backend uses the employee's effective work schedule, work date/time zone, active holiday and approved leave records, effective office assignment, existing WFH approvals, official field-duty approvals, and server time to build a policy decision. A pure policy engine returns an allow/deny result, a shift window, whether an interval may count, a reason/action, policy version and overtime status.

Shift windows use `[shift start, shift end)`: the start belongs to the shift; the end belongs to post-shift. An in-shift or pre-shift office session can count only with verified location. Outside work during a shift needs an active WFH or field-duty approval. Post-shift remote access is allowed until the configured cutoff, but overtime remains pending/not credited when the required base shift is incomplete. Unknown location is denied during login by default and never makes work countable.

The policy runs at password sign-in, again when MFA finishes, when attendance sessions start, at desktop heartbeats and for each accepted desktop activity interval. Raw desktop activity intervals remain unchanged. The latest linked policy decision controls whether a desktop interval contributes to work summaries and TCR evidence. Legacy intervals are marked `LEGACY_UNVERIFIED` and non-countable until reviewed.

If one immutable desktop interval crosses a shift/cutoff boundary or a confirmed office-location state change, that whole interval is retained but marked non-countable as `POLICY_BOUNDARY_CROSSED`. This avoids crediting time across mixed policy states. Exact partial credit by splitting the decision range is not implemented yet, so this conservative under-count remains a release blocker.

The desktop companion asks for location only when the server says an office System Work session needs it. The employee must enable sharing in the companion. Samples are sent only with that choice and are not requested for remote/WFH work. Three recent outside readings are required before an outside state is confirmed; a missing, stale or inaccurate reading prevents the office lease from being renewed.

## Data and API flow

1. The signed-in employee starts an attendance/work-mode session through existing APIs.
2. The paired Electron companion requests the existing authenticated `POST /api/v1/desktop/heartbeat` endpoint over HTTPS. The endpoint may return `location_sample_required` and the current `location_status`.
3. If office location is required and the employee opts in, the companion sends `location_sharing_enabled: true` and an optional `location_sample` with latitude, longitude, accuracy and a UTC capture time. Server validation and the effective office geofence decide `verified`, `outside_geofence`, `inaccurate` or `unavailable`.
4. The companion uploads activity through the existing `POST /api/v1/desktop/activity-batches` endpoint. The backend stamps a new append-only decision for each accepted interval. Replayed event UUIDs are handled by the existing activity-sync idempotency path.
5. Work summaries and daily TCR evidence use the policy countability flag. A missing decision is treated as non-countable.

The `attendance_policy_decisions` table stores source IDs, decision result, window, location state, reason, action, approval reference, flags, policy version, overtime status and evaluation time. The existing `attendance_location_records` table receives the new `continuous_sample` event type; no second location table is introduced. Its existing session/event/time index is reused.

## Configuration currently present

These keys are read from `config/attendance_policy.php`. Values are environment-backed, but there is not yet an administrator-managed, effective-dated policy history.

| Environment key | Default | Purpose |
| --- | ---: | --- |
| `ATTENDANCE_POLICY_VERSION` | `location-shift-v1` | Version written on new decisions |
| `ATTENDANCE_PENDING_LOGIN_ON_UNVERIFIABLE` | `false` | Whether a login can proceed while location is unknown; unknown time remains non-countable |
| `ATTENDANCE_MIN_BASE_SHIFT_PERCENT` | `100` | Countable base-shift percentage required before overtime may be credited |
| `ATTENDANCE_MAX_OT_PER_DAY_MINUTES` | `180` | Proposed daily standing overtime limit |
| `ATTENDANCE_MAX_OT_PER_WEEK_MINUTES` | `900` | Proposed weekly standing overtime limit |
| `ATTENDANCE_OT_AUTOCLOSE_MINUTES` | `60` | Close/cut off overtime before the next assigned shift |
| `ATTENDANCE_LOCATION_MAX_AGE_SECONDS` | `120` | Maximum location sample age |
| `ATTENDANCE_LOCATION_SAMPLE_INTERVAL_SECONDS` | `15` | Expected sample spacing |
| `ATTENDANCE_OUTSIDE_CONFIRMATION_SAMPLES` | `3` | Consecutive outside readings to confirm a walk-out |
| `ATTENDANCE_MAX_LOCATION_ACCURACY_METERS` | `150` | Additional sample accuracy ceiling; the existing login geofence can impose a stricter limit |

These defaults need management/HR/IT approval before production activation. `policy_version` is presently a configured label, not a versioned policy registry. Overtime standing approval records, manager weekly bulk review, escalation notifications, and durable per-policy effective dates are not integrated by this change.

## Reason codes and employee actions

| Reason/flag | Meaning | Next action |
| --- | --- | --- |
| `PRE_SHIFT_NO_WFH`, `IN_SHIFT_NO_WFH` | Outside office without an active approval | Return to the assigned office, retry location, or request WFH |
| `LOCATION_UNVERIFIABLE` | No recent reliable evidence | Enable location permission/sharing or contact HR if it persists |
| `OUTSIDE_OFFICE` | Consecutive samples confirm the employee left the office | Return to the office or request WFH; affected time is not counted |
| `NO_SHIFT_ASSIGNED` | No valid shift instance could be resolved | Contact HR/manager to correct the schedule |
| `BASE_SHIFT_INCOMPLETE` | Required countable base time is not proven | Overtime is recorded as not credited; request authorized review |
| `OVERTIME_CUTOFF_REACHED` | The next-shift cutoff has passed | Start a new, currently authorized work session |
| `PREVIOUS_OVERTIME_WINDOW_UNRESOLVED` | Adjacent shift/cutoff data is ambiguous | Contact HR; do not rely on automatic time credit |
| `POLICY_CONFIGURATION_INVALID` | Server policy settings are invalid | Administrator fixes configuration; fail closed |
| `POSSIBLE_VPN_OR_SPOOF` | Conflicting evidence was supplied to the pure engine | Manual review; do not apply an automatic penalty |
| `LEGACY_UNVERIFIED` | Historical interval predates policy decisions | HR/authorized reviewer decides whether it can be reconciled |

## Investigation runbook

When an employee says sign-in was denied or work time was not counted:

1. Check the employee's effective shift, business time zone, holiday/leave and effective office assignment for that exact instant.
2. Check whether WFH or official field duty was approved, active and not revoked at that instant. A request that is only submitted is not approval.
3. Check the latest policy decision's `policy_version`, `window_type`, `location_status`, `countable`, reason and action. Do not edit raw activity intervals to fix a decision.
4. For an office check, confirm the operating system granted location access, the employee enabled sharing, the sample is recent/accurate, and the assigned office has approved coordinates and radius.
5. If an approval/schedule was wrong, use an authorized correction/re-evaluation process after it is implemented. Preserve the original decision and record who changed what and why.
6. Do not send coordinates, credentials, MFA values or employee identity into general application logs or screenshots. Restrict access to raw location rows.

## Privacy and safe-use limits

New desktop GPS collection is opt-in and limited to active office System Work. Remote/WFH sessions do not request or transmit GPS. Raw coordinates are stored in the existing location table when submitted. This change does **not** implement the proposed 90-day retention/purge/aggregation job, an employee-visible location history, or a role-scoped raw-coordinate review screen. Those need explicit privacy/management review before production use.

The current implementation uses GPS/geofence evidence only. BSSID/SSID and public-IP/CIDR evidence, VPN conflict detection from real sources, spoof/impossible-travel review queues, offline policy snapshots, retroactive policy re-evaluation, multi-device union accounting, manager notifications, and 48-hour soak/performance evidence are not implemented or verified. Do not represent these as working features.

## Verification record

On 2026-12-09:

- Electron suite: `cd desktop; npm test` — 61 passed, 0 failed, 0 skipped.
- Node syntax: `node --check` passed for `src/main.cjs`, `src/renderer.js`, `src/preload.cjs` and `src/desktop-api-client.cjs`.
- PHP policy runtime smoke: 7 pure-engine cases passed (outside at shift start, inside at shift start, exact shift end, unknown location fail-closed, approved WFH, invalid configuration fail-closed and a raw interval crossing a shift boundary). This is a small CLI smoke check, not the missing PHPUnit matrix.
- Work-summary runtime smoke passed: a missing policy decision contributed zero system/active seconds and remained unknown; a verified decision contributed its interval.
- PHP syntax checks passed for all changed PHP files.
- `git diff --check` passed after removing an extra end-of-file blank line.
- Laravel is 13.44.1 and requires PHP >= 8.3; the available CLI is PHP 8.2.12. Therefore PHPUnit, Pint and Laravel integration/full regression tests could not run here.
- No migration, DB command, live office/home test or production/Aiven connection was run. The migration and MySQL behavior remain unverified.

## Open decisions and recommended defaults

These recommendations are not approvals:

1. Early arrival: keep as separately labelled pending overtime; do not add it to base-shift minutes.
2. Base shift threshold: 100% of scheduled required minutes, with any approved half-day/leave treatment explicitly configured.
3. Pre-shift outside: deny login; no interval/session is created.
4. Unknown location during shift: block login by default (`ATTENDANCE_PENDING_LOGIN_ON_UNVERIFIABLE=false`); never count unknown intervals.
5. Overtime: keep proposed 180 minutes/day and 900 minutes/ISO week as configuration only. Require a real standing approval and manager bulk review before any automatic credit. Weekend/holiday time stays pending until HR defines paid-vs-comp-off treatment.
6. Breaks: exclude approved breaks from work totals; leaving the office during a recorded break should not create an outside-work penalty.
7. Escalation: configure the employee's manager, then an alternate manager/HR; block self-approval and audit every escalation. HR must approve the actual timing.
8. Evidence mode: keep GPS geofence as the only active evidence until IT supplies trusted office BSSID/CIDR values and management approves precedence. Do not infer office presence from VPN alone.
9. WFH quota and outing: keep quota disabled until policy is approved; reuse existing approved official-duty/field-duty records for client visits.
10. Location retention: recommend raw coordinates retained for at most 90 days, then aggregate/purge, subject to privacy/legal approval; access should be least-privilege and audited.
11. Denied-attempt manager notifications: default to no per-attempt manager notification; retain a restricted audit trail and notify only on approved repeated-risk thresholds.
