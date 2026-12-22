<?php

namespace App\Services\Employees;

use App\Events\EmployeeInvitationIssued;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\Office;
use App\Models\Team;
use App\Models\User;
use App\Services\Biometrics\BiometricMappingService;
use App\Support\EasyTimeProId;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role as PermissionRole;

class EmployeeProvisioningService
{
    public function __construct(
        private readonly EmployeeStructureLock $structureLock,
        private readonly TeamMembershipService $teamMemberships,
        private readonly ReportingRelationshipService $reportingRelationships,
        private readonly EmployeeOfficeAssignmentService $officeAssignments,
        private readonly OrganizationAudit $audit,
        private readonly MfaSessionVerifier $mfaSessionVerifier,
        private readonly EmployeeInvitationService $invitations,
        private readonly EmployeeInvitationDelivery $invitationDelivery,
        private readonly WorkspaceContext $workspaces,
    ) {}

    /**
     * @param  array{
     *     full_name: string,
     *     easy_timepro_id: string,
     *     official_email: string,
     *     mobile_number: string,
     *     department_id: int,
     *     designation_id: int,
     *     office_id: int|null,
     *     reporting_manager_employee_id: int|null,
     *     team_id?: int|null,
     *     joining_date: string,
     *     pre_onboarding_date: string,
     *     employment_type: string
     * }  $data
     * @return array{employee: Employee, user: User, invitation: EmployeeInvitation, activation_code: string, delivery_status: string, otp_code: ?string, otp_expires_at_utc: ?string}
     */
    public function provision(User $actor, array $data, ?Closure $onProvisioned = null): array
    {
        $data = $this->validateProvisioningInput($data);
        // Mail unconfigured must NOT block provisioning: the employee +
        // invitation are created and the authorized provisioner gets
        // the manual activation code (+ OTP) with
        // delivery_status=not_configured to share out-of-band.

        $invitationToken = null;

        try {
            $result = $this->structureLock->run(function () use ($actor, $data, $onProvisioned, &$invitationToken): array {
                $provisioner = User::query()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
                $this->authorizeProvisioner($provisioner);
                $roleName = $data['role'] ?? 'Employee';
                // HR and Manager are privileged workspaces: only the
                // active Admin workspace may provision them (Manager
                // onboarding must not need a manual DB role grant;
                // User::assignRole adds Team Leader + Employee).
                if (in_array($roleName, ['HR', 'Manager'], true) && $this->workspaces->activeRoleName($provisioner) !== 'Admin') {
                    throw new AuthorizationException('Only the active Admin workspace may provision HR or Manager accounts.');
                }
                $this->assertReferencesAreCurrent($data);

                $email = mb_strtolower(trim($data['official_email']));
                if (User::withTrashed()->where('email', $email)->exists()) {
                    throw ValidationException::withMessages(['official_email' => 'This official email is already assigned.']);
                }
                // One ID in both systems: the easy TimePro ID captured
                // at invitation IS the HRMS Employee ID (unique,
                // case-insensitive). Checked under the structure lock;
                // the DB unique index is the final guard.
                $easyTimeProId = EasyTimeProId::normalize($data['easy_timepro_id']);
                if ($easyTimeProId === null || Employee::query()
                    ->whereRaw('LOWER(employee_number) = ?', [EasyTimeProId::identityKey($easyTimeProId)])
                    ->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages(['easy_timepro_id' => EasyTimeProId::DUPLICATE_MESSAGE]);
                }

                $employeeRole = PermissionRole::query()
                    ->where('name', $roleName)
                    ->where('guard_name', 'web')
                    ->lockForUpdate()
                    ->first();

                if ($employeeRole === null) {
                    throw new \LogicException('The requested account role must be seeded before provisioning.');
                }

                $user = User::query()->create([
                    'name' => $data['full_name'],
                    'email' => $email,
                    'password' => bin2hex(random_bytes(32)),
                ]);
                $user->forceFill([
                    'account_status' => 'pending',
                    'email_verified_at' => null,
                    'must_change_password' => true,
                    'temporary_password_expires_at' => null,
                ])->save();
                $user->assignRole($employeeRole);

                $employee = $user->employee()->create([
                    'designation_id' => (int) $data['designation_id'],
                    'office_id' => $data['office_id'] === null ? null : (int) $data['office_id'],
                    'employee_number' => $easyTimeProId,
                    'employment_started_at' => $data['joining_date'],
                    'pre_onboarding_date' => $data['pre_onboarding_date'],
                    'employment_type' => $data['employment_type'],
                ]);

                if ($roleName === 'Employee' && in_array($employee->designation()->value('name'), ['Team Lead', 'Team Leader'], true)) {
                    $user->assignRole('Team Leader');
                }

                $employee->personalDetails()->create([
                    'mobile_number' => $data['mobile_number'],
                ]);

                // Biometric mapping auto-created from the same ID for
                // every active device in the employee's office, so
                // easy TimePro punches/import match with no manual step.
                app(BiometricMappingService::class)->autoMapEmployee($provisioner, $employee);

                $effectiveFrom = CarbonImmutable::createFromFormat('!Y-m-d', $data['joining_date'], 'UTC');
                if ($data['office_id'] !== null) {
                    $this->officeAssignments->assign(
                        $provisioner,
                        (int) $employee->getKey(),
                        (int) $data['office_id'],
                        $effectiveFrom->greaterThan(CarbonImmutable::now('UTC')) ? $effectiveFrom : CarbonImmutable::now('UTC'),
                    );
                }
                $managerId = isset($data['reporting_manager_employee_id']) && $data['reporting_manager_employee_id'] !== null
                    ? (int) $data['reporting_manager_employee_id']
                    : null;

                if ($managerId !== null) {
                    $this->reportingRelationships->assign(
                        (int) $employee->getKey(),
                        $managerId,
                        'primary',
                        $effectiveFrom,
                        actor: $provisioner,
                    );
                }

                $teamId = isset($data['team_id']) && $data['team_id'] !== null ? (int) $data['team_id'] : null;
                if ($teamId !== null) {
                    $this->teamMemberships->assign(
                        (int) $employee->getKey(),
                        $teamId,
                        'primary',
                        $effectiveFrom,
                        actor: $provisioner,
                    );
                }

                $this->audit->record(
                    $provisioner,
                    'employee.provisioned',
                    'employee',
                    (int) $employee->getKey(),
                    after: [
                        'user_id' => (int) $user->getKey(),
                        'employee_number' => $employee->employee_number,
                        'easy_timepro_id' => $employee->employee_number,
                        'department_id' => (int) $data['department_id'],
                        'designation_id' => (int) $employee->designation_id,
                        'office_id' => $employee->office_id === null ? null : (int) $employee->office_id,
                        'reporting_manager_employee_id' => $managerId,
                        'team_id' => $teamId,
                        'role' => $roleName,
                        'account_status' => 'pending',
                    ],
                );

                $configuredExpiry = (int) config('auth.employee_invitation_expire_minutes', 1440);
                $expiry = CarbonImmutable::now('UTC')->addMinutes(
                    $configuredExpiry > 0 ? min(1440, $configuredExpiry) : 1440,
                );
                $issued = $this->invitations->issue($provisioner, (int) $employee->getKey(), $expiry);
                DB::table('employee_onboarding_records')->insert([
                    'employee_id' => $employee->getKey(),
                    'employee_invitation_id' => $issued['invitation']->getKey(),
                    'created_by_user_id' => $provisioner->getKey(),
                    'submission_version' => 1,
                    'status' => 'draft',
                    'created_at' => now('UTC'),
                    'updated_at' => now('UTC'),
                ]);
                $onProvisioned?->__invoke($employee, $user, $issued['invitation']);
                $invitationToken = $issued['token'];

                return [
                    'employee' => $employee->fresh(),
                    'user' => $user->fresh(),
                    'invitation' => $issued['invitation']->fresh(),
                ];
            });
        } catch (QueryException $exception) {
            $isDuplicateEmail = (int) ($exception->errorInfo[1] ?? 0) === 1062
                && str_contains($exception->getMessage(), 'users_email_unique');

            if ($isDuplicateEmail) {
                throw ValidationException::withMessages(['official_email' => 'This official email is already assigned.']);
            }
            $isDuplicateEmployeeId = (int) ($exception->errorInfo[1] ?? 0) === 1062
                && str_contains($exception->getMessage(), 'employee_number');
            if ($isDuplicateEmployeeId) {
                throw ValidationException::withMessages(['easy_timepro_id' => EasyTimeProId::DUPLICATE_MESSAGE]);
            }

            throw $exception;
        }

        $result['invitation']->setRelation('employee', $result['employee']);
        $deliveryStatus = 'not_configured';
        if ($this->invitationDelivery->isConfigured()) {
            try {
                Event::dispatch(new EmployeeInvitationIssued($result['invitation'], (string) $invitationToken));
                $deliveryStatus = 'sent';
            } catch (HttpResponseException) {
                $deliveryStatus = 'failed';
            } catch (\Throwable $exception) {
                Log::warning('employee_provisioning.invitation_delivery_failed', [
                    'invitation_id' => (int) $result['invitation']->getKey(),
                    'exception_class' => $exception::class,
                ]);
                $deliveryStatus = 'failed';
            }
        } else {
            // Persist not_configured on the invitation row so Admin
            // sees it in the pending-invitations list later.
            $this->invitationDelivery->recordOutcome($result['invitation'], 'not_configured', 'mail_not_configured');
        }
        // Master Drive folder + details snapshot (Admin-only, append-only,
        // queued). No-op while disabled; never blocks provisioning.
        app(\App\Services\Drive\EmployeeDriveSyncService::class)
            ->provisionEmployee($result['employee'], $actor);
        $result['activation_code'] = (string) $invitationToken;
        $result['delivery_status'] = $deliveryStatus;
        $otp = app(\App\Services\Auth\FirstLoginOtpService::class)
            ->issueForManualSharing($result['invitation'], (int) $actor->getKey());
        $result['otp_code'] = $otp['code'] ?? null;
        $result['otp_expires_at_utc'] = $otp['expires_at_utc'] ?? null;

        return $result;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function assertReferencesAreCurrent(array $data): void
    {
        $department = Department::query()
            ->whereKey((int) $data['department_id'])
            ->where('status', 'active')
            ->lockForUpdate()
            ->first();
        $designation = Designation::query()
            ->whereKey((int) $data['designation_id'])
            ->where('status', 'active')
            ->lockForUpdate()
            ->first();

        if ($department === null || $designation === null || (int) $designation->department_id !== (int) $department->getKey()) {
            throw ValidationException::withMessages(['designation_id' => 'Choose an active designation in the selected department.']);
        }
        if ($designation->code === 'REVIEW-SYSADMIN') {
            throw ValidationException::withMessages(['designation_id' => 'The bootstrap administrator designation cannot be assigned to a new employee. Create a staff designation first.']);
        }

        if ($data['office_id'] !== null) {
            $office = Office::query()
                ->whereKey((int) $data['office_id'])
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if ($office === null) {
                throw ValidationException::withMessages(['office_id' => 'Choose an active office.']);
            }
        }

        if (! isset($data['reporting_manager_employee_id']) || $data['reporting_manager_employee_id'] === null) {
            $manager = null;
        } else {
        $manager = Employee::query()
            ->whereKey((int) $data['reporting_manager_employee_id'])
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->whereNull('employment_ended_at')
            ->lockForUpdate()
            ->first();

        if ($manager === null || $manager->user()->where('account_status', 'active')->first() === null) {
            throw ValidationException::withMessages(['reporting_manager_employee_id' => 'Choose an active reporting manager.']);
        }
        }

        if (! isset($data['team_id']) || $data['team_id'] === null) {
            return;
        }

        $team = Team::query()
            ->whereKey((int) $data['team_id'])
            ->where('status', 'active')
            ->lockForUpdate()
            ->first();

        if ($team === null || (int) $team->department_id !== (int) $department->getKey()) {
            throw ValidationException::withMessages(['team_id' => 'Choose an active team in the selected department.']);
        }

        if ($team->office_id !== null && (int) $team->office_id !== (int) ($data['office_id'] ?? 0)) {
            throw ValidationException::withMessages(['office_id' => 'The selected office must match the team location.']);
        }
    }

    private function authorizeProvisioner(User $actor): void
    {
        if (! $actor->canAuthenticate() && ! $this->mfaSessionVerifier->currentSessionMatches($actor)) {
            throw new AuthorizationException('The account is not eligible to provision employees.');
        }

        Gate::forUser($actor)->authorize('provision', Employee::class);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function validateProvisioningInput(array $data): array
    {
        if (isset($data['easy_timepro_id']) && is_string($data['easy_timepro_id'])) {
            $data['easy_timepro_id'] = trim($data['easy_timepro_id']);
        }
        $rules = [
            'full_name' => ['required', 'string', 'max:255'],
            'easy_timepro_id' => EasyTimeProId::rules(),
            'official_email' => ['required', 'string', 'email:rfc', 'max:254'],
            'mobile_number' => ['required', 'string', 'max:32', 'regex:/^\+?[0-9][0-9 ()\-.]{6,30}$/'],
            'department_id' => ['required', 'integer', 'min:1'],
            'designation_id' => ['required', 'integer', 'min:1'],
            'office_id' => ['required', 'nullable', 'integer', 'min:1'],
            'reporting_manager_employee_id' => ['required_unless:role,Manager,HR', 'nullable', 'integer', 'min:1'],
            'team_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'joining_date' => ['required', 'date_format:Y-m-d'],
            'pre_onboarding_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:joining_date'],
            'employment_type' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z][A-Za-z0-9 _-]{0,31}$/'],
            'role' => ['sometimes', 'required', 'in:Employee,HR,Manager'],
        ];
        $unexpectedFields = array_diff(array_keys($data), array_keys($rules));

        if ($unexpectedFields !== []) {
            $errors = [];
            foreach ($unexpectedFields as $field) {
                $errors[$field] = 'This field is not allowed.';
            }

            throw ValidationException::withMessages($errors);
        }

        $validated = Validator::make($data, $rules, [
            'easy_timepro_id.required' => 'Enter the easy TimePro ID. It is mandatory at invitation and becomes the HRMS Employee ID.',
            'easy_timepro_id.regex' => EasyTimeProId::FORMAT_MESSAGE,
            'easy_timepro_id.max' => EasyTimeProId::FORMAT_MESSAGE,
        ])->validate();
        if (Employee::query()
            ->whereRaw('LOWER(employee_number) = ?', [EasyTimeProId::identityKey($validated['easy_timepro_id'])])
            ->exists()) {
            throw ValidationException::withMessages(['easy_timepro_id' => EasyTimeProId::DUPLICATE_MESSAGE]);
        }

        return $validated;
    }
}
