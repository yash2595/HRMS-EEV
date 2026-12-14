<?php

namespace App\Services\Employees;

use App\Support\RequestMemo;

use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\AttendanceWorkModeInterval;
use App\Models\DesktopActivityInterval;
use App\Services\Attendance\AttendanceScheduleContextResolver;
use App\Services\Attendance\WorkModeSummaryCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Attendance alert automations (Dec 2026, spec §10 audit #30 — was PARTIAL).
 *
 * Four real, evaluated automations, all delivered through the existing
 * NotificationPublisher (in_app + email only — WhatsApp/SMS/push are spec
 * future scope and out of scope here; email rows are picked up by the
 * existing `notifications:dispatch` command + DeliverNotificationEmail job):
 *
 * 1. Late login — an employee's first clock-in of the day is after shift
 *    start + the shift's arrival grace. Employee + team lead(s) + primary
 *    manager. One alert per employee per day (occurrence key on the day).
 * 2. Idle alert — a desktop system_idle interval lasting at least the
 *    admin-configured idle threshold (IdleControlSetting, default 300s).
 *    Employee + team lead(s). One alert per idle episode (occurrence key
 *    on the interval id), never one per heartbeat.
 * 3. Logout reminder — an employee still clocked in from `lead` minutes
 *    before shift end until the missed-logout grace (PolicySettings)
 *    after shift end. Employee only. One per employee per day.
 * 4. Low productivity — a completed day's productivity % (the same
 *    effective active/(active+idle) figure the monthly analytics and the
 *    work-mode summary show, via WorkModeSummaryCalculator) below the
 *    admin-configured minimum (PolicySettings, default 60%). Evaluated
 *    only once the day is done (all sessions closed and past shift end,
 *    or a past work date). Employee + team lead(s). One per day.
 *
 * Every alert is a real evaluated condition: no alert is fabricated, and
 * re-running evaluation is idempotent — NotificationPublisher dedupes on
 * the idempotency key, so a second run creates nothing new.
 *
 * Delivery is governed by notification_rules like the existing reminders:
 * when an admin has configured a rule for an event, `enabled=false`
 * suppresses that automation; when no rule exists yet, the automation
 * runs with in_app delivery (the same default NotificationPublisher
 * applies). Channels and thresholds are admin-configurable through the
 * existing /admin/notification-rules and /admin/policy-settings
 * endpoints — the four events are registered in
 * AdminConfigurationService::EVENTS so they appear in the admin UI
 * without a new screen.
 *
 * Runs on demand via `notifications:evaluate` and automatically every
 * five minutes from the scheduler (routes/console.php).
 */
class AttendanceAlertService
{
    public const EVENT_LATE_LOGIN = 'attendance.late_login';

    public const EVENT_IDLE = 'attendance.idle_alert';

    public const EVENT_LOGOUT_REMINDER = 'attendance.logout_reminder';

    public const EVENT_LOW_PRODUCTIVITY = 'attendance.low_productivity';

    /** @var list<string> */
    public const EVENTS = [
        self::EVENT_LATE_LOGIN,
        self::EVENT_IDLE,
        self::EVENT_LOGOUT_REMINDER,
        self::EVENT_LOW_PRODUCTIVITY,
    ];

    public function __construct(
        private readonly NotificationPublisher $publisher,
        private readonly PolicySettings $policies,
        private readonly IdleControlSetting $idle,
        private readonly AttendanceScheduleContextResolver $schedules,
        private readonly WorkModeSummaryCalculator $calculator,
    ) {}

    /**
     * Evaluate all four automations as of $now (UTC now when omitted).
     *
     * @return array<string, int> Notifications actually created per event key.
     */
    public function evaluate(?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $created = [];
        foreach (self::EVENTS as $event) {
            $created[$event] = $this->ruleEnabled($event) ? match ($event) {
                self::EVENT_LATE_LOGIN => $this->lateLogins($now),
                self::EVENT_IDLE => $this->idleAlerts($now),
                self::EVENT_LOGOUT_REMINDER => $this->logoutReminders($now),
                self::EVENT_LOW_PRODUCTIVITY => $this->productivityAlerts($now),
            } : 0;
        }

        return $created;
    }

    // -- Late login ---------------------------------------------------------

