<?php

namespace App\Services\Attendance;

use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\DesktopActivityInterval;
use App\Models\DesktopDevice;
use App\Models\Employee;
use App\Models\OvertimeRequest;
use App\Models\User;
use App\Services\Desktop\LiveUpdatesService;
use App\Services\Employees\PolicySettings;
use App\Services\Shifts\WorkScheduleResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Admin dashboard live panels (Dec 2026, spec-gaps Group 4 — PDF §4/§5).
 *
 * Read-only aggregates over data the portal already records; no new tables.
 * - Presence list: who is active / idle / offline right now. Presence uses
 *   the SAME definition as the SSE feed (LiveUpdatesService::presenceFor):
 *   an open session today plus a fresh desktop heartbeat
 *   (PolicySettings::desktopPresenceOnlineSeconds); the device's
 *   last_activity_state decides active vs idle. Today active/idle seconds
 *   come from the countable desktop intervals, same subquery as presenceFor.
 * - Late logins: today's first check-in vs the resolved shift start, using
 *   the shift's arrival_grace_minutes — the SAME late_minutes definition as
 *   AttendanceSummaryCalculator (late only when past start + grace).
 *   Employees with no resolved shift, a weekly-off day, or no check-in yet
 *   are not late; a schedule that fails to resolve is skipped, never fatal.
 * - Overtime panel: today's overtime requests by status, with approved
 *   minutes/hours for the day. "Pending" means submitted + reported
 *   (both await a Team Lead decision; the review queue itself only lists
 *   submitted ones).
 *
 * Gated by the same org-snapshot permission as the SSE feed
 * (desktop.presence.view.all or attendance.history.view.all) — the admin
 * dashboard page itself additionally requires organization.dashboard.view.
 */
class AdminDashboardLiveService
{
    public function __construct(
        private readonly LiveUpdatesService $live,
        private readonly WorkScheduleResolver $schedules,
        private readonly AttendanceSummaryCalculator $summary,
        private readonly PolicySettings $policies,
    ) {}

    /** @return array<string, mixed> */
    public function live(User $actor, int $perPage = 200, int $page = 1): array
    {
        abort_unless($this->live->canSeeOrgSnapshot($actor), 403);

        // 20s cache: kai Admin ek saath poll karein to presence/late/
        // overtime ka poora compute baar-baar nahi chalega.
        return Cache::remember(
            'admin-dash-live:'.$actor->getKey().':'.$perPage.':'.$page,
            20,
            fn (): array => $this->computeLive($actor, $perPage, $page),
        );
    }

    /** @return array<string, mixed> */
    private function computeLive(User $actor, int $perPage = 200, int $page = 1): array
    {

        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        $today = CarbonImmutable::now($timezone)->toDateString();
        $now = CarbonImmutable::now('UTC');

        return [
            'date' => $today,
            'timezone' => $timezone,
            'generated_at_utc' => $now->toIso8601String(),
            'refresh_interval_ms' => 30000,
            'presence' => $this->presence($today, $now, min(max($perPage, 1), 500), max($page, 1)),
            'late_logins' => $this->lateLogins($today, $now),
            'overtime' => $this->overtime($today),
        ];
    }

