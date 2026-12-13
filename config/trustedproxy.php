<?php

/**
 * Trusted reverse proxies (security fix, Dec 2026 — Worker C H1).
 *
 * `trustProxies(at: '*')` made `$request->ip()` client-controlled via
 * X-Forwarded-For, which let anyone rotate the header and get a fresh
 * login-throttle budget per spoofed IP. Only the loopback addresses
 * plus the proxy IPs/CIDRs listed here are trusted; every other client
 * IP is the real socket peer (REMOTE_ADDR). Loopback is always merged
 * in by bootstrap/app.php even when TRUSTED_PROXIES is set — on Render
 * the edge router reaches the container over ::1, and a value without
 * loopback (e.g. `10.0.0.0/8` alone) left X-Forwarded-Proto ignored,
 * so every desktop endpoint 426d on live (2026-12-13). `*` is rejected.
 *
 * - Local dev / single-host deploy: leave the default (loopback only).
 * - Behind a real reverse proxy (e.g. Render): set TRUSTED_PROXIES to the
 *   proxy's IPs/CIDRs, e.g. `TRUSTED_PROXIES=10.0.0.0/8,203.0.113.5`.
 *   Never set it to `*`.
 */
return [
    'proxies' => array_values(array_filter(array_map(
        'trim', explode(',', (string) env('TRUSTED_PROXIES', '127.0.0.1,::1')),
    ), static fn (string $proxy): bool => $proxy !== '')),
];
