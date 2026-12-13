<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\Team;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class TeamMemberPolicy
{
    public function __construct(private readonly EmployeeScopedAuthorization $scope) {}

    public function manageAny(User $actor): bool
    {
        return $this->scope->hasPermission($actor, 'organization.structure.manage')
            || $this->scope->hasPermission($actor, 'employees.team-members.manage');
    }

    public function assign(User $actor, Employee $employee, Team $team): bool
    {
        if ($this->scope->hasPermission($actor, 'organization.structure.manage')) {
            return true;
        }

        if (! $this->scope->hasPermission($actor, 'employees.team-members.manage')
            || ! $this->scope->containsEmployee($actor, 'employees.team-members.manage', (int) $employee->getKey(), ['direct_reports'])) {
            return false;
        }

        $actorEmployeeId = $this->scope->activeEmployeeId($actor);
        if ($actorEmployeeId === null) {
            return false;
        }

        $now = CarbonImmutable::now('UTC');

        return DB::table('team_members')
            ->where('employee_id', $actorEmployeeId)
            ->where('team_id', $team->getKey())
            ->whereIn('status', ['active', 'scheduled'])
            ->where('effective_from', '<=', $now)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $now))
            ->exists();
    }

    public function viewHistory(User $actor, Employee $employee): bool
    {
        return $this->scope->containsEmployee($actor, 'organization.structure.view', (int) $employee->getKey(), ['organization'])
            || $this->scope->containsEmployee($actor, 'employees.team-members.view', (int) $employee->getKey(), ['self', 'direct_reports', 'indirect_reports']);
    }
}
