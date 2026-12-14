<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Support\RequestMemo;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Minimal colleague picker for anyone-to-anyone work assignment
 * (gap-fix 2026-12-14).
 *
 * GET /api/v1/colleagues/search?q=&limit=
 *
 * The full employee directory needs employees.directory.view (HR/Admin),
 * which left Employee/TL/Manager workspaces without an all-employee
 * assignee picker. This endpoint is open to any authenticated ACTIVE
 * employee and returns ONLY picker fields — employee_id, name,
 * designation, department, team, is_self. No email, phone, salary,
 * employee number or any other personal/HR data ever leaves here.
 *
 * Self is INCLUDED with is_self=true (assigning work to yourself is a
 * valid anyone-to-anyone case); the picker labels it "(you)".
 * Inactive, archived, employment-ended and inactive-account employees
 * are excluded. An empty q returns the first `limit` colleagues by
 * name so the picker has a base list before typing.
 */
class ColleagueSearchController extends Controller
{
    public function search(Request $request, EmployeeScopedAuthorization $scope): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $actorEmployeeId = $scope->activeEmployeeId($actor);
        abort_if($actorEmployeeId === null || $actor->account_status !== 'active' || $actor->trashed(), 403);

        $data = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:80'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $term = trim((string) ($data['q'] ?? ''));
        $limit = (int) ($data['limit'] ?? 25);

        $query = DB::table('employees')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->leftJoin('designations', 'designations.id', '=', 'employees.designation_id')
            ->leftJoin('departments', 'departments.id', '=', 'designations.department_id')
            ->where('employees.status', 'active')
            ->whereNull('employees.archived_at')
            ->whereNull('employees.employment_ended_at')
            ->where('users.account_status', 'active')
            ->whereNull('users.deleted_at');

        if ($term !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
            $query->where('users.name', 'like', '%'.$escaped.'%');
        }

        $query->select([
            'employees.id as employee_id',
            'users.name as name',
            'designations.name as designation',
            'departments.name as department',
        ]);
        if (RequestMemo::hasTable('team_members') && RequestMemo::hasTable('teams')) {
            $at = CarbonImmutable::now('UTC');
            // Current active team (first by name when several), as a
            // correlated subquery so multi-team employees never duplicate.
            $query->selectSub(
                DB::table('team_members')
                    ->join('teams', 'teams.id', '=', 'team_members.team_id')
                    ->whereColumn('team_members.employee_id', 'employees.id')
                    ->where('team_members.status', 'active')
                    ->where('team_members.effective_from', '<=', $at)
                    ->where(fn ($q) => $q->whereNull('team_members.effective_to')
                        ->orWhere('team_members.effective_to', '>', $at))
                    ->where('teams.status', 'active')->whereNull('teams.deleted_at')
                    ->orderBy('teams.name')->limit(1)
                    ->select('teams.name'),
                'team',
            );
        }

        $rows = $query->orderBy('users.name')->orderBy('employees.id')
            ->limit($limit)->get();

        return response()->json([
            'data' => $rows->map(static fn (object $row): array => [
                'employee_id' => (int) $row->employee_id,
                'name' => $row->name,
                'designation' => $row->designation ?? null,
                'department' => $row->department ?? null,
                'team' => $row->team ?? null,
                'is_self' => (int) $row->employee_id === $actorEmployeeId,
            ])->all(),
            'meta' => ['count' => $rows->count(), 'limit' => $limit],
        ])->header('Cache-Control', 'private, no-store');
    }
}
