<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Projects\ProjectAccess;
use App\Services\Projects\ProjectMembershipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProjectMembershipController extends Controller
{
    public function eligible(Request $request, string $project, ProjectAccess $access,
        EmployeeScopedAuthorization $scope): JsonResponse
    {
        $actor = $this->actor($request);
        $record = Project::query()->whereKey((int) $project)->firstOrFail();
        $data = $request->validate([
            'team_id' => ['required', 'integer', 'min:1'],
            'search' => ['sometimes', 'string', 'max:80'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $teamId = (int) $data['team_id'];
        abort_unless(in_array($record->status, ['planning', 'active'], true), 409);
        abort_unless($access->allowed($actor, 'projects.members.allocate')
            && $access->canManageTeam($actor, $record, $teamId), 403);
        abort_unless(DB::table('teams')->where('id', $teamId)->where('status', 'active')
            ->whereNull('deleted_at')->exists(), 404);
        $scopes = $access->allowed($actor, 'projects.manage.all')
            ? ['organization']
            : ($access->canManage($actor, $record)
                ? ['self', 'direct_reports', 'shared_teams'] : ['self', 'shared_teams']);
        $now = now('UTC');
        $query = $scope->employees($actor, 'projects.members.allocate', $scopes)
            ->whereHas('user', fn ($user) => $user->where('account_status', 'active')->whereNull('deleted_at'))
            ->whereExists(fn ($members) => $members->selectRaw('1')->from('team_members')
                ->whereColumn('team_members.employee_id', 'employees.id')->where('team_members.team_id', $teamId)
                ->whereIn('team_members.status', ['active', 'scheduled'])
                ->where('team_members.effective_from', '<=', $now)
                ->where(fn ($period) => $period->whereNull('team_members.effective_to')
                    ->orWhere('team_members.effective_to', '>', $now)))
            ->whereNotExists(fn ($members) => $members->selectRaw('1')->from('project_members')
                ->whereColumn('project_members.employee_id', 'employees.id')
                ->where('project_members.project_id', $record->getKey())
                ->whereIn('project_members.status', ['active', 'scheduled']));
        if (isset($data['search'])) {
            $term = addcslashes(trim($data['search']), '%_\\');
            $query->where('employee_number', 'like', $term.'%');
        }
        $page = $query->select(['employees.id', 'employees.employee_number'])
            ->orderBy('employees.id')->paginate((int) ($data['per_page'] ?? 20));

        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function index(Request $request, string $project, ProjectAccess $access): JsonResponse
    {
        $actor = $this->actor($request);
        $record = Project::query()->whereKey((int) $project)->firstOrFail();
        abort_unless($access->visible($actor)->where('projects.id', $record->getKey())->exists(), 404);
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $query = DB::table('project_members')->where('project_id', $record->getKey())
            ->select(['id', 'project_id', 'employee_id', 'team_id', 'project_role', 'responsibilities',
                'allocation_percent', 'status', 'effective_from_utc', 'effective_to_utc']);
        if (! $access->canManage($actor, $record)) {
            $employeeId = $access->employeeId($actor);
            $query->where(function ($visible) use ($actor, $employeeId, $access): void {
                $visible->where('employee_id', $employeeId ?? 0);
                if ($access->allowed($actor, 'projects.view.team') && $employeeId !== null) {
                    $visible->orWhereIn('team_id', DB::table('team_lead_assignments')
                        ->select('team_id')->where('employee_id', $employeeId)->where('status', 'active')
                        ->where('effective_from', '<=', now('UTC'))
                        ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', now('UTC'))));
                }
            });
        }
        $page = $query->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 20));

        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function store(Request $request, string $project, ProjectMembershipService $members): JsonResponse
    {
        return response()->json(['data' => $members->assign($this->actor($request), (int) $project, $this->validateAssignment($request))], 201);
    }

    public function reassign(Request $request, string $project, string $membership, ProjectMembershipService $members): JsonResponse
    {
        return response()->json(['data' => $members->assign($this->actor($request), (int) $project,
            $this->validateAssignment($request), (int) $membership)], 201);
    }

    public function end(Request $request, string $project, string $membership, ProjectMembershipService $members): JsonResponse
    {
        return response()->json(['data' => $members->end($this->actor($request), (int) $project, (int) $membership)]);
    }

    /** @return array<string, mixed> */
    private function validateAssignment(Request $request): array
    {
        return $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'],
            'team_id' => ['required', 'integer', 'min:1'],
            'project_role' => ['required', 'string', 'max:80'],
            'responsibilities' => ['nullable', 'string', 'max:2000'],
            'allocation_percent' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'effective_from_utc' => ['required', 'date_format:Y-m-d\TH:i:sP'],
            'status' => ['prohibited'], 'effective_to_utc' => ['prohibited'],
            'project_id' => ['prohibited'],
        ]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
