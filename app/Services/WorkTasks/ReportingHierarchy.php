<?php

namespace App\Services\WorkTasks;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data-driven reporting hierarchy for work-task rules (2026-12-14).
 *
 * "Chain" of an employee = everyone above them: their team lead(s)
 * (team_lead_assignments for teams they belong to) plus the primary
 * reporting_relationships line walked upwards (TL -> Manager ->
 * Admin/Director...). Nothing is hardcoded to a person or role name
 * except the Admin role, which the spec makes never-declineable.
 *
 * All queries are effective-dated (status active, effective window
 * covering now) and cycle-safe (visited set + depth cap), matching
 * how NotificationPublisher resolves reviewers.
 */
class ReportingHierarchy
{
    private const MAX_DEPTH = 32;

    /**
     * Employee ids above $employeeId, nearest first: team lead(s)
     * first (the day-to-day TL), then the reporting line upwards.
     *
     * @return list<int>
     */
    public function chainAbove(int $employeeId): array
    {
        $chain = [];
        $seen = [$employeeId => true];

        foreach ($this->teamLeadEmployeeIds($employeeId) as $leadId) {
            if (! isset($seen[$leadId])) {
                $seen[$leadId] = true;
                $chain[] = $leadId;
            }
        }

        // Walk the primary line upwards. A node already in the chain
        // (e.g. the TL, added via team leadership) must NOT stop the
        // walk — the Manager above the TL is still in the chain.
        // Only a true cycle (revisiting a node as the current step,
        // or coming back to the employee) stops it.
        $current = $employeeId;
        $walked = [$employeeId => true];
        for ($depth = 0; $depth < self::MAX_DEPTH; $depth++) {
            $managerId = $this->primaryManagerEmployeeId($current);
            if ($managerId === null || isset($walked[$managerId])) {
                break;
            }
            $walked[$managerId] = true;
            if (! isset($seen[$managerId])) {
                $seen[$managerId] = true;
                $chain[] = $managerId;
            }
            $current = $managerId;
        }

        return $chain;
    }

    /** The employee's immediate TL: team lead if any, else primary manager. */
    public function teamLeadEmployeeId(int $employeeId): ?int
    {
        $leads = $this->teamLeadEmployeeIds($employeeId);
        if ($leads !== []) {
            return $leads[0];
        }

        return $this->primaryManagerEmployeeId($employeeId);
    }

