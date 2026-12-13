# Notification Automations — PDF §10

Four attendance automations built on the existing notification system
(`NotificationPublisher`, `notification_rules`, in-app inbox + email).
Channels are **in_app + email only** — WhatsApp/SMS/push are out of scope
per the spec's future scope. Every alert is triggered by a real evaluated
condition; there are no fake or seeded notifications.

## The four automations

| Event key | Trigger | Recipients | Dedupe |
|---|---|---|---|
| `attendance.late_login` | First clock-in of the day after shift start + the shift's `arrival_grace_minutes` | Employee + team leads + primary reporting manager | One per employee per day |
| `attendance.idle_alert` | A `system_idle` activity interval of at least the idle threshold (admin-configurable, default 300s) during a work session | Employee + team leads | One per idle episode (interval id) |
| `attendance.logout_reminder` | Employee still clocked in in `[shift_end − logout_reminder_lead_minutes, shift_end + missed-logout grace]` | Employee only | One per employee per day |
| `attendance.low_productivity` | Completed day's productivity % (effective `system_active_seconds` / active + idle, same figures as the work-mode summary and monthly analytics) below the configured minimum | Employee + team leads | One per employee per day |

Evaluator: `App\Services\Employees\AttendanceAlertService::evaluate(?CarbonImmutable $now)`,
which returns per-event counts. Idempotency is enforced by
`NotificationPublisher` idempotency keys (`late-login:{day}`, `idle-alert:{interval}`,
`logout-reminder:{day}`, `low-productivity:{day}`), so re-running the
evaluation never duplicates an alert.

## On-demand + automatic

```bash
php artisan notifications:evaluate
# attendance.late_login: N notification(s) created.
# attendance.idle_alert: N notification(s) created.
# attendance.logout_reminder: N notification(s) created.
# attendance.low_productivity: N notification(s) created.
# Total: N notification(s) created.
```

Scheduler (`routes/console.php`): `notifications:evaluate` runs **every 5
minutes** with `withoutOverlapping()`.

## Where the thresholds are configured (Admin portal)

- **Late-login grace**: the shift's `arrival_grace_minutes` (per-shift field).
- **Idle threshold**: Admin idle control setting (`IdleControlSetting`,
  default 300s).
- **Logout reminder lead**: Policy Settings → `notifications.logout_reminder_lead_minutes`
  (default 30, range 5–240). The upper bound is the existing missed-logout
  grace `attendance.missed_logout_grace_minutes` (default 60).
- **Productivity minimum**: Policy Settings → `notifications.min_productivity_percent`
  (default 60, range 0–100).
- **Per-event channels / enable/disable**: Admin → Notification Rules. All four
  events are listed there (`AdminConfigurationService::EVENTS`) with their
  recipient rules. Note: the rules' `after_minutes` / `repeat_minutes` are
  **not** used by this evaluator — each automation's timing lives in its own
  policy above; the rule's `enabled` flag and `channels` are honoured
  (a disabled rule suppresses that automation; no rule row = enabled, in-app).

## Admin visibility

- Personal inbox: `GET /api/v1/notifications` — filterable by
  `?event_key=attendance.late_login` (and the other event keys).
- Admin notification log: `GET /api/v1/admin/notifications` (Admin-gated) —
  filters `event_key`, `employee_id`, `category`, `channel`, `from`, `to`.
  Every notification's `data` JSON carries the trigger (`event_key`), the
  employee the alert is about (`employee_id`, `employee_name` — distinct
  from the recipient), and the timestamp (`created_at`).

## Email path

Email rows are delivered by the existing `DeliverNotificationEmail` job
(`notifications:dispatch`); a notification is marked `delivered` only after
the mailer accepts it. Mail goes through the configured SMTP (Hostinger in
`.env`); no provider is invented and no password is recorded anywhere.

## Live verification (2026-12-12, scratch server :8125 + scratch SQLite)

Seeded 4 scenarios and ran `notifications:evaluate` twice:

- 1st run: `late_login 3, idle_alert 4, logout_reminder 1, low_productivity 2`
  — total 10 (in-app 10, email 3, total rows 13).
- 2nd run: `0` for every event (dedupe proven).
- Employee A inbox `?event_key=attendance.late_login` → total 1; idle → 0.
- Admin log `?event_key=attendance.late_login` → total 6 (3 in-app + 3 email);
  `?employee_id=<A>` → 6 (every late-login row is about employee A).
- Admin notification-rules list contains all 4 events.
- `schedule:list` shows `notifications:evaluate` every 5 minutes.
- One late-login email row delivered through `DeliverNotificationEmail` to a
  local SMTP sink: status `delivered`, message captured (subject
  "Late login — Employee Live"). No real addresses were contacted.

## Tests

`tests/Feature/AttendanceAlertServiceTest.php` — 11 tests, 86 assertions:
trigger met → exact recipients + content; trigger not met → none; dedupe by
running the evaluation twice; disabled rule suppresses; email path via
`Mail::fake()`; inbox `event_key` filter; admin log (trigger/employee/time);
admin rules list contains the 4 events; non-admin forbidden.
