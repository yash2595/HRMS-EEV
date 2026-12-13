<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\User;
use App\Services\Projects\ProjectAccess;
use App\Services\Projects\ProjectTaskAttachmentService;
use App\Services\Projects\ProjectWorkService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class ProjectWorkController extends Controller
{
    public function milestones(Request $request, string $project, ProjectAccess $access): JsonResponse
    {
        $this->visibleProject($request, (int) $project, $access);
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = DB::table('project_milestones')->where('project_id', (int) $project)
            ->select(['id', 'project_id', 'sequence_number', 'title', 'description', 'due_on',
                'status', 'completed_at_utc'])->orderBy('sequence_number')
            ->paginate((int) ($data['per_page'] ?? 20));

        return $this->page($page);
    }

    public function addMilestone(Request $request, string $project, ProjectWorkService $work): JsonResponse
    {
        $data = $request->validate([
            'sequence_number' => ['required', 'integer', 'min:1', 'max:1000000'],
            'title' => ['required', 'string', 'max:190'],
            'description' => ['nullable', 'string', 'max:10000'],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['prohibited'], 'completed_at_utc' => ['prohibited'],
        ]);

        return response()->json(['data' => $work->addMilestone($this->actor($request), (int) $project, $data)], 201);
    }

    public function milestoneStatus(Request $request, string $project, string $milestone, ProjectWorkService $work): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['planned', 'in_progress', 'completed', 'on_hold', 'cancelled'])]]);

        return response()->json(['data' => $work->changeMilestoneStatus($this->actor($request),
            (int) $project, (int) $milestone, $data['status'])]);
    }

    public function tasks(Request $request, string $project, ProjectAccess $access): JsonResponse
    {
        $record = $this->visibleProject($request, (int) $project, $access);
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['not_started', 'in_progress', 'pending_review', 'completed', 'on_hold', 'delayed'])],
            'priority' => ['sometimes', Rule::in(['low', 'normal', 'high', 'urgent'])],
            'assignee_employee_id' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $this->visibleTasks($this->actor($request), $record, $access);
        $today = \Carbon\CarbonImmutable::now((string) config('app.business_timezone', 'Asia/Kolkata'))->toDateString();
        if (isset($data['status'])) {
            $data['status'] === 'delayed'
                ? $query->where(function (Builder $q) use ($today): void {
                    $q->where('status', 'delayed')
                        ->orWhere(function (Builder $sub) use ($today): void {
                            $sub->whereNotNull('due_on')
                                ->where('due_on', '<', $today)
                                ->whereNotIn('status', ['completed', 'on_hold', 'cancelled']);
                        });
                })
                : $query->where('status', $data['status']);
        }
        if (isset($data['priority'])) {
            $query->where('priority', $data['priority']);
        }
        if (isset($data['assignee_employee_id'])) {
            $query->where('assigned_employee_id', $data['assignee_employee_id']);
        }
        $page = $query->orderBy('due_on')->orderBy('id')->paginate((int) ($data['per_page'] ?? 20));
        $page->getCollection()->transform(fn ($task) => $this->effectiveTask($task));

        return $this->page($page);
    }

    public function task(Request $request, string $project, string $task, ProjectAccess $access): JsonResponse
    {
        $record = $this->visibleProject($request, (int) $project, $access);
        $row = $this->visibleTasks($this->actor($request), $record, $access)->where('id', (int) $task)->first();
        abort_if($row === null, 404);

        return response()->json(['data' => $this->effectiveTask($row)]);
    }

    public function addTask(Request $request, string $project, ProjectWorkService $work): JsonResponse
    {
        $data = $request->validate([
            'task_code' => ['nullable', 'string', 'alpha_dash:ascii', 'max:48'],
            'title' => ['required', 'string', 'max:190'],
            'description' => ['nullable', 'string', 'max:10000'],
            'milestone_id' => ['nullable', 'integer', 'min:1'],
            'parent_task_id' => ['nullable', 'integer', 'min:1'],
            'assigned_employee_id' => ['nullable', 'integer', 'min:1'],
            'assigned_team_id' => ['nullable', 'integer', 'min:1'],
            'priority' => ['sometimes', Rule::in(['low', 'normal', 'high', 'urgent'])],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['prohibited'], 'completion_percent' => ['prohibited'],
            'assigned_by_user_id' => ['prohibited'],
        ]);

        return response()->json(['data' => $this->effectiveTask($work->createTask($this->actor($request), (int) $project, $data))], 201);
    }

    public function updateTask(Request $request, string $project, string $task, ProjectWorkService $work): JsonResponse
    {
        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:190'],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'priority' => ['sometimes', Rule::in(['low', 'normal', 'high', 'urgent'])],
            'starts_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'milestone_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'task_code' => ['prohibited'], 'status' => ['prohibited'],
            'completion_percent' => ['prohibited'], 'assigned_employee_id' => ['prohibited'],
            'assigned_team_id' => ['prohibited'],
        ]);

        return response()->json(['data' => $this->effectiveTask($work->updateTask($this->actor($request),
            (int) $project, (int) $task, $data))]);
    }

    public function status(Request $request, string $project, string $task, ProjectWorkService $work): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['not_started', 'in_progress', 'pending_review', 'completed', 'on_hold'])],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        return response()->json(['data' => $this->effectiveTask($work->changeStatus($this->actor($request),
            (int) $project, (int) $task, $data['status'], $data['reason'] ?? null))]);
    }

    public function progress(Request $request, string $project, string $task, ProjectWorkService $work): JsonResponse
    {
        $data = $request->validate(['completion_percent' => ['required', 'integer', 'min:0', 'max:99']]);

        return response()->json(['data' => $this->effectiveTask($work->progress($this->actor($request),
            (int) $project, (int) $task, (int) $data['completion_percent']))]);
    }

    public function reassign(Request $request, string $project, string $task, ProjectWorkService $work): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'],
            'team_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        return response()->json(['data' => $this->effectiveTask($work->reassign($this->actor($request),
            (int) $project, (int) $task, (int) $data['employee_id'], (int) $data['team_id'], $data['reason']))]);
    }

    public function deliverables(Request $request, string $project, ProjectAccess $access): JsonResponse
    {
        $this->visibleProject($request, (int) $project, $access);
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['pending', 'in_progress', 'pending_review', 'completed', 'rejected'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = DB::table('project_deliverables')->where('project_id', (int) $project);
        if (isset($data['status'])) {
            $query->where('status', $data['status']);
        }
        $page = $query->orderBy('due_on')->orderBy('id')->paginate((int) ($data['per_page'] ?? 20));

        return $this->page($page);
    }

    public function addDeliverable(Request $request, string $project, ProjectWorkService $work): JsonResponse
    {
        $data = $request->validate([
            'milestone_id' => ['nullable', 'integer', 'min:1'],
            'owner_employee_id' => ['nullable', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:190'],
            'description' => ['nullable', 'string', 'max:2000'],
            'due_on' => ['required', 'date_format:Y-m-d'],
            'attachment_url' => ['nullable', 'string', 'max:512'],
            'status' => ['prohibited'],
        ]);

        return response()->json(['data' => $work->addDeliverable($this->actor($request), (int) $project, $data)], 201);
    }

    public function deliverableStatus(Request $request, string $project, string $deliverable, ProjectWorkService $work): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['pending', 'in_progress', 'pending_review', 'completed', 'rejected'])],
        ]);

        return response()->json(['data' => $work->changeDeliverableStatus($this->actor($request), (int) $project, (int) $deliverable, $data['status'])]);
    }

    public function kpis(Request $request, string $project, ProjectAccess $access): JsonResponse
    {
        $this->visibleProject($request, (int) $project, $access);
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = DB::table('project_kpis')->where('project_id', (int) $project)
            ->orderBy('id')->paginate((int) ($data['per_page'] ?? 20));

        return $this->page($page);
    }

    public function addKpi(Request $request, string $project, ProjectWorkService $work): JsonResponse
    {
        $data = $request->validate([
            'owner_employee_id' => ['nullable', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:190'],
            'description' => ['nullable', 'string', 'max:2000'],
            'metric_unit' => ['sometimes', 'string', 'max:48'],
            'target_value' => ['required', 'numeric', 'min:0.01'],
            'actual_value' => ['sometimes', 'numeric', 'min:0'],
            'weight_percent' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'measurement_period' => ['sometimes', 'string', 'max:64'],
        ]);

        return response()->json(['data' => $work->addKpi($this->actor($request), (int) $project, $data)], 201);
    }

    public function updateKpi(Request $request, string $project, string $kpi, ProjectWorkService $work): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:190'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'target_value' => ['sometimes', 'numeric', 'min:0.01'],
            'actual_value' => ['sometimes', 'numeric', 'min:0'],
            'weight_percent' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json(['data' => $work->updateKpi($this->actor($request), (int) $project, (int) $kpi, $data)]);
    }

    public function history(Request $request, string $project, string $task, ProjectAccess $access): JsonResponse
    {
        $record = $this->visibleProject($request, (int) $project, $access);
        abort_unless($this->visibleTasks($this->actor($request), $record, $access)->where('id', (int) $task)->exists(), 404);
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = DB::table('project_task_status_history')->where('project_task_id', (int) $task)
            ->select(['id', 'changed_by_user_id', 'from_status', 'to_status', 'reason', 'changed_at_utc'])
            ->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 20));

        return $this->page($page);
    }

    public function assignmentHistory(Request $request, string $project, string $task, ProjectAccess $access): JsonResponse
    {
        $record = $this->visibleProject($request, (int) $project, $access);
        $row = DB::table('project_tasks')->where('project_id', (int) $project)->where('id', (int) $task)->first();
        abort_if($row === null, 404);
        $actor = $this->actor($request);
        abort_unless($access->canManage($actor, $record)
            || ($row->assigned_team_id !== null && $access->canManageTeam($actor, $record, (int) $row->assigned_team_id)), 403);
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = DB::table('project_task_assignments')->where('project_task_id', (int) $task)
            ->select(['id', 'project_task_id', 'employee_id', 'team_id', 'assigned_by_user_id',
                'effective_from_utc', 'effective_to_utc', 'status'])
            ->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 20));

        return $this->page($page);
    }

    public function comments(Request $request, string $project, string $task, ProjectAccess $access): JsonResponse
    {
        $record = $this->visibleProject($request, (int) $project, $access);
        abort_unless($this->visibleTasks($this->actor($request), $record, $access)->where('id', (int) $task)->exists(), 404);
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = DB::table('project_task_comments')->where('project_task_id', (int) $task)
            ->whereNull('deleted_at')->select(['id', 'author_user_id', 'body', 'created_at', 'edited_at_utc'])
            ->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 20));

        return $this->page($page);
    }

    public function addComment(Request $request, string $project, string $task, ProjectWorkService $work): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:10000']]);
        $id = $work->comment($this->actor($request), (int) $project, (int) $task, $data['body']);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function attachments(Request $request, string $project, string $task, ProjectAccess $access): JsonResponse
    {
        $record = $this->visibleProject($request, (int) $project, $access);
        abort_unless($this->visibleTasks($this->actor($request), $record, $access)->where('id', (int) $task)->exists(), 404);
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = DB::table('project_task_attachments')->where('project_task_id', (int) $task)
            ->where('status', 'available')->select(['id', 'project_task_id', 'original_filename',
                'mime_type', 'file_size_bytes', 'created_at'])->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20));

        return $this->page($page);
    }

    public function uploadAttachment(Request $request, string $project, string $task, ProjectTaskAttachmentService $files): JsonResponse
    {
        $data = $request->validate(['file' => ['required', 'file', 'max:5120', 'mimes:pdf,png,jpg,jpeg']]);

        return response()->json(['data' => $files->upload($this->actor($request),
            (int) $project, (int) $task, $data['file'])], 201);
    }

    public function downloadAttachment(Request $request, string $project, string $task, string $attachment,
        ProjectTaskAttachmentService $files): Response
    {
        return $files->download($this->actor($request), (int) $project, (int) $task, (int) $attachment);
    }

    private function visibleProject(Request $request, int $id, ProjectAccess $access): Project
    {
        $project = Project::query()->whereKey($id)->firstOrFail();
        abort_unless($access->visible($this->actor($request))->where('projects.id', $id)->exists(), 404);

        return $project;
    }

    private function visibleTasks(User $actor, Project $project, ProjectAccess $access): Builder
    {
        $query = DB::table('project_tasks')->where('project_id', $project->getKey())
            ->select(['id', 'project_id', 'milestone_id', 'parent_task_id', 'task_code', 'title',
                'description', 'assigned_employee_id', 'assigned_team_id', 'priority', 'status',
                'starts_on', 'due_on', 'completion_percent', 'created_at', 'updated_at']);
        if ($access->canManage($actor, $project)) {
            return $query;
        }
        $employeeId = $access->employeeId($actor);
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $visible) use ($actor, $access, $employeeId): void {
            $visible->where('assigned_employee_id', $employeeId);
            if ($access->allowed($actor, 'projects.view.team')) {
                $visible->orWhereIn('assigned_team_id', DB::table('team_lead_assignments')
                    ->select('team_id')->where('employee_id', $employeeId)->where('status', 'active')
                    ->where('effective_from', '<=', now('UTC'))
                    ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', now('UTC'))));
            }
        });
    }

    private function effectiveTask(object|array $task): array
    {
        $data = (array) $task;
        $today = \Carbon\CarbonImmutable::now((string) config('app.business_timezone', 'Asia/Kolkata'))->toDateString();
        $data['effective_status'] = $data['due_on'] !== null
            && $data['due_on'] < $today
            && ! in_array($data['status'], ['completed', 'on_hold', 'cancelled'], true)
                ? 'delayed' : $data['status'];

        return $data;
    }

    private function page($page): JsonResponse
    {
        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
