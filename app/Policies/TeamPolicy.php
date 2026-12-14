<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\Team;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;

class TeamPolicy extends OrganizationCatalogPolicy
{
    public function viewAny(User $actor): bool
    {
        return parent::viewAny($actor)
            || app(EmployeeScopedAuthorization::class)->hasPermission($actor, 'employees.team-members.view');
    }

    protected function resourceName(): string
    {
        return 'teams';
    }

    public function viewMembers(User $actor, Team $team): bool
    {
        if (parent::viewAny($actor)) {
            return true;
        }

        $scope = app(EmployeeScopedAuthorization::class);
        if (! $scope->hasPermission($actor, 'employees.team-members.view')) {
            return false;
        }

        // Members, leaders, and managers whose reporting subtree contains
        // an active member of the team (a Manager need not be a member).
        return in_array((int) $team->getKey(), $scope->subtreeTeamIds($actor), true);
    }

    public function viewLeadership(User $actor, Team $team): bool
    {
        if (app(EmployeeScopedAuthorization::class)->hasPermission($actor, 'organization.structure.view')) {
            return true;
        }

        return $this->viewMembers($actor, $team);
    }

    public function assignLeadership(User $actor, Team $team, Employee $employee): bool
    {
        $scope = app(EmployeeScopedAuthorization::class);

        return $scope->hasPermission($actor, 'organization.team-leadership.manage')
            && $scope->hasPermission($actor, 'organization.structure.manage')
            && $scope->containsEmployee(
                $actor,
                'organization.team-leadership.manage',
                (int) $employee->getKey(),
                ['organization'],
            );
    }

    public function removeLeadership(User $actor, Team $team, Employee $employee): bool
    {
        return $this->assignLeadership($actor, $team, $employee);
    }
}
