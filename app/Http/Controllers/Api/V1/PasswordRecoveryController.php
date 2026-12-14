<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\SystemAccessSessionService;
use App\Support\SmtpConfiguration;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class PasswordRecoveryController extends Controller
{
    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $this->assertDeliveryConfigured();
        $email = Str::lower($data['email']);
        $user = User::query()->with('employee')->where('email', $email)->first();

        if ($user?->canRecoverPassword()) {
            try {
                Password::broker()->sendResetLink(['email' => $email]);
            } catch (\Throwable $exception) {
                // Transport and non-transport mail errors alike: a 500
                // here would both break the generic response and leave
                // a live token for an email that never arrived.
                $errorCode = $exception instanceof TransportExceptionInterface ? 'transport_failure' : 'delivery_error';
                Password::broker()->deleteToken($user);
                // Generic response stays (no account enumeration), but the
                // failure is no longer silent: log transport + hashed
                // email only — never the address or any token.
                Log::warning('password_recovery.delivery_failed', [
                    'mailer' => (string) config('mail.default'),
                    'exception_class' => $exception::class,
                    'email_hash' => hash('sha256', $email),
                ]);
                // Durable Admin visibility (GET
                // /api/v1/admin/mail-delivery-failures): audit row with
                // a machine-readable reason only — never the address,
                // token or transport message. Audit failure must not
                // change the generic anti-enumeration response.
                try {
                    app(\App\Services\Employees\AuthenticationSecurityAudit::class)
                        ->record($user, 'auth.password_recovery_delivery_failed', $errorCode);
                } catch (\Throwable) {
                    // Log above already captured the failure.
                }
            }
        }

        return response()->json(['message' => 'If the account is eligible, a recovery email will be sent.']);
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'token' => ['required', 'string'],
            'password' => ['required', 'confirmed', PasswordRule::min(12)->mixedCase()->letters()->numbers()->symbols()],
        ]);
        $email = Str::lower($data['email']);

        $status = DB::transaction(function () use ($email, $data): string {
            $user = User::query()->where('email', $email)->lockForUpdate()->first();

            if ($user === null || ! $user->load('employee')->canRecoverPassword()) {
                return Password::INVALID_TOKEN;
            }

            return Password::broker()->reset(
                ['email' => $email, 'token' => $data['token'], 'password' => $data['password']],
                function (User $user, string $password): void {
                    $user->forceFill([
                        'password' => Hash::make($password),
                        'password_changed_at' => CarbonImmutable::now('UTC'),
                        'remember_token' => Str::random(60),
                    ])->save();

                    DB::connection(config('session.connection'))
                        ->table(config('session.table', 'sessions'))
                        ->where('user_id', $user->getKey())
                        ->delete();
                    $user->tokens()->delete();
                },
            );
        }, 3);

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json(['message' => 'The recovery link is invalid or expired.'], 422);
        }

        // File-driver-proof revocation: close system access sessions
        // too, not just the Laravel sessions table rows.
        $resetUserForSessions = User::query()->where('email', $email)->first();
        if ($resetUserForSessions !== null) {
            app(SystemAccessSessionService::class)
                ->closeAllForUser($resetUserForSessions, 'Closed after password reset.');
        }

        // M5: a successful password reset is audited (sessions + tokens
        // were already invalidated inside the reset callback above).
        try {
            $resetUser = User::query()->where('email', $email)->first();
            if ($resetUser !== null) {
                app(\App\Services\Employees\AuthenticationSecurityAudit::class)->record($resetUser, 'auth.password_reset', 'password_reset');
            }
        } catch (\Throwable) {
            // Audit storage must not turn a completed reset into a 500.
        }

        if ($request->user('web')?->email === $email) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => 'Password updated. Please sign in again.']);
    }

    private function assertDeliveryConfigured(): void
    {
        $url = config('app.password_recovery_url');
        $parts = is_string($url) ? parse_url($url) : false;
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : null;
        $host = is_array($parts) ? strtolower(trim((string) ($parts['host'] ?? ''), '[]')) : null;

        // Mirror the invitation-delivery checks: an explicit recovery URL
        // carrying credentials, a query string or a fragment is rejected
        // (the reset token is appended by the mailer; a pre-baked query
        // would leak/confuse it), http is loopback-only (incl. ::1), and
        // the mailer must actually be able to deliver — hostinger token
        // present, SMTP host/user/pass complete, failover with a real
        // sub-mailer. Misconfiguration is a loud 503, not a silent 200
        // that tells the user a mail is coming when none can send.
        if (
            ! is_array($parts)
            || ! in_array($scheme, ['https', 'http'], true)
            || $host === null || $host === ''
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || ($scheme === 'http' && ! in_array($host, ['localhost', '127.0.0.1', '::1'], true))
            || ! SmtpConfiguration::mailConfiguredFromConfig()
        ) {
            abort(503, 'Password recovery is temporarily unavailable.');
        }
    }
}
