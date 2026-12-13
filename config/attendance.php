<?php

return [
    'allow_admin_override' => (bool) env('ATTENDANCE_ALLOW_ADMIN_OVERRIDE', false),
    'missed_logout_grace_minutes' => (int) env('ATTENDANCE_MISSED_LOGOUT_GRACE_MINUTES', 60),
    'export_max_rows' => (int) env('ATTENDANCE_EXPORT_MAX_ROWS', 5000),
];
