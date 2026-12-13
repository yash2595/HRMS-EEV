<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Employees\PolicySettings;

/**
 * Mandatory MFA for privileged roles (security fix, Dec 2026 — Worker C H5).
 *
 * Roles that require MFA are admin-configurable via PolicySettings
 * `auth.mfa_required_roles` (default `['Admin','HR']`); hard enforcement
 * is a separate switch, `auth.mfa_enforce` (config `auth-security.mfa.enforce`,
 * env AUTH_MFA_ENFORCE, default false).
 *
 * Why two switches: hard enforcement used to have no logged-out MFA
 * enrolment flow — enrolment happened only from the authenticated
 * `/security` page — so flipping it on before every Admin/HR user had
 * enrolled would lock them out. That flow now exists
 * (`MfaEnrolmentController`: the enforce-mode 403 carries an enrolment
 * token; start -> confirm without a session). Grace mode stays the
 * default because enforcement still requires every Admin/HR user to
 * have enrolled first — flip AUTH_MFA_ENFORCE=true only after the
 * enrolment audit shows no Admin/HR missing MFA. Grace mode is NOT
 * enforcement and is reported as such — do not present it as "MFA is
 * mandatory" until AUTH_MFA_ENFORCE=true and every Admin/HR user has
 * `two_factor_confirmed_at` set.
 */
class MfaRequirementService
{
    /** @return list<string> */
    public function requiredRoles(): array
    {
        try {
            $roles = app(PolicySettings::class)->get('auth.mfa_required_roles');
            if (is_array($roles)) {
                return array_values(array_filter(array_map('strval', $roles), static fn (string $role): bool => $role !== ''));
            }
        } catch (\Throwable) {
            // Fall through to the config default.
        }

        $configured = (string) config('auth-security.mfa.required_roles', 'Admin,HR');

        return array_values(array_filter(array_map('trim', explode(',', $configured)), static fn (string $role): bool => $role !== ''));
    }

    public function enforcementEnabled(): bool
    {
        try {
            return (bool) app(PolicySettings::class)->get('auth.mfa_enforce');
        } catch (\Throwable) {
            return (bool) config('auth-security.mfa.enforce', false);
        }
    }

    public function requiresMfa(User $user): bool
    {
        $roles = $this->requiredRoles();
        if ($roles === []) {
            return false;
        }

        return $user->getRoleNames()->intersect($roles)->isNotEmpty();
    }

    /** True when the user is in a role that requires MFA but has none enrolled. */
    public function isMissingMfa(User $user): bool
    {
        return $this->requiresMfa($user) && $user->two_factor_confirmed_at === null;
    }
}
