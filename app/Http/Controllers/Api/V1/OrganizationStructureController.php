<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\ReportingRelationship;
use App\Models\Team;
use App\Models\TeamLeadAssignment;
use App\Models\TeamMember;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\OrganizationChartService;
use App\Services\Employees\ReportingRelationshipService;
use App\Services\Employees\TeamLeadershipService;
use App\Services\Employees\TeamMembershipService;
use App\Support\VersionedCache;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class OrganizationStructureController extends Controller
{
    public function teamMembers(Request $request, string $team): JsonResponse
    {
        $team = (int) $team;
        $teamRecord = Team::query()->where('status', 'active')->whereKey($team)->first();
        if ($teamRecord === null || ! Gate::forUser($this->actor($request))->allows('viewMembers', $teamRecord)) {
            abort(404);
        }

        $filters = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $now = CarbonImmutable::now('UTC');
        $page = $this->effectiveMembershipQuery($teamRecord->getKey(), $now)
            ->orderBy('memberships.employee_id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return response()->json([
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function currentTeamLeader(Request $request, string $team): JsonResponse
    {
        $teamRecord = Team::query()->where('status', 'active')->whereKey((int) $team)->firstOrFail();
        $actor = $this->actor($request);
        abort_unless(Gate::forUser($actor)->allows('viewLeadership', $teamRecord), 404);

        $assignments = TeamLeadAssignment::query()
            ->effectiveAt(CarbonImmutable::now('UTC'))
            ->where('team_id', $teamRecord->getKey())
            ->limit(2)
            ->get([
                'id', 'team_id', 'employee_id', 'assigned_by_user_id', 'status', 'effective_from', 'effective_to',
                'terminated_by_user_id', 'termination_recorded_at', 'termination_reason',
                'cancelled_by_user_id', 'cancelled_at', 'cancellation_reason',
            ]);

        if ($assignments->count() > 1) {
            abort(409, 'Conflicting team leadership records require administrator review.');
        }

        return response()->json(['data' => $assignments->first() === null ? null : $this->leadershipData($assignments->first())]);
    }

    public function teamLeadershipHistory(Request $request, string $team): JsonResponse
    {
        $teamRecord = Team::withTrashed()->whereKey((int) $team)->firstOrFail();
        $actor = $this->actor($request);
        abort_unless(Gate::forUser($actor)->allows('viewLeadership', $teamRecord), 404);
        $filters = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        $page = TeamLeadAssignment::query()
            ->where('team_id', $teamRecord->getKey())
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 50), [
                'id', 'team_id', 'employee_id', 'assigned_by_user_id', 'status', 'effective_from', 'effective_to',
                'terminated_by_user_id', 'termination_recorded_at', 'termination_reason',
                'cancelled_by_user_id', 'cancelled_at', 'cancellation_reason',
            ]);

        return response()->json([
            'data' => array_map(fn (TeamLeadAssignment $assignment): array => $this->leadershipData($assignment), $page->items()),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function assignTeamLeader(Request $request, string $team, TeamLeadershipService $leaders): JsonResponse
    {
        $actor = $this->actor($request);
        $teamRecord = Team::query()->where('status', 'active')->whereKey((int) $team)->firstOrFail();
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'],
            'effective_from' => ['sometimes', 'required', 'date', 'regex:/T.*(?:Z|[+-][0-9]{2}:[0-9]{2})$/i'],
            'effective_to' => ['sometimes', 'nullable', 'date', 'regex:/T.*(?:Z|[+-][0-9]{2}:[0-9]{2})$/i'],
        ]);
        $employee = Employee::query()->whereKey((int) $data['employee_id'])->firstOrFail();
        abort_unless(Gate::forUser($actor)->allows('assignLeadership', [$teamRecord, $employee]), 404);

        $authorize = function (Team $lockedTeam, Employee $lockedEmployee) use ($actor): void {
            abort_unless(Gate::forUser($actor)->allows('assignLeadership', [$lockedTeam, $lockedEmployee]), 404);
        };
        $assignment = $leaders->assign(
            (int) $teamRecord->getKey(),
            (int) $employee->getKey(),
            isset($data['effective_from']) ? CarbonImmutable::parse($data['effective_from'])->utc() : CarbonImmutable::now('UTC'),
            isset($data['effective_to']) ? CarbonImmutable::parse($data['effective_to'])->utc() : null,
            $authorize,
            $actor,
        );

        return response()->json(['data' => $this->leadershipData($assignment)], 201);
    }

    public function removeTeamLeader(Request $request, string $team, string $assignment, TeamLeadershipService $leaders): JsonResponse
    {
        $actor = $this->actor($request);
        $teamId = (int) $team;
        $teamRecord = Team::withTrashed()->whereKey($teamId)->firstOrFail();
        $assignmentRecord = TeamLeadAssignment::query()
            ->where('team_id', $teamId)
            ->whereKey((int) $assignment)
            ->firstOrFail();
        $employee = Employee::query()->whereKey($assignmentRecord->employee_id)->firstOrFail();
        abort_unless(Gate::forUser($actor)->allows('removeLeadership', [$teamRecord, $employee]), 404);
        $data = $request->validate([
            'effective_at' => ['sometimes', 'nullable', 'date', 'regex:/T.*(?:Z|[+-][0-9]{2}:[0-9]{2})$/i'],
        ]);

        $authorize = function (Team $lockedTeam, Employee $lockedEmployee) use ($actor): void {
            abort_unless(Gate::forUser($actor)->allows('removeLeadership', [$lockedTeam, $lockedEmployee]), 404);
        };
        $record = $leaders->remove(
            $teamId,
            (int) $assignmentRecord->getKey(),
            isset($data['effective_at']) ? CarbonImmutable::parse($data['effective_at'])->utc() : null,
            $authorize,
            $actor,
        );

        return response()->json(['data' => $this->leadershipData($record)]);
    }

    public function assignTeamMember(Request $request, string $team, TeamMembershipService $memberships): JsonResponse
    {
        $team = (int) $team;
        $actor = $this->actor($request);
        Gate::forUser($actor)->authorize('manageAny', TeamMember::class);
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'],
            'membership_type' => ['required', Rule::in(['primary', 'secondary'])],
            'effective_from' => ['required', 'date', 'regex:/T.*(?:Z|[+-][0-9]{2}:[0-9]{2})$/i'],
            'effective_to' => ['sometimes', 'nullable', 'date', 'regex:/T.*(?:Z|[+-][0-9]{2}:[0-9]{2})$/i'],
        ]);

        $authorize = function (Employee $employee, Team $teamRecord) use ($actor): void {
            abort_unless(Gate::forUser($actor)->allows('assign', [TeamMember::class, $employee, $teamRecord]), 404);
        };
        $record = $memberships->assign(
            (int) $data['employee_id'],
            $team,
            $data['membership_type'],
            CarbonImmutable::parse($data['effective_from'])->utc(),
            isset($data['effective_to']) ? CarbonImmutable::parse($data['effective_to'])->utc() : null,
            $authorize,
            $actor,
        );

        return response()->json(['data' => $this->membershipData($record)], 201);
    }

    public function transferTeamMember(Request $request, string $employee, TeamMembershipService $memberships): JsonResponse
    {
        $employee = (int) $employee;
        $actor = $this->actor($request);
        Gate::forUser($actor)->authorize('manageAny', TeamMember::class);
        $data = $request->validate([
            'team_id' => ['required', 'integer', 'min:1'],
            'effective_from' => ['required', 'date', 'regex:/T.*(?:Z|[+-][0-9]{2}:[0-9]{2})$/i'],
        ]);
        $authorize = function (Employee $target, Team $teamRecord) use ($actor): void {
            abort_unless(Gate::forUser($actor)->allows('assign', [TeamMember::class, $target, $teamRecord]), 404);
        };

        $record = $memberships->assign(
            $employee,
            (int) $data['team_id'],
            'primary',
            CarbonImmutable::parse($data['effective_from'])->utc(),
            null,
            $authorize,
            $actor,
        );

        return response()->json(['data' => $this->membershipData($record)], 201);
    }

    public function teamHistory(Request $request, string $employee, EmployeeScopedAuthorization $scope): JsonResponse
    {
        $employee = (int) $employee;
        $actor = $this->actor($request);
        $target = $this->scopedEmployee($actor, $employee, $scope, 'team');
        Gate::forUser($actor)->authorize('viewHistory', [TeamMember::class, $target]);

        $page = DB::table('team_members as memberships')
            ->join('teams', 'teams.id', '=', 'memberships.team_id')
            ->where('memberships.employee_id', $target->getKey())
            ->orderByDesc('memberships.effective_from')
            ->orderByDesc('memberships.id')
            ->paginate(100, [
                'memberships.id', 'memberships.team_id', 'teams.code as team_code', 'teams.name as team_name',
                'memberships.membership_type', 'memberships.status', 'memberships.effective_from', 'memberships.effective_to',
            ]);

        return response()->json([
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function assignReportingRelationship(Request $request, ReportingRelationshipService $relationships): JsonResponse
    {
        $actor = $this->actor($request);
        Gate::forUser($actor)->authorize('manageAny', ReportingRelationship::class);
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'],
            'reports_to_employee_id' => ['required', 'integer', 'min:1', 'different:employee_id'],
            'relationship_type' => ['required', Rule::in(['primary', 'matrix', 'functional'])],
            'effective_from' => ['required', 'date', 'regex:/T.*(?:Z|[+-][0-9]{2}:[0-9]{2})$/i'],
            'effective_to' => ['sometimes', 'nullable', 'date', 'regex:/T.*(?:Z|[+-][0-9]{2}:[0-9]{2})$/i'],
        ]);

        $authorize = function (Employee $employee, Employee $manager) use ($actor): void {
            abort_unless(Gate::forUser($actor)->allows('assign', [ReportingRelationship::class, $employee, $manager]), 404);
        };
        $record = $relationships->assign(
            (int) $data['employee_id'],
            (int) $data['reports_to_employee_id'],
            $data['relationship_type'],
            CarbonImmutable::parse($data['effective_from'])->utc(),
            isset($data['effective_to']) ? CarbonImmutable::parse($data['effective_to'])->utc() : null,
            $authorize,
            $actor,
        );
        VersionedCache::bump('chart_ver');

        return response()->json(['data' => $this->reportingData($record)], 201);
    }

    public function reportingHistory(Request $request, string $employee, EmployeeScopedAuthorization $scope): JsonResponse
    {
        $employee = (int) $employee;
        $actor = $this->actor($request);
        $target = $this->scopedEmployee($actor, $employee, $scope, 'reporting');
        Gate::forUser($actor)->authorize('viewHistory', [ReportingRelationship::class, $target]);

        $page = ReportingRelationship::query()
            ->where('employee_id', $target->getKey())
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->paginate(100, ['id', 'employee_id', 'reports_to_employee_id', 'relationship_type', 'status', 'effective_from', 'effective_to']);

        return response()->json([
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function organizationChart(Request $request, OrganizationChartService $chart): JsonResponse
    {
        Gate::forUser($this->actor($request))->authorize('viewOrganizationChart', Employee::class);
        $filters = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return response()->json($chart->page($this->actor($request), (int) ($filters['per_page'] ?? 50)));
    }

    private function scopedEmployee(User $actor, int $employeeId, EmployeeScopedAuthorization $scope, string $kind): Employee
    {
        if ($kind === 'team') {
            $organizationPermission = 'organization.structure.view';
            $scopedPermission = 'employees.team-members.view';
        } else {
            $organizationPermission = 'organization.reporting.view';
            $scopedPermission = 'employees.reporting.view';
        }

        if ($scope->hasPermission($actor, $organizationPermission)) {
            $query = $scope->employees($actor, $organizationPermission, ['organization']);
        } elseif ($scope->hasPermission($actor, $scopedPermission)) {
            $query = $scope->employees($actor, $scopedPermission, ['self', 'direct_reports', 'indirect_reports']);
        } else {
            abort(404);
        }

        return $query->whereKey($employeeId)->firstOrFail();
    }

    private function effectiveMembershipQuery(int $teamId, CarbonImmutable $at): Builder
    {
        return DB::table('team_members as memberships')
            ->join('employees', 'employees.id', '=', 'memberships.employee_id')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->where('memberships.team_id', $teamId)
            ->whereIn('memberships.status', ['active', 'scheduled'])
            ->where('memberships.effective_from', '<=', $at)
            ->where(fn ($query) => $query->whereNull('memberships.effective_to')->orWhere('memberships.effective_to', '>', $at))
            ->where('employees.status', 'active')
            ->whereNull('employees.archived_at')
            ->whereNull('employees.employment_ended_at')
            ->select([
                'memberships.id', 'memberships.employee_id', 'users.name as employee_name',
                'employees.employee_number', 'memberships.team_id', 'memberships.membership_type',
                'memberships.status', 'memberships.effective_from', 'memberships.effective_to',
            ]);
    }

    /** @return array<string, mixed> */
    private function membershipData(TeamMember $record): array
    {
        return $record->only(['id', 'employee_id', 'team_id', 'membership_type', 'status', 'effective_from', 'effective_to']);
    }

    /** @return array<string, mixed> */
    private function reportingData(ReportingRelationship $record): array
    {
        return $record->only(['id', 'employee_id', 'reports_to_employee_id', 'relationship_type', 'status', 'effective_from', 'effective_to']);
    }

    /** @return array<string, mixed> */
    private function leadershipData(TeamLeadAssignment $record): array
    {
        $record->loadMissing('employee.user');

        return $record->only([
            'id', 'team_id', 'employee_id', 'assigned_by_user_id', 'status', 'effective_from', 'effective_to',
            'terminated_by_user_id', 'termination_recorded_at', 'termination_reason',
            'cancelled_by_user_id', 'cancelled_at', 'cancellation_reason',
        ]) + [
            'employee_name' => $record->employee?->user?->name,
            'employee_number' => $record->employee?->employee_number,
        ];
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
