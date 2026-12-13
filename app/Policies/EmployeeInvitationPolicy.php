<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\WorkspaceContext;

class EmployeeInvitationPolicy
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly WorkspaceContext $workspace,
    ) {}

    public function issue(User $issuer, Employee $employee): bool
    {
        if (! $this->scope->hasPermission($issuer, 'employees.invite')
            && ! $this->scope->hasPermission($issuer, 'employees.provision')) {
            return false;
        }

        if ($employee->status !== 'active'
            || $employee->archived_at !== null
            || $employee->employment_ended_at !== null
            || (int) $employee->user_id === (int) $issuer->getKey()) {
            return false;
        }

        return match ($this->workspace->activeRoleName($issuer)) {
            'Admin' => $this->scope->containsEmployee($issuer, 'employees.invite', (int) $employee->getKey(), ['organization'])
                || $this->scope->containsEmployee($issuer, 'employees.provision', (int) $employee->getKey(), ['organization']),
            'HR' => $this->scope->containsEmployee($issuer, 'employees.provision', (int) $employee->getKey(), ['organization']),
            'Manager' => $this->scope->containsEmployee($issuer, 'employees.invite', (int) $employee->getKey(), ['direct_reports']),
            default => false,
        };
    }

    public function cancel(User $issuer, EmployeeInvitation $invitation): bool
    {
        return $invitation->status === 'pending' && $this->mayManage($issuer, $invitation);
    }

    public function reissue(User $issuer, EmployeeInvitation $invitation): bool
    {
        return $invitation->status === 'pending' && $this->mayManage($issuer, $invitation);
    }

    private function mayManage(User $issuer, EmployeeInvitation $invitation): bool
    {
        $employee = Employee::query()->whereKey($invitation->employee_id)->first();

        return $employee !== null && $this->issue($issuer, $employee);
    }
}