    /**
     * Presence rows are capped/paginated (default 200, max 500) with
     * meta total; counts stay organisation-wide. Today seconds are
     * fetched only for the returned page, and the countable-interval
     * filter uses a window-function join instead of a per-interval
     * correlated subquery.
     *
     * @return array<string, mixed>
     */
    private function presence(string $today, CarbonImmutable $now, int $perPage = 200, int $page = 1): array
    {
        $onlineSeconds = $this->policies->desktopPresenceOnlineSeconds();
        $futureBound = $now->addSeconds(max(0, (int) config('desktop.maximum_future_skew_seconds', 30)));

        $employees = Employee::query()
            ->with(['user:id,name', 'designation:id,department_id', 'designation.department:id,name'])
            ->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at')
            ->orderBy('id')
            ->get(['id', 'user_id', 'designation_id', 'employee_number', 'first_name', 'last_name']);

        $devices = DesktopDevice::query()->where('status', 'active')
            ->whereNotNull('access_token_id')
            ->where('credential_expires_at_utc', '>', $now->format('Y-m-d H:i:s.u'))
            ->whereNotNull('last_heartbeat_at_utc')
            ->orderByDesc('last_heartbeat_at_utc')
            ->get(['employee_id', 'device_name', 'last_heartbeat_at_utc', 'last_activity_state'])
            ->unique('employee_id')
            ->keyBy('employee_id');

        $openSessions = AttendanceSession::query()
            ->join('attendance_days as days', 'days.id', '=', 'attendance_sessions.attendance_day_id')
            ->where('days.work_date', $today)
            ->where('attendance_sessions.status', 'active')
            ->whereNotNull('attendance_sessions.check_in_at_utc')
            ->whereNull('attendance_sessions.check_out_at_utc')
            ->get(['attendance_sessions.employee_id', 'attendance_sessions.check_in_at_utc'])
            ->keyBy('employee_id');

        $rows = [];
        $counts = ['active' => 0, 'idle' => 0, 'offline' => 0];
        foreach ($employees as $employee) {
            $id = (int) $employee->getKey();
            $device = $devices->get($id);
            $session = $openSessions->get($id);
            $heartbeatAt = $device?->last_heartbeat_at_utc === null
                ? null
                : CarbonImmutable::parse($device->last_heartbeat_at_utc)->utc();
            $fresh = $heartbeatAt !== null
                && $heartbeatAt->addSeconds($onlineSeconds)->greaterThanOrEqualTo($now)
                && $heartbeatAt->lessThanOrEqualTo($futureBound);
            $presence = 'offline';
            if ($session !== null && $fresh) {
                $presence = $device->last_activity_state === 'system_idle' ? 'idle' : 'active';
            }
            $counts[$presence]++;

            $rows[] = [
                'employee_id' => $id,
                'employee_number' => $employee->employee_number,
                'full_name' => $this->employeeName($employee),
                'department_id' => $employee->designation?->department_id,
                'department_name' => $employee->designation?->department?->name,
                'presence' => $presence,
                'clocked_in' => $session !== null,
                'clock_in_at_utc' => $session === null ? null : CarbonImmutable::parse($session->check_in_at_utc)->utc()->toIso8601String(),
                'device_name' => $device?->device_name,
                'last_heartbeat_at_utc' => $heartbeatAt?->toIso8601String(),
                'idle_since_utc' => null,
                'today_active_seconds' => 0,
                'today_idle_seconds' => 0,
            ];
        }

        // Active first, then idle, then offline; alphabetical inside each band.
        $order = ['active' => 0, 'idle' => 1, 'offline' => 2];
        usort($rows, static fn (array $a, array $b): int => ($order[$a['presence']] <=> $order[$b['presence']])
            ?: strcasecmp((string) $a['full_name'], (string) $b['full_name']));

        $total = count($rows);
        $pageRows = array_slice($rows, ($page - 1) * $perPage, $perPage);
        $pageEmployeeIds = array_column($pageRows, 'employee_id');

        if ($pageEmployeeIds !== []) {
            // Bound the window function to today's intervals for this
            // page of employees (go-live audit 2026-12-16): unbounded, it
            // window-sorted the entire attendance_policy_decisions table
            // on every 15s poll, growing ~1,920 rows/employee/day.
            $latestDecisions = DB::table('attendance_policy_decisions')
                ->select('desktop_activity_interval_id', 'countable')
                ->selectRaw('ROW_NUMBER() OVER (PARTITION BY desktop_activity_interval_id ORDER BY evaluated_at_utc DESC, id DESC) AS rn')
                ->whereIn('desktop_activity_interval_id', function ($query) use ($today, $pageEmployeeIds): void {
                    $query->select('desktop_activity_intervals.id')
                        ->from('desktop_activity_intervals')
                        ->join('attendance_days as bound_days', 'bound_days.id', '=', 'desktop_activity_intervals.attendance_day_id')
                        ->where('bound_days.work_date', $today)
                        ->whereIn('desktop_activity_intervals.employee_id', $pageEmployeeIds);
                });
            $intervals = DesktopActivityInterval::query()
                ->join('attendance_days as days', 'days.id', '=', 'desktop_activity_intervals.attendance_day_id')
                ->joinSub($latestDecisions, 'latest_decisions', function ($join): void {
                    $join->on('latest_decisions.desktop_activity_interval_id', '=', 'desktop_activity_intervals.id')
                        ->where('latest_decisions.rn', 1)
                        ->where('latest_decisions.countable', 1);
                })
                ->where('days.work_date', $today)
                ->whereIn('desktop_activity_intervals.employee_id', $pageEmployeeIds)
                ->get(['desktop_activity_intervals.employee_id', 'desktop_activity_intervals.activity_state', 'desktop_activity_intervals.started_at_utc', 'desktop_activity_intervals.ended_at_utc']);

            $todaySeconds = [];
            $idleSince = [];
            foreach ($intervals as $row) {
                $id = (int) $row->employee_id;
                $seconds = CarbonImmutable::parse($row->ended_at_utc)->getTimestamp()
                    - CarbonImmutable::parse($row->started_at_utc)->getTimestamp();
                $todaySeconds[$id] ??= ['active_seconds' => 0, 'idle_seconds' => 0];
                if ($row->activity_state === 'system_active') {
                    $todaySeconds[$id]['active_seconds'] += $seconds;
                } elseif ($row->activity_state === 'system_idle') {
                    $todaySeconds[$id]['idle_seconds'] += $seconds;
                    $started = CarbonImmutable::parse($row->started_at_utc);
                    if (! isset($idleSince[$id]) || $started->lessThan($idleSince[$id])) {
                        $idleSince[$id] = $started;
                    }
                }
            }
            foreach ($pageRows as &$row) {
                $id = $row['employee_id'];
                $row['today_active_seconds'] = (int) ($todaySeconds[$id]['active_seconds'] ?? 0);
                $row['today_idle_seconds'] = (int) ($todaySeconds[$id]['idle_seconds'] ?? 0);
                $row['idle_since_utc'] = $row['presence'] === 'idle' && isset($idleSince[$id])
                    ? $idleSince[$id]->utc()->toIso8601String() : null;
            }
            unset($row);
        }

        return [
            'counts' => $counts,
            'employees' => array_values($pageRows),
            'meta' => ['total' => $total, 'per_page' => $perPage, 'current_page' => $page],
        ];
    }

