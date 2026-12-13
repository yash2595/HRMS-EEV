<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
            } catch (TransportExceptionInterface) {
                Password::broker()->deleteToken($user);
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
        $scheme = is_string($url) ? parse_url($url, PHP_URL_SCHEME) : null;
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

        if (
            ! is_string($url)
            || ! in_array($scheme, ['https', 'http'], true)
            || ! is_string($host)
            || ($scheme === 'http' && ! in_array($host, ['localhost', '127.0.0.1'], true))
            || in_array(config('mail.default'), ['log', 'array'], true)
        ) {
            abort(503, 'Password recovery is temporarily unavailable.');
        }
    }
}
