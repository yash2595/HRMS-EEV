<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Attendance\AdminAttendanceVisibilityService;
use App\Services\Attendance\MissingAttendanceReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminAttendanceController extends Controller
{
    public function records(Request $request, AdminAttendanceVisibilityService $service): JsonResponse|StreamedResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->can('attendance.history.view.all'), 403);

        $filters = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'department_id' => ['sometimes', 'integer', 'min:1'],
            'project_id' => ['sometimes', 'integer', 'min:1'],
            'manager_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'string', 'in:Present,Absent,On Leave,WFH,On Duty,Half-day,Holiday,Weekend'],
            'work_mode' => ['sometimes', 'string', 'in:office,remote,field'],
            'search' => ['sometimes', 'string', 'max:100'],
            'sort_by' => ['sometimes', 'string', 'in:work_date,employee_name,employee_number,status,department'],
            'sort_dir' => ['sometimes', 'string', 'in:asc,desc'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'format' => ['sometimes', 'string', 'in:json,csv'],
        ]);

        if (($filters['format'] ?? 'json') === 'csv') {
            return $service->exportRecordsCsv($actor, $request, $filters);
        }

        $result = $service->records($actor, $request, $filters);

        return response()->json([
            'data' => $result['items'],
            'summary' => $result['summary'],
            'meta' => $result['meta'],
        ]);
    }

    public function reconciliation(Request $request, AdminAttendanceVisibilityService $service): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->can('attendance.history.view.all'), 403);

        $filters = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'department_id' => ['sometimes', 'integer', 'min:1'],
            'search' => ['sometimes', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $result = $service->reconciliation($actor, $request, $filters);

        return response()->json([
            'data' => $result['items'],
            'summary' => $result['summary'],
            'meta' => $result['meta'],
        ]);
    }

    public function loginLogout(Request $request, AdminAttendanceVisibilityService $service): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->can('attendance.history.view.all'), 403);

        $filters = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'department_id' => ['sometimes', 'integer', 'min:1'],
            'work_mode' => ['sometimes', 'string', 'in:office,remote,field'],
            'search' => ['sometimes', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $result = $service->loginLogout($actor, $request, $filters);

        return response()->json([
            'data' => $result['items'],
            'meta' => $result['meta'],
        ]);
    }

    public function exceptionsAndTcr(Request $request, AdminAttendanceVisibilityService $service): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->can('attendance.history.view.all') || $actor->can('attendance.discrepancies.view.all'), 403);

        $filters = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'string', 'in:open,under_review,resolved,waived'],
        ]);

        return response()->json(['data' => $service->exceptionsAndTcr($actor, $request, $filters)]);
    }

    public function overrides(Request $request, AdminAttendanceVisibilityService $service): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->can('attendance.history.view.all'), 403);

        $filters = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $result = $service->overrides($actor, $request, $filters);

        return response()->json([
            'data' => $result['items'],
            'meta' => $result['meta'],
        ]);
    }

    public function overrideFinalStatus(Request $request, string $day, AdminAttendanceVisibilityService $service): JsonResponse
    {
        $actor = $this->actor($request);
        $data = $request->validate([
            'final_status' => ['required', 'string', 'in:Present,Absent,On Leave,WFH,On Duty,Half-day,Holiday,Weekend'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        return response()->json([
            'data' => $service->overrideFinalStatus($actor, $request, (int) $day, $data['final_status'], $data['reason']),
        ]);
    }

    public function resolveException(Request $request, string $exception, AdminAttendanceVisibilityService $service): JsonResponse
    {
        $actor = $this->actor($request);
        $data = $request->validate([
            'status' => ['required', 'string', 'in:under_review,resolved,waived'],
            'notes' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        return response()->json([
            'data' => $service->resolveException($actor, $request, (int) $exception, $data['status'], $data['notes']),
        ]);
    }

    public function employeeProfile(Request $request, string $employee, AdminAttendanceVisibilityService $service): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->can('attendance.history.view.all'), 403);

        $now = now((string) config('app.business_timezone', 'Asia/Kolkata'));
        $filters = $request->validate([
            'year' => ['sometimes', 'integer', 'min:2020', 'max:2100'],
            'month' => ['sometimes', 'integer', 'min:1', 'max:12'],
        ]);

        return response()->json([
            'data' => $service->employeeProfile(
                $actor,
                $request,
                (int) $employee,
                (int) ($filters['year'] ?? $now->year),
                (int) ($filters['month'] ?? $now->month),
            ),
        ]);
    }

    /**
     * Dedicated missing login/logout/TCR report. Hierarchy-scoped in the
     * service (Admin/HR org-wide, Manager subtree, TL team) — no
     * view.all gate here or Manager/TL could never reach their scope.
     */
    public function missingReport(Request $request, MissingAttendanceReportService $service): JsonResponse|StreamedResponse|Response
    {
        $actor = $this->actor($request);

        $filters = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'issue' => ['sometimes', 'string', 'in:missing_clock_in,missing_clock_out,missing_tcr'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'format' => ['sometimes', 'string', 'in:json,csv,xlsx'],
        ]);

        if (($filters['format'] ?? 'json') === 'csv') {
            return $service->exportCsv($actor, $request, $filters);
        }
        if (($filters['format'] ?? 'json') === 'xlsx') {
            return response($service->exportXlsx($actor, $request, $filters), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="missing-login-logout-report.xlsx"',
            ]);
        }

        $result = $service->report($actor, $request, $filters);

        return response()->json([
            'data' => $result['items'],
            'summary' => $result['summary'],
            'meta' => $result['meta'],
        ]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
