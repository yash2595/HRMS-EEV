<?php

/**
 * Trusted reverse proxies (security fix, Dec 2026 — Worker C H1).
 *
 * `trustProxies(at: '*')` made `$request->ip()` client-controlled via
 * X-Forwarded-For, which let anyone rotate the header and get a fresh
 * login-throttle budget per spoofed IP. Only the proxy IPs/CIDRs listed
 * here are trusted; every other client IP is the real socket peer
 * (REMOTE_ADDR).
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
