<?php

/**
 * ADMS (iclock) device authentication (security fix, Dec 2026 — Worker C H3).
 *
 * Real ZKTeco-style devices speak plain HTTP and cannot carry credentials,
 * so ingestion used to be authenticated by serial number alone — anyone
 * who knew an active serial could POST fake punches. Ingestion now
 * requires one of, in order:
 *
 *  1. A per-device shared secret: `Authorization: Bearer <secret>` or
 *     `X-ADMS-Signature: HMAC-SHA256(secret, canonical_payload)` where the
 *     canonical payload is the raw POST body, or the raw query string for
 *     GETs. The secret is stored ENCRYPTED with the app key
 *     (`biometric_devices.api_secret_encrypted`); the plaintext is shown once
 *     to the admin at issue time. The secret is stored ENCRYPTED with the
 *     app key (not hashed) because HMAC verification must recompute
 *     HMAC(secret, payload) server-side, which a one-way hash cannot do;
 *     the database alone reveals no secret.
 *  2. A valid Sanctum biometric token (`biometric:ingest` ability) issued
 *     to that device via BiometricDeviceCredentialService — the pre-existing
 *     safer path, now also accepted on the iclock routes.
 *  3. A socket peer in `adms.ip_allowlist` (ADMS_IP_ALLOWLIST) — the
 *     interim control for real hardware that cannot sign: put the office
 *     egress IP(s) here until the devices are replaced. Empty by default.
 *
 * `require_device_secret` (ADMS_REQUIRE_DEVICE_SECRET, default true) turns
 * the whole gate off again for a legacy/dev setup. It must stay true in
 * every deployed environment; a device with no secret issued yet is
 * rejected with 401 `device_secret_required`, never silently accepted.
 */
return [
    'require_device_secret' => filter_var(env('ADMS_REQUIRE_DEVICE_SECRET', true), FILTER_VALIDATE_BOOLEAN),
    'ip_allowlist' => array_values(array_filter(array_map(
        'trim', explode(',', (string) env('ADMS_IP_ALLOWLIST', '')),
    ), static fn (string $peer): bool => $peer !== '')),
    'signature_header' => env('ADMS_SIGNATURE_HEADER', 'X-ADMS-Signature'),
    // Biometric (ADMS) credential lifetime (L3, Dec 2026): 90d -> 30d.
    // Credentials are re-issued via BiometricDeviceCredentialService.
    'credential_ttl_days' => (int) env('ADMS_CREDENTIAL_TTL_DAYS', 30),
];
