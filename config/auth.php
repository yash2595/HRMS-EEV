<?php

use App\Models\User;

return [

    'workspace' => [
        // Team Leader before Employee (Dec 2026): a TL+Employee user lands in the
        // Team Leader portal. Admin/HR/Manager order is unchanged, and this list
        // is only consumed by WorkspaceContext::initialRole().
        'initial_role_priority' => ['Admin', 'HR', 'Manager', 'Team Leader', 'Employee'],
    ],

    'location' => [
        // Desktop browsers have no GPS; Wi-Fi/IP accuracy is routinely
        // 100 m-several km. 1000 m cap + uncertainty-aware boundary math
        // (distance - accuracy <= radius) keeps in-office sign-in working
        // without opening the geofence to definitely-outside locations.
        'max_accuracy_meters' => (float) env('LOGIN_LOCATION_MAX_ACCURACY_METERS', 1000),
        'max_age_seconds' => (int) env('LOGIN_LOCATION_MAX_AGE_SECONDS', 120),
        'future_skew_seconds' => (int) env('LOGIN_LOCATION_FUTURE_SKEW_SECONDS', 10),
        'max_office_radius_meters' => (int) env('OFFICE_GEOFENCE_MAX_RADIUS_METERS', 5000),
        'timezone' => env('LOGIN_LOCATION_TIMEZONE', 'Asia/Kolkata'),
        'non_office_bound_roles' => array_values(array_filter(array_map('trim', explode(',', (string) env('LOGIN_GEOFENCE_NON_OFFICE_ROLES', ''))))),
        'allow_accuracy_overlap' => filter_var(env('LOGIN_LOCATION_ALLOW_ACCURACY_OVERLAP', true), FILTER_VALIDATE_BOOLEAN),
        'hr_exemption_min_reason_length' => (int) env('LOGIN_GEOFENCE_EXEMPTION_MIN_REASON_LENGTH', 10),
        'login_geofence_exemptions_enabled' => (bool) env('LOGIN_GEOFENCE_EXEMPTIONS_ENABLED', true),
        'login_exemption_sources' => array_values(array_filter(array_map('trim', explode(',', (string) env('LOGIN_GEOFENCE_EXEMPTION_SOURCES', 'wfh,official_duty,hr'))))),
        'attendance_exemption_sources' => array_values(array_filter(array_map('trim', explode(',', (string) env('ATTENDANCE_LOCATION_EXEMPTION_SOURCES', 'wfh,official_duty'))))),
        'hr_exemption_max_days' => (int) env('LOGIN_GEOFENCE_EXEMPTION_MAX_DAYS', 90),
        'attendance_test_geofence_bypass_until' => env('ATTENDANCE_GEOFENCE_TEST_BYPASS_UNTIL'),
        // H4 escape hatch (security fix, Dec 2026): when a policy table is
        // missing the login FAILS CLOSED (503 + audit). Only an explicit
        // LOGIN_GEOFENCE_FAIL_OPEN=true restores the old fail-open
        // behaviour — never enable it outside a conscious, temporary
        // degraded-mode decision; it is audited when used.
        'geofence_fail_open' => filter_var(env('LOGIN_GEOFENCE_FAIL_OPEN', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'mfa' => [
        'challenge_ttl_seconds' => (int) env('MFA_CHALLENGE_TTL_SECONDS', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | This option defines the default authentication "guard" and password
    | reset "broker" for your application. You may change these values
    | as required, but they're a perfect start for most applications.
    |
    */

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | which utilizes session storage plus the Eloquent user provider.
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | Supported: "session"
    |
    */

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | If you have multiple user tables or models you may configure multiple
    | providers to represent the model / table. These providers may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', User::class),
        ],

        // 'users' => [
        //     'driver' => 'database',
        //     'table' => 'users',
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | These configuration options specify the behavior of Laravel's password
    | reset functionality, including the table utilized for token storage
    | and the user provider that is invoked to actually retrieve users.
    |
    | The expiry time is the number of minutes that each reset token will be
    | considered valid. This security feature keeps tokens short-lived so
    | they have less time to be guessed. You may change this as needed.
    |
    | The throttle setting is the number of seconds a user must wait before
    | generating more password reset tokens. This prevents the user from
    | quickly generating a very large amount of password reset tokens.
    |
    */

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the number of seconds before a password confirmation
    | window expires and users are asked to re-enter their password via the
    | confirmation screen. By default, the timeout lasts for three hours.
    |
    */

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

    'employee_invitation_expire_minutes' => (static function (): int {
        $configured = (int) env('EMPLOYEE_INVITATION_EXPIRE_MINUTES', 1440);

        return $configured > 0 ? min(1440, $configured) : 1440;
    })(),

];
