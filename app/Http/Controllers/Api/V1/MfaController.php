<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Employees\AuthenticationSecurityAudit;
use App\Services\Employees\InitialOrganizationSetupService;
use App\Services\Employees\LoginLocationDecisionService;
use App\Services\Employees\LoginLocationPolicy;
use App\Services\Employees\SystemAccessSessionService;
use App\Services\Employees\WfhEligibilityResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

class MfaController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        // Grace-nag visibility beyond the login response: a required
        // role (Admin/HR by default) that has not enrolled must be
        // visible on every status read, with whether hard
        // enforcement is currently on (default OFF — Yash decision
        // pending; this endpoint only reports it).
        $requirement = app(\App\Services\Auth\MfaRequirementService::class);
        $missing = $requirement->isMissingMfa($user);

        return $this->privateJson([
            'enabled' => $user->hasEnabledTwoFactorAuthentication(),
            'confirmed_at' => $user->two_factor_confirmed_at?->toIso8601String(),
            'recovery_codes_remaining' => count($user->recoveryCodes()),
            'required' => $requirement->requiresMfa($user),
            'missing' => $missing,
            'enforcement_enabled' => $requirement->enforcementEnabled(),
            'mfa_enrol_url' => $missing ? '/security' : null,
        ]);
    }

    public function enroll(Request $request, EnableTwoFactorAuthentication $enable): JsonResponse
    {
        $data = $request->validate(['current_password' => ['required', 'string', 'max:1024']]);

        if ($request->user()->two_factor_confirmed_at !== null) {
            return $this->privateJson(['message' => 'MFA is already enabled.'], 409);
        }

        $user = DB::transaction(function () use ($request, $enable, $data): User {
            $user = User::query()->whereKey($request->user()->getKey())->lockForUpdate()->firstOrFail();
            $this->assertCurrentPassword($user, $data['current_password']);
            abort_if($user->two_factor_confirmed_at !== null, 409, 'MFA is already enabled.');
            $enable($user);
            app(AuthenticationSecurityAudit::class)->record($user, 'auth.mfa_enrollment_started');

            return $user->fresh();
        }, 3);

        $secret = Fortify::currentEncrypter()->decrypt($user->two_factor_secret);

        return $this->privateJson([
            'enabled' => false,
            'confirmed' => false,
            'secret' => $secret,
            'qr_code_svg' => $user->twoFactorQrCodeSvg(),
            'message' => 'Scan the QR code and confirm with a current authenticator code.',
        ], 201);
    }

    public function confirm(Request $request, ConfirmTwoFactorAuthentication $confirm): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:1024'],
            'code' => ['required', 'digits:6'],
        ]);

        $user = DB::transaction(function () use ($request, $confirm, $data): User {
            $user = User::query()->whereKey($request->user()->getKey())->lockForUpdate()->firstOrFail();
            $this->assertCurrentPassword($user, $data['current_password']);
            abort_if($user->two_factor_secret === null, 409, 'Start MFA enrollment before confirming it.');
            abort_if($user->two_factor_confirmed_at !== null, 409, 'MFA is already enabled.');
            $confirm($user, $data['code']);
            app(AuthenticationSecurityAudit::class)->record($user, 'auth.mfa_enrollment_confirmed');

            return $user->fresh();
        }, 3);

        $this->revokeOtherSessions($user);

        Auth::guard('web')->logout();
        $this->sessionStore($request)->invalidate();
        $this->sessionStore($request)->regenerateToken();

        // One-time disclosure of the initial recovery codes: they
        // were generated at enrolment start and previously never
        // shown to the user, so losing the authenticator meant no
        // recovery path short of an Admin reset. This response (and
        // the logged-out enrolment confirm) is the only place the
        // initial set is returned; regeneration replaces them.
        $recoveryCodes = $user->recoveryCodes();

        return $this->privateJson([
            'enabled' => true,
            'confirmed_at' => $user->two_factor_confirmed_at?->toIso8601String(),
            'recovery_codes' => $recoveryCodes,
            'recovery_codes_remaining' => count($recoveryCodes),
        ]);
    }

    public function regenerateRecoveryCodes(Request $request, GenerateNewRecoveryCodes $generate): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:1024'],
            'code' => ['required_without:recovery_code', 'nullable', 'digits:6'],
            'recovery_code' => ['required_without:code', 'nullable', 'string', 'max:64'],
        ]);
        $this->assertSingleSecondFactorProof($data);

        $codes = DB::transaction(function () use ($request, $generate, $data): array {
            $user = User::query()->whereKey($request->user()->getKey())->lockForUpdate()->firstOrFail();
            $this->assertCurrentPassword($user, $data['current_password']);
            $this->assertConfirmedMfa($user);
            $this->assertSecondFactorProof($user, $data);
            $generate($user);
            $codes = $user->fresh()->recoveryCodes();
            app(AuthenticationSecurityAudit::class)->record($user, 'auth.mfa_recovery_codes_regenerated');

            return $codes;
        }, 3);

        // Recovery-code regeneration is an MFA credential change:
        // revoke every other system access session (file-driver-proof),
        // keeping only the current one.
        $employeeId = $request->user()->employee()->value('id');
        $currentAccessSessionId = $employeeId === null ? null
            : app(SystemAccessSessionService::class)->activeSessionIdForEmployee((int) $employeeId, $request);
        app(SystemAccessSessionService::class)
            ->closeAllForUser($request->user(), 'Closed after MFA recovery codes regenerated.', $currentAccessSessionId);

        return $this->privateJson(['recovery_codes' => $codes]);
    }

    public function disable(Request $request, DisableTwoFactorAuthentication $disable): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:1024'],
            'code' => ['required_without:recovery_code', 'nullable', 'digits:6'],
            'recovery_code' => ['required_without:code', 'nullable', 'string', 'max:64'],
        ]);
        $this->assertSingleSecondFactorProof($data);

        $user = DB::transaction(function () use ($request, $disable, $data): User {
            $user = User::query()->whereKey($request->user()->getKey())->lockForUpdate()->firstOrFail();
            $this->assertCurrentPassword($user, $data['current_password']);
            $this->assertConfirmedMfa($user);
            $this->assertSecondFactorProof($user, $data);
            $disable($user);
            app(AuthenticationSecurityAudit::class)->record($user, 'auth.mfa_disabled');
            DB::table(config('session.table', 'sessions'))->where('user_id', $user->getKey())->delete();
            $user->tokens()->delete();

            return $user->fresh();
        }, 3);
        app(\App\Services\Employees\SystemAccessSessionService::class)
            ->closeAllForUser($user, 'Closed after MFA change.');

        Auth::guard('web')->logout();
        $this->sessionStore($request)->invalidate();
        $this->sessionStore($request)->regenerateToken();

        return $this->privateJson(['enabled' => false, 'message' => 'MFA disabled; sign in again.']);
    }

    public function challenge(Request $request): JsonResponse
    {
        $data = $request->validate([
            'challenge_id' => ['required', 'string', 'size:64', 'alpha_num'],
            'code' => ['required_without:recovery_code', 'nullable', 'digits:6'],
            'recovery_code' => ['required_without:code', 'nullable', 'string', 'max:64'],
        ]);
        $this->assertSingleSecondFactorProof($data);

        $pending = $request->session()->get('auth.mfa.pending');
        if (! is_array($pending) || ! is_string($pending['challenge_digest'] ?? null)
            || ! hash_equals($pending['challenge_digest'], hash('sha256', $data['challenge_id']))) {
            $this->clearChallenge($request);

            return $this->privateJson(['code' => 'mfa_challenge_invalid', 'message' => 'The MFA challenge is invalid or expired.'], 401);
        }

        $now = CarbonImmutable::now('UTC');
        try {
            $expired = ! is_string($pending['expires_at'] ?? null)
                || CarbonImmutable::parse($pending['expires_at'], 'UTC')->lessThanOrEqualTo($now);
        } catch (\Throwable) {
            $expired = true;
        }
        if ($expired) {
            $this->clearChallenge($request);

            return $this->privateJson(['code' => 'mfa_challenge_expired', 'message' => 'The MFA challenge expired. Sign in again.'], 401);
        }

        try {
            $result = DB::transaction(function () use ($pending, $data, $request): array {
                $user = User::query()->with('employee')->whereKey($pending['user_id'] ?? null)->lockForUpdate()->first();
                if (! $user instanceof User || ! $user->canCompleteAuthentication()
                    || ! hash_equals((string) ($pending['password_digest'] ?? ''), hash('sha256', $user->getAuthPassword()))
                    || ! hash_equals((string) ($pending['secret_digest'] ?? ''), hash('sha256', (string) $user->two_factor_secret))
                    || ! hash_equals((string) ($pending['recovery_digest'] ?? ''), hash('sha256', (string) $user->two_factor_recovery_codes))
                    || ($pending['confirmed_at'] ?? null) !== $user->two_factor_confirmed_at?->format('Y-m-d H:i:s.u')) {
                    return ['status' => 'invalidated'];
                }

                $completedAt = CarbonImmutable::now('UTC');
                if (CarbonImmutable::parse($pending['expires_at'], 'UTC')->lessThanOrEqualTo($completedAt)) {
                    return ['status' => 'expired'];
                }

                $initialSetup = (bool) ($pending['initial_organization_setup'] ?? false);
                if ($pending['mode'] === 'wfh_exempt'
                    && ($user->employee === null || ! app(WfhEligibilityResolver::class)->isEligibleForUpdate($user->employee, $completedAt))) {
                    return ['status' => 'invalidated'];
                }
                $currentDecision = app(LoginLocationDecisionService::class)
                    ->decide($user, $request, $completedAt, null, $initialSetup);
                if (! $currentDecision['allowed'] && ! $currentDecision['location_required']) {
                    return ['status' => 'invalidated'];
                }
                if ($currentDecision['location_required'] && $pending['mode'] !== 'location') {
                    return ['status' => 'location_expired'];
                }

                if ($pending['mode'] === 'location' && $currentDecision['location_required']) {
                    if (app(LoginLocationPolicy::class)->timestampError($pending['location_captured_at'] ?? null, $completedAt) !== null) {
                        return ['status' => 'location_expired'];
                    }
                }

                if (isset($data['code'])) {
                    $remaining = null;
                    $valid = app(TwoFactorAuthenticationProvider::class)->verify(
                        Fortify::currentEncrypter()->decrypt($user->two_factor_secret),
                        $data['code'],
                    );
                    $usedRecoveryCode = false;
                } else {
                    $codes = $user->recoveryCodes();
                    $matched = collect($codes)->first(fn (string $code): bool => hash_equals($code, $data['recovery_code']));
                    $valid = is_string($matched);
                    $usedRecoveryCode = $valid;

                    $remaining = $valid
                        ? array_values(array_filter($codes, fn (string $code): bool => ! hash_equals($code, $matched)))
                        : null;
                }

                if (! $valid) {
                    app(AuthenticationSecurityAudit::class)->record($user, 'auth.mfa_challenge_rejected', 'invalid_proof');

                    return ['status' => 'invalid_proof'];
                }

                $verifiedAt = CarbonImmutable::now('UTC');
                if ($pending['mode'] === 'wfh_exempt'
                    && ($user->employee === null || ! app(WfhEligibilityResolver::class)->isEligibleForUpdate($user->employee, $verifiedAt))) {
                    return ['status' => 'invalidated'];
                }
                $location = $request->session()->get('auth.login_location_payload');
                $currentDecision = app(LoginLocationDecisionService::class)
                    ->decide($user, $request, $verifiedAt, is_array($location) ? $location : null, $initialSetup);
                if (! $currentDecision['allowed']) {
                    return ['status' => 'location_expired'];
                }
                if ($initialSetup && ! app(InitialOrganizationSetupService::class)->mayStart($user)) {
                    return ['status' => 'invalidated'];
                }

                if ($usedRecoveryCode && is_array($remaining)) {
                    $user->forceFill([
                        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode($remaining, JSON_THROW_ON_ERROR)),
                    ])->save();
                }

                $request->session()->forget('auth.mfa.pending');
                $request->session()->regenerate(true);
                $request->session()->regenerateToken();
                Auth::guard('web')->login($user, (bool) ($pending['remember'] ?? false));
                $request->session()->put('auth.mfa_verified', [
                    'user_id' => $user->getKey(),
                    'secret_digest' => hash('sha256', (string) $user->two_factor_secret),
                    'confirmed_at' => $user->two_factor_confirmed_at?->format('Y-m-d H:i:s.u'),
                ]);
                if ($currentDecision['mode'] === 'wfh_exempt') {
                    $request->session()->put('auth.wfh_exempt', $user->getKey());
                } else {
                    $request->session()->forget('auth.wfh_exempt');
                }
                if (($pending['initial_organization_setup'] ?? false)
                    && app(InitialOrganizationSetupService::class)->mayStart($user)) {
                    app(InitialOrganizationSetupService::class)->markPending($request, $user);
                }
                $request->session()->forget(['auth.field_duty_id', 'auth.field_duty_pending']);
                $request->session()->pull('auth.login_location_payload');
                app(SystemAccessSessionService::class)->recordLogin(
                    $user,
                    $request,
                    $initialSetup || $currentDecision['mode'] !== 'location' || ! is_array($location) ? null : $location,
                );
                $request->session()->forget('auth.login_location_captured_at');
                $user->forceFill(['last_login_at' => CarbonImmutable::now('UTC')])->save();
                app(AuthenticationSecurityAudit::class)->record($user, $usedRecoveryCode ? 'auth.mfa_recovery_login' : 'auth.mfa_login');
                return ['status' => 'authenticated', 'location_mode' => $currentDecision['mode']];
            }, 3);
        } catch (\Throwable) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $this->privateJson(['message' => 'Authentication is temporarily unavailable.'], 503);
        }

        if ($result['status'] === 'invalid_proof') {
            return $this->privateJson(['code' => 'mfa_invalid_code', 'message' => 'The MFA code or recovery code is invalid.'], 422);
        }

        if ($result['status'] === 'location_expired') {
            $this->recordChallengeInvalidation($pending, 'location_stale');
            $this->clearChallenge($request);

            return $this->privateJson(['code' => 'location_revalidation_required', 'message' => 'Location authorization expired. Submit a fresh location and sign in again.'], 428);
        }

        if ($result['status'] === 'expired') {
            $this->recordChallengeInvalidation($pending, 'expired');
            $this->clearChallenge($request);

            return $this->privateJson(['code' => 'mfa_challenge_expired', 'message' => 'The MFA challenge expired. Sign in again.'], 401);
        }

        if ($result['status'] !== 'authenticated') {
            $this->recordChallengeInvalidation($pending, $result['status']);
            $this->clearChallenge($request);

            return $this->privateJson(['code' => 'mfa_challenge_invalidated', 'message' => 'The account or its authentication state changed. Sign in again.'], 401);
        }

        $body = ['message' => 'Authenticated.'];
        if (! ($pending['initial_organization_setup'] ?? false)) {
            try {
                $desktopCompanion = app(DesktopSessionHandoffService::class)->issueForAuthenticatedSession(
                    User::query()->with('employee')->findOrFail($pending['user_id']),
                    $request,
                );
                if ($desktopCompanion !== null) {
                    $body['desktop_companion'] = $desktopCompanion;
                }
            } catch (\Throwable) {
                // An optional desktop handoff must not change successful MFA authentication.
            }
        }

        return $this->privateJson($body)
            ->withCookie(cookie(
                'XSRF-TOKEN',
                $this->sessionStore($request)->token(),
                0,
                config('session.path'),
                config('session.domain'),
                (bool) config('session.secure'),
                false,
                false,
                config('session.same_site'),
            ));
    }

    private function assertCurrentPassword(User $user, string $password): void
    {
        if (! Hash::check($password, $user->getAuthPassword())) {
            throw ValidationException::withMessages(['current_password' => ['The current password is incorrect.']]);
        }
    }

    private function assertSingleSecondFactorProof(array $data): void
    {
        if (isset($data['code']) && isset($data['recovery_code'])) {
            throw ValidationException::withMessages(['code' => ['Provide either an authenticator code or a recovery code.']]);
        }
    }

    private function assertConfirmedMfa(User $user): void
    {
        if ($user->two_factor_secret === null || $user->two_factor_confirmed_at === null) {
            abort(409, 'MFA is not enabled.');
        }
    }

    private function assertSecondFactorProof(User $user, array $data): void
    {
        if (isset($data['code'])) {
            $valid = app(TwoFactorAuthenticationProvider::class)->verify(
                Fortify::currentEncrypter()->decrypt($user->two_factor_secret),
                $data['code'],
            );
        } else {
            $codes = $user->recoveryCodes();
            $matched = collect($codes)->first(fn (string $code): bool => hash_equals($code, $data['recovery_code']));
            $valid = is_string($matched);
            if ($valid) {
                $remaining = array_values(array_filter($codes, fn (string $code): bool => ! hash_equals($code, $matched)));
                $user->forceFill([
                    'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode($remaining, JSON_THROW_ON_ERROR)),
                ])->save();
            }
        }

        if (! $valid) {
            throw ValidationException::withMessages(['code' => ['The MFA proof is invalid or already used.']]);
        }
    }

    private function revokeOtherSessions(User $user): void
    {
        DB::table(config('session.table', 'sessions'))->where('user_id', $user->getKey())->delete();
        $user->tokens()->delete();
        // SESSION_DRIVER=file makes the sessions-table delete a no-op;
        // closing system access sessions is what actually revokes.
        app(\App\Services\Employees\SystemAccessSessionService::class)
            ->closeAllForUser($user, 'Closed after MFA change.');
    }

    private function clearChallenge(Request $request): void
    {
        $request->session()->forget(['auth.mfa.pending', 'auth.login_mode_pending', 'auth.login_location_captured_at', 'login.id', 'login.remember']);
    }

    private function recordChallengeInvalidation(array $pending, string $reason): void
    {
        try {
            $user = User::query()->find($pending['user_id'] ?? null);
            if ($user instanceof User) {
                app(AuthenticationSecurityAudit::class)->record($user, 'auth.mfa_challenge_invalidated', $reason);
            }
        } catch (\Throwable) {
            // The challenge is invalidated even when audit storage is unavailable.
        }
    }

    private function sessionStore(Request $request): Store
    {
        return $request->hasSession() ? $request->session() : Auth::guard('web')->getSession();
    }

    private function privateJson(array $payload, int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache');
    }
}
