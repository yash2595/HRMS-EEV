<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\RequestMemo;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Projects\ProjectAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class ProjectDashboardController extends Controller
{
    public function employee(Request $request, ProjectAccess $access): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($access->allowed($actor, 'projects.view.own'), 403);
        $employeeId = $access->employeeId($actor);
        abort_if($employeeId === null, 403);
        $data = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'task_page' => ['sometimes', 'integer', 'min:1'],
            'task_per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'project_status' => ['sometimes', Rule::in(['active', 'completed', 'all'])],
            'task_status' => ['sometimes', Rule::in(config('projects.task_statuses', ['not_started', 'in_progress', 'pending_review', 'completed', 'on_hold', 'delayed']))],
            'task_priority' => ['sometimes', Rule::in(config('projects.task_priorities', ['low', 'normal', 'high', 'urgent']))],
            'task_search' => ['sometimes', 'string', 'max:80'],
        ]);
        $now = CarbonImmutable::now('UTC');
        $tz = (string) config('app.business_timezone', 'Asia/Kolkata');
        $todayIst = CarbonImmutable::now($tz)->toDateString();
        $dueSoonDate = CarbonImmutable::now($tz)->addDays((int) config('projects.due_soon_days', 3))->toDateString();

        $projectStatusFilter = $data['project_status'] ?? 'active';
        $hasResponsibilities = RequestMemo::hasColumn('project_members', 'responsibilities');
        $selectCols = [
            'projects.id as project_id', 'projects.project_code', 'projects.name',
            'projects.client_or_partner', 'projects.project_manager_employee_id',
            'projects.status', 'projects.starts_on', 'projects.ends_on', 'projects.completion_percent',
            'members.id as membership_id', 'members.team_id', 'members.project_role',
            'members.effective_from_utc', 'members.effective_to_utc',
        ];
        if ($hasResponsibilities) {
            $selectCols[] = 'members.responsibilities';
        }

        $membershipQuery = DB::table('project_members as members')
            ->join('projects', 'projects.id', '=', 'members.project_id')
            ->where('members.employee_id', $employeeId)->whereIn('members.status', ['active', 'scheduled'])
            ->where('members.effective_from_utc', '<=', $now)
            ->where(fn (Builder $q) => $q->whereNull('members.effective_to_utc')->orWhere('members.effective_to_utc', '>', $now))
            ->whereNotIn('projects.status', ['cancelled', 'archived']);
        if ($projectStatusFilter === 'active') {
            $membershipQuery->where('projects.status', '!=', 'completed');
        } elseif ($projectStatusFilter === 'completed') {
            $membershipQuery->where('projects.status', 'completed');
        }

        $memberships = $membershipQuery->select($selectCols)
            ->orderBy('projects.ends_on')->orderBy('projects.id')
            ->paginate((int) ($data['per_page'] ?? 20));

        $pmIds = collect($memberships->items())->pluck('project_manager_employee_id')->filter()->unique()->values()->all();
        $reportingManagerId = DB::table('reporting_relationships')
            ->where('employee_id', $employeeId)->where('relationship_type', 'primary')
            ->where('status', 'active')->where('effective_from', '<=', $now)
            ->where(fn (Builder $q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $now))
            ->value('reports_to_employee_id');

        $empIdsToLoad = array_values(array_unique(array_filter([...$pmIds, $reportingManagerId])));
        $fullNameExpression = RequestMemo::hasColumn('employees', 'full_name')
            ? "COALESCE(NULLIF(e.full_name, ''), u.name)"
            : 'u.name';
        $officialEmailExpression = RequestMemo::hasColumn('employees', 'official_email')
            ? "COALESCE(NULLIF(e.official_email, ''), u.email)"
            : 'u.email';
        $people = $empIdsToLoad === [] ? collect() : DB::table('employees as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('designations as d', 'd.id', '=', 'e.designation_id')
            ->whereIn('e.id', $empIdsToLoad)
            ->get([
                'e.id', DB::raw($fullNameExpression.' as full_name'),
                DB::raw($officialEmailExpression.' as official_email'), 'd.name as designation',
            ])
            ->keyBy('id');

        $projectRows = collect($memberships->items())->map(function (object $proj) use ($people): array {
            $pm = $proj->project_manager_employee_id ? $people->get($proj->project_manager_employee_id) : null;

            return [
                'project_id' => (int) $proj->project_id,
                'project_code' => $proj->project_code,
                'name' => $proj->name,
                'client_or_partner' => $proj->client_or_partner,
                'status' => $proj->status,
                'starts_on' => $proj->starts_on,
                'ends_on' => $proj->ends_on,
                'completion_percent' => max(0, min(100, (int) ($proj->completion_percent ?? 0))),
                'project_manager_employee_id' => $proj->project_manager_employee_id === null ? null : (int) $proj->project_manager_employee_id,
                'project_manager' => $pm ? [
                    'id' => (int) $pm->id,
                    'name' => $pm->full_name,
                    'designation' => $pm->designation,
                    'official_email' => $pm->official_email,
                ] : null,
                'membership_id' => (int) $proj->membership_id,
                'team_id' => $proj->team_id === null ? null : (int) $proj->team_id,
                'project_role' => $proj->project_role,
                'responsibilities' => $proj->responsibilities ?? $proj->project_role,
                'effective_from_utc' => $proj->effective_from_utc,
                'effective_to_utc' => $proj->effective_to_utc,
            ];
        })->all();

        $projectIds = collect($projectRows)->pluck('project_id')->all();
        $activeTeamIds = collect($projectRows)->pluck('team_id')->filter()->unique()->values()->all();

        $allAssignedTasksQuery = $projectIds === [] ? null : DB::table('project_tasks')
            ->whereIn('project_id', $projectIds)
            ->where('status', '!=', 'cancelled')
            ->where(function (Builder $q) use ($employeeId, $activeTeamIds): void {
                $q->where('assigned_employee_id', $employeeId);
                if ($activeTeamIds !== []) {
                    $q->orWhere(function (Builder $teamQ) use ($activeTeamIds): void {
                        $teamQ->whereNull('assigned_employee_id')->whereIn('assigned_team_id', $activeTeamIds);
                    });
                }
            });

        $totalTasks = $allAssignedTasksQuery ? (clone $allAssignedTasksQuery)->count() : 0;
        $completedCount = $allAssignedTasksQuery ? (clone $allAssignedTasksQuery)->where('status', 'completed')->count() : 0;
        $pendingCount = max(0, $totalTasks - $completedCount);
        $overdueCount = $allAssignedTasksQuery ? (clone $allAssignedTasksQuery)
            ->whereNotNull('due_on')
            ->where('due_on', '<', $todayIst)
            ->whereNotIn('status', ['completed', 'on_hold', 'cancelled'])
            ->count() : 0;

        $tasksQuery = $allAssignedTasksQuery ? (clone $allAssignedTasksQuery) : null;
        if ($tasksQuery !== null) {
            if (isset($data['task_status'])) {
                if ($data['task_status'] === 'delayed') {
                    $tasksQuery->where(function (Builder $q) use ($todayIst): void {
                        $q->where('status', 'delayed')
                            ->orWhere(function (Builder $sub) use ($todayIst): void {
                                $sub->whereNotNull('due_on')->where('due_on', '<', $todayIst)
                                    ->whereNotIn('status', ['completed', 'on_hold', 'cancelled']);
                            });
                    });
                } else {
                    $tasksQuery->where('status', $data['task_status']);
                }
            } else {
                $tasksQuery->where('status', '!=', 'completed');
            }
            if (isset($data['task_priority'])) {
                $tasksQuery->where('priority', $data['task_priority']);
            }
            if (! empty($data['task_search'])) {
                $term = addcslashes(trim((string) $data['task_search']), '%_\\');
                $tasksQuery->where('title', 'like', '%'.$term.'%');
            }
        }

        $taskPage = $tasksQuery === null
            ? null
            : $tasksQuery->select([
                'id', 'project_id', 'milestone_id', 'title', 'description',
                'priority', 'status', 'starts_on', 'due_on', 'completion_percent', 'created_at',
            ])->orderBy('due_on')->orderBy('id')->paginate(
                (int) ($data['task_per_page'] ?? 50),
                ['*'],
                'task_page',
                (int) ($data['task_page'] ?? 1),
            );

        $tasks = $taskPage === null ? collect() : collect($taskPage->items())->map(function (object $task) use ($todayIst, $dueSoonDate): array {
            $isDelayed = $task->due_on !== null && $task->due_on < $todayIst
                && ! in_array($task->status, ['completed', 'on_hold', 'cancelled'], true);
            $effectiveStatus = $isDelayed ? 'delayed' : $task->status;
            $deadlineFlag = null;
            if ($task->due_on !== null && ! in_array($task->status, ['completed', 'cancelled'], true)) {
                if ($task->due_on < $todayIst) {
                    $deadlineFlag = 'overdue';
                } elseif ($task->due_on === $todayIst) {
                    $deadlineFlag = 'due_today';
                } elseif ($task->due_on <= $dueSoonDate) {
                    $deadlineFlag = 'due_soon';
                } else {
                    $deadlineFlag = 'on_track';
                }
            }

            return [
                'id' => (int) $task->id,
                'project_id' => (int) $task->project_id,
                'milestone_id' => $task->milestone_id === null ? null : (int) $task->milestone_id,
                'title' => $task->title,
                'description' => $task->description,
                'priority' => $task->priority,
                'status' => $task->status,
                'effective_status' => $effectiveStatus,
                'starts_on' => $task->starts_on,
                'due_on' => $task->due_on,
                'deadline_flag' => $deadlineFlag,
                'completion_percent' => max(0, min(100, (int) ($task->completion_percent ?? 0))),
                'assigned_at_utc' => $task->created_at,
            ];
        });

        $deliverables = $projectIds === [] ? [] : (RequestMemo::hasTable('project_deliverables')
            ? DB::table('project_deliverables')
                ->whereIn('project_id', $projectIds)
                ->orderBy('due_on')->orderBy('id')
                ->limit(100)
                ->get(['id', 'project_id', 'milestone_id', 'owner_employee_id', 'title', 'description', 'due_on', 'status'])
                ->map(static fn (object $d): array => [
                    'id' => (int) $d->id,
                    'project_id' => (int) $d->project_id,
                    'milestone_id' => $d->milestone_id === null ? null : (int) $d->milestone_id,
                    'owner_employee_id' => $d->owner_employee_id === null ? null : (int) $d->owner_employee_id,
                    'title' => $d->title,
                    'description' => $d->description,
                    'due_on' => $d->due_on,
                    'status' => $d->status,
                ])->all()
            : DB::table('project_milestones')
                ->whereIn('project_id', $projectIds)
                ->orderBy('due_on')->orderBy('id')
                ->limit(100)
                ->get(['id', 'project_id', 'title', 'description', 'due_on', 'status'])
                ->map(static fn (object $m): array => [
                    'id' => (int) $m->id,
                    'project_id' => (int) $m->project_id,
                    'title' => $m->title,
                    'description' => $m->description,
                    'due_on' => $m->due_on,
                    'status' => $m->status,
                ])->all());

        $kpis = ($projectIds === [] || ! RequestMemo::hasTable('project_kpis')) ? [] : DB::table('project_kpis')
            ->whereIn('project_id', $projectIds)
            ->where(fn (Builder $q) => $q->whereNull('owner_employee_id')->orWhere('owner_employee_id', $employeeId))
            ->orderBy('id')
            ->limit(100)
            ->get(['id', 'project_id', 'owner_employee_id', 'name', 'metric_unit', 'target_value', 'actual_value', 'weight_percent', 'measurement_period', 'achievement_percent'])
            ->map(static fn (object $k): array => [
                'id' => (int) $k->id,
                'project_id' => (int) $k->project_id,
                'owner_employee_id' => $k->owner_employee_id === null ? null : (int) $k->owner_employee_id,
                'name' => $k->name,
                'metric_unit' => $k->metric_unit,
                'target_value' => (float) $k->target_value,
                'actual_value' => (float) $k->actual_value,
                'weight_percent' => (int) $k->weight_percent,
                'measurement_period' => $k->measurement_period,
                'achievement_percent' => (float) $k->achievement_percent,
            ])->all();

        $rm = $reportingManagerId ? $people->get($reportingManagerId) : null;

        return response()->json([
            'data' => [
                'reporting_manager_employee_id' => $reportingManagerId,
                'reporting_manager' => $rm ? [
                    'id' => (int) $rm->id,
                    'name' => $rm->full_name,
                    'designation' => $rm->designation,
                    'official_email' => $rm->official_email,
                ] : null,
                'summary' => [
                    'total_projects' => $memberships->total(),
                    'total_tasks' => $totalTasks,
                    'pending_count' => $pendingCount,
                    'overdue_count' => $overdueCount,
                    'completed_count' => $completedCount,
                ],
                'projects' => $projectRows,
                'pending_tasks' => $tasks,
                'deliverables' => $deliverables,
                'kpis' => $kpis,
            ],
            'meta' => [
                'current_page' => $memberships->currentPage(),
                'per_page' => $memberships->perPage(),
                'total' => $memberships->total(),
                'tasks_meta' => $taskPage ? [
                    'current_page' => $taskPage->currentPage(),
                    'per_page' => $taskPage->perPage(),
                    'total' => $taskPage->total(),
                ] : ['current_page' => 1, 'per_page' => 50, 'total' => 0],
            ],
        ]);
    }

    public function team(Request $request, ProjectAccess $access): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($access->allowed($actor, 'projects.dashboard.team'), 403);
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $employeeId = $access->employeeId($actor);
        $projects = $access->visible($actor)->select(['projects.id', 'projects.project_code', 'projects.name',
            'projects.status', 'projects.project_manager_employee_id', 'projects.ends_on',
            'projects.completion_percent'])->whereNotIn('projects.status', ['cancelled', 'archived'])
            ->orderBy('projects.id')->paginate((int) ($data['per_page'] ?? 20));
        $ids = collect($projects->items())->pluck('id')->all();
        $visibleProjects = DB::table('projects')->whereIn('id', $ids)->select('projects.id');
        $work = $access->visibleTasks($actor, $visibleProjects);
        $pendingReviews = $ids === [] ? collect() : (clone $work)
            ->where('status', 'pending_review')
            ->select(['id', 'project_id', 'milestone_id', 'title', 'assigned_employee_id',
                'assigned_team_id', 'priority', 'due_on'])->orderBy('due_on')->orderBy('id')->limit(100)->get();
        // Milestone-linked tasks are the current schema's deliverable work items.
        $deliverables = $ids === [] ? collect() : (clone $work)
            ->whereNotNull('milestone_id')
            ->select(['id', 'project_id', 'milestone_id', 'title', 'status', 'due_on',
                'completion_percent'])->orderBy('due_on')->orderBy('id')->limit(100)->get();
        $workloads = $ids === [] ? collect() : $work->whereNotNull('assigned_employee_id')
            ->select('project_id', 'assigned_employee_id')
            ->selectRaw('COUNT(*) as total_tasks')
            ->selectRaw("SUM(CASE WHEN status = 'pending_review' THEN 1 ELSE 0 END) as pending_reviews")
            ->selectRaw("SUM(CASE WHEN status NOT IN ('completed','cancelled') THEN 1 ELSE 0 END) as pending_tasks")
            ->groupBy('project_id', 'assigned_employee_id')->orderBy('project_id')
            ->limit(500)->get();

        $allocations = DB::table('project_members')->whereIn('project_id', $ids)
            ->whereIn('status', ['active', 'scheduled'])->where('effective_from_utc', '<=', now('UTC'))
            ->where(fn (Builder $period) => $period->whereNull('effective_to_utc')
                ->orWhere('effective_to_utc', '>', now('UTC')));
        if (! $access->allowed($actor, 'projects.view.all') && $employeeId !== null) {
            $allocations->where(function (Builder $visible) use ($employeeId): void {
                $visible->whereIn('project_id', DB::table('projects')->select('id')
                    ->where('project_manager_employee_id', $employeeId))
                    ->orWhereIn('team_id', DB::table('team_lead_assignments')->select('team_id')
                        ->where('employee_id', $employeeId)->where('status', 'active')
                        ->where('effective_from', '<=', now('UTC'))
                        ->where(fn (Builder $period) => $period->whereNull('effective_to')
                            ->orWhere('effective_to', '>', now('UTC'))));
            });
        }
        $allocationSummary = $ids === [] ? collect() : $allocations
            ->select(['project_id', 'team_id'])->selectRaw('COUNT(*) as employee_count')
            ->groupBy('project_id', 'team_id')->orderBy('project_id')->limit(500)->get();

        $recentReassignments = DB::table('audit_logs as changes')
            ->join('project_tasks as tasks', 'tasks.id', '=', 'changes.entity_id')
            ->where('changes.entity_type', 'project_task')->where('changes.action', 'projects.task.reassigned')
            ->whereIn('tasks.project_id', $ids);
        if (! $access->allowed($actor, 'projects.view.all') && $employeeId !== null) {
            $recentReassignments->where(function (Builder $visible) use ($employeeId): void {
                $visible->whereIn('tasks.project_id', DB::table('projects')->select('id')
                    ->where('project_manager_employee_id', $employeeId))
                    ->orWhereIn('tasks.assigned_team_id', DB::table('team_lead_assignments')->select('team_id')
                        ->where('employee_id', $employeeId)->where('status', 'active')
                        ->where('effective_from', '<=', now('UTC'))
                        ->where(fn (Builder $period) => $period->whereNull('effective_to')
                            ->orWhere('effective_to', '>', now('UTC'))));
            });
        }
        $reassignments = $ids === [] ? collect() : $recentReassignments
            ->select(['changes.entity_id as task_id', 'tasks.project_id', 'changes.occurred_at_utc'])
            ->orderByDesc('changes.id')->limit(100)->get();

        $projectKpis = ($ids === [] || ! RequestMemo::hasTable('project_kpis')) ? collect() : DB::table('project_kpis')
            ->whereIn('project_id', $ids)->orderBy('id')->limit(200)->get();
        $projectDeliverables = ($ids === [] || ! RequestMemo::hasTable('project_deliverables')) ? collect() : DB::table('project_deliverables')
            ->whereIn('project_id', $ids)->orderBy('due_on')->orderBy('id')->limit(200)->get();

        return response()->json(['data' => ['projects' => $projects->items(), 'allocations' => $allocationSummary,
            'workloads' => $workloads, 'pending_reviews' => $pendingReviews,
            'deliverables' => $deliverables, 'project_deliverables' => $projectDeliverables,
            'project_kpis' => $projectKpis, 'recent_reassignments' => $reassignments],
            'meta' => ['current_page' => $projects->currentPage(), 'per_page' => $projects->perPage(),
                'total' => $projects->total()]]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
