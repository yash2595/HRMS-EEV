<?php

namespace App\Services\Employees;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

class MfaSessionVerifier
{
    public function matches(User $user, mixed $proof): bool
    {
        return $user->two_factor_confirmed_at !== null
            && $user->canCompleteAuthentication()
            && is_array($proof)
            && ($proof['user_id'] ?? null) === $user->getKey()
            && is_string($proof['secret_digest'] ?? null)
            && hash_equals($proof['secret_digest'], hash('sha256', (string) $user->two_factor_secret))
            && ($proof['confirmed_at'] ?? null) === $user->two_factor_confirmed_at->format('Y-m-d H:i:s.u');
    }

    public function currentSessionMatches(User $user): bool
    {
        return $this->matches($user, Auth::guard('web')->getSession()->get('auth.mfa_verified'));
    }
}
