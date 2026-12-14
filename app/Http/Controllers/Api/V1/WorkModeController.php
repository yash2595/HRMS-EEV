<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\RequestMemo;

use App\Http\Controllers\Controller;
use App\Models\AttendanceWorkModeInterval;
use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\ReportExportService;
use App\Services\Attendance\WeeklyProductivityScore;
use App\Services\Attendance\WorkModeService;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WorkModeController extends Controller
{
    public function current(Request $request, string $session, WorkModeService $modes): JsonResponse
    {
        $interval = $modes->current($this->actor($request), (int) $session);

        return response()->json(['data' => $interval === null ? null : $this->payload($interval)]);
    }

    public function switch(Request $request, string $session, WorkModeService $modes): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', 'in:SYSTEM_WORK,NON_SYSTEM_WORK'],
            'non_system_category' => ['required_if:mode,NON_SYSTEM_WORK', 'prohibited_if:mode,SYSTEM_WORK', 'string', 'max:64'],
            'description' => ['required_if:mode,NON_SYSTEM_WORK', 'prohibited_if:mode,SYSTEM_WORK', 'string', 'min:3', 'max:500'],
            'started_at_utc' => ['prohibited'],
            'ended_at_utc' => ['prohibited'],
            'employee_id' => ['prohibited'],
        ]);
        $actor = $this->actor($request);
        $interval = $modes->switch($actor, (int) $session, $data, $request);

        return response()->json(['data' => $this->payload($interval)], 201);
    }

    public function ownHistory(Request $request, WorkModeService $modes): JsonResponse
    {
        $actor = $this->actor($request);
        $employee = Employee::query()->where('user_id', $actor->getKey())->firstOrFail();

        return $this->page($modes->history($actor, (int) $employee->getKey(), $this->sessionFilter($request), $this->perPage($request)));
    }

    public function employeeHistory(Request $request, string $employee, WorkModeService $modes): JsonResponse
    {
        return $this->page($modes->history($this->actor($request), (int) $employee, $this->sessionFilter($request), $this->perPage($request)));
    }

    public function ownSummary(Request $request, string $date, WorkModeService $modes): JsonResponse
    {
        $this->validateDate($request, $date);
        $actor = $this->actor($request);
        $employee = Employee::query()->where('user_id', $actor->getKey())->firstOrFail();

        return response()->json(['data' => $modes->dailySummary($actor, (int) $employee->getKey(), $date)]);
    }

    public function employeeSummary(Request $request, string $employee, string $date, WorkModeService $modes): JsonResponse
    {
        $this->validateDate($request, $date);

        return response()->json(['data' => $modes->dailySummary($this->actor($request), (int) $employee, $date)]);
    }

    /**
     * Weekly productivity SCORE (spec-gaps G1, PDF §3 + §9): a single 0–100
     * score per employee for one Mon–Sun week, derived from the PDF's own
     * daily productivity % — weighted mean of daily % by worked seconds,
     * i.e. round(100 * Σactive / Σ(active+idle)). Not a KPI.
     */
    public function ownWeeklyScore(Request $request, WeeklyProductivityScore $scores): JsonResponse
    {
        $actor = $this->actor($request);
        $employee = Employee::query()->where('user_id', $actor->getKey())->firstOrFail();
        $data = $request->validate(['week_start' => ['sometimes', 'date_format:Y-m-d']]);

        return response()->json(['data' => $scores->forEmployee($actor, (int) $employee->getKey(), $data['week_start'] ?? null)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function employeeWeeklyScore(Request $request, string $employee, WeeklyProductivityScore $scores): JsonResponse
    {
        $data = $request->validate(['week_start' => ['sometimes', 'date_format:Y-m-d']]);

        return response()->json(['data' => $scores->forEmployee($this->actor($request), (int) $employee, $data['week_start'] ?? null)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function ownActivityReport(Request $request, WorkModeService $modes): JsonResponse
    {
        $actor = $this->actor($request);
        $employee = Employee::query()->where('user_id', $actor->getKey())->firstOrFail();
        [$from, $to, $perPage] = $this->reportFilters($request);

        return $this->activityPage($modes->activityReport($actor, (int) $employee->getKey(), $from, $to, $perPage));
    }

    public function employeeActivityReport(Request $request, string $employee, WorkModeService $modes): JsonResponse
    {
        [$from, $to, $perPage] = $this->reportFilters($request);

        return $this->activityPage($modes->activityReport($this->actor($request), (int) $employee, $from, $to, $perPage));
    }

    public function employeeActivityExport(Request $request, string $employee, WorkModeService $modes, ReportExportService $exports): StreamedResponse|Response
    {
        [$from, $to] = $this->reportFilters($request, 31);
        $format = $request->validate(['format' => ['sometimes', 'string', 'in:csv,xlsx,pdf']])['format'] ?? 'csv';
        $page = $modes->activityReport($this->actor($request), (int) $employee, $from, $to, 31);
        if ($page->total() > 31) {
            throw ValidationException::withMessages(['to' => 'Export is limited to 31 attendance days.']);
        }

        $headers = ['work_date', 'gross_recorded_seconds', 'net_recorded_seconds', 'break_seconds', 'system_active_seconds', 'system_idle_seconds', 'declared_non_system_seconds', 'unknown_or_unverified_seconds', 'recorded_outside_schedule_seconds', 'approved_overtime_seconds', 'work_summary_status'];
        $rows = [];
        foreach ($page->items() as $row) {
            $activity = $row['activity'];
            $rows[] = [
                $row['work_date'], $activity['gross_recorded_seconds'], $activity['net_recorded_seconds'], $activity['break_seconds'],
                $activity['system_active_seconds'], $activity['system_idle_seconds'], $activity['declared_non_system_seconds'],
                $activity['unknown_or_unverified_seconds'], $activity['recorded_outside_schedule_seconds'], $activity['approved_overtime_seconds'],
                $row['work_summary_status'],
            ];
        }

        if ($format === 'xlsx') {
            $contents = $exports->xlsx($headers, $rows, 'Activity', "Attendance activity {$from} to {$to} (employee {$employee})");

            return response($contents, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="attendance-activity-'.$employee.'-'.$from.'-'.$to.'.xlsx"',
                'Cache-Control' => 'private, no-store',
            ]);
        }
        if ($format === 'pdf') {
            $contents = $exports->pdf("Attendance activity {$from} to {$to} (employee {$employee})", $headers, $rows,
                'Generated '.now()->toIso8601String().' · Productive = login − idle − break.');

            return response($contents, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="attendance-activity-'.$employee.'-'.$from.'-'.$to.'.pdf"',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['work_date', 'gross_recorded_seconds', 'net_recorded_seconds', 'break_seconds', 'system_active_seconds', 'system_idle_seconds', 'declared_non_system_seconds', 'unknown_or_unverified_seconds', 'recorded_outside_schedule_seconds', 'approved_overtime_seconds', 'work_summary_status']);
            foreach ($rows as $row) {
                fputcsv($output, $row);
            }
            fclose($output);
        }, 'attendance-activity.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{string, string, int} */
    private function reportFilters(Request $request, int $maximumDays = 93): array
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:31'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $data['from'], 'UTC');
        $to = CarbonImmutable::createFromFormat('!Y-m-d', $data['to'], 'UTC');
        if ($from === false || $to === false || $from->greaterThan($to) || $from->diffInDays($to) >= $maximumDays) {
            throw ValidationException::withMessages(['to' => "Choose a valid date range of at most {$maximumDays} days."]);
        }

        return [$data['from'], $data['to'], (int) ($data['per_page'] ?? 20)];
    }

    private function activityPage(LengthAwarePaginator $page): JsonResponse
    {
        return response()->json([
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }

    private function sessionFilter(Request $request): ?int
    {
        $data = $request->validate(['attendance_session_id' => ['sometimes', 'integer', 'min:1']]);

        return isset($data['attendance_session_id']) ? (int) $data['attendance_session_id'] : null;
    }

    private function perPage(Request $request): int
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return (int) ($data['per_page'] ?? 20);
    }

    public function blockedAttempts(Request $request, OrganizationAudit $audit): JsonResponse|StreamedResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->can('attendance.reports.view.all') || $actor->can('attendance.discrepancies.view.all') || $actor->can('attendance.history.view.all'), 403);
        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'format' => ['sometimes', 'string', 'in:json,csv'],
        ]);

        $query = DB::table('audit_logs as al')
            ->leftJoin('users as u', 'u.id', '=', 'al.actor_user_id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'al.actor_user_id')
            ->whereIn('al.action', ['attendance.system_work.blocked', 'attendance.desktop_required.blocked'])
            ->when(isset($data['employee_id']), fn ($q) => $q->where('e.id', (int) $data['employee_id']))
            ->when(isset($data['from']), fn ($q) => $q->where('al.created_at', '>=', $data['from'].' 00:00:00'))
            ->when(isset($data['to']), fn ($q) => $q->where('al.created_at', '<=', $data['to'].' 23:59:59'))
            ->select([
                'al.id', 'al.actor_user_id', 'e.id as employee_id', 'e.employee_number',
                'u.name as full_name', 'al.after_state', 'al.created_at',
            ])
            ->orderByDesc('al.id');

        $format = $data['format'] ?? 'json';
        $audit->record($actor, $format === 'csv' ? 'attendance.system_work.blocked.exported' : 'attendance.system_work.blocked.viewed', 'audit_log', null, null, [
            'filters' => array_filter($data, fn ($v) => $v !== null),
            'ip' => $request->ip(),
        ]);

        if ($format === 'csv') {
            $rows = $query->limit((int) config('attendance.export_max_rows', 5000))->get();

            return response()->streamDownload(function () use ($rows): void {
                $out = fopen('php://output', 'w');
                if ($out === false) {
                    return;
                }
                fputcsv($out, ['id', 'employee_id', 'employee_number', 'full_name', 'reason_code', 'work_mode', 'occurred_at_utc']);
                foreach ($rows as $row) {
                    $state = is_string($row->after_state) ? json_decode($row->after_state, true) : (array) $row->after_state;
                    fputcsv($out, [
                        $row->id,
                        $row->employee_id,
                        $row->employee_number,
                        $row->full_name,
                        $state['code'] ?? $state['reason_code'] ?? '',
                        $state['work_mode'] ?? '',
                        $row->created_at,
                    ]);
                }
                fclose($out);
            }, 'blocked-system-work-attempts.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $page = $query->paginate((int) ($data['per_page'] ?? 20));
        $items = collect($page->items())->map(function (object $row): array {
            $state = is_string($row->after_state) ? json_decode($row->after_state, true) : (array) $row->after_state;

            return [
                'id' => (int) $row->id,
                'actor_user_id' => $row->actor_user_id === null ? null : (int) $row->actor_user_id,
                'employee_id' => $row->employee_id === null ? null : (int) $row->employee_id,
                'employee_number' => $row->employee_number,
                'full_name' => $row->full_name,
                'reason_code' => $state['code'] ?? $state['reason_code'] ?? null,
                'work_mode' => $state['work_mode'] ?? null,
                'after_state' => $row->after_state,
                'occurred_at_utc' => $row->created_at,
            ];
        })->all();

        return response()->json([
            'data' => $items,
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function heartbeatLossClosures(Request $request, OrganizationAudit $audit): JsonResponse|StreamedResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->can('attendance.reports.view.all') || $actor->can('attendance.discrepancies.view.all') || $actor->can('attendance.history.view.all'), 403);
        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'format' => ['sometimes', 'string', 'in:json,csv'],
        ]);

        $query = DB::table('attendance_work_mode_intervals as wmi')
            ->join('employees as e', 'e.id', '=', 'wmi.employee_id')
            ->join('users as u', 'u.id', '=', 'e.user_id')
            ->join('attendance_days as d', 'd.id', '=', 'wmi.attendance_day_id')
            ->join('attendance_sessions as s', 's.id', '=', 'wmi.attendance_session_id')
            ->where('wmi.ended_reason', 'heartbeat_lost')
            ->when(isset($data['employee_id']), fn ($q) => $q->where('wmi.employee_id', (int) $data['employee_id']))
            ->when(isset($data['from']), fn ($q) => $q->where('d.work_date', '>=', $data['from']))
            ->when(isset($data['to']), fn ($q) => $q->where('d.work_date', '<=', $data['to']))
            ->select([
                'wmi.id as interval_id', 'wmi.attendance_session_id', 'wmi.employee_id',
                'e.employee_number', 'u.name as full_name', 'd.work_date',
                's.work_mode', 'wmi.started_at_utc', 'wmi.ended_at_utc', 'wmi.ended_reason',
            ])
            ->orderByDesc('wmi.id');

        $format = $data['format'] ?? 'json';
        $audit->record($actor, $format === 'csv' ? 'attendance.heartbeat_loss.exported' : 'attendance.heartbeat_loss.viewed', 'attendance_work_mode_interval', null, null, [
            'filters' => array_filter($data, fn ($v) => $v !== null),
            'ip' => $request->ip(),
        ]);

        if ($format === 'csv') {
            $rows = $query->limit((int) config('attendance.export_max_rows', 5000))->get();

            return response()->streamDownload(function () use ($rows): void {
                $out = fopen('php://output', 'w');
                if ($out === false) {
                    return;
                }
                fputcsv($out, ['interval_id', 'attendance_session_id', 'employee_id', 'employee_number', 'full_name', 'work_date', 'work_mode', 'started_at_utc', 'ended_at_utc', 'ended_reason']);
                foreach ($rows as $row) {
                    fputcsv($out, [
                        $row->interval_id, $row->attendance_session_id, $row->employee_id,
                        $row->employee_number, $row->full_name, $row->work_date,
                        $row->work_mode, $row->started_at_utc, $row->ended_at_utc, $row->ended_reason,
                    ]);
                }
                fclose($out);
            }, 'heartbeat-loss-closures.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $page = $query->paginate((int) ($data['per_page'] ?? 50));

        return response()->json([
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function invalidSystemWorkCheckins(Request $request, OrganizationAudit $audit): JsonResponse|StreamedResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->can('attendance.reports.view.all') || $actor->can('attendance.discrepancies.view.all') || $actor->can('attendance.history.view.all'), 403);
        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'format' => ['sometimes', 'string', 'in:json,csv'],
            'include_legacy' => ['sometimes', 'boolean'],
        ]);

        $deployedRaw = config('desktop.invalid_checkins_feature_deployed_at');
        $cutoff = is_string($deployedRaw) && trim($deployedRaw) !== ''
            ? CarbonImmutable::parse($deployedRaw, 'UTC')
            : null;
        $includeLegacy = $request->boolean('include_legacy');
        $hasHandoffTable = RequestMemo::hasTable('desktop_session_handoffs');

        $query = DB::table('attendance_work_mode_intervals as wmi')
            ->join('employees as e', 'e.id', '=', 'wmi.employee_id')
            ->join('users as u', 'u.id', '=', 'e.user_id')
            ->join('attendance_sessions as s', 's.id', '=', 'wmi.attendance_session_id')
            ->where('wmi.mode', 'SYSTEM_WORK')
            ->when(isset($data['employee_id']), fn ($q) => $q->where('wmi.employee_id', (int) $data['employee_id']))
            ->when(isset($data['from']), fn ($q) => $q->where('s.check_in_at_utc', '>=', $data['from'].' 00:00:00'))
            ->when(isset($data['to']), fn ($q) => $q->where('s.check_in_at_utc', '<=', $data['to'].' 23:59:59'))
            ->when($cutoff !== null && ! $includeLegacy, function ($q) use ($cutoff): void {
                $q->where('s.check_in_at_utc', '>=', $cutoff->format('Y-m-d H:i:s.u'));
            })
            ->whereNotExists(function ($q) use ($hasHandoffTable): void {
                if ($hasHandoffTable) {
                    $q->selectRaw('1')->from('desktop_session_handoffs as h')
                        ->whereColumn('h.employee_id', 'wmi.employee_id')
                        ->where('h.status', 'consumed');
                } else {
                    $q->selectRaw('1')->from('desktop_devices as dd')
                        ->whereColumn('dd.employee_id', 'wmi.employee_id')
                        ->where('dd.status', 'active')
                        ->whereColumn('dd.enrolled_at_utc', '<=', 'wmi.started_at_utc');
                }
            })
            ->select([
                'wmi.id as interval_id', 'wmi.attendance_session_id', 'wmi.employee_id',
                'e.employee_number', 'u.name as full_name', 's.check_in_at_utc', 's.work_mode',
                'wmi.started_at_utc', 'wmi.ended_at_utc', 'wmi.ended_reason',
            ])
            ->orderByDesc('wmi.id');

        $format = $data['format'] ?? 'json';
        $audit->record($actor, $format === 'csv' ? 'attendance.invalid_checkins.exported' : 'attendance.invalid_checkins.viewed', 'attendance_work_mode_interval', null, null, [
            'filters' => array_filter($data, fn ($v) => $v !== null),
            'ip' => $request->ip(),
        ]);

        if ($format === 'csv') {
            $rows = $query->limit((int) config('attendance.export_max_rows', 5000))->get();

            return response()->streamDownload(function () use ($rows): void {
                $out = fopen('php://output', 'w');
                if ($out === false) {
                    return;
                }
                fputcsv($out, [
                    'interval_id', 'attendance_session_id', 'employee_id', 'employee_number',
                    'full_name', 'check_in_at_utc', 'work_mode', 'started_at_utc',
                    'ended_at_utc', 'ended_reason', 'flag_status',
                ]);
                foreach ($rows as $row) {
                    fputcsv($out, [
                        $row->interval_id,
                        $row->attendance_session_id,
                        $row->employee_id,
                        $row->employee_number,
                        $row->full_name,
                        $row->check_in_at_utc,
                        $row->work_mode,
                        $row->started_at_utc,
                        $row->ended_at_utc,
                        $row->ended_reason,
                        'flagged_no_desktop_binding',
                    ]);
                }
                fclose($out);
            }, 'invalid-system-work-checkins.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $page = $query->paginate((int) ($data['per_page'] ?? 50));

        return response()->json([
            'data' => [
                'count' => $page->total(),
                'feature_deployed_at_utc' => $cutoff?->toIso8601String(),
                'include_legacy' => $includeLegacy,
                'flagged_only' => true,
                'items' => $page->items(),
            ],
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    private function validateDate(Request $request, string $date): void
    {
        validator(['work_date' => $date], ['work_date' => ['required', 'date_format:Y-m-d']])->validate();
    }

    /** @return array<string, mixed> */
    private function payload(AttendanceWorkModeInterval $interval): array
    {
        return [
            'id' => (int) $interval->getKey(),
            'employee_id' => (int) $interval->employee_id,
            'attendance_day_id' => (int) $interval->attendance_day_id,
            'attendance_session_id' => (int) $interval->attendance_session_id,
            'mode' => $interval->mode,
            'non_system_category' => $interval->non_system_category,
            'description' => $interval->description,
            'started_at_utc' => $interval->started_at_utc->utc()->toIso8601String(),
            'ended_at_utc' => $interval->ended_at_utc?->utc()->toIso8601String(),
            'ended_reason' => $interval->ended_reason,
        ];
    }

    private function page(LengthAwarePaginator $page): JsonResponse
    {
        return response()->json([
            'data' => $page->getCollection()->map(fn (AttendanceWorkModeInterval $interval): array => $this->payload($interval))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }
}
