<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\AttendanceAuthorization;
use App\Services\Attendance\AttendanceQueryService;
use App\Services\Attendance\ReportExportService;
use App\Services\Employees\EmployeeOfficeAssignmentResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceQueryController extends Controller
{
    public function locationEvents(Request $request, string $employee, AttendanceAuthorization $authorization): JsonResponse
    {
        $actor = $this->actor($request);
        $record = Employee::query()->whereKey((int) $employee)->firstOrFail();
        $authorization->assertCanViewActivityEmployee($actor, $record);
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        abort_if((new \DateTimeImmutable($filters['from']))->diff(new \DateTimeImmutable($filters['to']))->days > 31, 422);
        $officeSql = app(EmployeeOfficeAssignmentResolver::class)->officeIdSql('employees', 'locations.captured_at_utc');
        $page = DB::table('attendance_location_records as locations')
            ->leftJoin('attendance_sessions as sessions', 'sessions.id', '=', 'locations.attendance_session_id')
            ->join('employees', 'employees.id', '=', 'locations.employee_id')
            ->leftJoin('offices as sites', DB::raw('sites.id'), '=', DB::raw("COALESCE(sessions.office_id, {$officeSql})"))
            ->where('locations.employee_id', $record->getKey())
            ->where('locations.event_type', '!=', 'continuous_sample')
            ->where('locations.captured_at_utc', '>=', $filters['from'].' 00:00:00')
            ->where('locations.captured_at_utc', '<', (new \DateTimeImmutable($filters['to']))->modify('+1 day')->format('Y-m-d').' 00:00:00')
            ->select('locations.id', 'locations.event_type', 'locations.verification_status',
                'locations.approved_work_location_id', 'locations.accuracy_meters', 'locations.latitude', 'locations.longitude',
                'locations.captured_at_utc', DB::raw('COALESCE(sessions.office_id, sites.id) AS office_id'),
                'sites.latitude as office_latitude', 'sites.longitude as office_longitude', 'sites.geofence_radius_meters')
            ->orderByDesc('locations.captured_at_utc')->orderByDesc('locations.id')
            ->paginate((int) ($filters['per_page'] ?? 20));
        $rows = collect($page->items())->map(function (object $row): array {
            $latitude = $row->latitude === null ? null : (float) $row->latitude;
            $longitude = $row->longitude === null ? null : (float) $row->longitude;
            $officeLatitude = $row->office_latitude === null ? null : (float) $row->office_latitude;
            $officeLongitude = $row->office_longitude === null ? null : (float) $row->office_longitude;
            $distance = null;
            if ($latitude !== null && $longitude !== null && $officeLatitude !== null && $officeLongitude !== null) {
                $latDelta = deg2rad($officeLatitude - $latitude);
                $lonDelta = deg2rad($officeLongitude - $longitude);
                $a = sin($latDelta / 2) ** 2 + cos(deg2rad($latitude)) * cos(deg2rad($officeLatitude)) * sin($lonDelta / 2) ** 2;
                $distance = round(6371008.8 * 2 * atan2(sqrt($a), sqrt(max(0, 1 - $a))), 2);
            }

            return [
                'id' => (int) $row->id,
                'event_type' => $row->event_type,
                'verification_status' => $row->verification_status,
                'office_id' => $row->office_id === null ? null : (int) $row->office_id,
                'approved_work_location_id' => $row->approved_work_location_id === null ? null : (int) $row->approved_work_location_id,
                'distance_meters' => $distance,
                'accuracy_meters' => $row->accuracy_meters === null ? null : (float) $row->accuracy_meters,
                'geofence_radius_meters' => $row->geofence_radius_meters === null ? null : (int) $row->geofence_radius_meters,
                'captured_at_utc' => $row->captured_at_utc,
            ];
        })->all();

        return response()->json(['data' => $rows, 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function ownHistory(Request $request, AttendanceAuthorization $authorization, AttendanceQueryService $queries): JsonResponse
    {
        $actor = $this->actor($request);
        $employee = $authorization->ownEmployee($actor, 'attendance.history.view-own');

        return $this->historyResponse($queries, $actor, (int) $employee->getKey(), $request);
    }

    public function history(Request $request, string $employee, AttendanceQueryService $queries): JsonResponse
    {
        return $this->historyResponse($queries, $this->actor($request), (int) $employee, $request);
    }

    public function ownSummary(Request $request, AttendanceAuthorization $authorization, AttendanceQueryService $queries): JsonResponse
    {
        $actor = $this->actor($request);
        $employee = $authorization->ownEmployee($actor, 'attendance.history.view-own');
        $data = $request->validate(['work_date' => ['required', 'date_format:Y-m-d']]);

        return response()->json(['data' => $queries->summary($actor, (int) $employee->getKey(), $data['work_date'])]);
    }

    public function summary(Request $request, string $employee, AttendanceQueryService $queries): JsonResponse
    {
        $data = $request->validate(['work_date' => ['required', 'date_format:Y-m-d']]);

        return response()->json(['data' => $queries->summary($this->actor($request), (int) $employee, $data['work_date'])]);
    }

    public function export(Request $request, string $employee, AttendanceQueryService $queries, ReportExportService $exports): StreamedResponse|Response
    {
        $actor = $this->actor($request);
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'format' => ['sometimes', 'string', 'in:csv,xlsx,pdf'],
        ]);
        abort_if((new \DateTimeImmutable($filters['from']))->diff(new \DateTimeImmutable($filters['to']))->days > 366, 422, 'The requested export range is too large.');
        $queries->exportableEmployee($actor, (int) $employee);
        $days = $queries->historyQuery($actor, (int) $employee, $filters['from'], $filters['to'])
            ->withCount('sessions')
            ->orderBy('id');

        $format = $filters['format'] ?? 'csv';
        if ($format !== 'csv') {
            $rows = [];
            $days->chunkById(500, function ($records) use (&$rows): void {
                foreach ($records as $day) {
                    $rows[] = [(int) $day->employee_id, $day->work_date->format('Y-m-d'), $day->status, (int) $day->sessions_count];
                }
            });
            $headers = ['employee_id', 'work_date', 'day_status', 'session_count'];
            if ($format === 'xlsx') {
                return response($exports->xlsx($headers, $rows, 'Attendance', "Attendance {$filters['from']} to {$filters['to']} (employee {$employee})"), 200, [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'Content-Disposition' => 'attachment; filename="attendance-'.$employee.'-'.$filters['from'].'-'.$filters['to'].'.xlsx"',
                    'Cache-Control' => 'no-store, private',
                ]);
            }

            return response($exports->pdf("Attendance {$filters['from']} to {$filters['to']} (employee {$employee})", $headers, $rows,
                'Generated '.now()->toIso8601String().'.'), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="attendance-'.$employee.'-'.$filters['from'].'-'.$filters['to'].'.pdf"',
                'Cache-Control' => 'no-store, private',
            ]);
        }

        return response()->streamDownload(function () use ($days): void {
            $output = fopen('php://output', 'wb');
            fputcsv($output, ['employee_id', 'work_date', 'day_status', 'session_count']);
            $days->chunkById(500, function ($records) use ($output): void {
                foreach ($records as $day) {
                    fputcsv($output, [
                        (int) $day->employee_id,
                        $day->work_date->format('Y-m-d'),
                        $day->status,
                        (int) $day->sessions_count,
                    ]);
                }
            });
            fclose($output);
        }, 'attendance-'.$employee.'-'.$filters['from'].'-'.$filters['to'].'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function historyResponse(AttendanceQueryService $queries, User $actor, int $employeeId, Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        abort_if((new \DateTimeImmutable($filters['from']))->diff(new \DateTimeImmutable($filters['to']))->days > 366, 422);
        $page = $queries->history($actor, $employeeId, $filters['from'], $filters['to'], (int) ($filters['per_page'] ?? 20));

        return response()->json([
            'data' => $page->getCollection()->map(fn (AttendanceDay $day): array => $this->dayPayload($day))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    private function dayPayload(AttendanceDay $day): array
    {
        return [
            'id' => (int) $day->getKey(),
            'employee_id' => (int) $day->employee_id,
            'work_date' => $day->work_date->format('Y-m-d'),
            'work_timezone' => $day->work_timezone,
            'status' => $day->status,
            'shift_id' => $day->shift_id === null ? null : (int) $day->shift_id,
            'sessions' => $day->sessions->map(fn ($session): array => [
                'id' => (int) $session->getKey(),
                'check_in_at_utc' => $session->check_in_at_utc?->utc()->toIso8601String(),
                'check_out_at_utc' => $session->check_out_at_utc?->utc()->toIso8601String(),
                'check_in_source' => $session->check_in_source,
                'check_out_source' => $session->check_out_source,
                'work_mode' => $session->work_mode,
                'office_id' => $session->office_id === null ? null : (int) $session->office_id,
                'breaks' => $session->breakSessions->map(fn ($break): array => [
                    'id' => (int) $break->getKey(),
                    'type' => $break->break_type,
                    'started_at_utc' => $break->started_at_utc?->utc()->toIso8601String(),
                    'ended_at_utc' => $break->ended_at_utc?->utc()->toIso8601String(),
                ])->all(),
            ])->all(),
        ];
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
