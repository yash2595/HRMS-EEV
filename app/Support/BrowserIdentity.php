<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Stable per-browser identity (2026-12-14 cross-machine incident).
 *
 * The portal session fingerprint (hash of the Laravel session id)
 * changes on every login, so it cannot tell "same browser, re-login"
 * apart from "a different machine signed in". This identity is a
 * random 64-hex value kept in a long-lived httpOnly cookie set by
 * EnsureBrowserIdentity; only its SHA-256 hash is ever stored
 * (system_access_sessions.browser_fingerprint_hash and
 * desktop_devices.last_confirmed_browser_fingerprint_hash).
 *
 * Locality rule built on it: a desktop device may only auto-bind
 * (heartbeat self-heal / pending-handoff delivery) to a portal
 * session whose browser identity hash matches the hash confirmed
 * when that device last consumed a deep-link handoff or pairing on
 * that machine. A different browser must pair/connect explicitly —
 * the deep link opening on that machine is the locality proof.
 */
class BrowserIdentity
{
    public const COOKIE = 'eev_browser_identity';

    public const HEADER = 'X-EEV-Browser-Identity';

    /** Raw identity value from cookie/header when well-formed. */
    public static function valueFromRequest(Request $request): ?string
    {
        foreach ([$request->cookie(self::COOKIE), $request->header(self::HEADER)] as $candidate) {
            if (is_string($candidate) && preg_match('/\A[a-f0-9]{64}\z/D', $candidate) === 1) {
                return $candidate;
            }
        }

        return null;
    }

    /** SHA-256 hash of the browser identity, or null when absent. */
    public static function hashFromRequest(Request $request): ?string
    {
        $value = self::valueFromRequest($request);

        return $value === null ? null : hash('sha256', $value);
    }

    public static function isHash(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1;
    }
}
