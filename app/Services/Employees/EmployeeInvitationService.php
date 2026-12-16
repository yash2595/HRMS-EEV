<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\User;
use App\Services\Employees\AuditHashChain;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class EmployeeInvitationService
{
    /** @return array{invitation: EmployeeInvitation, token: string} */
    public function issue(User $issuer, int $employeeId, CarbonInterface $expiresAt): array
    {
        $this->authorizeIssuer($issuer);
        $now = CarbonImmutable::now('UTC');
        $expiry = CarbonImmutable::instance($expiresAt)->utc();

        $configuredExpiry = (int) config('auth.employee_invitation_expire_minutes', 1440);
        $expiryLimitMinutes = $configuredExpiry > 0 ? min(1440, $configuredExpiry) : 1440;

        if ($expiry->lessThanOrEqualTo($now) || $expiry->greaterThan($now->addMinutes($expiryLimitMinutes))) {
            throw ValidationException::withMessages(['expires_at' => 'Invitation expiry exceeds the configured limit.']);
        }

        return DB::transaction(function () use ($issuer, $employeeId, $expiry, $now): array {
            $currentIssuer = User::query()->whereKey($issuer->id)->lockForUpdate()->firstOrFail();
            $this->authorizeIssuer($currentIssuer);
            $employeeIdentity = Employee::query()->whereKey($employeeId)->firstOrFail();
            $user = User::query()->whereKey($employeeIdentity->user_id)->lockForUpdate()->firstOrFail();
            $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            $this->authorizeIssuer($currentIssuer, $employee);

            if ($employee->user_id !== $user->id || $employee->status !== 'active' || $employee->archived_at !== null
                || $employee->employment_ended_at !== null || $user->account_status !== 'pending'
                || $user->email_verified_at !== null) {
                throw ValidationException::withMessages(['employee' => 'Employee is not eligible for invitation.']);
            }

            if ($currentIssuer->id === $user->id) {
                throw ValidationException::withMessages(['issuer' => 'Self-invitation is not allowed.']);
            }

            EmployeeInvitation::query()->where('user_id', $user->id)->where('status', 'pending')
                ->lockForUpdate()->get()->each(function (EmployeeInvitation $prior) use ($now, $currentIssuer): void {
                    $prior->status = 'cancelled';
                    $prior->cancelled_at = $now;
                    $prior->save();
                    $this->recordAudit($currentIssuer->id, 'invitation.invalidated', $prior->id, ['status' => 'pending'], ['status' => 'cancelled']);
                });

            $token = bin2hex(random_bytes(32));
            $invitation = new EmployeeInvitation([
                'employee_id' => $employee->id,
                'user_id' => $user->id,
                'issued_by_user_id' => $currentIssuer->id,
                'recipient_email' => mb_strtolower($user->email),
                'token_hash' => hash('sha256', $token),
                'expires_at' => $expiry,
            ]);
            $invitation->status = 'pending';
            $invitation->save();
            $this->recordAudit($currentIssuer->id, 'invitation.issued', $invitation->id, null, ['status' => 'pending']);
            $businessTz = (string) config('app.business_timezone', 'Asia/Kolkata');
            $formattedExpiry = $expiry->setTimezone($businessTz)->format('j M Y, g:i A T');
            app(NotificationPublisher::class)->publish((int) $currentIssuer->id, 'invitation.issued', 'onboarding',
                'employee_invitation', (int) $invitation->id, 'Invitation issued',
                'An employee invitation was issued (valid for 24 hours; expires '.$formattedExpiry.').');

            return ['invitation' => $invitation, 'token' => $token];
        }, 3);
    }

    public function cancel(User $issuer, int $invitationId): EmployeeInvitation
    {
        $this->authorizeIssuer($issuer);

        return DB::transaction(function () use ($issuer, $invitationId): EmployeeInvitation {
            $currentIssuer = User::query()->whereKey($issuer->id)->lockForUpdate()->firstOrFail();
            $this->authorizeIssuer($currentIssuer);
            $identity = EmployeeInvitation::query()->whereKey($invitationId)->firstOrFail();
            User::query()->whereKey($identity->user_id)->lockForUpdate()->firstOrFail();
            $employee = Employee::query()->whereKey($identity->employee_id)->lockForUpdate()->firstOrFail();
            $this->authorizeIssuer($currentIssuer, $employee);
            $invitation = EmployeeInvitation::query()->whereKey($invitationId)->lockForUpdate()->firstOrFail();

            try {
                Gate::forUser($currentIssuer)->authorize('cancel', $invitation);
            } catch (AuthorizationException) {
                throw ValidationException::withMessages(['employee' => 'Invitation is outside the issuer scope.']);
            }

            if ($invitation->status !== 'pending') {
                throw ValidationException::withMessages(['invitation' => 'Invitation is no longer pending.']);
            }

            $invitation->status = 'cancelled';
            $invitation->cancelled_at = CarbonImmutable::now('UTC');
            $invitation->save();
            $this->recordAudit($currentIssuer->id, 'invitation.cancelled', $invitation->id, ['status' => 'pending'], ['status' => 'cancelled']);

            return $invitation->refresh();
        }, 3);
    }

    public function accept(string $token, string $password, ?string $email = null): EmployeeInvitation
    {
        if (! preg_match('/\A[0-9a-f]{64}\z/D', $token)) {
            throw ValidationException::withMessages(['invitation' => 'Invalid or expired invitation.']);
        }

        Validator::make(['password' => $password], [
            'password' => ['required', 'string', 'max:255', Password::min(12)->mixedCase()->letters()->numbers()->symbols()],
        ])->validate();

        $tokenHash = hash('sha256', $token);

        $invitation = DB::transaction(function () use ($tokenHash, $password, $email): EmployeeInvitation {
            $identity = EmployeeInvitation::query()->where('token_hash', $tokenHash)->first();
            if ($identity === null) {
                throw ValidationException::withMessages(['invitation' => 'Invalid or expired invitation.']);
            }

            $user = User::query()->whereKey($identity->user_id)->lockForUpdate()->first();
            $invitation = EmployeeInvitation::query()->whereKey($identity->id)->lockForUpdate()->firstOrFail();
            $employee = Employee::query()->whereKey($invitation->employee_id)->lockForUpdate()->first();
            $now = CarbonImmutable::now('UTC');

            if ($user === null || $employee === null || $invitation->status !== 'pending'
                || $invitation->expires_at->lessThanOrEqualTo($now)
                || $employee->user_id !== $user->id || $employee->status !== 'active'
                || $employee->archived_at !== null || $employee->employment_ended_at !== null
                || $user->account_status !== 'pending' || $user->email_verified_at !== null
                || mb_strtolower($user->email) !== $invitation->recipient_email
                || ($email !== null && mb_strtolower(trim($email)) !== $invitation->recipient_email)) {
                throw ValidationException::withMessages(['invitation' => 'Invalid or expired invitation.']);
            }

            $user->password = Hash::make($password);
            $user->account_status = 'active';
            $user->must_change_password = false;
            $user->temporary_password_expires_at = null;
            $user->password_changed_at = $now;
            $user->email_verified_at = $now;
            $user->remember_token = Str::random(60);
            $user->save();

            DB::connection(config('session.connection'))
                ->table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->delete();
            $user->tokens()->delete();

            $invitation->status = 'accepted';
            $invitation->accepted_at = $now;
            $invitation->save();
            $this->recordAudit($user->id, 'invitation.accepted', $invitation->id, ['status' => 'pending'], ['status' => 'accepted']);
            app(NotificationPublisher::class)->publish((int) $invitation->issued_by_user_id, 'invitation.accepted', 'onboarding',
                'employee_invitation', (int) $invitation->id, 'Invitation accepted', 'An employee accepted the invitation.');

            return $invitation->refresh();
        }, 3);

        // Master Drive folder + snapshot on activation (Admin-only,
        // append-only, queued, idempotent). No-op while disabled.
        $activatedEmployee = Employee::query()->find($invitation->employee_id);
        if ($activatedEmployee !== null) {
            app(\App\Services\Drive\EmployeeDriveSyncService::class)
                ->provisionEmployee($activatedEmployee, null);
        }

        return $invitation;
    }

    /** @return array{invitation: EmployeeInvitation, token: string} */
    public function reissue(User $issuer, int $invitationId, CarbonInterface $expiresAt): array
    {
        $identity = EmployeeInvitation::query()->whereKey($invitationId)->firstOrFail();
        $this->authorizeIssuer($issuer);

        return DB::transaction(function () use ($issuer, $identity, $expiresAt): array {
            $currentIssuer = User::query()->whereKey($issuer->id)->lockForUpdate()->firstOrFail();
            $this->authorizeIssuer($currentIssuer);
            User::query()->whereKey($identity->user_id)->lockForUpdate()->firstOrFail();
            $employee = Employee::query()->whereKey($identity->employee_id)->lockForUpdate()->firstOrFail();
            $this->authorizeIssuer($currentIssuer, $employee);
            $invitation = EmployeeInvitation::query()->whereKey($identity->id)->lockForUpdate()->firstOrFail();

            try {
                Gate::forUser($currentIssuer)->authorize('reissue', $invitation);
            } catch (AuthorizationException) {
                throw ValidationException::withMessages(['employee' => 'Invitation is outside the issuer scope.']);
            }

            if ($invitation->status !== 'pending') {
                throw ValidationException::withMessages(['invitation' => 'Invitation is no longer pending.']);
            }

            return $this->issue($currentIssuer, $invitation->employee_id, $expiresAt);
        }, 3);
    }

    private function authorizeIssuer(User $issuer, ?Employee $employee = null): void
    {
        $role = app(WorkspaceContext::class)->activeRoleName($issuer);
        $mayInvite = in_array($role, ['Admin', 'Manager'], true)
            && app(EmployeeScopedAuthorization::class)->hasPermission($issuer, 'employees.invite');
        $mayProvision = in_array($role, ['Admin', 'HR'], true)
            && app(EmployeeScopedAuthorization::class)->hasPermission($issuer, 'employees.provision');

        if (
            (! $issuer->canAuthenticate() && ! app(MfaSessionVerifier::class)->currentSessionMatches($issuer))
            || (! $mayInvite && ! $mayProvision)
        ) {
            throw ValidationException::withMessages(['issuer' => 'Invitation issuer is not authorized.']);
        }

        if ($employee === null) {
            return;
        }

        try {
            Gate::forUser($issuer)->authorize('issue', [EmployeeInvitation::class, $employee]);
        } catch (AuthorizationException) {
            throw ValidationException::withMessages(['employee' => 'Employee is outside the issuer scope.']);
        }
    }

    /** @param array<string, mixed>|null $before @param array<string, mixed> $after */
    private function recordAudit(int $actorId, string $action, int $invitationId, ?array $before, array $after): void
    {
        // M7: chained insert (tamper-evident audit trail).
        AuditHashChain::insertChained([
            'actor_user_id' => $actorId,
            'action' => $action,
            'entity_type' => 'employee_invitation',
            'entity_id' => $invitationId,
            'before_state' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_state' => json_encode($after, JSON_THROW_ON_ERROR),
            'occurred_at_utc' => CarbonImmutable::now('UTC'),
        ]);
    }
}