    private function lateLogins(CarbonImmutable $now): int
    {
        $sent = 0;
        $days = AttendanceDay::query()
            ->whereBetween('work_date', [$now->subDays(2)->toDateString(), $now->toDateString()])
            ->get();
        foreach ($days as $day) {
            $firstCheckIn = AttendanceSession::query()->where('attendance_day_id', $day->getKey())
                ->where('status', 'active')->whereNotNull('check_in_at_utc')->min('check_in_at_utc');
            if ($firstCheckIn === null) {
                continue;
            }
            $schedule = $this->scheduleFor($day);
            if ($schedule === null || ! is_string($schedule['start_at_utc'] ?? null)) {
                continue;
            }
            $grace = (int) ($schedule['shift']['arrival_grace_minutes'] ?? 0);
            $deadline = CarbonImmutable::parse($schedule['start_at_utc'], 'UTC')->addMinutes($grace);
            $checkIn = CarbonImmutable::parse($firstCheckIn, 'UTC');
            if ($checkIn->lessThanOrEqualTo($deadline)) {
                continue;
            }
            $lateMinutes = $deadline->diffInMinutes($checkIn);
            $employee = $this->employeeRow((int) $day->employee_id);
            if ($employee === null) {
                continue;
            }
            $shiftStart = CarbonImmutable::parse($schedule['start_at_utc'], 'UTC')
                ->setTimezone($day->work_timezone)->format('H:i');
            $checkedIn = $checkIn->setTimezone($day->work_timezone)->format('H:i');
            foreach ($this->recipientsFor((int) $day->employee_id, true, true) as $recipientId) {
                $sent += (int) $this->publisher->publish(
                    $recipientId, self::EVENT_LATE_LOGIN, 'attendance', 'attendance_day', (int) $day->getKey(),
                    'Late login — '.$employee['name'],
                    $employee['name'].' clocked in at '.$checkedIn.' on '.$day->work_date->toDateString()
                    .', '.$lateMinutes.' minute(s) after the '.$shiftStart.' shift start'
                    .($grace > 0 ? ' (grace '.$grace.' min)' : '').'.',
                    'late-login:'.$day->getKey(),
                    null,
                    ['employee_id' => (int) $day->employee_id, 'employee_name' => $employee['name']],
                );
            }
        }

        return $sent;
    }

    // -- Idle alerts --------------------------------------------------------

    private function idleAlerts(CarbonImmutable $now): int
    {
        $threshold = $this->idle->effectiveThresholdSeconds();
        $sent = 0;
        $intervals = DesktopActivityInterval::query()
            ->where('activity_state', 'system_idle')
            ->where('ended_at_utc', '>=', $now->subHours(48)->format('Y-m-d H:i:s.u'))
            ->where('ended_at_utc', '<=', $now->format('Y-m-d H:i:s.u'))
            ->orderBy('ended_at_utc')->limit(500)
            ->get(['id', 'employee_id', 'attendance_day_id', 'started_at_utc', 'ended_at_utc']);
        foreach ($intervals as $interval) {
            // Carbon 3 diffIn* is signed ($other - $this): started→ended is positive.
            $seconds = (int) CarbonImmutable::parse($interval->started_at_utc, 'UTC')
                ->diffInSeconds(CarbonImmutable::parse($interval->ended_at_utc, 'UTC'));
            if ($seconds < $threshold) {
                continue;
            }
            $employee = $this->employeeRow((int) $interval->employee_id);
            if ($employee === null) {
                continue;
            }
            $day = AttendanceDay::query()->find($interval->attendance_day_id);
            $timezone = $day?->work_timezone ?? (string) config('app.business_timezone', 'Asia/Kolkata');
            $started = CarbonImmutable::parse($interval->started_at_utc, 'UTC')->setTimezone($timezone)->format('H:i');
            $ended = CarbonImmutable::parse($interval->ended_at_utc, 'UTC')->setTimezone($timezone)->format('H:i');
            foreach ($this->recipientsFor((int) $interval->employee_id, true, false) as $recipientId) {
                $sent += (int) $this->publisher->publish(
                    $recipientId, self::EVENT_IDLE, 'attendance', 'desktop_activity_interval', (int) $interval->getKey(),
                    'Idle alert — '.$employee['name'],
                    $employee['name'].' was idle for '.$this->formatDuration($seconds)
                    .' ('.$started.'–'.$ended.') during the work session; threshold is '
                    .$this->formatDuration($threshold).'.',
                    'idle-alert:'.$interval->getKey(),
                    null,
                    ['employee_id' => (int) $interval->employee_id, 'employee_name' => $employee['name']],
                );
            }
        }

        return $sent;
    }

