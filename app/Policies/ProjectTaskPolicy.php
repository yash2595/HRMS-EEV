<?php

namespace App\Policies;

use App\Models\ProjectTask;
use App\Models\User;
use App\Services\Projects\ProjectAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ProjectTaskPolicy
{
    public function __construct(private readonly ProjectAccess $access) {}

    public function view(User $actor, ProjectTask $task): bool
    {
        if (! $this->access->visible($actor)->where('projects.id', $task->project_id)->exists()) {
            return false;
        }
        if ($task->project !== null && $this->access->canManage($actor, $task->project)) {
            return true;
        }
        $employeeId = $this->access->employeeId($actor);

        return $employeeId !== null && ((int) $task->assigned_employee_id === $employeeId
            || ($task->assigned_team_id !== null && $this->access->allowed($actor, 'projects.view.team')
                && $this->access->canManageTeam($actor, $task->project, (int) $task->assigned_team_id)));
    }

    public function progress(User $actor, ProjectTask $task): bool
    {
        $at = CarbonImmutable::now('UTC');

        return $task->project?->status === 'active'
            && ! in_array($task->status, ['completed', 'cancelled'], true)
            && $this->access->allowed($actor, 'projects.tasks.progress.own')
            && (int) $task->assigned_employee_id === $this->access->employeeId($actor)
            && DB::table('project_members')->where('project_id', $task->project_id)
                ->where('employee_id', $task->assigned_employee_id)
                ->whereIn('status', ['active', 'scheduled'])
                ->where('effective_from_utc', '<=', $at)
                ->where(fn ($period) => $period->whereNull('effective_to_utc')
                    ->orWhere('effective_to_utc', '>', $at))->exists();
    }

    public function manage(User $actor, ProjectTask $task): bool
    {
        return $task->project !== null && $this->access->allowed($actor, 'projects.tasks.manage')
            && ($this->access->canManage($actor, $task->project)
                || ($task->assigned_team_id !== null
                    && $this->access->canManageTeam($actor, $task->project, (int) $task->assigned_team_id)));
    }

    public function review(User $actor, ProjectTask $task): bool
    {
        return $this->manage($actor, $task)
            && (int) $task->assigned_employee_id !== $this->access->employeeId($actor)
            && $this->access->allowed($actor, 'projects.tasks.review');
    }
}
