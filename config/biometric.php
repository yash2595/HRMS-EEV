<?php

return [
    // Lifetime of a biometric device-ingestion API credential (days).
    'credential_ttl_days' => (int) env('BIOMETRIC_CREDENTIAL_TTL_DAYS', 30),

    // Punches ahead of server time are rejected (batch A2). Skew
    // tolerance in seconds; zero means any future punch is rejected.
    'future_punch_skew_seconds' => (int) env('BIOMETRIC_FUTURE_PUNCH_SKEW_SECONDS', 0),

    // Punch pairing by order (device only shows clock-in): rapid
    // duplicate grace, and the stale open-pair cap past which a punch
    // is flagged instead of closing/opening beside the stale pair.
    'punch_pairing' => [
        'duplicate_grace_seconds' => (int) env('BIOMETRIC_DUPLICATE_GRACE_SECONDS', 120),
        'max_open_pair_seconds' => (int) env('BIOMETRIC_MAX_OPEN_PAIR_SECONDS', 18 * 3600),
    ],
];
