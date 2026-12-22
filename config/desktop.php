<?php

return [
    'api_base_url' => env('EEV_API_BASE_URL'),
    // Server-side installer download fallback: when public/downloads/
    // E2V-Workforce-Setup.exe is absent (e.g. Render testing, where the
    // installer is hosted on Drive), GET that path redirects here instead
    // of returning the SPA shell. On Hostinger the real file is served
    // directly and this is unused.
    // Server-side only. Do NOT fall back to VITE_EEV_DESKTOP_DOWNLOAD_URL:
    // that is a build-time frontend value (production = the relative
    // /downloads/... path), which can never satisfy the https:// redirect
    // check in routes/web.php and made this fallback silently dead.
    'installer_download_url' => env('EEV_DESKTOP_INSTALLER_DOWNLOAD_URL'),
    // The middleware still limits this opt-in to local app env + loopback host/peer.
    // Preserve the older env name while honoring the documented EEV-specific flag.
    'allow_loopback_http' => filter_var(env('EEV_DESKTOP_ALLOW_LOOPBACK_HTTP', false), FILTER_VALIDATE_BOOL)
        || filter_var(env('DESKTOP_ALLOW_LOOPBACK_HTTP', false), FILTER_VALIDATE_BOOL),
    // Server-side allowlist of socket peers (REMOTE_ADDR) that may use the
    // loopback-HTTP review bypass in addition to true loopback (127.0.0.0/8,
    // ::1). This is the ONLY way a non-loopback peer is ever trusted: the
    // Host header and X-Forwarded-For are client-controlled and are never
    // consulted by RequireDesktopTls. Example: the Docker bridge gateway
    // (172.17.0.1) when the Vite dev proxy forwards a local browser.
    // Leave empty in every deployed environment.
    'loopback_peers' => array_values(array_filter(array_map(
        'trim', explode(',', (string) env('DESKTOP_LOOPBACK_PEERS', '')),
    ), static fn (string $peer): bool => $peer !== '')),
    'enrollment_ttl_minutes' => 5,
    // Desktop companion credential lifetime (L2, Dec 2026): 30d -> 7d.
    // Tokens are re-issued on re-pair / rotation, so a shorter life only
    // bounds the damage of a stolen desktop token.
    'credential_ttl_days' => (int) env('DESKTOP_CREDENTIAL_TTL_DAYS', 7),
    'offline_authorization_minutes' => 5,
    'maximum_sync_age_hours' => 24,
    'maximum_future_skew_seconds' => 30,
    'maximum_client_clock_skew_seconds' => 120,
    'maximum_interval_seconds' => 300,
    // Retroactive idle (Dec 2026): a single idle interval may run past the
    // 300s active cap (e.g. 301s of no input counts as 301s idle, backdated
    // to the last input). The idle cap is therefore higher; the 5-minute
    // offline lease remains the binding constraint, because every interval
    // must still lie inside its lease window (issued..expires, <=300s), so
    // no accepted interval can exceed one lease even with this higher cap.
    // The desktop additionally slices idle into its own <=240s segments and
    // reclassifies already-stored active slices instead of merging them.
    'maximum_idle_interval_seconds' => (int) env('DESKTOP_MAXIMUM_IDLE_INTERVAL_SECONDS', 3600),
    'maximum_batch_intervals' => 50,
    'maximum_batch_bytes' => 65536,
    'heartbeat_seconds' => 15,
    // Idle threshold. Retroactive idle (Dec 2026): once no keyboard/mouse
    // input is observed for this long, the FULL period since the last input
    // counts as idle — the desktop backdates the transition to the last
    // input and reclassifies the active slices stored since then.
    'idle_threshold_seconds' => (int) env('DESKTOP_IDLE_THRESHOLD_SECONDS', 300),
    // 180s, not 90s: the companion heartbeats ~every 15-30s, but on a slow
    // DB a single heartbeat request can take 40-90s end to end, so a 90s
    // freshness window flipped a connected desktop to
    // DESKTOP_HEARTBEAT_STALE / DESKTOP_NOT_CONNECTED at clock-in
    // (2026-12-14 role-flow check, same class as Yash's live disconnect).
    'system_work_required_heartbeat_max_age_seconds' => (int) env('DESKTOP_HEARTBEAT_FRESHNESS_SECONDS', 180),
    'mid_session_heartbeat_grace_seconds' => (int) env('DESKTOP_MID_SESSION_HEARTBEAT_GRACE_SECONDS', 180),
    'count_grace_period_as_tracked' => (bool) env('DESKTOP_COUNT_GRACE_AS_TRACKED', false),
    // Every new work session requires a healthy paired E2V desktop.
    'require_pairing_for_clock_in' => true,
    'pairing_enforced_after_utc' => env('DESKTOP_PAIRING_ENFORCED_AFTER_UTC'),
    'pairing_employee_allowlist' => array_values(array_filter(array_map(
        'intval', explode(',', (string) env('DESKTOP_PAIRING_EMPLOYEE_ALLOWLIST', '')),
    ), static fn (int $employeeId): bool => $employeeId > 0)),
    'clock_in_exemption_min_reason_length' => (int) env('DESKTOP_CLOCK_IN_EXEMPTION_MIN_REASON_LENGTH', 10),
    'clock_in_exemption_max_days' => (int) env('DESKTOP_CLOCK_IN_EXEMPTION_MAX_DAYS', 30),
    'invalid_checkins_feature_deployed_at' => env('SYSTEM_WORK_ENFORCEMENT_DEPLOYED_AT'),
    'presence_online_seconds' => 45,
    // One-time session handoff links must survive a human copy-paste round
    // trip (portal -> copy -> switch window -> paste into companion -> Connect).
    // 90s was too short: on live, handoffs were issued but never consumed
    // (Dec 2026 incident) because the deep link was blocked and the paste
    // took longer than 90s. The code is single-use, so a 10-minute window
    // is safe.
    'session_handoff_ttl_seconds' => 600,
    'session_pulse_interval_seconds' => 60,
    'maximum_browser_session_hours' => (int) env('DESKTOP_MAXIMUM_BROWSER_SESSION_HOURS', 12),
];
