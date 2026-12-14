<?php

namespace App\Services\Attendance;

use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\OfficeHoursSetting;
use App\Services\Employees\OrganizationAudit;
use App\Services\Employees\PolicySettings;
use App\Support\RequestMemo;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Dedicated missing login/logout report (spec-compliance build, worker 1).
 *
 * One row per employee-day with at least one issue, reusing the same
 * source data as the exceptions panel (attendance_days/sessions,
 * daily_tcr_reports, attendance_exceptions):
 *
 * - missing_clock_in: a working day (not weekend / holiday / approved
 *   leave) with no clock-in, once the day is over (past date, or today
 *   after the common shift end). Today before shift end is not yet
 *   "missing" — that live case is the missing-clock-in warning alert.
 * - missing_clock_out: an open session still open past shift end plus
 *   the Admin-configured missed-logout grace (PolicySettings).
 * - missing_tcr: a past day the employee worked (session exists) with
 *   no TCR report row at all — same definition as exceptionsAndTcr.
 *
 * Hierarchy-scoped: Admin/HR (attendance.history.view.all) see the whole
 * organisation, a Manager (…view.department) their reporting subtree,
 * a Team Leader (…view.team) their shared teams. Anyone else gets 403.
 * Flag/report only — nothing here deducts pay or closes a session
 * (clock-out is always the user's own action).
 */
class MissingAttendanceReportService
{
    public const ISSUES = ['missing_clock_in', 'missing_clock_out', 'missing_tcr'];

    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly OrganizationAudit $audit,
        private readonly PolicySettings $policies,
        private readonly OfficeHoursSetting $officeHours,
        private readonly ReportExportService $exports,
    ) {}

    /** @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function report(User $actor, Request $request, array $filters, bool $auditView = true): array
    {
        $rows = $this->buildRows($actor, $filters);

        if ($auditView) {
            $this->audit->record($actor, 'attendance.missing_report.viewed', 'attendance_day', null, null, [
                'filters' => $filters,
                'ip' => $request->ip(),
                'result_count' => $rows->count(),
            ]);
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 25)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = $rows->count();

        return [
            'items' => $rows->slice(($page - 1) * $perPage, $perPage)->values()->all(),
            'all_rows' => $rows,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
            'summary' => [
                'total' => $total,
                'missing_clock_in' => $rows->filter(fn (array $row): bool => in_array('missing_clock_in', $row['issues'], true))->count(),
                'missing_clock_out' => $rows->filter(fn (array $row): bool => in_array('missing_clock_out', $row['issues'], true))->count(),
                'missing_tcr' => $rows->filter(fn (array $row): bool => in_array('missing_tcr', $row['issues'], true))->count(),
            ],
        ];
    }

    /** @param array<string, mixed> $filters */
    public function exportCsv(User $actor, Request $request, array $filters): StreamedResponse
    {
        $rows = $this->exportRows($actor, $request, $filters);

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, self::exportHeaders());
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, 'missing-login-logout-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @param array<string, mixed> $filters */
    public function exportXlsx(User $actor, Request $request, array $filters): string
    {
        return $this->exports->xlsx(
            self::exportHeaders(),
            $this->exportRows($actor, $request, $filters),
            'Missing login-logout',
            'Missing login / logout / TCR report',
        );
    }

    /** @return list<string> */
    private static function exportHeaders(): array
    {
        return ['work_date', 'employee_id', 'employee_number', 'full_name', 'department',
            'issues', 'check_in_ist', 'check_out_ist', 'open_exceptions'];
    }

    /** @param array<string, mixed> $filters
     * @return list<list<int|string|null>>
     */
    private function exportRows(User $actor, Request $request, array $filters): array
    {
        $result = $this->report($actor, $request, $filters, false);
        /** @var Collection<int, array<string, mixed>> $allRows */
        $allRows = $result['all_rows'];
        $maxRows = (int) config('attendance.export_max_rows', 5000);
        $exportRows = $allRows->take($maxRows);

        $this->audit->record($actor, 'attendance.missing_report.exported', 'attendance_day', null, null, [
            'filters' => $filters,
            'ip' => $request->ip(),
            'exported_count' => $exportRows->count(),
        ]);

        return $exportRows->map(fn (array $row): array => [
            $row['work_date'],
            $row['employee_id'],
            $row['employee_number'],
            $row['full_name'],
            $row['department_name'] ?? '',
            implode(', ', $row['issues']),
            $row['check_in_ist'] ?? '',
            $row['check_out_ist'] ?? '',
            implode(', ', $row['open_exceptions']),
        ])->values()->all();
    }

    /** @param array<string, mixed> $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function buildRows(User $actor, array $filters): Collection
    {
        $tz = (string) config('app.business_timezone', 'Asia/Kolkata');
        $today = CarbonImmutable::now($tz)->toDateString();
        $from = (string) ($filters['from'] ?? CarbonImmutable::now($tz)->subDays(6)->toDateString());
        $to = (string) ($filters['to'] ?? $today);
        abort_if($from > $to, 422, 'The from date must be on or before the to date.');
        $dates = [];
        $cursor = CarbonImmutable::parse($from, $tz);
        $end = CarbonImmutable::parse($to, $tz);
        while ($cursor->lessThanOrEqualTo($end)) {
            $dates[] = $cursor->toDateString();
            $cursor = $cursor->addDay();
            abort_if(count($dates) > 62, 422, 'The missing login/logout report covers at most 62 days at a time.');
        }

        $employeeIds = $this->scopedEmployeeIds($actor);
        if (isset($filters['employee_id'])) {
            $employeeIds = array_values(array_intersect($employeeIds, [(int) $filters['employee_id']]));
        }
        if ($employeeIds === []) {
            return collect();
        }

        $employees = DB::table('employees as e')
            ->join('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('designations as des', 'des.id', '=', 'e.designation_id')
            ->leftJoin('departments as d', 'd.id', '=', 'des.department_id')
            ->whereIn('e.id', $employeeIds)
            ->orderBy('e.id')
            ->get(['e.id as employee_id', 'e.employee_number', 'u.name as full_name', 'd.name as department_name']);

        $days = DB::table('attendance_days as ad')
            ->leftJoin('shifts as sh', 'sh.id', '=', 'ad.shift_id')
            ->whereIn('ad.employee_id', $employeeIds)
            ->whereBetween('ad.work_date', [$from, $to])
            ->get(['ad.id', 'ad.employee_id', 'ad.work_date', 'ad.work_timezone', 'sh.end_time as shift_end_time'])
            ->keyBy(fn (object $day): string => $day->employee_id.'|'.substr((string) $day->work_date, 0, 10));

        $dayIds = $days->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $sessionsByDay = $dayIds === [] ? collect() : DB::table('attendance_sessions')
            ->whereIn('attendance_day_id', $dayIds)
            ->orderBy('id')
            ->get(['id', 'attendance_day_id', 'check_in_at_utc', 'check_out_at_utc'])
            ->groupBy('attendance_day_id');

        $tcrKeys = RequestMemo::hasTable('daily_tcr_reports')
            ? DB::table('daily_tcr_reports')
                ->whereIn('employee_id', $employeeIds)
                ->whereBetween('work_date', [$from, $to])
                ->get(['employee_id', 'work_date'])
                ->map(fn (object $row): string => $row->employee_id.'|'.substr((string) $row->work_date, 0, 10))
                ->flip()->all()
            : null;

        $exceptionsByDay = ($dayIds === [] || ! RequestMemo::hasTable('attendance_exceptions'))
            ? collect()
            : DB::table('attendance_exceptions')
                ->whereIn('attendance_day_id', $dayIds)
                ->whereIn('status', ['open', 'under_review'])
                ->get(['attendance_day_id', 'exception_code'])
                ->groupBy('attendance_day_id');

        $holidays = RequestMemo::hasTable('holidays')
            ? DB::table('holidays')->where('status', 'active')
                ->whereBetween('holiday_date', [$from, $to])
                ->pluck('holiday_date')
                ->map(fn ($date): string => substr((string) $date, 0, 10))
                ->flip()->all()
            : [];

        $leaves = RequestMemo::hasTable('leave_applications')
            ? DB::table('leave_applications')
                ->whereIn('employee_id', $employeeIds)
                ->where('status', 'approved')
                ->where('starts_on', '<=', $to)
                ->where('ends_on', '>=', $from)
                ->get(['employee_id', 'starts_on', 'ends_on'])
                ->groupBy('employee_id')
            : collect();

        $office = $this->officeHours->effective();
        $missedGrace = $this->policies->attendanceMissedLogoutGraceMinutes();
        $nowUtc = CarbonImmutable::now('UTC');
        $issueFilter = isset($filters['issue']) && in_array($filters['issue'], self::ISSUES, true)
            ? (string) $filters['issue'] : null;

        $rows = collect();
        foreach ($employees as $employee) {
            $employeeId = (int) $employee->employee_id;
            foreach ($dates as $date) {
                $day = $days->get($employeeId.'|'.$date);
                $sessions = $day ? $sessionsByDay->get($day->id, collect()) : collect();
                $zone = $day->work_timezone ?? $tz;
                $shiftEndTime = $day->shift_end_time ?? $office['end'].':00';
                $shiftEndUtc = CarbonImmutable::parse($date.' '.$shiftEndTime, $zone)->utc();

                $hasClockIn = $sessions->contains(fn (object $s): bool => $s->check_in_at_utc !== null);
                $openSession = $sessions->first(fn (object $s): bool => $s->check_in_at_utc !== null && $s->check_out_at_utc === null);
                $onLeave = $leaves->get($employeeId, collect())
                    ->contains(fn (object $leave): bool => substr((string) $leave->starts_on, 0, 10) <= $date
                        && substr((string) $leave->ends_on, 0, 10) >= $date);
                $isWorkingDay = ! CarbonImmutable::parse($date, $tz)->isWeekend()
                    && ! isset($holidays[$date]) && ! $onLeave;

                $issues = [];
                if ($isWorkingDay && ! $hasClockIn
                    && ($date < $today || $nowUtc->greaterThan($shiftEndUtc))) {
                    $issues[] = 'missing_clock_in';
                }
                if ($openSession !== null && $nowUtc->greaterThan($shiftEndUtc->addMinutes($missedGrace))) {
                    $issues[] = 'missing_clock_out';
                }
                if ($tcrKeys !== null && $date < $today && $sessions->isNotEmpty()
                    && ! isset($tcrKeys[$employeeId.'|'.$date])) {
                    $issues[] = 'missing_tcr';
                }
                if ($issues === [] || ($issueFilter !== null && ! in_array($issueFilter, $issues, true))) {
                    continue;
                }

                $firstIn = $sessions->first(fn (object $s): bool => $s->check_in_at_utc !== null)?->check_in_at_utc;
                $lastOut = $sessions->filter(fn (object $s): bool => $s->check_out_at_utc !== null)->last()?->check_out_at_utc;
                $rows->push([
                    'work_date' => $date,
                    'employee_id' => $employeeId,
                    'employee_number' => $employee->employee_number,
                    'full_name' => $employee->full_name,
                    'department_name' => $employee->department_name,
                    'issues' => $issues,
                    'attendance_day_id' => $day ? (int) $day->id : null,
                    'check_in_ist' => $firstIn ? CarbonImmutable::parse($firstIn, 'UTC')->setTimezone($zone)->format('h:i a') : null,
                    'check_out_ist' => $lastOut ? CarbonImmutable::parse($lastOut, 'UTC')->setTimezone($zone)->format('h:i a') : null,
                    'open_exceptions' => $day
                        ? $exceptionsByDay->get($day->id, collect())->pluck('exception_code')->values()->all()
                        : [],
                ]);
            }
        }

        return $rows->sortBy(fn (array $row): string => $row['work_date'].'|'.str_pad((string) $row['employee_id'], 8, '0', STR_PAD_LEFT))
            ->values();
    }

    /** @return list<int> */
    private function scopedEmployeeIds(User $actor): array
    {
        abort_unless($actor->account_status === 'active' && ! $actor->trashed(), 403);
        if ($this->scope->hasPermission($actor, 'attendance.history.view.all')) {
            $query = $this->scope->employees($actor, 'attendance.history.view.all', ['organization']);
        } elseif ($this->scope->hasPermission($actor, 'attendance.history.view.department')) {
            $query = $this->scope->employees($actor, 'attendance.history.view.department', ['direct_reports', 'indirect_reports']);
        } elseif ($this->scope->hasPermission($actor, 'attendance.history.view.team')) {
            $query = $this->scope->employees($actor, 'attendance.history.view.team', ['shared_teams']);
        } else {
            abort(403, 'The missing login/logout report needs attendance history access for your team, department or the organisation.');
        }

        return $query->pluck('employees.id')->map(fn ($id): int => (int) $id)->all();
    }
}
