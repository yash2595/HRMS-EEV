<?php

namespace App\Services\Attendance;

use App\Support\RequestMemo;

use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\OrganizationAudit;
use App\Services\Employees\PolicySettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminAttendanceVisibilityService
{
    public function __construct(
        private readonly OrganizationAudit $audit,
    ) {}

    public function businessTimezone(): string
    {
        return (string) config('app.business_timezone', 'Asia/Kolkata');
    }

    /** @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function records(User $actor, Request $request, array $filters, bool $auditView = true): array
    {
        $tz = $this->businessTimezone();
        $today = CarbonImmutable::now($tz)->toDateString();
        $from = (string) ($filters['from'] ?? $today);
        $to = (string) ($filters['to'] ?? $today);

        $employees = $this->scopedEmployeesQuery($filters)
            ->orderBy('e.id')
            ->get([
                'e.id as employee_id',
                'e.employee_number',
                'e.status as employee_status',
                'u.name as full_name',
                'd.id as department_id',
                'd.name as department_name',
                'des.name as designation_name',
            ]);

        $employeeIds = $employees->pluck('employee_id')->map(fn ($id) => (int) $id)->all();
        $dates = $this->dateRange($from, $to);

        $rows = $this->buildDailyRecords($employees, $employeeIds, $dates, $from, $to, $filters);

        $sortBy = (string) ($filters['sort_by'] ?? 'work_date');
        $sortDir = strtolower((string) ($filters['sort_dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $rows = $rows->sortBy(function (array $row) use ($sortBy): string {
            return match ($sortBy) {
                'employee_name' => strtolower((string) $row['full_name']).'|'.$row['work_date'],
                'employee_number' => (string) $row['employee_number'].'|'.$row['work_date'],
                'status' => (string) $row['status'].'|'.$row['work_date'],
                'department' => (string) ($row['department_name'] ?? '').'|'.$row['work_date'],
                default => (string) $row['work_date'].'|'.str_pad((string) $row['employee_id'], 8, '0', STR_PAD_LEFT),
            };
        }, SORT_REGULAR, $sortDir === 'desc')->values();

        if ($auditView) {
            $this->audit->record($actor, 'attendance.admin.records.viewed', 'attendance_day', null, null, [
                'filters' => $filters,
                'ip' => $request->ip(),
                'result_count' => $rows->count(),
            ]);
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 25)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = $rows->count();
        $items = $rows->slice(($page - 1) * $perPage, $perPage)->values()->all();

        return [
            'items' => $items,
            'all_rows' => $rows,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
            'summary' => [
                'total' => $total,
                'present' => $rows->where('status', 'Present')->count(),
                'absent' => $rows->where('status', 'Absent')->count(),
                'on_leave' => $rows->where('status', 'On Leave')->count(),
                'wfh' => $rows->where('status', 'WFH')->count(),
                'on_duty' => $rows->where('status', 'On Duty')->count(),
                'half_day' => $rows->where('status', 'Half-day')->count(),
                'holiday' => $rows->where('status', 'Holiday')->count(),
                'weekend' => $rows->where('status', 'Weekend')->count(),
                // Flag-only attendance policy warnings (Admin-configured
                // in PolicySettings; all zero until Admin sets a value).
                'policy_flagged' => $rows->filter(fn (array $row): bool => ($row['policy_flags'] ?? []) !== [])->count(),
                'below_min_working' => $rows->filter(fn (array $row): bool => in_array('below_min_working_minutes', $row['policy_flags'] ?? [], true))->count(),
                'excess_idle' => $rows->filter(fn (array $row): bool => in_array('excess_idle', $row['policy_flags'] ?? [], true))->count(),
                'excess_break_minutes' => $rows->filter(fn (array $row): bool => in_array('excess_break_minutes', $row['policy_flags'] ?? [], true))->count(),
                'excess_break_count' => $rows->filter(fn (array $row): bool => in_array('excess_break_count', $row['policy_flags'] ?? [], true))->count(),
            ],
        ];
    }

    /** @param array<string, mixed> $filters */
    public function exportRecordsCsv(User $actor, Request $request, array $filters): StreamedResponse
    {
        $result = $this->records($actor, $request, $filters, false);
        /** @var Collection<int, array<string, mixed>> $allRows */
        $allRows = $result['all_rows'];
        $maxRows = (int) config('attendance.export_max_rows', 5000);
        $exportRows = $allRows->take($maxRows);

        $this->audit->record($actor, 'attendance.admin.records.exported', 'attendance_day', null, null, [
            'filters' => $filters,
            'ip' => $request->ip(),
            'exported_count' => $exportRows->count(),
        ]);

        return response()->streamDownload(function () use ($exportRows): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, [
                'work_date', 'employee_id', 'employee_number', 'full_name', 'department',
                'status', 'work_mode', 'check_in_ist', 'check_out_ist', 'worked_minutes',
                'break_minutes', 'reconciliation_status', 'final_status',
            ]);
            foreach ($exportRows as $row) {
                fputcsv($out, [
                    $row['work_date'],
                    $row['employee_id'],
                    $row['employee_number'],
                    $row['full_name'],
                    $row['department_name'] ?? '',
                    $row['status'],
                    $row['work_mode'] ?? '',
                    $row['check_in_ist'] ?? '',
                    $row['check_out_ist'] ?? '',
                    $row['worked_minutes'],
                    $row['break_minutes'],
                    $row['system_status'],
                    $row['final_status'] ?? '',
                ]);
            }
            fclose($out);
        }, 'admin-attendance-records.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function reconciliation(User $actor, Request $request, array $filters): array
    {
        $records = $this->records($actor, $request, $filters, false);
        /** @var Collection<int, array<string, mixed>> $rows */
        $rows = $records['all_rows'];

        $this->audit->record($actor, 'attendance.admin.reconciliation.viewed', 'attendance_reconciliation', null, null, [
            'filters' => $filters,
            'ip' => $request->ip(),
            'row_count' => $rows->count(),
        ]);

        return [
            'items' => $records['items'],
            'meta' => $records['meta'],
            'summary' => [
                'total' => $rows->count(),
                'verified' => $rows->where('system_status', 'Verified')->count(),
                'review_required' => $rows->where('system_status', 'Review Required')->count(),
                'tcr_pending' => $rows->where('system_status', 'TCR Pending')->count(),
                'exception' => $rows->where('system_status', 'Exception')->count(),
                'not_reconciled' => $rows->where('system_status', 'Not Reconciled')->count(),
            ],
        ];
    }

    /** @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function loginLogout(User $actor, Request $request, array $filters): array
    {
        $tz = $this->businessTimezone();
        $today = CarbonImmutable::now($tz)->toDateString();
        $from = (string) ($filters['from'] ?? $today);
        $to = (string) ($filters['to'] ?? $today);

        $fromUtc = CarbonImmutable::parse($from, $tz)->startOfDay()->utc()->format('Y-m-d H:i:s');
        $toUtc = CarbonImmutable::parse($to, $tz)->endOfDay()->utc()->format('Y-m-d H:i:s');

        $query = DB::table('attendance_sessions as s')
            ->join('attendance_days as ad', 'ad.id', '=', 's.attendance_day_id')
            ->join('employees as e', 'e.id', '=', 's.employee_id')
            ->join('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('designations as des', 'des.id', '=', 'e.designation_id')
            ->leftJoin('departments as d', 'd.id', '=', 'des.department_id')
            ->leftJoin('shifts as sh', 'sh.id', '=', 'ad.shift_id')
            ->whereBetween('ad.work_date', [$from, $to])
            ->when(isset($filters['employee_id']), fn ($q) => $q->where('e.id', (int) $filters['employee_id']))
            ->when(isset($filters['department_id']), fn ($q) => $q->where('d.id', (int) $filters['department_id']))
            ->when(isset($filters['work_mode']), fn ($q) => $q->where('s.work_mode', $filters['work_mode']))
            ->when(! empty($filters['search']), function ($q) use ($filters): void {
                $term = '%'.strtolower(trim((string) $filters['search'])).'%';
                $q->where(fn ($sub) => $sub->whereRaw('LOWER(u.name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(e.employee_number) LIKE ?', [$term]));
            })
            ->select([
                's.id as session_id', 's.attendance_day_id', 's.employee_id',
                'e.employee_number', 'u.name as full_name', 'd.name as department_name',
                'ad.work_date', 'ad.work_timezone', 's.work_mode', 's.status as session_status',
                's.check_in_at_utc', 's.check_out_at_utc', 's.check_in_source', 's.check_out_source',
                'sh.start_time as shift_start_time', 'sh.end_time as shift_end_time', 'sh.grace_minutes',
            ])
            ->orderByDesc('ad.work_date')
            ->orderByDesc('s.id');

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 25)));
        $page = $query->paginate($perPage);
        $sessionIds = collect($page->items())->pluck('session_id')->map(fn ($id) => (int) $id)->all();
        $employeeIds = collect($page->items())->pluck('employee_id')->map(fn ($id) => (int) $id)->unique()->all();

        $breaksBySession = $sessionIds === [] ? collect() : DB::table('attendance_break_sessions')
            ->whereIn('attendance_session_id', $sessionIds)
            ->get(['attendance_session_id', 'started_at_utc', 'ended_at_utc'])
            ->groupBy('attendance_session_id');

        $modesBySession = ($sessionIds === [] || ! RequestMemo::hasTable('attendance_work_mode_intervals'))
            ? collect()
            : DB::table('attendance_work_mode_intervals')
                ->whereIn('attendance_session_id', $sessionIds)
                ->orderByDesc('id')
                ->get(['attendance_session_id', 'mode', 'ended_reason'])
                ->groupBy('attendance_session_id');

        $systemLoginsByEmp = $employeeIds === [] ? collect() : DB::table('system_access_sessions')
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('logged_in_at_utc', [$fromUtc, $toUtc])
            ->orderBy('logged_in_at_utc')
            ->get(['employee_id', 'logged_in_at_utc', 'logged_out_at_utc', 'status', 'closure_reason'])
            ->groupBy('employee_id');

        $nowUtc = CarbonImmutable::now('UTC');
        $missedGrace = app(PolicySettings::class)->attendanceMissedLogoutGraceMinutes();

        $items = collect($page->items())->map(function (object $row) use ($breaksBySession, $modesBySession, $systemLoginsByEmp, $nowUtc, $missedGrace, $tz): array {
            $zone = $row->work_timezone ?: $tz;
            $inUtc = $row->check_in_at_utc ? CarbonImmutable::parse($row->check_in_at_utc, 'UTC') : null;
            $outUtc = $row->check_out_at_utc ? CarbonImmutable::parse($row->check_out_at_utc, 'UTC') : null;
            $endRef = $outUtc ?? $nowUtc;

            $breakSeconds = 0;
            foreach ($breaksBySession->get($row->session_id, collect()) as $brk) {
                $bStart = CarbonImmutable::parse($brk->started_at_utc, 'UTC');
                $bEnd = $brk->ended_at_utc ? CarbonImmutable::parse($brk->ended_at_utc, 'UTC') : $nowUtc;
                $breakSeconds += max(0, $bStart->diffInSeconds($bEnd, false));
            }
            $grossSeconds = $inUtc ? max(0, $inUtc->diffInSeconds($endRef, false)) : 0;
            $workSeconds = max(0, $grossSeconds - $breakSeconds);

            $lateFlag = false;
            $earlyFlag = false;
            $missedLogoutFlag = false;
            if ($row->shift_start_time && $inUtc) {
                $shiftStart = CarbonImmutable::parse($row->work_date.' '.$row->shift_start_time, $zone)->utc();
                $grace = (int) ($row->grace_minutes ?? 15);
                $lateFlag = $inUtc->greaterThan($shiftStart->addMinutes($grace));
            }
            if ($row->shift_end_time) {
                $shiftEnd = CarbonImmutable::parse($row->work_date.' '.$row->shift_end_time, $zone)->utc();
                if ($outUtc && $outUtc->lessThan($shiftEnd)) {
                    $earlyFlag = true;
                }
                if ($outUtc === null && $nowUtc->greaterThan($shiftEnd->addMinutes($missedGrace))) {
                    $missedLogoutFlag = true;
                }
            }

            $latestMode = $modesBySession->get($row->session_id, collect())->first();
            $sysSessions = $systemLoginsByEmp->get($row->employee_id, collect())
                ->filter(fn (object $s) => CarbonImmutable::parse($s->logged_in_at_utc, 'UTC')->setTimezone($zone)->toDateString() === $row->work_date)
                ->values()
                ->all();

            return [
                'session_id' => (int) $row->session_id,
                'attendance_day_id' => (int) $row->attendance_day_id,
                'employee_id' => (int) $row->employee_id,
                'employee_number' => $row->employee_number,
                'full_name' => $row->full_name,
                'department_name' => $row->department_name,
                'work_date' => $row->work_date,
                'work_timezone' => $zone,
                'work_mode' => $row->work_mode,
                'activity_mode' => $latestMode?->mode ?? 'NON_SYSTEM_WORK',
                'activity_ended_reason' => $latestMode?->ended_reason,
                'check_in_source' => $row->check_in_source,
                'check_out_source' => $row->check_out_source,
                'check_in_at_utc' => $inUtc?->toIso8601String(),
                'check_out_at_utc' => $outUtc?->toIso8601String(),
                'check_in_ist' => $inUtc?->setTimezone($zone)->format('d M Y, h:i a'),
                'check_out_ist' => $outUtc?->setTimezone($zone)->format('d M Y, h:i a'),
                'break_seconds' => $breakSeconds,
                'break_minutes' => (int) floor($breakSeconds / 60),
                'workday_timer_seconds' => $workSeconds,
                'late_flag' => $lateFlag,
                'early_departure_flag' => $earlyFlag,
                'missed_logout_flag' => $missedLogoutFlag,
                'session_status' => $row->session_status,
                'system_access_sessions' => $sysSessions,
            ];
        })->all();

        $this->audit->record($actor, 'attendance.admin.login_logout.viewed', 'attendance_session', null, null, [
            'filters' => $filters,
            'ip' => $request->ip(),
        ]);

        return [
            'items' => $items,
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ];
    }

    /** @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function exceptionsAndTcr(User $actor, Request $request, array $filters): array
    {
        $tz = $this->businessTimezone();
        $today = CarbonImmutable::now($tz)->toDateString();
        $from = (string) ($filters['from'] ?? CarbonImmutable::now($tz)->subDays(6)->toDateString());
        $to = (string) ($filters['to'] ?? $today);

        $exceptions = RequestMemo::hasTable('attendance_exceptions')
            ? DB::table('attendance_exceptions as ex')
                ->join('attendance_days as ad', 'ad.id', '=', 'ex.attendance_day_id')
                ->join('employees as e', 'e.id', '=', 'ex.employee_id')
                ->join('users as u', 'u.id', '=', 'e.user_id')
                ->whereBetween('ad.work_date', [$from, $to])
                ->when(isset($filters['employee_id']), fn ($q) => $q->where('ex.employee_id', (int) $filters['employee_id']))
                ->when(isset($filters['status']), fn ($q) => $q->where('ex.status', $filters['status']))
                ->select([
                    'ex.id', 'ex.attendance_day_id', 'ex.employee_id', 'e.employee_number', 'u.name as full_name',
                    'ad.work_date', 'ex.exception_code', 'ex.source', 'ex.severity', 'ex.status', 'ex.resolution_notes', 'ex.raised_at_utc',
                ])
                ->orderByDesc('ad.work_date')
                ->orderByDesc('ex.id')
                ->limit(100)
                ->get()
                ->all()
            : [];

        $missingTcr = [];
        $pendingTcr = [];
        if (RequestMemo::hasTable('daily_tcr_reports')) {
            $pendingTcr = DB::table('daily_tcr_reports as tcr')
                ->join('employees as e', 'e.id', '=', 'tcr.employee_id')
                ->join('users as u', 'u.id', '=', 'e.user_id')
                ->whereBetween('tcr.work_date', [$from, $to])
                ->whereIn('tcr.status', ['draft', 'submitted', 'clarification_requested'])
                ->when(isset($filters['employee_id']), fn ($q) => $q->where('tcr.employee_id', (int) $filters['employee_id']))
                ->select(['tcr.id', 'tcr.employee_id', 'e.employee_number', 'u.name as full_name', 'tcr.work_date', 'tcr.status', 'tcr.version'])
                ->orderByDesc('tcr.work_date')
                ->limit(100)
                ->get()
                ->all();

            $missingTcr = DB::table('attendance_days as ad')
                ->join('employees as e', 'e.id', '=', 'ad.employee_id')
                ->join('users as u', 'u.id', '=', 'e.user_id')
                ->whereExists(function ($q): void {
                    $q->selectRaw('1')->from('attendance_sessions as s')
                        ->whereColumn('s.attendance_day_id', 'ad.id');
                })
                ->whereNotExists(function ($q): void {
                    $q->selectRaw('1')->from('daily_tcr_reports as tcr')
                        ->whereColumn('tcr.employee_id', 'ad.employee_id')
                        ->whereColumn('tcr.work_date', 'ad.work_date');
                })
                ->whereBetween('ad.work_date', [$from, $to])
                ->when(isset($filters['employee_id']), fn ($q) => $q->where('ad.employee_id', (int) $filters['employee_id']))
                ->select(['ad.id as attendance_day_id', 'ad.employee_id', 'e.employee_number', 'u.name as full_name', 'ad.work_date', 'ad.status'])
                ->orderByDesc('ad.work_date')
                ->limit(100)
                ->get()
                ->all();
        }

        $this->audit->record($actor, 'attendance.admin.exceptions.viewed', 'attendance_exception', null, null, [
            'filters' => ['from' => $from, 'to' => $to],
            'ip' => $request->ip(),
        ]);

        return [
            'exceptions' => $exceptions,
            'missing_tcr' => $missingTcr,
            'pending_tcr' => $pendingTcr,
        ];
    }

    /** @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function overrides(User $actor, Request $request, array $filters): array
    {
        $items = DB::table('audit_logs as al')
            ->leftJoin('users as actor', 'actor.id', '=', 'al.actor_user_id')
            ->whereIn('al.action', [
                'attendance.final_status.overridden',
                'attendance.exception.resolved',
                'attendance.correction.approved',
                'attendance.correction.rejected',
            ])
            ->when(isset($filters['from']), fn ($q) => $q->where('al.created_at', '>=', $filters['from'].' 00:00:00'))
            ->when(isset($filters['to']), fn ($q) => $q->where('al.created_at', '<=', $filters['to'].' 23:59:59'))
            ->select(['al.id', 'al.actor_user_id', 'actor.name as actor_name', 'al.action', 'al.entity_type', 'al.entity_id', 'al.before_state', 'al.after_state', 'al.created_at'])
            ->orderByDesc('al.id')
            ->paginate(max(1, min(100, (int) ($filters['per_page'] ?? 25))));

        $this->audit->record($actor, 'attendance.admin.overrides.viewed', 'audit_log', null, null, [
            'filters' => $filters,
            'ip' => $request->ip(),
        ]);

        return [
            'items' => $items->items(),
            'meta' => [
                'current_page' => $items->currentPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
            ],
        ];
    }

    public function overrideFinalStatus(User $actor, Request $request, int $dayId, string $finalStatus, string $reason): array
    {
        $allowed = $actor->can('attendance.override')
            || ($actor->can('attendance.history.view.all') && (bool) config('attendance.allow_admin_override', false));
        abort_unless($allowed, 403, 'Final attendance override is restricted to authorized HR.');

        $now = CarbonImmutable::now('UTC');
        $updated = DB::transaction(function () use ($actor, $request, $dayId, $finalStatus, $reason, $now): array {
            $day = AttendanceDay::query()->whereKey($dayId)->lockForUpdate()->firstOrFail();
            $before = ['status' => $day->status, 'final_status' => $day->final_status];
            $day->forceFill([
                'status' => 'finalized',
                'final_status' => $finalStatus,
                'finalized_by_user_id' => $actor->getKey(),
                'finalized_at_utc' => $now->format('Y-m-d H:i:s.u'),
                'override_reason' => $reason,
            ])->save();

            $after = [
                'status' => 'finalized',
                'final_status' => $finalStatus,
                'reason' => $reason,
                'ip' => $request->ip(),
            ];
            $this->audit->record($actor, 'attendance.final_status.overridden', 'attendance_day', (int) $day->getKey(), $before, $after);

            return [
                'id' => (int) $day->getKey(),
                'work_date' => $day->work_date->toDateString(),
                'final_status' => $day->final_status,
                'override_reason' => $day->override_reason,
                'finalized_at_utc' => $now->toIso8601String(),
            ];
        }, 3);

        return $updated;
    }

    public function resolveException(User $actor, Request $request, int $exceptionId, string $status, string $notes): array
    {
        $allowed = $actor->can('attendance.exceptions.resolve')
            || ($actor->can('attendance.history.view.all') && (bool) config('attendance.allow_admin_override', false));
        abort_unless($allowed, 403, 'Exception resolution is restricted to authorized HR.');

        $now = CarbonImmutable::now('UTC');

        return DB::transaction(function () use ($actor, $request, $exceptionId, $status, $notes, $now): array {
            $row = DB::table('attendance_exceptions')->where('id', $exceptionId)->lockForUpdate()->first();
            abort_if($row === null, 404);
            $before = ['status' => $row->status, 'resolution_notes' => $row->resolution_notes];
            DB::table('attendance_exceptions')->where('id', $exceptionId)->update([
                'status' => $status,
                'resolved_by_user_id' => $actor->getKey(),
                'resolved_at_utc' => $now->format('Y-m-d H:i:s.u'),
                'resolution_notes' => $notes,
                'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
            $this->audit->record($actor, 'attendance.exception.resolved', 'attendance_exception', $exceptionId, $before, [
                'status' => $status,
                'reason' => $notes,
                'ip' => $request->ip(),
            ]);

            return ['id' => $exceptionId, 'status' => $status, 'resolution_notes' => $notes];
        }, 3);
    }

    /** @return array<string, mixed> */
    public function employeeProfile(User $actor, Request $request, int $employeeId, int $year, int $month): array
    {
        $tz = $this->businessTimezone();
        $start = CarbonImmutable::create($year, $month, 1, 0, 0, 0, $tz)->startOfMonth();
        $end = $start->endOfMonth();

        $emp = Employee::query()->whereKey($employeeId)->firstOrFail();
        $records = $this->records($actor, $request, [
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'employee_id' => $employeeId,
            'per_page' => 100,
        ], false);

        /** @var Collection<int, array<string, mixed>> $days */
        $days = $records['all_rows'];
        $loginRows = $this->loginLogout($actor, $request, [
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'employee_id' => $employeeId,
            'per_page' => 100,
        ])['items'];

        $lateCount = collect($loginRows)->where('late_flag', true)->count();
        $workedDays = $days->filter(fn (array $d) => $d['worked_minutes'] > 0);
        $avgHours = $workedDays->isEmpty()
            ? 0.0
            : round($workedDays->avg('worked_minutes') / 60, 2);

        $timeline = [];
        foreach ($loginRows as $sess) {
            if ($sess['check_in_at_utc']) {
                $timeline[] = [
                    'at_utc' => $sess['check_in_at_utc'],
                    'at_ist' => $sess['check_in_ist'],
                    'type' => 'check_in',
                    'detail' => "Checked in ({$sess['work_mode']}, {$sess['check_in_source']})",
                ];
            }
            if ($sess['check_out_at_utc']) {
                $timeline[] = [
                    'at_utc' => $sess['check_out_at_utc'],
                    'at_ist' => $sess['check_out_ist'],
                    'type' => 'check_out',
                    'detail' => "Checked out ({$sess['check_out_source']})",
                ];
            }
        }
        usort($timeline, fn (array $a, array $b) => strcmp($b['at_utc'], $a['at_utc']));

        $userName = DB::table('users')->where('id', $emp->user_id)->value('name');
        $this->audit->record($actor, 'attendance.admin.employee_profile.viewed', 'employee', $employeeId, null, [
            'year' => $year,
            'month' => $month,
            'ip' => $request->ip(),
        ]);

        return [
            'employee' => [
                'id' => (int) $emp->getKey(),
                'employee_number' => $emp->employee_number,
                'full_name' => $userName,
            ],
            'period' => ['year' => $year, 'month' => $month, 'from' => $start->toDateString(), 'to' => $end->toDateString()],
            'totals' => [
                'present_days' => $days->whereIn('status', ['Present', 'WFH', 'On Duty', 'Half-day'])->count(),
                'absent_days' => $days->where('status', 'Absent')->count(),
                'leave_days' => $days->where('status', 'On Leave')->count(),
                'late_count' => $lateCount,
                'avg_hours' => $avgHours,
            ],
            'calendar' => $days->values()->all(),
            'timeline' => $timeline,
        ];
    }

    /** @return array<string, mixed> */
    public function todaySummaryForDashboard(string $workDate): array
    {
        $employees = $this->scopedEmployeesQuery([])->get([
            'e.id as employee_id', 'e.employee_number', 'e.status as employee_status',
            'u.name as full_name', 'd.id as department_id', 'd.name as department_name', 'des.name as designation_name',
        ]);
        $ids = $employees->pluck('employee_id')->map(fn ($id) => (int) $id)->all();
        $rows = $this->buildDailyRecords($employees, $ids, [$workDate], $workDate, $workDate, []);

        $inSessionCount = $ids === [] ? 0 : DB::table('attendance_sessions as s')
            ->join('attendance_days as ad', 'ad.id', '=', 's.attendance_day_id')
            ->where('ad.work_date', $workDate)
            ->whereNull('s.check_out_at_utc')
            ->distinct('s.employee_id')
            ->count('s.employee_id');

        $onBreakCount = $ids === [] ? 0 : DB::table('attendance_break_sessions as b')
            ->join('attendance_sessions as s', 's.id', '=', 'b.attendance_session_id')
            ->join('attendance_days as ad', 'ad.id', '=', 's.attendance_day_id')
            ->where('ad.work_date', $workDate)
            ->whereNull('b.ended_at_utc')
            ->distinct('b.employee_id')
            ->count('b.employee_id');

        return [
            'work_date' => $workDate,
            'total_employees' => $rows->count(),
            'present_count' => $rows->whereIn('status', ['Present', 'WFH', 'On Duty', 'Half-day'])->count(),
            'in_session_count' => $inSessionCount,
            'on_break_count' => $onBreakCount,
            'absent_count' => $rows->where('status', 'Absent')->count(),
            'on_leave_count' => $rows->where('status', 'On Leave')->count(),
            'wfh_count' => $rows->where('status', 'WFH')->count(),
            'on_duty_count' => $rows->where('status', 'On Duty')->count(),
            'drilldowns' => [
                'present' => "/attendance?tab=records&from={$workDate}&to={$workDate}&status=Present",
                'absent' => "/attendance?tab=records&from={$workDate}&to={$workDate}&status=Absent",
                'on_leave' => "/attendance?tab=records&from={$workDate}&to={$workDate}&status=On+Leave",
                'wfh' => "/attendance?tab=records&from={$workDate}&to={$workDate}&status=WFH",
                'on_duty' => "/attendance?tab=records&from={$workDate}&to={$workDate}&status=On+Duty",
                'discrepancies' => '/attendance?tab=exceptions',
                'reconciliation' => "/attendance?tab=reconciliation&from={$workDate}&to={$workDate}",
                'desktop_enforcement' => '/attendance?tab=desktop',
            ],
        ];
    }

    /** @param array<string, mixed> $filters */
    private function scopedEmployeesQuery(array $filters)
    {
        return DB::table('employees as e')
            ->join('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('designations as des', 'des.id', '=', 'e.designation_id')
            ->leftJoin('departments as d', 'd.id', '=', 'des.department_id')
            ->where('e.status', 'active')
            ->when(RequestMemo::hasColumn('employees', 'archived_at'), fn ($q) => $q->whereNull('e.archived_at'))
            ->when(isset($filters['employee_id']), fn ($q) => $q->where('e.id', (int) $filters['employee_id']))
            ->when(isset($filters['department_id']), fn ($q) => $q->where('d.id', (int) $filters['department_id']))
            ->when(isset($filters['manager_id']) && RequestMemo::hasTable('employee_reporting_assignments'), function ($q) use ($filters): void {
                $q->whereExists(function ($sub) use ($filters): void {
                    $sub->selectRaw('1')->from('employee_reporting_assignments as era')
                        ->whereColumn('era.employee_id', 'e.id')
                        ->where('era.manager_employee_id', (int) $filters['manager_id'])
                        ->whereNull('era.effective_to');
                });
            })
            ->when(isset($filters['project_id']) && RequestMemo::hasTable('project_allocations'), function ($q) use ($filters): void {
                $q->whereExists(function ($sub) use ($filters): void {
                    $sub->selectRaw('1')->from('project_allocations as pa')
                        ->whereColumn('pa.employee_id', 'e.id')
                        ->where('pa.project_id', (int) $filters['project_id'])
                        ->where('pa.status', 'active');
                });
            })
            ->when(! empty($filters['search']), function ($q) use ($filters): void {
                $term = '%'.strtolower(trim((string) $filters['search'])).'%';
                $q->where(fn ($sub) => $sub->whereRaw('LOWER(u.name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(e.employee_number) LIKE ?', [$term]));
            });
    }

    /** @return array<int, string> */
    private function dateRange(string $from, string $to): array
    {
        $dates = [];
        $cursor = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);
        while ($cursor->lessThanOrEqualTo($end) && count($dates) < 93) {
            $dates[] = $cursor->toDateString();
            $cursor = $cursor->addDay();
        }

        return $dates;
    }

    /** @param Collection<int, object> $employees
     * @param array<int, int> $employeeIds
     * @param array<int, string> $dates
     * @param array<string, mixed> $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function buildDailyRecords(Collection $employees, array $employeeIds, array $dates, string $from, string $to, array $filters): Collection
    {
        if ($employeeIds === [] || $dates === []) {
            return collect();
        }

        $tz = $this->businessTimezone();
        $days = DB::table('attendance_days')
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('work_date', [$from, $to])
            ->get()
            ->keyBy(fn (object $d) => $d->employee_id.'|'.substr((string) $d->work_date, 0, 10));

        $dayIds = $days->pluck('id')->map(fn ($id) => (int) $id)->all();
        $sessionsByDay = $dayIds === [] ? collect() : DB::table('attendance_sessions')
            ->whereIn('attendance_day_id', $dayIds)
            ->orderBy('id')
            ->get()
            ->groupBy('attendance_day_id');

        $sessionIds = $sessionsByDay->flatten(1)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $breaksBySession = $sessionIds === [] ? collect() : DB::table('attendance_break_sessions')
            ->whereIn('attendance_session_id', $sessionIds)
            ->get(['attendance_session_id', 'started_at_utc', 'ended_at_utc'])
            ->groupBy('attendance_session_id');

        $reconciliationsByDay = ($dayIds === [] || ! RequestMemo::hasTable('attendance_reconciliations'))
            ? collect()
            : DB::table('attendance_reconciliations')
                ->whereIn('attendance_day_id', $dayIds)
                ->get()
                ->keyBy('attendance_day_id');

        $exceptionsByDay = ($dayIds === [] || ! RequestMemo::hasTable('attendance_exceptions'))
            ? collect()
            : DB::table('attendance_exceptions')
                ->whereIn('attendance_day_id', $dayIds)
                ->get(['id', 'attendance_day_id', 'exception_code', 'status'])
                ->groupBy('attendance_day_id');

        $leaves = RequestMemo::hasTable('leave_applications')
            ? DB::table('leave_applications')
                ->whereIn('employee_id', $employeeIds)
                ->where('status', 'approved')
                ->where('starts_on', '<=', $to)
                ->where('ends_on', '>=', $from)
                ->get(['employee_id', 'starts_on', 'ends_on'])
                ->groupBy('employee_id')
            : collect();

        $fromUtc = CarbonImmutable::parse($from, $tz)->startOfDay()->utc()->format('Y-m-d H:i:s');
        $toUtc = CarbonImmutable::parse($to, $tz)->endOfDay()->utc()->format('Y-m-d H:i:s');

        $wfh = RequestMemo::hasTable('employee_wfh_requests')
            ? DB::table('employee_wfh_requests')
                ->whereIn('employee_id', $employeeIds)
                ->where('status', 'approved')
                ->whereNull('revoked_at_utc')
                ->where('starts_at_utc', '<=', $toUtc)
                ->where('ends_at_utc', '>=', $fromUtc)
                ->get(['employee_id', 'starts_at_utc', 'ends_at_utc'])
                ->groupBy('employee_id')
            : collect();

        $od = (RequestMemo::hasTable('official_duty_requests') && RequestMemo::hasTable('official_duty_intervals'))
            ? DB::table('official_duty_requests as requests')
                ->join('official_duty_intervals as intervals', 'intervals.official_duty_request_id', '=', 'requests.id')
                ->whereIn('requests.employee_id', $employeeIds)
                ->where('requests.status', 'approved')
                ->where('intervals.starts_at_utc', '<=', $toUtc)
                ->where('intervals.ends_at_utc', '>=', $fromUtc)
                ->get(['requests.employee_id', 'intervals.starts_at_utc', 'intervals.ends_at_utc'])
                ->groupBy('employee_id')
            : collect();

        $holidays = RequestMemo::hasTable('holidays')
            ? DB::table('holidays')
                ->where('status', 'active')
                ->whereBetween('holiday_date', [$from, $to])
                ->pluck('holiday_date')
                ->map(fn ($d) => substr((string) $d, 0, 10))
                ->flip()
                ->all()
            : [];

        // Tracked idle per session for the allowed-idle flag. Guarded:
        // minimal/legacy schemas without desktop telemetry simply have
        // no idle data and therefore never flag.
        $idleSecondsBySession = ($sessionIds === [] || ! RequestMemo::hasTable('desktop_activity_intervals'))
            ? collect()
            : DB::table('desktop_activity_intervals')
                ->whereIn('attendance_session_id', $sessionIds)
                ->where('activity_state', 'system_idle')
                ->get(['attendance_session_id', 'started_at_utc', 'ended_at_utc'])
                ->groupBy('attendance_session_id')
                ->map(fn (Collection $intervals): int => (int) $intervals->sum(
                    fn (object $interval): int => max(0, CarbonImmutable::parse($interval->started_at_utc, 'UTC')
                        ->diffInSeconds(CarbonImmutable::parse($interval->ended_at_utc, 'UTC'), false))
                ));

        // Configurable attendance policies (flag only). Defaults keep
        // today's behaviour: half-day at 240 net minutes, the rest off.
        $policies = app(PolicySettings::class);
        $halfDayThreshold = $policies->attendanceHalfDayThresholdMinutes();
        $minWorkingMinutes = $policies->attendanceMinWorkingMinutes();
        $allowedIdleMinutes = $policies->attendanceAllowedIdleMinutes();
        $maxBreakMinutes = $policies->attendanceMaxBreakMinutesPerDay();
        $maxBreaks = $policies->attendanceMaxBreaksPerDay();

        $nowUtc = CarbonImmutable::now('UTC');
        $result = collect();

        foreach ($employees as $emp) {
            $empId = (int) $emp->employee_id;
            foreach ($dates as $date) {
                $day = $days->get($empId.'|'.$date);
                $daySessions = $day ? $sessionsByDay->get($day->id, collect()) : collect();
                $firstSession = $daySessions->first();
                $lastSession = $daySessions->last();

                $workedSeconds = 0;
                $breakSeconds = 0;
                foreach ($daySessions as $s) {
                    $in = $s->check_in_at_utc ? CarbonImmutable::parse($s->check_in_at_utc, 'UTC') : null;
                    $out = $s->check_out_at_utc ? CarbonImmutable::parse($s->check_out_at_utc, 'UTC') : $nowUtc;
                    if ($in !== null) {
                        $workedSeconds += max(0, $in->diffInSeconds($out, false));
                    }
                    foreach ($breaksBySession->get($s->id, collect()) as $brk) {
                        $bs = CarbonImmutable::parse($brk->started_at_utc, 'UTC');
                        $be = $brk->ended_at_utc ? CarbonImmutable::parse($brk->ended_at_utc, 'UTC') : $nowUtc;
                        $breakSeconds += max(0, $bs->diffInSeconds($be, false));
                    }
                }
                $netWorkedMinutes = (int) floor(max(0, $workedSeconds - $breakSeconds) / 60);
                $breakMinutes = (int) floor($breakSeconds / 60);
                $breakCount = 0;
                $idleSeconds = 0;
                foreach ($daySessions as $s) {
                    $breakCount += $breaksBySession->get($s->id, collect())->count();
                    $idleSeconds += (int) $idleSecondsBySession->get($s->id, 0);
                }
                $idleMinutes = (int) floor($idleSeconds / 60);
                $dayCompleted = $daySessions->isNotEmpty() && $lastSession->check_out_at_utc !== null;
                // Flag-only policy warnings — never a pay deduction.
                // Minimum-working only judges a completed day (an open
                // session is still accumulating minutes).
                $policyFlags = [];
                if ($minWorkingMinutes > 0 && $dayCompleted && $netWorkedMinutes < $minWorkingMinutes) {
                    $policyFlags[] = 'below_min_working_minutes';
                }
                if ($allowedIdleMinutes > 0 && $daySessions->isNotEmpty() && $idleMinutes > $allowedIdleMinutes) {
                    $policyFlags[] = 'excess_idle';
                }
                if ($maxBreakMinutes > 0 && $breakMinutes > $maxBreakMinutes) {
                    $policyFlags[] = 'excess_break_minutes';
                }
                if ($maxBreaks > 0 && $breakCount > $maxBreaks) {
                    $policyFlags[] = 'excess_break_count';
                }

                $onLeave = $leaves->get($empId, collect())->contains(fn (object $l) => $l->starts_on <= $date && $l->ends_on >= $date);
                $dayStartUtc = CarbonImmutable::parse($date, $tz)->startOfDay()->utc();
                $dayEndUtc = CarbonImmutable::parse($date, $tz)->endOfDay()->utc();
                $hasWfh = $wfh->get($empId, collect())->contains(fn (object $w) => CarbonImmutable::parse($w->starts_at_utc, 'UTC')->lessThanOrEqualTo($dayEndUtc) && CarbonImmutable::parse($w->ends_at_utc, 'UTC')->greaterThanOrEqualTo($dayStartUtc));
                $hasOd = $od->get($empId, collect())->contains(fn (object $o) => CarbonImmutable::parse($o->starts_at_utc, 'UTC')->lessThanOrEqualTo($dayEndUtc) && CarbonImmutable::parse($o->ends_at_utc, 'UTC')->greaterThanOrEqualTo($dayStartUtc));
                $isHoliday = isset($holidays[$date]);
                $isWeekend = CarbonImmutable::parse($date, $tz)->isWeekend();

                $status = match (true) {
                    $daySessions->isNotEmpty() && ($firstSession->work_mode === 'remote' || $hasWfh) => 'WFH',
                    $daySessions->isNotEmpty() && ($firstSession->work_mode === 'field' || $hasOd) => 'On Duty',
                    $daySessions->isNotEmpty() && $lastSession->check_out_at_utc !== null && $netWorkedMinutes > 0 && $halfDayThreshold > 0 && $netWorkedMinutes < $halfDayThreshold => 'Half-day',
                    $daySessions->isNotEmpty() => 'Present',
                    $onLeave => 'On Leave',
                    $hasOd => 'On Duty',
                    $hasWfh => 'WFH',
                    $isHoliday => 'Holiday',
                    $isWeekend => 'Weekend',
                    default => 'Absent',
                };

                $rec = $day ? $reconciliationsByDay->get($day->id) : null;
                $systemStatus = match ($rec?->result_status) {
                    'verified' => 'Verified',
                    'review_required' => 'Review Required',
                    'tcr_pending' => 'TCR Pending',
                    'exception' => 'Exception',
                    default => 'Not Reconciled',
                };
                $dayExceptions = $day ? $exceptionsByDay->get($day->id, collect()) : collect();

                if (! empty($filters['status']) && $status !== $filters['status']) {
                    continue;
                }
                if (! empty($filters['work_mode']) && ($firstSession?->work_mode ?? null) !== $filters['work_mode']) {
                    continue;
                }

                $inUtc = $firstSession?->check_in_at_utc ? CarbonImmutable::parse($firstSession->check_in_at_utc, 'UTC') : null;
                $outUtc = $lastSession?->check_out_at_utc ? CarbonImmutable::parse($lastSession->check_out_at_utc, 'UTC') : null;

                $result->push([
                    'attendance_day_id' => $day ? (int) $day->id : null,
                    'work_date' => $date,
                    'employee_id' => $empId,
                    'employee_number' => $emp->employee_number,
                    'full_name' => $emp->full_name,
                    'department_id' => $emp->department_id === null ? null : (int) $emp->department_id,
                    'department_name' => $emp->department_name,
                    'designation_name' => $emp->designation_name,
                    'status' => $status,
                    'work_mode' => $firstSession?->work_mode,
                    'check_in_ist' => $inUtc?->setTimezone($tz)->format('h:i a'),
                    'check_out_ist' => $outUtc?->setTimezone($tz)->format('h:i a'),
                    'worked_minutes' => $netWorkedMinutes,
                    'break_minutes' => $breakMinutes,
                    'break_count' => $breakCount,
                    'idle_minutes' => $idleMinutes,
                    'policy_flags' => $policyFlags,
                    'biometric_status' => $rec?->biometric_status ?? 'unknown',
                    'system_session_status' => $rec?->system_session_status ?? 'unknown',
                    'tcr_status' => $rec?->tcr_status ?? 'unknown',
                    'system_status' => $systemStatus,
                    'final_status' => $day->final_status ?? null,
                    'override_reason' => $day->override_reason ?? null,
                    'open_exceptions_count' => $dayExceptions->whereIn('status', ['open', 'under_review'])->count(),
                    'resolved_exceptions_count' => $dayExceptions->whereIn('status', ['resolved', 'waived'])->count(),
                ]);
            }
        }

        return $result;
    }
}
