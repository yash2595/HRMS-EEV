<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\ReportingRelationship;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class EmployeeScopedAuthorization
{
    private const MAX_REPORTING_DEPTH = 32;

    private const MAX_REPORTING_EMPLOYEES = 5000;

    public function __construct(private readonly WorkspaceContext $workspaceContext) {}

    public function hasPermission(User $actor, string $permission): bool
    {
        if ($actor->account_status !== 'active' || $actor->trashed()) {
            return false;
        }

        return $this->workspaceContext->allowsPermission($actor, $permission, 'web', DB::transactionLevel() > 0);
    }

    /**
     * Capability check used by the calendar/policy import service.
     *
     * Capabilities are stored as permission names in the Spatie store, so a
     * capability check is a permission check. This method exists because
     * CalendarAndPolicyImportService calls it; without it every holiday /
     * leave-policy import fatals with "Call to undefined method".
     */
    public function hasCapability(User $actor, string $capability): bool
    {
        return $this->hasPermission($actor, $capability);
    }

    /**
     * Scopes employee records before retrieval. Callers select only scopes expressly
     * permitted by the current business operation; an unknown or unverified scope denies access.
     *
     * @param  list<string>  $scopes  self, direct_reports, indirect_reports, shared_teams, organization
     */
    public function employees(User $actor, string $permission, array $scopes): Builder
    {
        $query = Employee::query()
            ->where('employees.status', 'active')
            ->whereNull('employees.archived_at')
            ->whereNull('employees.employment_ended_at');
        $allowedScopes = ['self', 'direct_reports', 'indirect_reports', 'shared_teams', 'organization'];

        if (! $this->hasPermission($actor, $permission)
            || $scopes === []
            || array_diff($scopes, $allowedScopes) !== []) {
            return $query->whereRaw('1 = 0');
        }

        if (in_array('organization', $scopes, true)) {
            return $scopes === ['organization'] ? $query : $query->whereRaw('1 = 0');
        }

        $actorEmployeeId = $this->activeEmployeeId($actor);
        if ($actorEmployeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        $now = CarbonImmutable::now('UTC');
        $scopeQueries = [];

        if (in_array('self', $scopes, true)) {
            $scopeQueries[] = Employee::query()->select('employees.id')->where('employees.user_id', $actor->getKey());
        }

        if (in_array('direct_reports', $scopes, true)) {
            $scopeQueries[] = $this->activePrimaryReportIds($actorEmployeeId, $now);
        }

        if (in_array('indirect_reports', $scopes, true)) {
            $descendantIds = $this->indirectReportIds($actorEmployeeId, $now);
            if ($descendantIds === null) {
                return $query->whereRaw('1 = 0');
            }
            $scopeQueries[] = Employee::query()->select('employees.id')->whereIn('employees.id', $descendantIds);
        }

        if (in_array('shared_teams', $scopes, true)) {
            $scopeQueries[] = $this->sharedActiveTeamEmployeeIds($actorEmployeeId, $now);
        }

        if ($scopeQueries === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $scoped) use ($scopeQueries): void {
            foreach ($scopeQueries as $index => $scopeQuery) {
                $method = $index === 0 ? 'whereIn' : 'orWhereIn';
                $scoped->{$method}('employees.id', $scopeQuery);
            }
        });
    }

    public function containsEmployee(User $actor, string $permission, int $employeeId, array $scopes): bool
    {
        return $this->employees($actor, $permission, $scopes)->whereKey($employeeId)->exists();
    }

    public function activeEmployeeId(User $actor): ?int
    {
        if ($actor->relationLoaded('employee')) {
            $employee = $actor->getRelation('employee');
            if (! $employee instanceof Employee) {
                return null;
            }

            return $employee->status === 'active'
                && $employee->archived_at === null
                && $employee->employment_ended_at === null
                ? (int) $employee->getKey()
                : null;
        }

        $id = Employee::query()
            ->active()
            ->whereNull('employment_ended_at')
            ->where('user_id', $actor->getKey())
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    private function activePrimaryReportIds(int $managerId, CarbonImmutable $at): Builder
    {
        return ReportingRelationship::query()
            ->join('employees as reportees', 'reportees.id', '=', 'reporting_relationships.employee_id')
            ->where('reporting_relationships.reports_to_employee_id', $managerId)
            ->where('reporting_relationships.relationship_type', 'primary')
            ->whereIn('reporting_relationships.status', ['active', 'scheduled'])
            ->where('reporting_relationships.effective_from', '<=', $at)
            ->where(fn ($query) => $query->whereNull('reporting_relationships.effective_to')->orWhere('reporting_relationships.effective_to', '>', $at))
            ->where('reportees.status', 'active')
            ->whereNull('reportees.archived_at')
            ->whereNull('reportees.employment_ended_at')
            ->select('reporting_relationships.employee_id');
    }

    /** @return list<int>|null Null means the graph was too deep, too large, or cyclic. */
    private function indirectReportIds(int $managerId, CarbonImmutable $at): ?array
    {
        $frontier = [$managerId];
        $visited = [$managerId => true];
        $descendants = [];

        for ($depth = 0; $depth < self::MAX_REPORTING_DEPTH; $depth++) {
            $edges = ReportingRelationship::query()
                ->join('employees as reportees', 'reportees.id', '=', 'reporting_relationships.employee_id')
                ->whereIn('reporting_relationships.reports_to_employee_id', $frontier)
                ->where('reporting_relationships.relationship_type', 'primary')
                ->whereIn('reporting_relationships.status', ['active', 'scheduled'])
                ->where('reporting_relationships.effective_from', '<=', $at)
                ->where(fn ($query) => $query->whereNull('reporting_relationships.effective_to')->orWhere('reporting_relationships.effective_to', '>', $at))
                ->where('reportees.status', 'active')
                ->whereNull('reportees.archived_at')
                ->whereNull('reportees.employment_ended_at')
                ->get(['reporting_relationships.employee_id', 'reporting_relationships.reports_to_employee_id']);

            if ($edges->isEmpty()) {
                return $descendants;
            }

            $next = [];
            foreach ($edges as $edge) {
                $employeeId = (int) $edge->employee_id;
                if (isset($visited[$employeeId])) {
                    return null;
                }

                $visited[$employeeId] = true;
                if ($depth > 0) {
                    $descendants[] = $employeeId;
                }
                $next[] = $employeeId;

                if (count($visited) > self::MAX_REPORTING_EMPLOYEES) {
                    return null;
                }
            }
            $frontier = $next;
        }

        $hasFurtherReports = ReportingRelationship::query()
            ->whereIn('reports_to_employee_id', $frontier)
            ->where('relationship_type', 'primary')
            ->whereIn('status', ['active', 'scheduled'])
            ->where('effective_from', '<=', $at)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $at))
            ->exists();

        return $hasFurtherReports ? null : $descendants;
    }

    private function sharedActiveTeamEmployeeIds(int $employeeId, CarbonImmutable $at): \Illuminate\Database\Query\Builder
    {
        $actorTeams = DB::table('team_members as actor_memberships')
            ->join('teams as actor_teams', 'actor_teams.id', '=', 'actor_memberships.team_id')
            ->where('actor_memberships.employee_id', $employeeId)
            ->whereIn('actor_memberships.status', ['active', 'scheduled'])
            ->where('actor_memberships.effective_from', '<=', $at)
            ->where(fn ($query) => $query->whereNull('actor_memberships.effective_to')->orWhere('actor_memberships.effective_to', '>', $at))
            ->where('actor_teams.status', 'active')
            ->whereNull('actor_teams.deleted_at')
            ->select('actor_memberships.team_id');

        return DB::table('team_members as target_memberships')
            ->join('teams as target_teams', 'target_teams.id', '=', 'target_memberships.team_id')
            ->join('employees as teammates', 'teammates.id', '=', 'target_memberships.employee_id')
            ->whereIn('target_memberships.team_id', $actorTeams)
            ->whereIn('target_memberships.status', ['active', 'scheduled'])
            ->where('target_memberships.effective_from', '<=', $at)
            ->where(fn ($query) => $query->whereNull('target_memberships.effective_to')->orWhere('target_memberships.effective_to', '>', $at))
            ->where('target_teams.status', 'active')
            ->whereNull('target_teams.deleted_at')
            ->where('teammates.status', 'active')
            ->whereNull('teammates.archived_at')
            ->whereNull('teammates.employment_ended_at')
            ->select('target_memberships.employee_id');
    }
}
