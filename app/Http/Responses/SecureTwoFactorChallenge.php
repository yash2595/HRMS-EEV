<?php

namespace App\Http\Responses;

use App\Models\User;
use App\Services\Employees\AuthenticationSecurityAudit;
use App\Services\Employees\InitialOrganizationSetupService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;

class SecureTwoFactorChallenge extends RedirectIfTwoFactorAuthenticatable
{
    protected function twoFactorChallengeResponse($request, $user): JsonResponse
    {
        $mode = $request->session()->pull('auth.login_mode_pending');
        $locationCapturedAt = $request->session()->pull('auth.login_location_captured_at');
        $setupUserId = (int) $request->session()->pull('auth.initial_organization_setup_pending', 0);
        $initialSetup = $user instanceof User && $setupUserId === (int) $user->getKey()
            && app(InitialOrganizationSetupService::class)->mayStart($user);
        $request->session()->forget('auth.field_duty_pending');
        $ttl = (int) config('auth.mfa.challenge_ttl_seconds', 300);

        if (! $user instanceof User || ! in_array($mode, ['location', 'wfh_exempt', 'off_hours', 'shift_not_configured', 'role_exempt', 'on_duty_exempt', 'leave_exempt', 'hr_exempt'], true)
            || $ttl < 30 || $ttl > 600) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['message' => 'Authentication is temporarily unavailable.'], 503);
        }

        $challengeId = Str::random(64);
        $issuedAt = CarbonImmutable::now('UTC');
        $expiresAt = $issuedAt->addSeconds($ttl);

        try {
            app(AuthenticationSecurityAudit::class)->record($user, 'auth.mfa_challenge_issued');
        } catch (\Throwable) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['message' => 'Authentication is temporarily unavailable.'], 503);
        }

        $remember = $request->boolean('remember');
        $request->session()->forget(['login.id', 'login.remember']);
        $request->session()->regenerate(true);
        $request->session()->regenerateToken();
        $request->session()->put('auth.mfa.pending', [
            'user_id' => $user->getKey(),
            'challenge_digest' => hash('sha256', $challengeId),
            'password_digest' => hash('sha256', $user->getAuthPassword()),
            'secret_digest' => hash('sha256', (string) $user->two_factor_secret),
            'recovery_digest' => hash('sha256', (string) $user->two_factor_recovery_codes),
            'confirmed_at' => $user->two_factor_confirmed_at?->format('Y-m-d H:i:s.u'),
            'mode' => $mode,
            'initial_organization_setup' => $initialSetup,
            'location_captured_at' => $locationCapturedAt,
            'remember' => $remember,
            'expires_at' => $expiresAt->format('Y-m-d H:i:s.u'),
        ]);

        TwoFactorAuthenticationChallenged::dispatch($user);

        return response()->json([
            'code' => 'mfa_required',
            'challenge_id' => $challengeId,
            'expires_at' => $expiresAt->toIso8601String(),
        ], 202)->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache')
            ->withCookie(cookie(
                'XSRF-TOKEN',
                $request->session()->token(),
                0,
                config('session.path'),
                config('session.domain'),
                (bool) config('session.secure'),
                false,
                false,
                config('session.same_site'),
            ));
    }
}
