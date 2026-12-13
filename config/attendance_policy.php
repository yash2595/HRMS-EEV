<?php

return [
    // These defaults implement the supplied specification. Management should review
    // the overtime limits before individual standing approvals are activated.
    'policy_version' => env('ATTENDANCE_POLICY_VERSION', 'location-shift-v1'),
    'pending_login_on_unverifiable' => (bool) env('ATTENDANCE_PENDING_LOGIN_ON_UNVERIFIABLE', false),
    // A verified in-office check-in can start without a shift, but remains non-countable
    // and pending review until HR assigns the employee's schedule.
    'pending_login_on_missing_shift' => (bool) env('ATTENDANCE_PENDING_LOGIN_ON_MISSING_SHIFT', true),
    'min_base_shift_percent' => (int) env('ATTENDANCE_MIN_BASE_SHIFT_PERCENT', 100),
    'max_ot_per_day_minutes' => (int) env('ATTENDANCE_MAX_OT_PER_DAY_MINUTES', 180),
    'max_ot_per_week_minutes' => (int) env('ATTENDANCE_MAX_OT_PER_WEEK_MINUTES', 900),
    'ot_autoclose_minutes_before_next_shift' => (int) env('ATTENDANCE_OT_AUTOCLOSE_MINUTES', 60),
    'location_max_age_seconds' => (int) env('ATTENDANCE_LOCATION_MAX_AGE_SECONDS', 120),
    'location_sample_interval_seconds' => (int) env('ATTENDANCE_LOCATION_SAMPLE_INTERVAL_SECONDS', 15),
    'outside_confirmation_samples' => (int) env('ATTENDANCE_OUTSIDE_CONFIRMATION_SAMPLES', 3),
    'max_location_accuracy_meters' => (int) env('ATTENDANCE_MAX_LOCATION_ACCURACY_METERS', 150),
];