    /** @return array<string, mixed> */
    private function lateLogins(string $today, CarbonImmutable $now): array
    {
        $days = AttendanceDay::query()
            ->with(['employee.user', 'employee.designation.department'])
            ->where('work_date', $today)
            ->orderBy('employee_id')->get();

        // Batch: one sessions query + one breaks query for all of
        // today's days instead of two queries per employee.
        $dayIds = $days->pluck('id')->all();
        $sessionsByDay = $dayIds === [] ? collect() : AttendanceSession::query()
            ->whereIn('attendance_day_id', $dayIds)
            ->where('status', 'active')
            ->whereNotNull('check_in_at_utc')
            ->orderBy('check_in_at_utc')
            ->get(['attendance_day_id', 'check_in_at_utc', 'check_out_at_utc'])
            ->groupBy('attendance_day_id');
        $breaksByDay = $dayIds === [] ? collect() : DB::table('attendance_break_sessions')
            ->whereIn('attendance_day_id', $dayIds)->where('status', 'ended')
            ->get(['attendance_day_id', 'started_at_utc', 'ended_at_utc'])
            ->groupBy('attendance_day_id');

        // Batch schedule resolution (round-2 load sweep): the common
        // shift is identical for everyone today, so resolveMany computes
        // it once instead of ~7 queries per employee on this 15s poll.
        $employeesById = [];
        foreach ($days as $day) {
            if ($day->employee instanceof Employee) {
                $employeesById[(int) $day->employee->getKey()] = $day->employee;
            }
        }
        try {
            $schedulesByEmployee = $this->schedules->resolveMany(array_values($employeesById), $today);
        } catch (RuntimeException) {
            $schedulesByEmployee = [];
        }

        $rows = [];
        foreach ($days as $day) {
            $employee = $day->employee;
            if (! $employee instanceof Employee || $employee->status !== 'active') {
                continue;
            }
            $sessions = $sessionsByDay->get($day->getKey(), collect());
            if ($sessions->isEmpty()) {
                continue;
            }
            $schedule = $schedulesByEmployee[(int) $employee->getKey()] ?? null;
            if ($schedule === null || (bool) ($schedule['is_weekly_off'] ?? false) || ! isset($schedule['start_at_utc'])) {
                continue;
            }
            $breaks = $breaksByDay->get($day->getKey(), collect())
                ->map(fn ($row): array => ['started_at_utc' => $row->started_at_utc, 'ended_at_utc' => $row->ended_at_utc])
                ->all();
            $calc = $this->summary->calculate(
                $schedule,
                $sessions->map(fn ($s): array => ['check_in_at_utc' => $s->check_in_at_utc, 'check_out_at_utc' => $s->check_out_at_utc])->all(),
                $breaks,
                $now,
            );
            $lateMinutes = (int) ($calc['late_minutes'] ?? 0);
            if ($lateMinutes <= 0) {
                continue;
            }
            $rows[] = [
                'employee_id' => (int) $employee->getKey(),
                'employee_number' => $employee->employee_number,
                'full_name' => $this->employeeName($employee),
                'department_name' => $employee->designation?->department?->name,
                'shift_start_at_utc' => CarbonImmutable::parse($schedule['start_at_utc'])->utc()->toIso8601String(),
                'shift_start_local' => CarbonImmutable::parse($schedule['start_at_utc'])
                    ->setTimezone($schedule['schedule']['timezone'] ?? 'Asia/Kolkata')->format('H:i'),
                'first_check_in_at_utc' => CarbonImmutable::parse($sessions->first()->check_in_at_utc)->utc()->toIso8601String(),
                'arrival_grace_minutes' => (int) ($schedule['shift']['arrival_grace_minutes'] ?? 0),
                'late_by_minutes' => $lateMinutes,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $b['late_by_minutes'] <=> $a['late_by_minutes']);

        return ['count' => count($rows), 'rows' => $rows];
    }

    /** @return array<string, mixed> */
    private function overtime(string $today): array
    {
        $requests = OvertimeRequest::query()
            ->with('employee.user')
            ->where('work_date', $today)
            ->orderByDesc('id')->get();

        $byStatus = [];
        $approvedMinutes = 0;
        $rows = [];
        foreach ($requests as $request) {
            $status = (string) $request->status;
            $byStatus[$status] = ($byStatus[$status] ?? 0) + 1;
            if ($status === 'approved') {
                $approvedMinutes += (int) ($request->approved_minutes ?? 0);
            }
            $rows[] = [
                'id' => (int) $request->getKey(),
                'employee_id' => (int) $request->employee_id,
                'employee_number' => $request->employee?->employee_number,
                'full_name' => $request->employee === null ? null : $this->employeeName($request->employee),
                'status' => $status,
                'requested_minutes' => (int) $request->requested_minutes,
                'approved_minutes' => $request->approved_minutes === null ? null : (int) $request->approved_minutes,
                'planned_start_at_utc' => $request->planned_start_at_utc === null ? null : CarbonImmutable::parse($request->planned_start_at_utc)->utc()->toIso8601String(),
                'planned_end_at_utc' => $request->planned_end_at_utc === null ? null : CarbonImmutable::parse($request->planned_end_at_utc)->utc()->toIso8601String(),
            ];
        }

        return [
            'count' => $requests->count(),
            'pending_count' => ($byStatus['submitted'] ?? 0) + ($byStatus['reported'] ?? 0),
            'counts_by_status' => $byStatus,
            'approved_minutes' => $approvedMinutes,
            'approved_hours' => round($approvedMinutes / 60, 2),
            'requests' => $rows,
        ];
    }

    private function employeeName(Employee $employee): ?string
    {
        $name = trim(($employee->first_name ?? '').' '.($employee->last_name ?? ''));

        return $name !== '' ? $name : ($employee->user?->name ?? $employee->full_name ?? null);
    }
}
