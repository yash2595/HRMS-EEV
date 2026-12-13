<?php

namespace App\Services\Auth;

use App\Mail\FirstLoginOtpMail;
use App\Models\EmployeeInvitation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Email OTP verification for first-time login (Group 5, Dec 2026).
 *
 * Flow: invitation activation / first-time password creation requires the
 * 6-digit OTP sent to the employee's official email before the account
 * activates. The plain code is generated with random_int, sent through
 * the existing mailer (Hostinger SMTP in .env — no new provider), and
 * only its SHA-256 hash is stored. Codes are time-limited (10 min),
 * single-use, and allow at most 5 wrong attempts before the code is
 * voided. Re-sends are cooldown-limited and hourly-capped.
 *
 * In tests the mailer is faked (MAIL_MAILER=array); request() returns the
 * plain code only to its direct caller so tests can complete the flow
 * without reading email — the HTTP controller never returns it.
 */
class FirstLoginOtpService
{
    public const CODE_LENGTH = 6;

    public function ttlSeconds(): int
    {
        return max(60, (int) config('auth-security.otp.ttl_seconds', 600));
    }

    public function maxAttempts(): int
    {
        return max(1, (int) config('auth-security.otp.max_attempts', 5));
    }

    public function resendCooldownSeconds(): int
    {
        return max(0, (int) config('auth-security.otp.resend_cooldown_seconds', 60));
    }

    public function maxRequestsPerHour(): int
    {
        return max(1, (int) config('auth-security.otp.max_requests_per_hour', 5));
    }

    /**
     * Issue (and email) a fresh OTP for a pending invitation.
     *
     * @return array{code: string, expires_at_utc: string} Plain code is
     *   returned only to the direct caller (tests / internal use).
     */
    public function request(EmployeeInvitation $invitation): array
    {
        $now = CarbonImmutable::now('UTC');

        if ($invitation->status !== 'pending' || $invitation->expires_at->lessThanOrEqualTo($now)) {
            throw ValidationException::withMessages(['invitation' => 'Invalid or expired invitation.']);
        }

        $user = User::query()->whereKey($invitation->user_id)->first();
        if ($user === null || mb_strtolower($user->email) !== mb_strtolower($invitation->recipient_email)) {
            throw ValidationException::withMessages(['invitation' => 'Invalid or expired invitation.']);
        }

        $this->assertRequestAllowed($invitation, $now);

        $code = $this->generateCode();
        $expiresAt = $now->addSeconds($this->ttlSeconds());

        DB::transaction(function () use ($invitation, $user, $code, $expiresAt, $now): void {
            // A fresh code voids any earlier unused code for this invitation.
            DB::table('first_login_otps')
                ->where('invitation_id', $invitation->getKey())
                ->whereNull('used_at_utc')
                ->update(['used_at_utc' => $now]);

            DB::table('first_login_otps')->insert([
                'invitation_id' => $invitation->getKey(),
                'user_id' => $user->getKey(),
                'email' => mb_strtolower($invitation->recipient_email),
                'code_hash' => hash('sha256', $code),
                'expires_at_utc' => $expiresAt,
                'attempts' => 0,
                'max_attempts' => $this->maxAttempts(),
                'used_at_utc' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }, 3);

        Mail::to($invitation->recipient_email)->send(new FirstLoginOtpMail(
            $user->name ?? $invitation->recipient_email,
            $code,
            $expiresAt,
        ));

        return ['code' => $code, 'expires_at_utc' => $expiresAt->toIso8601String()];
    }

    /**
     * Verify the OTP for an invitation. Throws ValidationException with a
     * machine-readable code on every failure path. Verification does NOT
     * consume the code: the caller consumes it only after the activation
     * itself succeeds, so a password-policy failure does not burn the
     * employee's code. A code is single-use because consume() marks it
     * used the moment its activation succeeds, and a later activation
     * attempt for the same invitation fails the invitation check anyway.
     */
    public function verify(EmployeeInvitation $invitation, string $code): void
    {
        $now = CarbonImmutable::now('UTC');

        if (! preg_match('/\A\d{6}\z/', $code)) {
            throw ValidationException::withMessages(['otp' => 'Enter the 6-digit code sent to your official email.']);
        }

        $outcome = DB::transaction(function () use ($invitation, $code, $now): array {
            $locked = DB::table('first_login_otps')
                ->where('invitation_id', $invitation->getKey())
                ->whereNull('used_at_utc')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return ['error' => 'No verification code is active for this invitation. Request a new code.'];
            }

            if ($locked->used_at_utc !== null) {
                return ['error' => 'This code has already been used. Request a new code.'];
            }

            $expiresAt = CarbonImmutable::parse($locked->expires_at_utc, 'UTC');
            if ($expiresAt->lessThanOrEqualTo($now)) {
                return ['error' => 'This code has expired. Request a new code.'];
            }

            if ((int) $locked->attempts >= (int) $locked->max_attempts) {
                return ['error' => 'Too many wrong attempts. Request a new code.'];
            }

            if (! hash_equals((string) $locked->code_hash, hash('sha256', $code))) {
                // Increment FIRST and let this transaction commit — the
                // throw below happens after commit, so the attempt is
                // counted (a throw inside the transaction would roll
                // the increment back and allow unlimited guesses).
                DB::table('first_login_otps')->where('id', $locked->id)->increment('attempts');
                $remaining = (int) $locked->max_attempts - (int) $locked->attempts - 1;

                return ['error' => $remaining > 0
                    ? "That code is incorrect. {$remaining} attempt(s) left before this code is voided."
                    : 'That code is incorrect. This code is now voided — request a new code.'];
            }

            return ['ok' => true];
        }, 3);

        if (isset($outcome['error'])) {
            throw ValidationException::withMessages(['otp' => $outcome['error']]);
        }
    }

    /** Mark the invitation's active OTP used after its activation succeeds. */
    public function consume(EmployeeInvitation $invitation): void
    {
        DB::table('first_login_otps')
            ->where('invitation_id', $invitation->getKey())
            ->whereNull('used_at_utc')
            ->update(['used_at_utc' => CarbonImmutable::now('UTC')]);
    }

    private function assertRequestAllowed(EmployeeInvitation $invitation, CarbonImmutable $now): void
    {
        $last = DB::table('first_login_otps')
            ->where('invitation_id', $invitation->getKey())
            ->orderByDesc('id')
            ->first();

        if ($last !== null) {
            $cooldownEnds = CarbonImmutable::parse($last->created_at, 'UTC')->addSeconds($this->resendCooldownSeconds());
            if ($cooldownEnds->greaterThan($now)) {
                $wait = $now->diffInSeconds($cooldownEnds);
                throw ValidationException::withMessages([
                    'otp' => "A code was just sent. Wait {$wait} second(s) before requesting another.",
                ]);
            }
        }

        $recent = DB::table('first_login_otps')
            ->where('invitation_id', $invitation->getKey())
            ->where('created_at', '>=', $now->subHour())
            ->count();

        if ($recent >= $this->maxRequestsPerHour()) {
            throw ValidationException::withMessages([
                'otp' => 'Too many codes requested. Try again in an hour.',
            ]);
        }
    }

    private function generateCode(): string
    {
        $length = (int) config('auth-security.otp.length', self::CODE_LENGTH);

        return str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);
    }
}
