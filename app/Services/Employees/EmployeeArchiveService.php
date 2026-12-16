<?php

namespace App\Services\Employees;

use App\Events\EmployeeInvitationIssued;
use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\WorkModeLifecycleService;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Employees\AuditHashChain;
use App\Services\Projects\EmployeeTaskTimeTrackingService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class EmployeeArchiveService
{
    public function __construct(private readonly EmployeeStructureLock $structureLock) {}

    public function assertAdminAccess(User $actor): void
    {
        abort_unless($actor->canCompleteAuthentication()
            && app(WorkspaceContext::class)->activeRoleName($actor) === 'Admin'
            && app(EmployeeScopedAuthorization::class)->hasPermission($actor, 'employees.lifecycle.manage'), 403);
    }

    public function archiveForAdmin(User $actor, int $employeeId, array $proof): Employee
    {
        $at = CarbonImmutable::now('UTC');

        return $this->structureLock->run(function () use ($actor, $employeeId, $at, $proof): Employee {
            $actor = User::query()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
            $reason = $this->authorizeAdmin($actor, $proof);
            $identity = Employee::query()->whereKey($employeeId)->firstOrFail();
            User::query()->whereKey($identity->user_id)->lockForUpdate()->firstOrFail();
            $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            abort_unless((int) $employee->user_id === (int) $identity->user_id, 409,
                'Employee identity changed during archival. Retry the request.');
            abort_unless(($proof['confirmation'] ?? null) === $employee->employee_number, 422,
                'Employee confirmation does not match.');
            abort_if((int) $employee->user_id === (int) $actor->getKey(), 403, 'An administrator cannot archive their own account.');
            abort_if($employee->status === 'archived', 409, 'Employee is already archived.');
            $this->assertNotLastAdministrator($employee);
            $this->assertDependenciesResolved($employeeId, $at);

            $before = [
                'status' => $employee->status,
                'employment_ended_at' => $employee->employment_ended_at?->toDateString(),
                'roles' => User::query()->findOrFail($employee->user_id)->roles()->pluck('roles.name')->all(),
            ];
            $archived = $this->archive($employeeId, $at, $actor, $reason);
            $this->recordLifecycle($actor, 'employee.archived', $employeeId, $reason, $before, [
                'status' => 'archived', 'archived_at_utc' => $at->toIso8601String(),
                'roles' => User::query()->findOrFail($employee->user_id)->roles()->pluck('roles.name')->all(),
            ]);

            return $archived;
        });
    }

    public function restoreForAdmin(User $actor, int $employeeId, array $proof): Employee
    {
        return $this->structureLock->run(function () use ($actor, $employeeId, $proof): Employee {
            $actor = User::query()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
            $reason = $this->authorizeAdmin($actor, $proof);
            $identity = Employee::query()->whereKey($employeeId)->firstOrFail();
            User::query()->whereKey($identity->user_id)->lockForUpdate()->firstOrFail();
            $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            abort_unless(($proof['confirmation'] ?? null) === $employee->employee_number, 422,
                'Employee confirmation does not match.');
            abort_unless($employee->status === 'archived', 409, 'Employee is not archived.');
            $archive = DB::table('audit_logs')->where('entity_type', 'employee')->where('entity_id', $employeeId)
                ->where('action', 'employee.archived')->orderByDesc('id')->first();
            abort_if($archive === null, 409, 'Archive history is required for a safe restoration.');
            $prior = json_decode($archive->before_state ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            $restoredStatus = $prior['status'] ?? null;
            abort_unless(in_array($restoredStatus, ['active', 'inactive', 'suspended'], true), 409,
                'The prior employment status is unavailable for restoration.');
            $this->assertDesignationRestorable($employee);
            $employee->status = $restoredStatus;
            $employee->archived_at = null;
            $employee->employment_ended_at = $prior['employment_ended_at'] ?? null;
            $employee->save();
            $this->recordLifecycle($actor, 'employee.restored', $employeeId, $reason,
                ['status' => 'archived'], ['status' => $restoredStatus, 'account_status' => 'disabled']);

            return $employee->refresh();
        });
    }

    public function reactivateForAdmin(User $actor, int $employeeId, array $proof): Employee
    {
        // Mail unconfigured/failed must not block or roll back
        // reactivation (same rule as provisioning): the account goes
        // pending, the invitation is issued, the delivery outcome is
        // persisted on the invitation row for Admin visibility, and
        // the authorized Admin gets the manual activation code + OTP.
        $issued = null;
        $employee = $this->structureLock->run(function () use ($actor, $employeeId, $proof, &$issued): Employee {
            $actor = User::query()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
            $reason = $this->authorizeAdmin($actor, $proof);
            $identity = Employee::query()->whereKey($employeeId)->firstOrFail();
            $user = User::query()->whereKey($identity->user_id)->lockForUpdate()->firstOrFail();
            $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            abort_unless((int) $employee->user_id === (int) $identity->user_id
                && ($proof['confirmation'] ?? null) === $employee->employee_number, 422,
                'Employee confirmation does not match.');
            abort_unless($employee->status === 'active' && $employee->archived_at === null
                && $employee->employment_ended_at === null && $user->account_status === 'disabled', 409);
            abort_if($employee->employment_started_at->isFuture() || ! $user->roles()->exists(), 409,
                'Joining eligibility and an explicitly assigned role are required.');
            $this->assertDesignationRestorable($employee);
            $onboarding = DB::table('employee_onboarding_records')->where('employee_id', $employeeId)
                ->orderByDesc('submission_version')->first();
            abort_if($onboarding !== null && ! in_array($onboarding->status, ['approved', 'completed'], true), 409,
                'Onboarding approval is required.');
            $now = CarbonImmutable::now('UTC');
            $requiredPolicies = DB::table('policy_documents')->where('status', 'published')->where('mandatory', true)
                ->where('effective_from_utc', '<=', $now)
                ->where(fn ($query) => $query->whereNull('retired_at_utc')->orWhere('retired_at_utc', '>', $now))
                ->pluck('id');
            abort_if($requiredPolicies->count() !== DB::table('employee_policy_acceptances')
                ->where('employee_id', $employeeId)->whereIn('policy_document_id', $requiredPolicies)->count(), 409,
                'Current mandatory policy acceptance is required.');

            $user->password = Hash::make(Str::random(96));
            $user->email_verified_at = null;
            $user->must_change_password = true;
            $user->account_status = 'pending';
            $user->remember_token = Str::random(60);
            $user->save();
            $issued = app(EmployeeInvitationService::class)->issue($actor, $employeeId,
                $now->addMinutes((int) config('auth.employee_invitation_expire_minutes', 1440)));
            $this->recordLifecycle($actor, 'employee.reactivation_invited', $employeeId, $reason,
                ['status' => $employee->status, 'account_status' => 'disabled'],
                ['status' => 'active', 'account_status' => 'pending', 'invitation_id' => $issued['invitation']->id]);

            return $employee->refresh();
        });

        // Delivery attempt AFTER the business transaction committed:
        // a transport failure can neither roll it back nor turn a
        // committed reactivation into a misleading 503 (retrying that
        // 503 used to 409 because the account was already pending).
        $delivery = app(EmployeeInvitationDelivery::class);
        $deliveryStatus = 'not_configured';
        if ($delivery->isConfigured()) {
            try {
                event(new EmployeeInvitationIssued($issued['invitation'], $issued['token']));
                $deliveryStatus = 'sent';
            } catch (\Throwable $exception) {
                \Illuminate\Support\Facades\Log::warning('employee_reactivation.invitation_delivery_failed', [
                    'invitation_id' => (int) $issued['invitation']->getKey(),
                    'exception_class' => $exception::class,
                ]);
                $deliveryStatus = 'failed';
            }
        } else {
            $delivery->recordOutcome($issued['invitation'], 'not_configured', 'mail_not_configured');
        }
        $otp = app(\App\Services\Auth\FirstLoginOtpService::class)
            ->issueForManualSharing($issued['invitation'], (int) $actor->getKey());
        $employee->setAttribute('invitation_id', (int) $issued['invitation']->getKey());
        $employee->setAttribute('invitation_delivery_status', $deliveryStatus);
        $employee->setAttribute('activation_code', $issued['token']);
        $employee->setAttribute('otp_code', $otp['code'] ?? null);
        $employee->setAttribute('otp_expires_at_utc', $otp['expires_at_utc'] ?? null);

        return $employee;
    }

    /**
     * C4 (2026-12-16 hardening): a designation archived while the
     * employee was archived must block restore/reactivate with a clear
     * 409 instead of resurrecting an employee whose designation
     * relation is null (500s in biometric/schedule department scope).
     * Admin must restore/reassign the designation first.
     */
    private function assertDesignationRestorable(Employee $employee): void
    {
        $designation = DB::table('designations')->where('id', $employee->designation_id)
            ->first(['status', 'deleted_at']);
        abort_if($designation === null || $designation->deleted_at !== null
            || $designation->status !== 'active', 409,
            'The employee designation is archived or inactive. Restore the designation or assign an active designation before restoring this employee.');
    }

    public function archive(
        int $employeeId,
        ?CarbonInterface $archivedAt = null,
        ?User $actor = null,
        ?string $reason = null,
    ): Employee {
        $at = $archivedAt === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::instance($archivedAt)->utc();

        return $this->structureLock->run(function () use ($employeeId, $at, $actor, $reason): Employee {
            $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();

            if ($employee->status === 'archived') {
                return $employee;
            }

            if ($employee->employment_started_at->greaterThan($at->toDateString())) {
                throw ValidationException::withMessages(['archived_at' => 'An employee cannot be archived before employment starts.']);
            }

            if ($employee->employment_ended_at !== null && $employee->employment_ended_at->greaterThan($at->toDateString())) {
                throw ValidationException::withMessages(['archived_at' => 'An employee cannot be archived before the recorded employment end date.']);
            }

            $this->closeTeamMemberships($employeeId, $at);
            $this->closeOfficeAssignments($employeeId, $at, $actor);
            app(TeamLeadershipService::class)->reconcileMembershipChangeWithinTransaction(
                $employeeId,
                $at,
                $actor,
                'employee_archived',
            );
            $this->closeReportingRelationships($employeeId, $at);

            $user = User::withTrashed()->whereKey($employee->user_id)->lockForUpdate()->firstOrFail();
            app(WorkModeLifecycleService::class)->closeEmployeeWithinTransaction(
                $employeeId,
                $at,
                $actor,
                'account_inactive',
            );
            app(EmployeeTaskTimeTrackingService::class)
                ->closeEmployeeWithinTransaction($employeeId, $at, 'account_inactive', $actor?->getKey());
            $user->account_status = 'disabled';
            $user->remember_token = Str::random(60);
            $user->save();

            $this->revokeAccess($user, $employeeId, $at, $actor, $reason);
            $this->revokeWorkAuthorizations($employeeId, $at, $actor, $reason);

            $employee->status = 'archived';
            $employee->archived_at = $at;
            $employee->employment_ended_at ??= $at->toDateString();
            $employee->save();

            return $employee->refresh();
        });
    }

    private function authorizeAdmin(User $actor, array $proof): string
    {
        $this->assertAdminAccess($actor);
        if (! Hash::check((string) ($proof['current_password'] ?? ''), $actor->password)) {
            throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
        }
        $reason = trim((string) ($proof['reason'] ?? ''));
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Provide a meaningful reason of 10 to 500 characters.']);
        }
        if (! is_string($proof['confirmation'] ?? null) || $proof['confirmation'] === '') {
            throw ValidationException::withMessages(['confirmation' => 'Employee confirmation is required.']);
        }
        if ($actor->hasEnabledTwoFactorAuthentication()) {
            $code = $proof['mfa_code'] ?? null;
            if (! is_string($code) || preg_match('/\A[0-9]{6}\z/D', $code) !== 1) {
                throw ValidationException::withMessages(['mfa_code' => 'MFA proof is required.']);
            }
            try {
                $secret = Fortify::currentEncrypter()->decrypt($actor->two_factor_secret);
                $valid = app(TwoFactorAuthenticationProvider::class)->verify($secret, $code);
            } catch (\Throwable) {
                $valid = false;
            }
            if (! $valid) {
                throw ValidationException::withMessages(['mfa_code' => 'MFA proof is invalid.']);
            }
            try {
                $key = 'security:employee-lifecycle-reauth:'.$actor->getKey().':'.hash('sha256', $code);
                if (! Cache::add($key, true, 90)) {
                    throw ValidationException::withMessages(['mfa_code' => 'MFA proof has already been used.']);
                }
            } catch (ValidationException $exception) {
                throw $exception;
            } catch (\Throwable) {
                abort(503, 'Secure re-authentication is unavailable.');
            }
        }

        return $reason;
    }

    private function assertNotLastAdministrator(Employee $employee): void
    {
        $targetIsAdmin = DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', User::class)->where('model_has_roles.model_id', $employee->user_id)
            ->where('roles.name', 'Admin')->where('roles.guard_name', 'web')->exists();
        if (! $targetIsAdmin) {
            return;
        }
        $count = DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->join('users', 'users.id', '=', 'model_has_roles.model_id')
            ->join('employees', 'employees.user_id', '=', 'users.id')
            ->where('model_has_roles.model_type', User::class)->where('roles.name', 'Admin')
            ->where('roles.guard_name', 'web')->where('users.account_status', 'active')
            ->whereNull('users.deleted_at')->where('employees.status', 'active')
            ->whereNull('employees.archived_at')->whereNull('employees.employment_ended_at')->count();
        abort_if($count <= 1, 409, 'The last active administrator cannot be archived.');
    }

    private function assertDependenciesResolved(int $employeeId, CarbonImmutable $at): void
    {
        $employee = Employee::query()->whereKey($employeeId)->firstOrFail();
        $counts = [
            'direct_reports' => DB::table('reporting_relationships')->where('reports_to_employee_id', $employeeId)
                ->whereIn('status', ['active', 'scheduled'])->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $at))->count(),
            'project_memberships' => DB::table('project_members')->where('employee_id', $employeeId)
                ->whereIn('status', ['active', 'scheduled'])->count(),
            'team_leadership' => DB::table('team_lead_assignments')->where('employee_id', $employeeId)
                ->whereIn('status', ['active', 'scheduled'])->count(),
            'task_assignments' => DB::table('project_task_assignments')->where('employee_id', $employeeId)
                ->where('status', 'active')->count(),
            'pending_approvals' => DB::table('approval_records')->where('assigned_to_user_id', $employee->user_id)
                ->where('decision', 'pending')->count(),
            'active_exits' => DB::table('employee_exit_records')->where('employee_id', $employeeId)
                ->whereIn('status', ['draft', 'notice_period', 'pending_clearance'])->count(),
            'issued_assets' => DB::table('asset_assignments')->where('employee_id', $employeeId)
                ->where('status', 'issued')->count(),
        ];
        $unresolved = array_filter($counts);
        if ($unresolved !== []) {
            throw new ConflictHttpException('Resolve employee dependencies before archive: '.json_encode($unresolved, JSON_THROW_ON_ERROR));
        }
    }

    private function revokeAccess(
        User $user,
        int $employeeId,
        CarbonImmutable $at,
        ?User $actor,
        ?string $reason,
    ): void {
        $sessions = DB::table('system_access_sessions')->where('employee_id', $employeeId)
            ->where('status', 'active')->whereNull('logged_out_at_utc')->orderBy('id')->lockForUpdate()->get();
        foreach ($sessions as $session) {
            abort_if(CarbonImmutable::parse($session->logged_in_at_utc, 'UTC')->greaterThan($at), 409,
                'An access session has a future start time.');
            DB::table('system_access_sessions')->where('id', $session->id)->update([
                'status' => 'revoked', 'logged_out_at_utc' => $at,
                'closure_reason' => 'employee_archived', 'updated_at' => $at,
            ]);
            app(DesktopSessionHandoffService::class)
                ->clearBindingsForAccessSession($employeeId, (int) $session->id);
        }
        $invitations = DB::table('employee_invitations')->where('employee_id', $employeeId)
            ->where('status', 'pending')->orderBy('id')->lockForUpdate()->get(['id']);
        foreach ($invitations as $invitation) {
            DB::table('employee_invitations')->where('id', $invitation->id)->update([
                'status' => 'cancelled', 'cancelled_at' => $at, 'updated_at' => $at,
            ]);
            if ($actor !== null) {
                $this->recordLifecycle($actor, 'employee.invitation_invalidated', $employeeId,
                    $reason ?? 'Employee archived', ['invitation_id' => (int) $invitation->id, 'status' => 'pending'],
                    ['invitation_id' => (int) $invitation->id, 'status' => 'cancelled']);
            }
        }
        DB::table('personal_access_tokens')->where('tokenable_type', User::class)
            ->where('tokenable_id', $user->getKey())->update(['expires_at' => $at, 'updated_at' => $at]);
        DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())->delete();
        app(DesktopSessionHandoffService::class)->revokeEmployeeHandoffs($employeeId);
        $devices = DB::table('desktop_devices')->where('employee_id', $employeeId)
            ->whereIn('status', ['pending', 'active'])->orderBy('id')->lockForUpdate()->get();
        if ($devices->isNotEmpty() && $actor === null) {
            throw new ConflictHttpException('An attributable administrator is required to revoke desktop devices.');
        }
        foreach ($devices as $device) {
            DB::table('desktop_devices')->where('id', $device->id)->update([
                'status' => 'revoked', 'enrollment_token_hash' => null, 'enrollment_expires_at_utc' => null,
                'credential_expires_at_utc' => $device->access_token_id === null ? null : $at,
                'revoked_at_utc' => $at, 'revoked_by_user_id' => $actor->getKey(),
                'offline_lease_id' => null, 'offline_lease_from_utc' => null, 'offline_lease_until_utc' => null,
                'offline_attendance_session_id' => null, 'offline_attendance_day_id' => null,
                'offline_work_mode_interval_id' => null, 'updated_at' => $at,
            ]);
            if ($actor !== null) {
                $this->recordLifecycle($actor, 'employee.desktop_device_revoked', $employeeId,
                    $reason ?? 'Employee account archived', ['device_id' => (int) $device->id, 'status' => $device->status],
                    ['device_id' => (int) $device->id, 'status' => 'revoked', 'revoked_at_utc' => $at->toIso8601String()]);
            }
        }
        $roles = $user->roles()->pluck('roles.name')->all();
        $user->syncRoles(in_array('Employee', $roles, true) ? ['Employee'] : []);
    }

    private function revokeWorkAuthorizations(
        int $employeeId,
        CarbonImmutable $at,
        ?User $actor,
        ?string $reason,
    ): void {
        $wfh = DB::table('employee_wfh_requests')->where('employee_id', $employeeId)
            ->where(function ($query) use ($at): void {
                $query->where('status', 'pending')->orWhere(function ($approved) use ($at): void {
                    $approved->where('status', 'approved')->where('ends_at_utc', '>', $at);
                });
            })->orderBy('id')->lockForUpdate()->get();
        foreach ($wfh as $request) {
            if ($actor === null) {
                throw new ConflictHttpException('An attributable administrator is required to close WFH requests.');
            }
            if ($request->status === 'pending') {
                DB::table('employee_wfh_requests')->where('id', $request->id)->update([
                    'status' => 'cancelled', 'cancelled_by_user_id' => $actor->getKey(),
                    'cancelled_at_utc' => $at, 'cancellation_reason' => $reason ?? 'Employee archived', 'updated_at' => $at,
                ]);
                $action = 'employee.wfh_request_cancelled';
            } else {
                DB::table('employee_wfh_requests')->where('id', $request->id)->update([
                    'status' => 'revoked', 'revoked_by_user_id' => $actor->getKey(),
                    'revoked_at_utc' => $at, 'revocation_reason' => $reason ?? 'Employee archived', 'updated_at' => $at,
                ]);
                $action = 'employee.wfh_request_revoked';
            }
            $this->recordLifecycle($actor, $action, $employeeId, $reason ?? 'Employee archived',
                ['request_id' => (int) $request->id, 'status' => $request->status],
                ['request_id' => (int) $request->id, 'status' => $request->status === 'pending' ? 'cancelled' : 'revoked']);
        }

        $duty = DB::table('official_duty_requests')->where('employee_id', $employeeId)
            ->where(function ($query) use ($at, $employeeId): void {
                $query->where('status', 'pending')->orWhere(function ($approved) use ($at, $employeeId): void {
                    $approved->where('status', 'approved')->where('field_access_approved', true)
                        ->where(function ($effective) use ($at, $employeeId): void {
                            $effective->where('duty_date', '>=', $at->subDay()->toDateString())
                                ->orWhereIn('id', DB::table('official_duty_intervals')->select('official_duty_request_id')
                                    ->where('employee_id', $employeeId)->where('ends_at_utc', '>', $at));
                        });
                });
            })->orderBy('id')->lockForUpdate()->get();
        foreach ($duty as $request) {
            if ($actor === null) {
                throw new ConflictHttpException('An attributable administrator is required to close official duty requests.');
            }
            if ($request->status === 'pending') {
                DB::table('official_duty_requests')->where('id', $request->id)->update([
                    'status' => 'cancelled', 'cancelled_by_user_id' => $actor->getKey(),
                    'cancelled_at_utc' => $at, 'cancellation_reason' => $reason ?? 'Employee archived', 'updated_at' => $at,
                ]);
                $action = 'employee.official_duty_cancelled';
                $nextStatus = 'cancelled';
            } else {
                DB::table('official_duty_requests')->where('id', $request->id)->update([
                    'status' => 'revoked', 'field_access_approved' => false, 'updated_at' => $at,
                ]);
                $action = 'employee.official_duty_revoked';
                $nextStatus = 'revoked';
            }
            $this->recordLifecycle($actor, $action, $employeeId, $reason ?? 'Employee archived',
                ['request_id' => (int) $request->id, 'status' => $request->status,
                    'field_access_approved' => (bool) $request->field_access_approved],
                ['request_id' => (int) $request->id, 'status' => $nextStatus,
                    'field_access_approved' => false]);
        }
    }

    private function recordLifecycle(User $actor, string $action, int $employeeId, string $reason, array $before, array $after): void
    {
        // M7: chained insert (tamper-evident audit trail).
        AuditHashChain::insertChained([
            'actor_user_id' => $actor->getKey(), 'action' => $action,
            'entity_type' => 'employee', 'entity_id' => $employeeId, 'reason' => $reason,
            'before_state' => json_encode($before, JSON_THROW_ON_ERROR),
            'after_state' => json_encode($after, JSON_THROW_ON_ERROR),
            'occurred_at_utc' => CarbonImmutable::now('UTC'),
        ]);
    }

    private function closeTeamMemberships(int $employeeId, CarbonImmutable $at): void
    {
        DB::table('team_members')
            ->where('employee_id', $employeeId)
            ->where('status', '!=', 'cancelled')
            ->where('effective_from', '<', $at)
            ->where(function ($query) use ($at): void {
                $query->whereNull('effective_to')->orWhere('effective_to', '>', $at);
            })
            ->update(['status' => 'ended', 'effective_to' => $at, 'updated_at' => $at]);

        DB::table('team_members')
            ->where('employee_id', $employeeId)
            ->where('status', '!=', 'cancelled')
            ->where('effective_from', '>=', $at)
            ->update(['status' => 'cancelled', 'updated_at' => $at]);
    }

    private function closeReportingRelationships(int $employeeId, CarbonImmutable $at): void
    {
        DB::table('reporting_relationships')
            ->where(function ($query) use ($employeeId): void {
                $query->where('employee_id', $employeeId)->orWhere('reports_to_employee_id', $employeeId);
            })
            ->where('status', '!=', 'cancelled')
            ->where('effective_from', '<', $at)
            ->where(function ($query) use ($at): void {
                $query->whereNull('effective_to')->orWhere('effective_to', '>', $at);
            })
            ->update(['status' => 'ended', 'effective_to' => $at, 'updated_at' => $at]);

        DB::table('reporting_relationships')
            ->where(function ($query) use ($employeeId): void {
                $query->where('employee_id', $employeeId)->orWhere('reports_to_employee_id', $employeeId);
            })
            ->where('status', '!=', 'cancelled')
            ->where('effective_from', '>=', $at)
            ->update(['status' => 'cancelled', 'updated_at' => $at]);
    }

    private function closeOfficeAssignments(int $employeeId, CarbonImmutable $at, ?User $actor): void
    {
        $assignments = DB::table('employee_office_assignments')->where('employee_id', $employeeId)
            ->whereIn('status', ['active', 'scheduled'])->orderBy('id')->lockForUpdate()->get();
        foreach ($assignments as $assignment) {
            $start = CarbonImmutable::parse($assignment->effective_from_utc, 'UTC');
            if ($start->greaterThanOrEqualTo($at)) {
                DB::table('employee_office_assignments')->where('id', $assignment->id)->update([
                    'status' => 'cancelled', 'updated_at' => $at,
                ]);

                continue;
            }
            if ($assignment->effective_to_utc === null
                || CarbonImmutable::parse($assignment->effective_to_utc, 'UTC')->greaterThan($at)) {
                DB::table('employee_office_assignments')->where('id', $assignment->id)->update([
                    'effective_to_utc' => $at, 'updated_at' => $at,
                ]);
            }
        }
        if ($actor !== null) {
            app(OrganizationAudit::class)->record($actor, 'organization.employee_office.assignments_closed',
                'employee', $employeeId, null, ['closed_at_utc' => $at->toIso8601String()]);
        }
    }
}