    // -- Logout reminders ---------------------------------------------------

    private function logoutReminders(CarbonImmutable $now): int
    {
        $lead = $this->policies->notificationsLogoutReminderLeadMinutes();
        $grace = $this->policies->attendanceMissedLogoutGraceMinutes();
        $sent = 0;
        $days = AttendanceDay::query()
            ->whereBetween('work_date', [$now->subDays(1)->toDateString(), $now->toDateString()])
            ->get();
        foreach ($days as $day) {
            $open = AttendanceSession::query()->where('attendance_day_id', $day->getKey())
                ->where('status', 'active')->whereNotNull('check_in_at_utc')->whereNull('check_out_at_utc')
                ->orderBy('check_in_at_utc')->first(['id', 'employee_id', 'check_in_at_utc']);
            if ($open === null) {
                continue;
            }
            $schedule = $this->scheduleFor($day);
            if ($schedule === null || ! is_string($schedule['end_at_utc'] ?? null)) {
                continue;
            }
            $end = CarbonImmutable::parse($schedule['end_at_utc'], 'UTC');
            if ($now->lessThan($end->subMinutes($lead)) || $now->greaterThan($end->addMinutes($grace))) {
                continue;
            }
            $employee = $this->employeeRow((int) $day->employee_id);
            if ($employee === null || $employee['user_id'] === null) {
                continue;
            }
            $shiftEnd = $end->setTimezone($day->work_timezone)->format('H:i');
            $sent += (int) $this->publisher->publish(
                (int) $employee['user_id'], self::EVENT_LOGOUT_REMINDER, 'attendance', 'attendance_day', (int) $day->getKey(),
                'Time to log out — '.$employee['name'],
                'Your shift ends at '.$shiftEnd.' on '.$day->work_date->toDateString()
                .' and you are still clocked in. Please log out and submit your work summary.',
                'logout-reminder:'.$day->getKey(),
                null,
                ['employee_id' => (int) $day->employee_id, 'employee_name' => $employee['name']],
            );
        }

        return $sent;
    }

    // -- Low-productivity alerts --------------------------------------------

    private function productivityAlerts(CarbonImmutable $now): int
    {
        $minimum = $this->policies->notificationsMinProductivityPercent();
        $businessTimezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        $todayLocal = $now->setTimezone($businessTimezone)->toDateString();
        $sent = 0;
        $days = AttendanceDay::query()
            ->whereBetween('work_date', [$now->subDays(2)->toDateString(), $todayLocal])
            ->get();
        foreach ($days as $day) {
            $sessions = AttendanceSession::query()->where('attendance_day_id', $day->getKey())
                ->where('status', 'active')->whereNotNull('check_in_at_utc')->whereNotNull('check_out_at_utc')
                ->get(['id', 'check_in_at_utc', 'check_out_at_utc']);
            if ($sessions->isEmpty()) {
                continue;
            }
            // A day only counts once it is done: every session closed, and
            // either the work date is past or the shift has ended. A
            // mid-day partial day must never trigger a low-productivity alert.
            $openExists = AttendanceSession::query()->where('attendance_day_id', $day->getKey())
                ->where('status', 'active')->whereNotNull('check_in_at_utc')->whereNull('check_out_at_utc')->exists();
            if ($openExists) {
                continue;
            }
            $schedule = $this->scheduleFor($day);
            $workDate = $day->work_date->toDateString();
            $dayDone = $workDate < $todayLocal
                || ($schedule !== null && is_string($schedule['end_at_utc'] ?? null)
                    && $now->greaterThanOrEqualTo(CarbonImmutable::parse($schedule['end_at_utc'], 'UTC')));
            if (! $dayDone) {
                continue;
            }
            $totals = $this->dayTotals($day, $sessions, $schedule);
            $active = (int) ($totals['system_active_seconds'] ?? 0);
            $idleSeconds = (int) ($totals['system_idle_seconds'] ?? 0);
            if ($active + $idleSeconds === 0) {
                continue;
            }
            $percent = (int) round($active / ($active + $idleSeconds) * 100);
            if ($percent >= $minimum) {
                continue;
            }
            $employee = $this->employeeRow((int) $day->employee_id);
            if ($employee === null) {
                continue;
            }
            $productive = (int) ($totals['productive_hours_seconds'] ?? 0);
            foreach ($this->recipientsFor((int) $day->employee_id, true, false) as $recipientId) {
                $sent += (int) $this->publisher->publish(
                    $recipientId, self::EVENT_LOW_PRODUCTIVITY, 'attendance', 'attendance_day', (int) $day->getKey(),
                    'Low productivity — '.$employee['name'],
                    $employee['name'].' finished '.$workDate.' at '.$percent.'% productivity'
                    .' (minimum '.$minimum.'%): '.$this->formatDuration($active).' active, '
                    .$this->formatDuration($idleSeconds).' idle, '
                    .$this->formatDuration($productive).' productive hours.',
                    'low-productivity:'.$day->getKey(),
                    null,
                    ['employee_id' => (int) $day->employee_id, 'employee_name' => $employee['name']],
                );
            }
        }

        return $sent;
    }

