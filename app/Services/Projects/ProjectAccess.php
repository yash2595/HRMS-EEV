<?php

namespace App\Services\Projects;

use App\Models\Project;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ProjectAccess
{
    public function __construct(private readonly EmployeeScopedAuthorization $scope) {}

    public function allowed(User $actor, string $permission): bool
    {
        return $this->scope->hasPermission($actor, $permission);
    }

    public function employeeId(User $actor): ?int
    {
        return $this->scope->activeEmployeeId($actor);
    }

    public function visible(User $actor): Builder
    {
        $query = DB::table('projects');
        if ($this->allowed($actor, 'projects.view.all')) {
            return $query;
        }

        $employeeId = $this->employeeId($actor);
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        $own = $this->allowed($actor, 'projects.view.own');
        $assigned = $this->allowed($actor, 'projects.view.assigned');
        $team = $this->allowed($actor, 'projects.view.team');
        if (! $own && ! $assigned && ! $team) {
            return $query->whereRaw('1 = 0');
        }

        $at = CarbonImmutable::now('UTC');

        return $query->where(function (Builder $visible) use ($own, $assigned, $team, $employeeId, $at): void {
            if ($assigned) {
                $visible->orWhere('projects.project_manager_employee_id', $employeeId);
            }
            if ($own) {
                $visible->orWhereExists(fn (Builder $members) => $members->selectRaw('1')
                    ->from('project_members')->whereColumn('project_members.project_id', 'projects.id')
                    ->where('project_members.employee_id', $employeeId)->whereIn('project_members.status', ['active', 'scheduled'])
                    ->where('project_members.effective_from_utc', '<=', $at)
                    ->where(fn (Builder $period) => $period->whereNull('project_members.effective_to_utc')
                        ->orWhere('project_members.effective_to_utc', '>', $at)));
            }
            if ($team) {
                $visible->orWhereExists(fn (Builder $members) => $members->selectRaw('1')
                    ->from('project_members')->join('team_lead_assignments as leads', 'leads.team_id', '=', 'project_members.team_id')
                    ->whereColumn('project_members.project_id', 'projects.id')
                    ->whereIn('project_members.status', ['active', 'scheduled'])->where('project_members.effective_from_utc', '<=', $at)
                    ->where(fn (Builder $period) => $period->whereNull('project_members.effective_to_utc')
                        ->orWhere('project_members.effective_to_utc', '>', $at))
                    ->where('leads.employee_id', $employeeId)->where('leads.status', 'active')
                    ->where('leads.effective_from', '<=', $at)
                    ->where(fn (Builder $period) => $period->whereNull('leads.effective_to')
                        ->orWhere('leads.effective_to', '>', $at)));
            }
        });
    }

    public function visibleTasks(User $actor, Builder $visibleProjects): Builder
    {
        $query = DB::table('project_tasks')->whereIn('project_id', $visibleProjects->select('projects.id'));
        if ($this->allowed($actor, 'projects.view.all')) {
            return $query;
        }

        $employeeId = $this->employeeId($actor);
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        $at = CarbonImmutable::now('UTC');

        return $query->where(function (Builder $scope) use ($employeeId, $at): void {
            $scope->whereIn('project_id', DB::table('projects')->where('project_manager_employee_id', $employeeId)->select('id'))
                ->orWhereIn('assigned_team_id', DB::table('team_lead_assignments')
                    ->select('team_id')->where('employee_id', $employeeId)->where('status', 'active')
                    ->where('effective_from', '<=', $at)
                    ->where(fn (Builder $period) => $period->whereNull('effective_to')->orWhere('effective_to', '>', $at)));
        });
    }

    public function canManage(User $actor, Project $project): bool
    {
        if ($this->allowed($actor, 'projects.manage.all')) {
            return true;
        }
        $employeeId = $this->employeeId($actor);

        return $employeeId !== null && $this->allowed($actor, 'projects.manage.assigned')
            && (int) $project->project_manager_employee_id === $employeeId;
    }

    public function canManageTeam(User $actor, Project $project, int $teamId): bool
    {
        if ($this->canManage($actor, $project)) {
            return true;
        }
        $employeeId = $this->employeeId($actor);
        $at = CarbonImmutable::now('UTC');

        return $employeeId !== null && $this->allowed($actor, 'projects.manage.team')
            && DB::table('team_lead_assignments')->where('team_id', $teamId)
                ->where('employee_id', $employeeId)->where('status', 'active')
                ->where('effective_from', '<=', $at)
                ->where(fn (Builder $q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $at))
                ->exists()
            && DB::table('project_members')->where('project_id', $project->getKey())->where('team_id', $teamId)
                ->whereIn('status', ['active', 'scheduled'])->where('effective_from_utc', '<=', $at)
                ->where(fn (Builder $q) => $q->whereNull('effective_to_utc')
                    ->orWhere('effective_to_utc', '>', $at))->exists();
    }
}
