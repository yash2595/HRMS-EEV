<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;

class ReportingRelationshipPolicy
{
    public function __construct(private readonly EmployeeScopedAuthorization $scope) {}

    public function manageAny(User $actor): bool
    {
        return $this->scope->hasPermission($actor, 'organization.reporting.manage');
    }

    public function assign(User $actor, Employee $employee, Employee $manager): bool
    {
        return $employee->isNot($manager)
            && $this->scope->hasPermission($actor, 'organization.reporting.manage')
            && $this->scope->containsEmployee($actor, 'organization.reporting.manage', (int) $employee->getKey(), ['organization'])
            && $this->scope->containsEmployee($actor, 'organization.reporting.manage', (int) $manager->getKey(), ['organization']);
    }

    public function viewHistory(User $actor, Employee $employee): bool
    {
        return $this->scope->containsEmployee($actor, 'organization.reporting.view', (int) $employee->getKey(), ['organization'])
            || $this->scope->containsEmployee($actor, 'employees.reporting.view', (int) $employee->getKey(), ['self', 'direct_reports', 'indirect_reports']);
    }
}
