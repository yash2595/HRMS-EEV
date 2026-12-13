<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Employees\PolicySettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Account lockout after N consecutive failed logins (Group 5, Dec 2026).
 *
 * Parameters: MAX_ATTEMPTS = 5 failures, LOCKOUT_MINUTES = 15. Both are
 * admin-configurable via PolicySettings `auth.lockout_max_attempts` /
 * `auth.lockout_duration_minutes` (policy.* keys, same store as the other
 * admin policies); config/auth-security.php holds the defaults.
 *
 * This composes with — never replaces — Fortify's 5/min per-IP+email rate
 * limit: the rate limit still fires first for bursts, the lockout fires
 * for repeated failures spread over time. Successful login resets the
 * counter. State lives in the cache store (array in tests, file/database
 * in production) keyed per user id; it holds no password material.
 */
class AccountLockoutService
{
    public const MAX_ATTEMPTS = 5;

    public const LOCKOUT_MINUTES = 15;

    public function maxAttempts(): int
    {
        return max(1, (int) $this->policyValue('auth.lockout_max_attempts', (int) config('auth-security.lockout.max_attempts', self::MAX_ATTEMPTS)));
    }

    public function lockoutMinutes(): int
    {
        return max(1, (int) $this->policyValue('auth.lockout_duration_minutes', (int) config('auth-security.lockout.duration_minutes', self::LOCKOUT_MINUTES)));
    }

    public function lockedUntil(User $user): ?CarbonImmutable
    {
        $stored = Cache::get($this->lockedKey($user));
        if ($stored === null) {
            return null;
        }

        $until = CarbonImmutable::parse($stored, 'UTC');
        if ($until->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
            Cache::forget($this->lockedKey($user));
            Cache::forget($this->failuresKey($user));

            return null;
        }

        return $until;
    }

    public function isLocked(User $user): bool
    {
        return $this->lockedUntil($user) !== null;
    }

    public function failedAttempts(User $user): int
    {
        return (int) Cache::get($this->failuresKey($user), 0);
    }

    /** Record one failed login; locks the account when the limit is hit. */
    public function recordFailure(User $user): void
    {
        if ($this->isLocked($user)) {
            return;
        }

        $attempts = $this->failedAttempts($user) + 1;
        Cache::put($this->failuresKey($user), $attempts, now()->addMinutes($this->lockoutMinutes() + 60));

        if ($attempts >= $this->maxAttempts()) {
            Cache::put(
                $this->lockedKey($user),
                CarbonImmutable::now('UTC')->addMinutes($this->lockoutMinutes())->toIso8601String(),
                now()->addMinutes($this->lockoutMinutes() + 60),
            );
        }
    }

    /** Successful login resets the counter and clears any lock. */
    public function recordSuccess(User $user): void
    {
        Cache::forget($this->failuresKey($user));
        Cache::forget($this->lockedKey($user));
    }

    /** Admin/support unlock (used by tests and the future admin action). */
    public function unlock(User $user): void
    {
        $this->recordSuccess($user);
    }

    private function failuresKey(User $user): string
    {
        return 'auth-lockout:failures:'.$user->getKey();
    }

    private function lockedKey(User $user): string
    {
        return 'auth-lockout:locked-until:'.$user->getKey();
    }

    private function policyValue(string $suffix, int $fallback): int
    {
        try {
            return (int) app(PolicySettings::class)->get($suffix);
        } catch (\Throwable) {
            return $fallback;
        }
    }
}
