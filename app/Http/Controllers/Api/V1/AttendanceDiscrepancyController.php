<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Attendance\AttendanceAuthorization;
use App\Services\Employees\EmployeeScopedAuthorization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AttendanceDiscrepancyController extends Controller
{
    public function index(Request $request, EmployeeScopedAuthorization $scope, AttendanceAuthorization $attendance): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'department_id' => ['sometimes', 'integer', 'min:1'],
            'type' => ['sometimes', 'string', 'max:64', 'regex:/^[A-Za-z0-9_]+$/'],
            'status' => ['sometimes', Rule::in(['open', 'under_review', 'acknowledged', 'resolved', 'waived'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        abort_if(CarbonImmutable::parse($filters['from'])->diffInDays(CarbonImmutable::parse($filters['to'])) > 366, 422);

        $employees = $this->scopedEmployees($actor, $scope, $attendance);
        if (isset($filters['employee_id'])) {
            $employees->whereKey((int) $filters['employee_id']);
        }
        if (isset($filters['department_id'])) {
            $employees->whereHas('designation', fn ($query) => $query->where('department_id', $filters['department_id']));
        }

        $page = DB::table('attendance_exceptions as exceptions')
            ->join('attendance_days as days', 'days.id', '=', 'exceptions.attendance_day_id')
            ->join('attendance_reconciliations as reconciliations', function ($join): void {
                $join->on('reconciliations.id', '=', 'exceptions.attendance_reconciliation_id')
                    ->on('reconciliations.employee_id', '=', 'exceptions.employee_id');
            })
            ->join('employees as alert_employees', 'alert_employees.id', '=', 'exceptions.employee_id')
            ->leftJoin('users as alert_users', 'alert_users.id', '=', 'alert_employees.user_id')
            ->whereIn('exceptions.employee_id', $employees->select('employees.id'))
            ->whereBetween('days.work_date', [$filters['from'], $filters['to']])
            ->when(isset($filters['type']), fn ($query) => $query->where('exceptions.exception_code', $filters['type']))
            ->when(isset($filters['status']), fn ($query) => $query->where('exceptions.status', $filters['status'] === 'acknowledged' ? 'under_review' : $filters['status']))
            ->select('exceptions.id', 'exceptions.employee_id', 'alert_users.name as employee_name', 'exceptions.attendance_day_id', 'days.work_date',
                'exceptions.exception_code', 'exceptions.source', 'exceptions.severity', 'exceptions.status', 'exceptions.assigned_to_user_id',
                'exceptions.raised_at_utc', 'exceptions.resolved_at_utc', 'reconciliations.biometric_status',
                'reconciliations.system_session_status', 'reconciliations.tcr_status', 'reconciliations.result_status',
                'reconciliations.final_status', 'reconciliations.reconciled_at_utc')
            ->selectRaw('COALESCE(reconciliations.system_status, reconciliations.result_status) AS system_status')
            ->orderByDesc('days.work_date')->orderByDesc('exceptions.id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        $isHrReviewer = $scope->hasPermission($actor, 'attendance.reconciliation.review');
        $items = collect($page->items())->map(function (object $item) use ($isHrReviewer): object {
            $item->workflow_status = $item->status === 'under_review' ? 'acknowledged' : $item->status;
            if (! $isHrReviewer) {
                unset($item->assigned_to_user_id, $item->final_status);
            }

            return $item;
        });

        return response()->json(['data' => $items, 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
            'from' => $filters['from'], 'to' => $filters['to'],
        ]])->header('Cache-Control', 'private, no-store');
    }

    private function scopedEmployees(User $actor, EmployeeScopedAuthorization $scope,
        AttendanceAuthorization $attendance): Builder
    {
        if ($scope->hasPermission($actor, 'attendance.history.view.all')) {
            return $scope->employees($actor, 'attendance.history.view.all', ['organization']);
        }
        if ($scope->hasPermission($actor, 'attendance.history.view.department')) {
            return $scope->employees($actor, 'attendance.history.view.department', ['self', 'direct_reports', 'indirect_reports']);
        }
        if ($scope->hasPermission($actor, 'attendance.history.view.team')) {
            return $attendance->viewableEmployees($actor);
        }

        abort(403);
    }
}