    /** @return list<int> */
    public function teamLeadEmployeeIds(int $employeeId): array
    {
        if (! Schema::hasTable('team_members') || ! Schema::hasTable('team_lead_assignments')) {
            return [];
        }
        $at = CarbonImmutable::now('UTC');

        return DB::table('team_members as members')
            ->join('team_lead_assignments as leadership', 'leadership.team_id', '=', 'members.team_id')
            ->where('members.employee_id', $employeeId)
            ->where('members.status', 'active')
            ->where('members.effective_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('members.effective_to')->orWhere('members.effective_to', '>', $at))
            ->where('leadership.status', 'active')
            ->where('leadership.effective_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('leadership.effective_to')->orWhere('leadership.effective_to', '>', $at))
            ->where('leadership.employee_id', '!=', $employeeId)
            ->orderBy('members.team_id')->orderBy('leadership.id')
            ->pluck('leadership.employee_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()->values()->all();
    }

    public function primaryManagerEmployeeId(int $employeeId): ?int
    {
        if (! Schema::hasTable('reporting_relationships')) {
            return null;
        }
        $at = CarbonImmutable::now('UTC');
        $managerId = DB::table('reporting_relationships')
            ->where('employee_id', $employeeId)
            ->where('relationship_type', 'primary')
            ->where('status', 'active')
            ->where('effective_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $at))
            ->orderByDesc('effective_from')->orderByDesc('id')
            ->value('reports_to_employee_id');

        return $managerId === null ? null : (int) $managerId;
    }

    /** True when $candidateEmployeeId sits anywhere above $employeeId. */
    public function isAbove(int $candidateEmployeeId, int $employeeId): bool
    {
        return in_array($candidateEmployeeId, $this->chainAbove($employeeId), true);
    }

    /**
     * True when $candidate is strictly above the employee's TL
     * (Director case): in the chain, but not the TL themselves.
     * An Admin assigner also counts, handled by the caller via role.
     */
    public function isAboveTeamLead(int $candidateEmployeeId, int $employeeId): bool
    {
        $tlId = $this->teamLeadEmployeeId($employeeId);
        if ($tlId === null || $candidateEmployeeId === $tlId) {
            return false;
        }

        return $this->isAbove($candidateEmployeeId, $employeeId);
    }

    /**
     * All employee ids below $employeeId (direct + indirect reports
     * via the primary line, plus members of teams they lead).
     *
     * @return list<int>
     */
    public function subtreeEmployeeIds(int $employeeId): array
    {
        $found = [];
        $frontier = [$employeeId];
        $seen = [$employeeId => true];

        for ($depth = 0; $depth < self::MAX_DEPTH && $frontier !== []; $depth++) {
            $next = [];
            if (Schema::hasTable('reporting_relationships')) {
                $at = CarbonImmutable::now('UTC');
                $reports = DB::table('reporting_relationships')
                    ->whereIn('reports_to_employee_id', $frontier)
                    ->where('relationship_type', 'primary')
                    ->where('status', 'active')
                    ->where('effective_from', '<=', $at)
                    ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $at))
                    ->pluck('employee_id');
                foreach ($reports as $reportId) {
                    $reportId = (int) $reportId;
                    if (! isset($seen[$reportId])) {
                        $seen[$reportId] = true;
                        $found[] = $reportId;
                        $next[] = $reportId;
                    }
                }
            }
            $frontier = $next;
        }

        // Members of teams this employee leads are in their subtree
        // even when the reporting line points elsewhere.
        if (Schema::hasTable('team_members') && Schema::hasTable('team_lead_assignments')) {
            $at = CarbonImmutable::now('UTC');
            $members = DB::table('team_lead_assignments as leadership')
                ->join('team_members as members', 'members.team_id', '=', 'leadership.team_id')
                ->where('leadership.employee_id', $employeeId)
                ->where('leadership.status', 'active')
                ->where('leadership.effective_from', '<=', $at)
                ->where(fn ($q) => $q->whereNull('leadership.effective_to')->orWhere('leadership.effective_to', '>', $at))
                ->where('members.status', 'active')
                ->where('members.effective_from', '<=', $at)
                ->where(fn ($q) => $q->whereNull('members.effective_to')->orWhere('members.effective_to', '>', $at))
                ->pluck('members.employee_id');
            foreach ($members as $memberId) {
                $memberId = (int) $memberId;
                if (! isset($seen[$memberId])) {
                    $seen[$memberId] = true;
                    $found[] = $memberId;
                }
            }
        }

        return $found;
    }

    public function userIdForEmployee(int $employeeId): ?int
    {
        $userId = DB::table('employees')->where('id', $employeeId)->value('user_id');

        return $userId === null ? null : (int) $userId;
    }

    /** @return list<string> role names across all assigned roles (not workspace-scoped) */
    public function roleNamesForEmployee(int $employeeId): array
    {
        $userId = $this->userIdForEmployee($employeeId);
        if ($userId === null) {
            return [];
        }
        $user = User::query()->find($userId);
        if ($user === null) {
            return [];
        }

        return $user->roles()->pluck('roles.name')->map(fn ($name): string => (string) $name)->all();
    }

    public function employeeIsAdmin(int $employeeId): bool
    {
        return in_array('Admin', $this->roleNamesForEmployee($employeeId), true);
    }

    /** @return list<int> user ids of every Admin-role holder with an active employee record */
    public function adminUserIds(): array
    {
        if (! Schema::hasTable('roles')) {
            return [];
        }

        return User::query()
            ->whereHas('roles', fn ($roles) => $roles->where('name', 'Admin'))
            ->whereHas('employee', fn ($employee) => $employee->where('status', 'active')->whereNull('archived_at'))
            ->orderBy('id')->pluck('id')
            ->map(fn ($id): int => (int) $id)->all();
    }
}
