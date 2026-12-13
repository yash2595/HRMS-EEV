<?php

namespace App\Services\Projects;

use App\Models\Project;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ProjectFinanceAuthorization
{
    public function __construct(private readonly EmployeeScopedAuthorization $employees) {}

    public function has(User $actor, string $permission): bool
    {
        return $this->employees->hasPermission($actor, $permission);
    }

    public function canViewSalaryCosts(User $actor): bool
    {
        return $this->has($actor, 'finance.employee-costs.view');
    }

    public function visibleProjects(User $actor, string $permission = 'finance.project.view'): Builder
    {
        $query = Project::query();
        if (! $this->has($actor, $permission)) {
            return $query->whereRaw('1 = 0');
        }
        if ($this->has($actor, 'finance.organization.view')) {
            return $query;
        }

        $employeeId = $this->employees->activeEmployeeId($actor);
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('project_manager_employee_id', $employeeId);
    }

    public function assertProject(User $actor, int $projectId, string $permission = 'finance.project.view'): Project
    {
        $project = $this->visibleProjects($actor, $permission)->whereKey($projectId)->first();
        if ($project === null) {
            abort_unless(Project::query()->whereKey($projectId)->exists(), 404);
            abort(403);
        }

        return $project;
    }

    public function assertCanViewOrganization(User $actor): void
    {
        abort_unless($this->has($actor, 'finance.organization.view'), 403);
    }
}
