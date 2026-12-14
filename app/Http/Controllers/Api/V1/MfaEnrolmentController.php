<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\MfaRequirementService;
use App\Services\Employees\AuthenticationSecurityAudit;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;

/**
 * Logged-out MFA enrolment (H5 — Worker C; flow built Dec 2026, Worker J).
 *
 * This is the missing piece that kept hard MFA enforcement
 * (AUTH_MFA_ENFORCE=true) in grace mode: under enforcement, an
 * unenrolled Admin/HR user is refused at login with 403
 * `mfa_required` — and therefore has no authenticated session with
 * which to call the authenticated enrolment endpoints
 * (`POST /api/v1/me/mfa/enrollment`). Without this flow, turning
 * enforcement on would lock every unenrolled Admin/HR out of their
 * own account.
 *
 * Flow (mirrors the login-requirements token + MFA challenge patterns
 * already in this codebase):
 *   1. Login under enforcement returns 403 with an `enrolment_token`
 *      (issued only after the password AND location checks passed).
 *   2. POST /auth/mfa/enrolment/start   {enrolment_token,
 *      current_password} -> 201 {secret, qr_code_svg}. The password is
 *      re-checked; the token is session-bound, IP-bound, 10-minute TTL.
 *   3. POST /auth/mfa/enrolment/confirm {enrolment_token, code} -> 200
 *      {enrolled: true}. The TOTP code is verified against the secret
 *      bound to the token; a password change invalidates the token.
 *   4. The user signs in normally; now enrolled, login proceeds to the
 *      regular MFA challenge (202) instead of the 403.
 *
 * The token is single-purpose: it can only enrol MFA for the user it
 * was issued to, only while that user still requires MFA and has none
 * confirmed. It grants no session and no other access.
 */
class MfaEnrolmentController extends Controller
{
    public const SESSION_KEY = 'auth.mfa.enrolment_pending';

    public const TTL_MINUTES = 10;

    public static function issueFor(Request $request, User $user): string
    {
        $token = Str::random(64);
        $request->session()->put(self::SESSION_KEY, [
            'user_id' => $user->getKey(),
            'token_digest' => hash('sha256', $token),
            'password_digest' => hash('sha256', $user->getAuthPassword()),
            'ip' => (string) ($request->ip() ?? ''),
            'secret_digest' => null,
            'expires_at' => CarbonImmutable::now('UTC')->addMinutes(self::TTL_MINUTES)->toIso8601String(),
        ]);

        return $token;
    }

    public function start(Request $request, EnableTwoFactorAuthentication $enable): JsonResponse
    {
        $data = $request->validate([
            'enrolment_token' => ['required', 'string', 'size:64', 'alpha_num'],
            'current_password' => ['required', 'string', 'max:1024'],
        ]);

        $user = $this->resolvePendingUser($request, $data['enrolment_token']);

        if (! Hash::check($data['current_password'], $user->getAuthPassword())) {
            throw ValidationException::withMessages(['current_password' => ['The current password is incorrect.']]);
        }

        if ($user->two_factor_confirmed_at !== null) {
            return $this->privateJson(['message' => 'MFA is already enabled.'], 409);
        }

        $user = DB::transaction(function () use ($request, $enable, $user): User {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            abort_if($locked->two_factor_confirmed_at !== null, 409, 'MFA is already enabled.');
            $enable($locked);
            app(AuthenticationSecurityAudit::class)->record($locked, 'auth.mfa_enrollment_started');

            return $locked->fresh();
        }, 3);

        // Bind the token to the secret that was just generated (or
        // re-used when enrolment had already started): a confirm against
        // a different secret must fail.
        $pending = $request->session()->get(self::SESSION_KEY, []);
        $pending['secret_digest'] = hash('sha256', (string) $user->two_factor_secret);
        $request->session()->put(self::SESSION_KEY, $pending);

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
            'enrolment_token' => ['required', 'string', 'size:64', 'alpha_num'],
            'code' => ['required', 'digits:6'],
        ]);

        $user = $this->resolvePendingUser($request, $data['enrolment_token']);

        $pending = $request->session()->get(self::SESSION_KEY, []);
        if (! is_string($pending['secret_digest'] ?? null)
            || $user->two_factor_secret === null
            || ! hash_equals((string) $pending['secret_digest'], hash('sha256', (string) $user->two_factor_secret))) {
            return $this->privateJson(['code' => 'mfa_enrolment_invalid', 'message' => 'Start MFA enrollment before confirming it.'], 409);
        }

        if ($user->two_factor_confirmed_at !== null) {
            return $this->privateJson(['message' => 'MFA is already enabled.'], 409);
        }

        $user = DB::transaction(function () use ($request, $confirm, $data, $user): User {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            abort_if($locked->two_factor_confirmed_at !== null, 409, 'MFA is already enabled.');
            $confirm($locked, $data['code']);
            app(AuthenticationSecurityAudit::class)->record($locked, 'auth.mfa_enrollment_confirmed');

            return $locked->fresh();
        }, 3);

        app(\App\Services\Employees\SystemAccessSessionService::class)
            ->closeAllForUser($user, 'Closed after MFA enrolment confirmed.');
        $request->session()->forget(self::SESSION_KEY);

        // One-time disclosure of the initial recovery codes (same
        // rule as the authenticated confirm): without this the user
        // never sees them and has no authenticator-loss recovery.
        $recoveryCodes = $user->recoveryCodes();

        return $this->privateJson([
            'enrolled' => true,
            'confirmed_at' => $user->two_factor_confirmed_at?->toIso8601String(),
            'recovery_codes' => $recoveryCodes,
            'recovery_codes_remaining' => count($recoveryCodes),
            'message' => 'MFA enrolled. Save the recovery codes, then sign in again — you will be asked for an authenticator code.',
        ]);
    }

    /**
     * Resolve the user bound to an enrolment token. Any failure is a
     * 419 (start over at login): the token is expired, belongs to a
     * different session/IP, the account changed, or the user no longer
     * needs MFA. The pending record is consumed on expiry so a stale
     * token cannot be replayed after a fresh login.
     */
    private function resolvePendingUser(Request $request, string $token): User
    {
        $pending = $request->session()->get(self::SESSION_KEY);

        $invalid = static function () use ($request): never {
            $request->session()->forget(self::SESSION_KEY);

            abort(response()->json(['message' => 'The MFA enrollment session expired. Sign in again to enrol MFA.'], 419)
                ->header('Cache-Control', 'no-store, private'));
        };

        try {
            $expired = ! is_string($pending['expires_at'] ?? null)
                || CarbonImmutable::parse($pending['expires_at'], 'UTC')->lessThanOrEqualTo(CarbonImmutable::now('UTC'));
        } catch (\Throwable) {
            $expired = true;
        }

        if (! is_array($pending)
            || ! is_string($pending['token_digest'] ?? null)
            || ! hash_equals($pending['token_digest'], hash('sha256', $token))
            || ! hash_equals((string) ($pending['ip'] ?? ''), (string) ($request->ip() ?? ''))
            || $expired) {
            $invalid();
        }

        $user = User::query()->whereKey($pending['user_id'] ?? null)->first();
        if (! $user instanceof User || ! $user->canCompleteAuthentication()
            || ! hash_equals((string) ($pending['password_digest'] ?? ''), hash('sha256', $user->getAuthPassword()))
            || ! app(MfaRequirementService::class)->isMissingMfa($user)) {
            $invalid();
        }

        return $user;
    }

    private function privateJson(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache');
    }
}
