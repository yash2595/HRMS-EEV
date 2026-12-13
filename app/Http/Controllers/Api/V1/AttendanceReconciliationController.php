<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Attendance\AttendanceReconciliationService;
use App\Services\Attendance\AttendanceReconciliationReviewService;
use App\Services\Employees\EmployeeScopedAuthorization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AttendanceReconciliationController extends Controller
{
    public function index(Request $request, EmployeeScopedAuthorization $scope): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        abort_unless($scope->hasPermission($actor, 'attendance.reconciliation.review'), 403);
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', Rule::in(['verified', 'exception', 'tcr_pending', 'review_required'])],
            'final_status' => ['sometimes', Rule::in(['verified', 'exception', 'tcr_pending', 'review_required'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        abort_if(CarbonImmutable::parse($filters['from'])->diffInDays(CarbonImmutable::parse($filters['to'])) > 366, 422);
        $employees = $scope->employees($actor, 'attendance.reconciliation.review', ['organization']);
        $employeeIds = $employees->select('employees.id');
        $query = DB::table('attendance_days as days')
            ->leftJoin('attendance_reconciliations as reconciliations', function ($join): void {
                $join->on('reconciliations.attendance_day_id', '=', 'days.id')
                    ->on('reconciliations.employee_id', '=', 'days.employee_id');
            })
            ->join('employees', 'employees.id', '=', 'days.employee_id')
            ->leftJoin('users', 'users.id', '=', 'employees.user_id')
            ->whereIn('days.employee_id', $employeeIds)
            ->whereBetween('days.work_date', [$filters['from'], $filters['to']])
            ->when(isset($filters['employee_id']), fn (Builder $q) => $q->where('days.employee_id', $filters['employee_id']))
            ->when(isset($filters['status']), fn (Builder $q) => $q->whereRaw('COALESCE(reconciliations.system_status, reconciliations.result_status) = ?', [$filters['status']]))
            ->when(isset($filters['final_status']), fn (Builder $q) => $q->where('reconciliations.final_status', $filters['final_status']))
            ->select('reconciliations.id', 'days.id as attendance_day_id', 'days.employee_id', 'users.name as employee_name', 'days.work_date',
                'reconciliations.biometric_status', 'reconciliations.system_session_status', 'reconciliations.tcr_status',
                'reconciliations.result_status', 'reconciliations.final_status', 'reconciliations.final_reason',
                'reconciliations.context_flags', 'reconciliations.finalized_by_user_id', 'reconciliations.finalized_at_utc', 'reconciliations.locked_at_utc',
                'reconciliations.decision_version', 'reconciliations.rules_version', 'reconciliations.reconciled_at_utc')
            ->selectRaw('COALESCE(reconciliations.system_status, reconciliations.result_status) AS system_status')
            ->selectSub(DB::table('attendance_exceptions as alerts')->selectRaw('COUNT(*)')
                ->whereColumn('alerts.attendance_reconciliation_id', 'reconciliations.id')
                ->whereIn('alerts.status', ['open', 'under_review']), 'open_alert_count')
            ->orderByDesc('days.work_date')->orderByDesc('reconciliations.id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return response()->json(['data' => $query->items(), 'meta' => [
            'current_page' => $query->currentPage(), 'per_page' => $query->perPage(), 'total' => $query->total(),
            'from' => $filters['from'], 'to' => $filters['to'],
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $day, AttendanceReconciliationService $reconciliations): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return response()->json(['data' => $reconciliations->reconcile($user, (int) $day)]);
    }

    public function rules(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        abort_unless(app(EmployeeScopedAuthorization::class)->hasPermission($actor, 'attendance.reconciliation.review'), 403);
        $active = DB::table('attendance_reconciliation_rule_sets')->where('status', 'active')->orderByDesc('version')->first();

        return response()->json(['data' => $active === null ? null : [
            'version' => (int) $active->version, 'rules' => json_decode($active->rules, true, 512, JSON_THROW_ON_ERROR),
            'tcr_late_grace_minutes' => (int) $active->tcr_late_grace_minutes,
            'published_at_utc' => $active->published_at_utc,
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function ruleHistory(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        abort_unless(app(EmployeeScopedAuthorization::class)->hasPermission($actor, 'attendance.reconciliation.review'), 403);
        $versions = DB::table('attendance_reconciliation_rule_sets')->orderByDesc('version')
            ->limit(50)->get(['version', 'rules', 'tcr_late_grace_minutes', 'status', 'published_by_user_id', 'published_at_utc'])
            ->map(function (object $version): object {
                $version->rules = json_decode($version->rules, true);

                return $version;
            });

        return response()->json(['data' => $versions])->header('Cache-Control', 'private, no-store');
    }

    public function publishRules(Request $request, AttendanceReconciliationReviewService $reviews): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $data = $request->validate([
            'rules' => ['required', 'array', 'size:8'],
            'tcr_late_grace_minutes' => ['sometimes', 'integer', 'min:0', 'max:1440'],
        ]);

        return response()->json(['data' => $reviews->publishRules($actor, $data['rules'],
            isset($data['tcr_late_grace_minutes']) ? (int) $data['tcr_late_grace_minutes'] : null)], 201);
    }

    public function decide(Request $request, string $reconciliation, AttendanceReconciliationReviewService $reviews): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $data = $request->validate([
            'final_status' => ['required', Rule::in(['verified', 'exception', 'tcr_pending', 'review_required'])],
            'reason' => ['nullable', 'string', 'max:1000'],
            'expected_version' => ['required', 'integer', 'min:0', 'max:65534'],
        ]);

        return response()->json(['data' => $reviews->decide($actor, (int) $reconciliation,
            $data['final_status'], $data['reason'] ?? null, (int) $data['expected_version'])]);
    }

    public function unlock(Request $request, string $reconciliation, AttendanceReconciliationReviewService $reviews): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'expected_version' => ['required', 'integer', 'min:0', 'max:65534'],
        ]);

        return response()->json(['data' => $reviews->unlock($actor, (int) $reconciliation,
            $data['reason'], (int) $data['expected_version'])]);
    }

    public function acknowledge(Request $request, string $exception, AttendanceReconciliationReviewService $reviews): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return response()->json(['data' => $reviews->acknowledgeException($actor, (int) $exception)]);
    }

    public function resolve(Request $request, string $exception, AttendanceReconciliationReviewService $reviews): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);

        return response()->json(['data' => $reviews->resolveException($actor, (int) $exception, $data['reason'])]);
    }
}