    // -- Shared helpers -----------------------------------------------------

    /** @return array<string, mixed>|null */
    private function scheduleFor(AttendanceDay $day): ?array
    {
        try {
            return $this->schedules->forDay($day);
        } catch (\Throwable) {
            // An unresolvable schedule (ambiguous local time, bad timezone)
            // must never break the whole evaluation run; that day is skipped.
            return null;
        }
    }

    /**
     * Same day inputs as WorkModeService::dailySummary, so the alert's
     * percentage reconciles exactly with the portal's work-mode summary
     * and monthly analytics for the same day.
     *
     * @param  \Illuminate\Support\Collection<int, AttendanceSession>  $sessions
     * @return array<string, mixed>
     */
    private function dayTotals(AttendanceDay $day, $sessions, ?array $schedule): array
    {
        $ids = $sessions->pluck('id')->all();
        $breaks = $ids === [] ? collect() : DB::table('attendance_break_sessions')
            ->whereIn('attendance_session_id', $ids)->where('status', 'ended')
            ->get(['started_at_utc', 'ended_at_utc']);
        $modes = $ids === [] ? collect() : AttendanceWorkModeInterval::query()
            ->whereIn('attendance_session_id', $ids)->whereNotNull('ended_at_utc')
            ->get(['mode', 'started_at_utc', 'ended_at_utc']);
        $activityQuery = DesktopActivityInterval::query()->whereIn('attendance_session_id', $ids);
        if (RequestMemo::hasTable('attendance_policy_decisions')) {
            $activityQuery
                ->addSelect(['policy_countable' => DB::table('attendance_policy_decisions as decisions')
                    ->select('countable')->whereColumn('decisions.desktop_activity_interval_id', 'desktop_activity_intervals.id')
                    ->orderByDesc('evaluated_at_utc')->orderByDesc('id')->limit(1)])
                ->addSelect(['policy_count_reason' => DB::table('attendance_policy_decisions as decisions')
                    ->select('count_reason')->whereColumn('decisions.desktop_activity_interval_id', 'desktop_activity_intervals.id')
                    ->orderByDesc('evaluated_at_utc')->orderByDesc('id')->limit(1)]);
        }
        $activity = $ids === [] ? collect() : $activityQuery
            ->get(['activity_state', 'connectivity_state', 'client_end_reason', 'started_at_utc', 'ended_at_utc']);
        $approvedMinutes = (int) DB::table('overtime_requests')
            ->where('attendance_day_id', $day->getKey())->where('status', 'approved')->sum('approved_minutes');
        $workDate = $day->work_date->toDateString();

        return $this->calculator->calculateActivity(
            $sessions->map(fn (AttendanceSession $s): array => ['started_at_utc' => $s->check_in_at_utc, 'ended_at_utc' => $s->check_out_at_utc])->all(),
            $breaks->map(fn ($r): array => ['started_at_utc' => $r->started_at_utc, 'ended_at_utc' => $r->ended_at_utc])->all(),
            $modes->map(fn (AttendanceWorkModeInterval $m): array => ['mode' => $m->mode, 'started_at_utc' => $m->started_at_utc, 'ended_at_utc' => $m->ended_at_utc])->all(),
            $activity->map(fn ($r): array => [
                'activity_state' => $r->activity_state,
                'connection_state' => $r->connectivity_state,
                'client_end_reason' => $r->client_end_reason,
                'policy_countable' => ($r->policy_countable ?? null) !== null && (bool) $r->policy_countable,
                'policy_count_reason' => $r->policy_count_reason ?? null,
                'started_at_utc' => $r->started_at_utc,
                'ended_at_utc' => $r->ended_at_utc,
            ])->all(),
            is_string($schedule['start_at_utc'] ?? null) ? $schedule['start_at_utc'] : null,
            is_string($schedule['end_at_utc'] ?? null) ? $schedule['end_at_utc'] : null,
            $approvedMinutes,
            $this->idle->effectiveThresholdSeconds(),
            $this->idle->getAdjustment((int) $day->employee_id, $workDate)['seconds'],
        );
    }

