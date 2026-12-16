<?php

namespace App\Providers;

use App\Http\Requests\Auth\LoginRequest as SecureLoginRequest;
use App\Http\Responses\AuthenticationLoginResponse;
use App\Http\Responses\AuthenticationLogoutResponse;
use App\Http\Responses\SecureTwoFactorChallenge;
use App\Models\User;
use App\Services\Employees\AuthenticationSecurityAudit;
use App\Services\Employees\InitialOrganizationSetupService;
use App\Services\Employees\LoginLocationDecisionService;
use App\Services\Employees\SystemAccessSessionService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider as TwoFactorAuthenticationProviderContract;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\LoginRequest as FortifyLoginRequest;
use Laravel\Fortify\LoginRateLimiter;
use Laravel\Fortify\TwoFactorAuthenticationProvider as FortifyTwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AuthenticationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Fortify::ignoreRoutes();
        $this->app->bind(FortifyLoginRequest::class, SecureLoginRequest::class);
        $this->app->singleton(LoginResponseContract::class, AuthenticationLoginResponse::class);
        $this->app->singleton(LogoutResponseContract::class, AuthenticationLogoutResponse::class);
        $this->app->singleton(TwoFactorAuthenticationProviderContract::class, function ($app): FortifyTwoFactorAuthenticationProvider {
            return new FortifyTwoFactorAuthenticationProvider(
                $app->make(Google2FA::class),
                $app->make('cache')->store('mfa'),
            );
        });
    }

    public function boot(): void
    {
        Event::listen(Logout::class, function (Logout $event): void {
            if ($event->user instanceof User) {
                try {
                    app(SystemAccessSessionService::class)->recordLogout($event->user, request());
                } catch (\Throwable) {
                    // Authentication logout must still invalidate the browser session.
                }
            }
        });

        Fortify::redirectUserForTwoFactorAuthenticationUsing(
            fn ($app): SecureTwoFactorChallenge => $app->make(SecureTwoFactorChallenge::class),
        );

        ResetPassword::createUrlUsing(function (User $user, string $token): string {
            $url = rtrim((string) config('app.password_recovery_url'), '/');

            return $url.'?'.http_build_query([
                'token' => $token,
                'email' => $user->getEmailForPasswordReset(),
            ], '', '&', PHP_QUERY_RFC3986);
        });

        RateLimiter::for('login', function (Request $request): array {
            $email = Str::transliterate(Str::lower((string) $request->input('email', '')));
            $ip = $request->ip() ?? 'unknown';

            // Security fix (Dec 2026 — Worker C H1): the per-email bucket
            // used to be keyed per-IP (`login:<ip>:sha256(email)`), so
            // rotating X-Forwarded-For gave a fresh 5-attempt budget per
            // spoofed IP. The per-email bucket is now GLOBAL (keyed on the
            // email hash only) — no header the client controls can reset
            // it. The per-IP bucket stays as a second, independent brake
            // against one source hammering many accounts; it now keys on
            // the real socket peer because trustProxies no longer trusts '*'.
            return [
                Limit::perMinute(5)->by('login:email:'.hash('sha256', $email)),
                // Per-IP ceiling is office-NAT sized (go-live audit
                // 2026-12-16): the whole office shares one public IP (and
                // behind a proxy possibly one peer IP), so 30/min would
                // 429 legitimate staff in the morning burst. The global
                // per-email 5/min bucket above remains the credential
                // brake; this only stops one source hammering many
                // accounts at machine speed.
                Limit::perMinute(300)->by('login-ip:'.$ip),
            ];
        });

        RateLimiter::for('login-requirements', function (Request $request): Limit {
            // Kept per-IP: the endpoint only answers with a 64-char
            // session-bound token (and re-checks the token's IP), so it is
            // not a credential-guessing surface; the IP is now the real
            // peer, not a spoofable header.
            // Office-NAT sized like the login IP bucket above: every
            // employee login calls this first, all from one public IP.
            return Limit::perMinute(600)->by('login-requirements:'.($request->ip() ?? 'unknown'));
        });

        RateLimiter::for('two-factor', function (Request $request): Limit {
            $pending = $request->session()->get('auth.mfa.pending', []);
            $challenge = is_array($pending) ? (string) ($pending['challenge_digest'] ?? '') : '';

            // Keyed on the session-bound challenge digest only — the IP
            // was removable by header rotation and added nothing, since a
            // challenge is already unguessable per session.
            return Limit::perMinute(5)->by('mfa-challenge:'.hash('sha256', $challenge));
        });

        RateLimiter::for('mfa-sensitive', function (Request $request): Limit {
            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');

            // Keyed on the authenticated user only; the IP part was
            // removable by header rotation.
            return Limit::perMinute(10)->by('mfa-settings:'.$userId);
        });

        RateLimiter::for('mfa-enrolment', function (Request $request): Limit {
            // Logged-out enrolment (H5, Worker J): keyed on the
            // session-bound enrolment token digest only — the token is
            // unguessable per session, and the IP was removable by
            // header rotation. 5 attempts/min per token is enough for a
            // human typing a 6-digit code, and too slow to brute-force
            // it (the token itself is 64 random chars).
            $token = (string) $request->input('enrolment_token', '');

            return Limit::perMinute(5)->by('mfa-enrolment:'.hash('sha256', $token));
        });

        Fortify::authenticateUsing(function (Request $request): ?User {
            $user = User::query()
                ->with('employee')
                ->where(function ($query) use ($request): void {
                    $identity = trim((string) $request->input(Fortify::username()));
                    if (str_contains($identity, '@')) {
                        $query->where('email', mb_strtolower($identity));
                    } else {
                        $query->whereHas('employee', fn ($employee) => $employee->where('employee_number', $identity));
                    }
                })
                ->first();

            // Account lockout (Group 5, Dec 2026): 5 consecutive failed
            // logins lock the account for 15 minutes (admin-configurable
            // via PolicySettings). This composes with Fortify's 5/min
            // rate limit — the limiter still fires first for bursts.
            // Unknown accounts stay generic: no user, no lockout state.
            $lockout = app(\App\Services\Auth\AccountLockoutService::class);
            if ($user !== null && $lockout->isLocked($user)) {
                $until = $lockout->lockedUntil($user);
                $retryAfter = $until !== null
                    ? max(1, CarbonImmutable::now('UTC')->diffInSeconds($until))
                    : 0;
                throw new HttpResponseException(response()->json([
                    'code' => 'account_locked',
                    'message' => 'Too many failed sign-in attempts. This account is locked until '
                        .$until?->setTimezone((string) config('app.business_timezone', 'Asia/Kolkata'))->format('j M Y, g:i A T')
                        .'. Try again later or contact HR.',
                    'locked_until' => $until?->toIso8601String(),
                    'retry_after_seconds' => $retryAfter,
                ], 423)->header('Cache-Control', 'no-store, private'));
            }

            if ($user === null || ! Hash::check((string) $request->input('password'), $user->getAuthPassword())) {
                if ($user !== null) {
                    $lockout->recordFailure($user);
                    // M5: failed logins are audited (invalid_credentials).
                    // Audit storage must never turn a failed login into a
                    // 500, so failures here are swallowed after logging.
                    try {
                        app(AuthenticationSecurityAudit::class)->record($user, 'auth.login_failed', 'invalid_credentials');
                    } catch (\Throwable $auditException) {
                        Log::warning('Failed-login audit could not be recorded.', [
                            'user_id' => $user->getKey(),
                            'exception_type' => $auditException::class,
                        ]);
                    }
                }

                return null;
            }

            if (! $user->canCompleteAuthentication()) {
                return null;
            }

            $now = CarbonImmutable::now('UTC');
            $location = $request->input('location');
            try {
                $initialSetup = app(InitialOrganizationSetupService::class)->mayStart($user);
                $decision = app(LoginLocationDecisionService::class)->decide($user, $request, $now, $location, $initialSetup);
            } catch (QueryException $exception) {
                // H4 (security fix, Dec 2026 — Worker C): a missing policy
                // table must FAIL CLOSED, never silently allow the login.
                // The old code treated the policy tables as absent and let
                // the sign-in proceed with no geofence at all, logging only
                // a warning. Now the login is refused with 503, an audit
                // row is written, and the failure is logged at critical so
                // an admin alert can fire on it. The only escape hatch is
                // an explicit LOGIN_GEOFENCE_FAIL_OPEN=true, which an admin
                // must consciously enable (and which is itself audited).
                if (! self::isMissingTableError($exception)) {
                    throw $exception;
                }
                if (self::failClosedForMissingPolicyTables($user, $exception->getMessage())) {
                    $initialSetup = false;
                    $decision = ['allowed' => true, 'mode' => 'shift_not_configured', 'reason_code' => 'SHIFT_NOT_CONFIGURED'];
                }
            } catch (HttpException $exception) {
                // LoginLocationDecisionService converts any failure inside the
                // location check into a generic 503 via abort(). When the
                // policy tables themselves are absent that 503 is a
                // missing-table failure, not a policy denial — and it fails
                // closed like the QueryException path above (H4). When the
                // tables exist the 503 is genuine (e.g. the WFH resolver
                // failed) and must be preserved.
                if ($exception->getStatusCode() !== 503
                    || ! str_contains($exception->getMessage(), 'Sign-in location requirements are temporarily unavailable')
                    || ! self::policyTablesAreMissing()) {
                    throw $exception;
                }
                if (self::failClosedForMissingPolicyTables($user, $exception->getMessage())) {
                    $initialSetup = false;
                    $decision = ['allowed' => true, 'mode' => 'shift_not_configured', 'reason_code' => 'SHIFT_NOT_CONFIGURED'];
                }
            }
            if (! $decision['allowed']) {
                app(LoginRateLimiter::class)->increment($request);
                if ($decision['reason_code'] === 'LOCATION_REQUIRED') {
                    $requirementsToken = \App\Http\Controllers\Auth\LoginRequirementsController::issueFor($request, $user, $initialSetup);
                    throw new HttpResponseException(response()->json([
                        'code' => 'location_required',
                        'message' => $decision['message'],
                        'reason_code' => $decision['reason_code'],
                        'data' => ['requirements_token' => $requirementsToken],
                    ], 428)->header('Cache-Control', 'no-store, private'));
                }

                $code = match ($decision['reason_code']) {
                    'LOCATION_LOW_ACCURACY' => 'location_low_accuracy',
                    'LOCATION_OUTSIDE_BOUNDARY' => 'location_outside_boundary',
                    'SHIFT_NOT_CONFIGURED' => 'shift_not_configured',
                    default => 'location_invalid',
                };
                $status = $decision['reason_code'] === 'SHIFT_NOT_CONFIGURED' ? 503 : 422;
                throw new HttpResponseException(response()->json([
                    'code' => $code,
                    'reason_code' => $decision['reason_code'],
                    'message' => $decision['message'],
                ], $status)->header('Cache-Control', 'no-store, private'));
            }

            $mode = $decision['mode'];
            if ($mode === 'location' && is_array($location)) {
                $request->session()->put('auth.login_location_captured_at', $location['captured_at']);
                $request->session()->put('auth.login_location_payload', [
                    'latitude' => (float) $location['latitude'],
                    'longitude' => (float) $location['longitude'],
                    'accuracy_meters' => (float) $location['accuracy_meters'],
                    'captured_at' => $location['captured_at'],
                ]);
            } else {
                $request->session()->forget(['auth.login_location_captured_at', 'auth.login_location_payload']);
            }

            $request->session()->put('auth.login_mode_pending', $mode);
            if ($initialSetup) {
                $request->session()->put('auth.initial_organization_setup_pending', (int) $user->getKey());
            } else {
                $request->session()->forget('auth.initial_organization_setup_pending');
            }

            // H5 — mandatory MFA for privileged roles (Worker C). The
            // user's password and location checks have passed; now check
            // whether their role requires enrolled MFA.
            $mfaRequirement = app(\App\Services\Auth\MfaRequirementService::class);
            if ($mfaRequirement->isMissingMfa($user)) {
                try {
                    app(AuthenticationSecurityAudit::class)->record($user, 'auth.mfa_required_missing', 'mfa_not_enrolled');
                } catch (\Throwable) {
                    // The audit write must not block the login decision.
                }
                if ($mfaRequirement->enforcementEnabled()) {
                    // H5 logged-out enrolment (Worker J): the 403 carries
                    // a single-purpose enrolment token (issued only after
                    // the password AND location checks passed), so the
                    // user can enrol MFA without an authenticated session
                    // and then sign in normally. Without it, enforcement
                    // would lock every unenrolled Admin/HR out.
                    $enrolmentToken = \App\Http\Controllers\Api\V1\MfaEnrolmentController::issueFor($request, $user);

                    throw new HttpResponseException(response()->json([
                        'code' => 'mfa_required',
                        'message' => 'Multi-factor authentication is required for your role. Enrol MFA from the Security page before signing in.',
                        'mfa_enrol_url' => '/security',
                        'enrolment_token' => $enrolmentToken,
                        'enrolment_url' => '/api/v1/auth/mfa/enrolment',
                        'enrolment_expires_in_seconds' => \App\Http\Controllers\Api\V1\MfaEnrolmentController::TTL_MINUTES * 60,
                    ], 403)->header('Cache-Control', 'no-store, private'));
                }
                // Grace mode (default): login proceeds, but the login
                // response flags the missing MFA so the frontend can nag
                // the user and an admin can see who is non-compliant.
                $request->session()->put('auth.mfa_required_missing', true);
            } else {
                $request->session()->forget('auth.mfa_required_missing');
            }

            // Full authentication passed: a successful login resets the
            // failed-login counter (and clears any expired lock).
            $lockout->recordSuccess($user);

            return $user;
        });
    }

    /**
     * H4 fail-closed handler: a missing policy table refuses the login
     * (503, code `location_requirements_unavailable`), writes an audit row
     * `auth.login_location_unavailable` and logs at critical so an admin
     * alert can fire. The weekend/off-hours exemption path is untouched —
     * it lives inside LoginLocationDecisionService::decide() and returns a
     * normal allowed decision; this handler only runs when the decision
     * itself could not be computed because the schema is incomplete.
     *
     * The explicit LOGIN_GEOFENCE_FAIL_OPEN=true escape hatch restores the
     * old fail-open behaviour for a conscious degraded-mode decision; its
     * use is itself audited (`auth.login_location_fail_open_used`).
     */
    private static function failClosedForMissingPolicyTables(User $user, string $error): bool
    {
        if ((bool) config('auth.location.geofence_fail_open', false)) {
            Log::critical('Login location check SKIPPED by explicit fail-open flag: a policy table is missing.', [
                'user_id' => $user->getKey(),
                'error' => $error,
            ]);
            try {
                app(AuthenticationSecurityAudit::class)->record($user, 'auth.login_location_fail_open_used', 'missing_policy_table');
            } catch (\Throwable) {
                // The audit write must not mask the (deliberate) fail-open.
            }

            return true;
        }

        Log::critical('Login refused: a sign-in location policy table is missing.', [
            'user_id' => $user->getKey(),
            'error' => $error,
        ]);
        try {
            app(AuthenticationSecurityAudit::class)->record($user, 'auth.login_location_unavailable', 'missing_policy_table');
        } catch (\Throwable $auditException) {
            Log::critical('Login-location-unavailable audit could not be recorded.', [
                'user_id' => $user->getKey(),
                'exception_type' => $auditException::class,
            ]);
        }

        throw new HttpResponseException(response()->json([
            'code' => 'location_requirements_unavailable',
            'message' => 'Sign-in location requirements are temporarily unavailable. Contact your administrator.',
            'reason_code' => 'LOCATION_REQUIREMENTS_UNAVAILABLE',
        ], 503)->header('Cache-Control', 'no-store, private'));
    }

    private static function isMissingTableError(QueryException $exception): bool
    {
        $code = (string) ($exception->getCode() ?: '');
        $message = strtolower($exception->getMessage());

        return $code === '42S02'
            || str_contains($message, 'no such table')
            || str_contains($message, "doesn't exist")
            || str_contains($message, 'does not exist')
            || str_contains($message, '1146');
    }

    /**
     * The policy tables the login location decision reads. If any of them is
     * absent, a 503 from that decision is a missing-schema failure, not a
     * policy denial.
     */
    private static function policyTablesAreMissing(): bool
    {
        foreach (['employee_wfh_requests', 'official_duty_requests', 'official_duty_intervals',
            'holidays', 'leave_applications', 'attendance_days', 'employee_shift_assignments',
            'attendance_policy_decisions', 'desktop_activity_intervals'] as $table) {
            if (! Schema::hasTable($table)) {
                return true;
            }
        }

        return false;
    }
}
