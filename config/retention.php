<?php

/*
|--------------------------------------------------------------------------
| Record retention (scheduled cleanup — records:prune)
|--------------------------------------------------------------------------
|
| Conservative defaults for the daily off-peak pruning job. Only
| operational/ephemeral rows are ever pruned here — never attendance,
| TCR, leave, overtime, payroll or audit records, which may be needed
| for audit / payroll disputes and have no approved deletion rule.
|
| - sessions: portal login sessions idle longer than BOTH the
|   configured session lifetime and this many days. The attendance
|   clock-in session is a different table and is never touched.
| - password_reset_tokens: tokens older than this many days (they
|   expire after 60 minutes; rows with no created_at are kept because
|   their age cannot be proven).
| - failed_jobs / job_batches: finished/failed queue bookkeeping
|   older than this many days (ops debugging window). Unfinished
|   batches are never pruned.
| - notifications: only rows that are READ, DELIVERED and read longer
|   ago than this many days. Unread, pending, failed and suppressed
|   rows are never pruned (inbox + Admin mail-failure visibility /
|   manual retry depend on them).
| - orientation playback events keep their own setting:
|   config('onboarding.orientation_playback_events_retention_days').
|
| A value below 1 day is treated as the default — a blank/zero env
| entry must never turn cleanup into "delete everything".
*/

return [
    'sessions_idle_days' => (int) env('RETENTION_SESSIONS_IDLE_DAYS', 7),
    'password_reset_tokens_days' => (int) env('RETENTION_PASSWORD_RESET_TOKENS_DAYS', 7),
    'failed_jobs_days' => (int) env('RETENTION_FAILED_JOBS_DAYS', 90),
    'job_batches_days' => (int) env('RETENTION_JOB_BATCHES_DAYS', 90),
    'read_notifications_days' => (int) env('RETENTION_READ_NOTIFICATIONS_DAYS', 365),
];
