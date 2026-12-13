<?php

return [
    'orientation_provider' => env('ONBOARDING_ORIENTATION_PROVIDER', 'youtube'),
    'orientation_version' => env('ONBOARDING_ORIENTATION_VERSION', 'youtube-5F9Ys0z9i0Q-v1'),
    'orientation_duration_seconds' => (int) env('ONBOARDING_ORIENTATION_DURATION_SECONDS', 1507),
    'orientation_youtube_video_id' => env('ONBOARDING_ORIENTATION_YOUTUBE_VIDEO_ID', '5F9Ys0z9i0Q'),
    'orientation_storage_disk' => env('ONBOARDING_ORIENTATION_STORAGE_DISK', 'private'),
    'orientation_storage_key' => env('ONBOARDING_ORIENTATION_STORAGE_KEY'),
    'orientation_sha256' => env('ONBOARDING_ORIENTATION_SHA256'),
    'orientation_min_playback_rate' => (float) env('ONBOARDING_ORIENTATION_MIN_PLAYBACK_RATE', 0.75),
    'orientation_max_playback_rate' => (float) env('ONBOARDING_ORIENTATION_MAX_PLAYBACK_RATE', 1.5),
    'orientation_max_heartbeat_seconds' => 30,
    'orientation_heartbeat_seconds' => (int) env('ONBOARDING_ORIENTATION_HEARTBEAT_SECONDS', 10),
    'orientation_resume_rewind_seconds' => (int) env('ONBOARDING_ORIENTATION_RESUME_REWIND_SECONDS', 5),
    'orientation_completion_coverage_pct' => (float) env('ONBOARDING_ORIENTATION_COMPLETION_COVERAGE_PCT', 98.0),
    'orientation_end_tail_seconds' => (int) env('ONBOARDING_ORIENTATION_END_TAIL_SECONDS', 30),
    'orientation_hidden_pause_seconds' => (int) env('ONBOARDING_ORIENTATION_HIDDEN_PAUSE_SECONDS', 10),
    'orientation_muted_credit_limit_seconds' => (int) env('ONBOARDING_ORIENTATION_MUTED_CREDIT_LIMIT_SECONDS', 60),
    'orientation_attention_idle_minutes' => (int) env('ONBOARDING_ORIENTATION_ATTENTION_IDLE_MINUTES', 20),
    'orientation_attention_timeout_seconds' => (int) env('ONBOARDING_ORIENTATION_ATTENTION_TIMEOUT_SECONDS', 60),
    'orientation_playback_events_retention_days' => (int) env('ONBOARDING_ORIENTATION_EVENTS_RETENTION_DAYS', 90),
    'orientation_require_segment_fetch_proof' => (bool) env('ONBOARDING_ORIENTATION_REQUIRE_SEGMENT_PROOF', false),
];
