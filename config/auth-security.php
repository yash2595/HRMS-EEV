<?php

/**
 * Auth & security settings (Group 5, Dec 2026 — PDF §1 + §12 spec gaps).
 *
 * - OTP: first-time login / invitation activation email verification.
 * - Lockout: consecutive failed-login lockout. Admin-configurable through
 *   PolicySettings `auth.lockout_max_attempts` /
 *   `auth.lockout_duration_minutes` (policy.* keys); the config values
 *   below are the defaults those policies fall back to.
 * - JWT: additive API-token path. Sanctum stays the login/session auth;
 *   JWT is issued only to an already Sanctum-authenticated user and
 *   guards the /api/v1/auth/jwt/* demo route(s) only.
 */
return [
    'otp' => [
        // Master switch for the email OTP step at invitation activation.
        // OFF by default per Yash 2026-12-14: mail is not fully live yet
        // (Render), so candidates activate with activation code + email
        // only. Re-enable via PolicySettings `auth.activation_otp_required`
        // (Admin policy settings) or AUTH_ACTIVATION_OTP_REQUIRED=true.
        'required' => filter_var(env('AUTH_ACTIVATION_OTP_REQUIRED', false), FILTER_VALIDATE_BOOLEAN),
        // 6-digit code, valid 10 minutes, single-use, 5 wrong attempts max.
        'length' => (int) env('AUTH_OTP_LENGTH', 6),
        'ttl_seconds' => (int) env('AUTH_OTP_TTL_SECONDS', 600),
        'max_attempts' => (int) env('AUTH_OTP_MAX_ATTEMPTS', 5),
        // Minimum seconds between OTP (re)sends for the same invitation.
        'resend_cooldown_seconds' => (int) env('AUTH_OTP_RESEND_COOLDOWN_SECONDS', 60),
        // Max OTP requests per invitation per hour (in addition to the
        // route throttle).
        'max_requests_per_hour' => (int) env('AUTH_OTP_MAX_REQUESTS_PER_HOUR', 5),
    ],

    'lockout' => [
        // Named constant default: 5 consecutive failed logins locks the
        // account for 15 minutes. See AccountLockoutService::MAX_ATTEMPTS
        // and ::LOCKOUT_MINUTES — keep the three in sync.
        'max_attempts' => (int) env('AUTH_LOCKOUT_MAX_ATTEMPTS', 5),
        'duration_minutes' => (int) env('AUTH_LOCKOUT_MINUTES', 15),
    ],

    'jwt' => [
        // HS256 (RFC 7519) signed with JWT_SECRET when set, otherwise a
        // key derived from APP_KEY. Never commit a production secret here.
        'secret' => env('JWT_SECRET'),
        'issuer' => env('JWT_ISSUER', 'eev-workforce'),
        'ttl_seconds' => (int) env('JWT_TTL_SECONDS', 3600),
        'max_ttl_seconds' => (int) env('JWT_MAX_TTL_SECONDS', 86400),
        // A-8: abilities a caller may request. Anything else is rejected
        // at issue time so a future route trusting JWT abilities can
        // never inherit a caller-invented privilege.
        'allowed_abilities' => ['read:me'],
        'algorithm' => 'HS256',
    ],

    'mfa' => [
        // Roles that must enrol MFA. Admin-configurable via PolicySettings
        // `auth.mfa_required_roles` (default Admin,HR); this is the fallback.
        'required_roles' => env('AUTH_MFA_REQUIRED_ROLES', 'Admin,HR'),
        // Hard enforcement switch (PolicySettings `auth.mfa_enforce` wins
        // when set). Default false: grace mode — missing MFA is audited +
        // flagged in the login response, but login still succeeds. The
        // logged-out enrolment flow (MfaEnrolmentController) now exists,
        // so enforcement no longer locks unenrolled Admin/HR out — but
        // flip to true only after every Admin/HR user has enrolled; see
        // MfaRequirementService.
        'enforce' => filter_var(env('AUTH_MFA_ENFORCE', false), FILTER_VALIDATE_BOOLEAN),
    ],
];