    /**
     * Recipients for an alert about one employee: the employee's own user,
     * plus their team lead(s) and/or primary reporting manager when asked.
     * These are personal alerts to named people, so — unlike the approval
     * review queues — no permission gate applies; the publisher still
     * drops recipients whose account cannot complete authentication.
     *
     * @return list<int>
     */
    private function recipientsFor(int $employeeId, bool $includeTeamLeads, bool $includeManager): array
    {
        $employee = $this->employeeRow($employeeId);
        $userIds = $employee !== null && $employee['user_id'] !== null ? [(int) $employee['user_id']] : [];
        $at = CarbonImmutable::now('UTC');
        if ($includeTeamLeads) {
            $leads = DB::table('team_members as members')
                ->join('teams', 'teams.id', '=', 'members.team_id')
                ->join('team_lead_assignments as leadership', 'leadership.team_id', '=', 'members.team_id')
                ->join('employees as leaders', 'leaders.id', '=', 'leadership.employee_id')
                ->where('members.employee_id', $employeeId)->where('members.status', 'active')
                ->where('members.effective_from', '<=', $at)
                ->where(fn ($query) => $query->whereNull('members.effective_to')->orWhere('members.effective_to', '>', $at))
                ->where('teams.status', 'active')->whereNull('teams.deleted_at')
                ->where('leadership.status', 'active')->where('leadership.effective_from', '<=', $at)
                ->where(fn ($query) => $query->whereNull('leadership.effective_to')->orWhere('leadership.effective_to', '>', $at))
                ->where('leaders.status', 'active')->whereNull('leaders.archived_at')
                ->whereNotNull('leaders.user_id')
                ->pluck('leaders.user_id');
            foreach ($leads as $leadId) {
                $userIds[] = (int) $leadId;
            }
        }
        if ($includeManager) {
            $managerUserId = DB::table('reporting_relationships as reports')
                ->join('employees as managers', 'managers.id', '=', 'reports.reports_to_employee_id')
                ->where('reports.employee_id', $employeeId)->where('reports.relationship_type', 'primary')
                ->where('reports.status', 'active')->where('reports.effective_from', '<=', $at)
                ->where(fn ($query) => $query->whereNull('reports.effective_to')->orWhere('reports.effective_to', '>', $at))
                ->where('managers.status', 'active')->whereNull('managers.archived_at')
                ->whereNotNull('managers.user_id')
                ->value('managers.user_id');
            if ($managerUserId !== null) {
                $userIds[] = (int) $managerUserId;
            }
        }

        return array_values(array_unique($userIds));
    }

    /** @return array{name: string, user_id: int|null}|null */
    private function employeeRow(int $employeeId): ?array
    {
        $row = DB::table('employees as employees')->join('users', 'users.id', '=', 'employees.user_id')
            ->where('employees.id', $employeeId)->first(['users.name', 'employees.user_id']);
        if ($row === null) {
            return null;
        }

        return ['name' => (string) $row->name, 'user_id' => $row->user_id === null ? null : (int) $row->user_id];
    }

    private function ruleEnabled(string $eventKey): bool
    {
        if (! RequestMemo::hasTable('notification_rules')) {
            return true;
        }
        $rule = DB::table('notification_rules')->where('event_key', $eventKey)->where('status', 'active')
            ->orderByDesc('version')->first();

        return $rule === null || (bool) $rule->enabled;
    }

    private function formatDuration(int $seconds): string
    {
        $minutes = intdiv($seconds, 60);
        $remainder = $seconds % 60;

        return $minutes > 0 ? $minutes.'m '.str_pad((string) $remainder, 2, '0', STR_PAD_LEFT).'s' : $seconds.'s';
    }
}
