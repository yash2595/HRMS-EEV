<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\User;
use App\Services\Projects\ProjectAccess;
use App\Services\Projects\ProjectCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ProjectCatalogController extends Controller
{
    private const FIELDS = ['id', 'project_code', 'name', 'client_or_partner', 'description',
        'project_manager_employee_id', 'created_by_user_id', 'starts_on', 'ends_on', 'status', 'priority',
        'completion_percent', 'created_at', 'updated_at'];

    public function index(Request $request, ProjectAccess $access): JsonResponse
    {
        $actor = $this->actor($request);
        Gate::forUser($actor)->authorize('viewAny', Project::class);
        $data = $request->validate([
            'search' => ['sometimes', 'string', 'max:80'],
            'status' => ['sometimes', Rule::in(config('projects.project_statuses', ['planning', 'active', 'on_hold', 'completed', 'cancelled', 'archived']))],
            'priority' => ['sometimes', Rule::in(config('projects.task_priorities', ['low', 'normal', 'high', 'urgent']))],
            'manager_employee_id' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $access->visible($actor)->select(self::FIELDS);
        if (isset($data['status'])) {
            $query->where('status', $data['status']);
        }
        if (isset($data['priority'])) {
            $query->where('priority', $data['priority']);
        }
        if (isset($data['manager_employee_id'])) {
            $query->where('project_manager_employee_id', $data['manager_employee_id']);
        }
        if (isset($data['search'])) {
            $term = addcslashes(trim($data['search']), '%_\\');
            $query->where(fn ($q) => $q->where('project_code', 'like', $term.'%')
                ->orWhere('name', 'like', $term.'%'));
        }
        $page = $query->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 20));

        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function show(Request $request, string $project, ProjectAccess $access): JsonResponse
    {
        $row = $access->visible($this->actor($request))->where('projects.id', (int) $project)
            ->select(self::FIELDS)->first();
        abort_if($row === null, 404);
        $teams = DB::table('project_members')->where('project_id', $row->id)
            ->where('status', 'active')->whereNotNull('team_id')->distinct()->orderBy('team_id')->pluck('team_id');

        return response()->json(['data' => [...(array) $row, 'assigned_team_ids' => $teams]]);
    }

    public function store(Request $request, ProjectCatalogService $catalog): JsonResponse
    {
        $priorities = config('projects.task_priorities', ['low', 'normal', 'high', 'urgent']);
        $data = $request->validate([
            'project_code' => ['nullable', 'string', 'alpha_dash:ascii', 'max:48'],
            'name' => ['required', 'string', 'max:190'],
            'client_or_partner' => ['required', 'string', 'max:190'],
            'description' => ['required', 'string', 'max:10000'],
            'project_manager_employee_id' => ['required', 'integer', 'min:1'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'priority' => ['sometimes', Rule::in($priorities)],
            'milestones' => ['sometimes', 'array', 'max:50'],
            'milestones.*.title' => ['required_with:milestones', 'string', 'max:190'],
            'milestones.*.due_on' => ['required_with:milestones', 'date_format:Y-m-d'],
            'deliverables' => ['sometimes', 'array', 'max:50'],
            'deliverables.*.title' => ['required_with:deliverables', 'string', 'max:190'],
            'deliverables.*.description' => ['nullable', 'string', 'max:2000'],
            'deliverables.*.due_on' => ['required_with:deliverables', 'date_format:Y-m-d'],
            'deliverables.*.owner_employee_id' => ['nullable', 'integer', 'min:1'],
            'members' => ['sometimes', 'array', 'max:100'],
            'members.*.employee_id' => ['required_with:members', 'integer', 'min:1'],
            'members.*.team_id' => ['required_with:members', 'integer', 'min:1'],
            'members.*.project_role' => ['required_with:members', 'string', 'max:80'],
            'members.*.responsibilities' => ['nullable', 'string', 'max:2000'],
            'members.*.allocation_percent' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'members.*.effective_from_utc' => ['required_with:members', 'date_format:Y-m-d\TH:i:sP'],
            'contract_value' => ['prohibited'], 'approved_budget' => ['prohibited'],
            'expected_revenue' => ['prohibited'], 'currency' => ['prohibited'],
            'status' => ['prohibited'], 'completion_percent' => ['prohibited'],
        ]);
        $created = $catalog->create($this->actor($request), $data);

        return response()->json(['data' => $this->safe($created)], 201);
    }

    public function update(Request $request, string $project, ProjectCatalogService $catalog): JsonResponse
    {
        $priorities = config('projects.task_priorities', ['low', 'normal', 'high', 'urgent']);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:190'],
            'client_or_partner' => ['sometimes', 'string', 'max:190'],
            'description' => ['sometimes', 'string', 'max:10000'],
            'project_manager_employee_id' => ['sometimes', 'integer', 'min:1'],
            'starts_on' => ['sometimes', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'date_format:Y-m-d'],
            'priority' => ['sometimes', Rule::in($priorities)],
            'project_code' => ['prohibited'], 'contract_value' => ['prohibited'],
            'approved_budget' => ['prohibited'], 'expected_revenue' => ['prohibited'],
            'currency' => ['prohibited'], 'status' => ['prohibited'],
            'completion_percent' => ['prohibited'],
        ]);

        return response()->json(['data' => $this->safe($catalog->update($this->actor($request), (int) $project, $data))]);
    }

    public function transition(Request $request, string $project, ProjectCatalogService $catalog): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['active', 'on_hold', 'completed', 'cancelled'])]]);

        return response()->json(['data' => $this->safe($catalog->transition($this->actor($request), (int) $project, $data['status']))]);
    }

    public function archive(Request $request, string $project, ProjectCatalogService $catalog): JsonResponse
    {
        return response()->json(['data' => $this->safe($catalog->archive($this->actor($request), (int) $project))]);
    }

    public function history(Request $request, string $project, ProjectAccess $access): JsonResponse
    {
        $actor = $this->actor($request);
        $record = Project::query()->whereKey((int) $project)->firstOrFail();
        abort_unless($access->visible($actor)->where('projects.id', (int) $project)->exists(), 404);
        abort_unless($access->canManage($actor, $record), 403);
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = DB::table('audit_logs')->where('entity_type', 'project')->where('entity_id', (int) $project)
            ->whereIn('action', ['projects.created', 'projects.updated', 'projects.status.changed', 'projects.archived'])
            ->select(['id', 'actor_user_id', 'action', 'before_state', 'after_state', 'occurred_at_utc'])
            ->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 20));

        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    /** @return array<string, mixed> */
    private function safe(Project $project): array
    {
        return $project->only(self::FIELDS);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
