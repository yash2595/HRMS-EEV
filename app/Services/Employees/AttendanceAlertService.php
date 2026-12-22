<?php

namespace App\Services\Employees;

use App\Support\RequestMemo;
use App\Support\HolidayCalendar;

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
 * 2. Idle alert — a desktop idle EPISODE lasting at least the
 *    admin-configured idle threshold (IdleControlSetting, default 300s).
 *    The companion splits tracking into short slices (heartbeat checkpoint
 *    every ~15s, segment cap 240s), so no single system_idle interval can
 *    ever reach 300s: contiguous idle slices are aggregated into one
 *    episode before the threshold is applied (retroactive rule: 301s of
 *    no input = the full 301s idle). Employee + team lead(s). One alert
 *    per episode (occurrence key on session + episode start, plus an
 *    overlap guard against already-sent alerts), never one per slice.
 *    Evaluated near-real-time on the desktop interval-sync and heartbeat
 *    paths (evaluateIdleForEmployee), not only by the scheduler — the
 *    Render free plan runs no scheduler, so scheduler-only evaluation
 *    meant live idle alerts effectively never fired (2026-12-14).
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
 * Runs on demand via `notifications:evaluate`, automatically every
 * five minutes from the scheduler (routes/console.php — production
 * deploy must run `php artisan schedule:run` every minute for that),
 * and, for idle only, near-real-time from the desktop sync/heartbeat
 * paths via evaluateIdleForEmployee().
 */
class AttendanceAlertService
{
    public const EVENT_LATE_LOGIN = 'attendance.late_login';

    public const EVENT_IDLE = 'attendance.idle_alert';

    public const EVENT_LOGOUT_REMINDER = 'attendance.logout_reminder';

    public const EVENT_LOW_PRODUCTIVITY = 'attendance.low_productivity';

    // Attendance warning notifications (spec-compliance build, worker 1):
    // absent / missing clock-in / missing clock-out, plus the missing-TCR
    // escalation. Same dedupe + notification_rules governance as above.
    public const EVENT_ABSENT = 'attendance.absent';

    public const EVENT_MISSING_CLOCK_IN = 'attendance.missing_clock_in';

    public const EVENT_MISSING_CLOCK_OUT = 'attendance.missing_clock_out';

    public const EVENT_TCR_ESCALATION = 'tcr.missing_escalation';

    /** @var list<string> */
    public const EVENTS = [
        self::EVENT_LATE_LOGIN,
        self::EVENT_IDLE,
        self::EVENT_LOGOUT_REMINDER,
        self::EVENT_LOW_PRODUCTIVITY,
        self::EVENT_ABSENT,
        self::EVENT_MISSING_CLOCK_IN,
        self::EVENT_MISSING_CLOCK_OUT,
        self::EVENT_TCR_ESCALATION,
    ];

    /** @var list<string> Events evaluated lazily on portal load (no scheduler dependency). */
    public const WARNING_EVENTS = [
        self::EVENT_ABSENT,
        self::EVENT_MISSING_CLOCK_IN,
        self::EVENT_MISSING_CLOCK_OUT,
        self::EVENT_TCR_ESCALATION,
    ];

    /**
     * Minutes after the common shift start at which a still-missing
     * clock-in becomes a warning. Operational warning point only — it
     * affects no pay/attendance status; Admin can suppress the whole
     * automation via its notification rule.
     */
    private const MISSING_CLOCK_IN_WARNING_AFTER_START_MINUTES = 60;

    public function __construct(
        private readonly NotificationPublisher $publisher,
        private readonly PolicySettings $policies,
        private readonly IdleControlSetting $idle,
        private readonly AttendanceScheduleContextResolver $schedules,
        private readonly WorkModeSummaryCalculator $calculator,
        private readonly OfficeHoursSetting $officeHours,
    ) {}

    /**
     * Evaluate all automations as of $now (UTC now when omitted).
     *
     * @return array<string, int> Notifications actually created per event key.
     */
    public function evaluate(?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $created = [];
        foreach (self::EVENTS as $event) {
            $created[$event] = $this->ruleEnabled($event) ? $this->evaluateEvent($event, $now) : 0;
        }

        return $created;
    }

    /**
     * Lazy evaluation of just the attendance warnings + TCR escalation,
     * called on portal load (MeController) like the missing-TCR reminder
     * — the Render free plan runs no scheduler, so warnings must not
     * depend on one. Deduped by occurrence key; safe to call often
     * (the caller throttles with a cache lock).
     *
     * @return array<string, int>
     */
    public function evaluateAttendanceWarnings(?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $created = [];
        foreach (self::WARNING_EVENTS as $event) {
            $created[$event] = $this->ruleEnabled($event) ? $this->evaluateEvent($event, $now) : 0;
        }

        return $created;
    }

    private function evaluateEvent(string $event, CarbonImmutable $now): int
    {
        return match ($event) {
            self::EVENT_LATE_LOGIN => $this->lateLogins($now),
            self::EVENT_IDLE => $this->idleAlerts($now),
            self::EVENT_LOGOUT_REMINDER => $this->logoutReminders($now),
            self::EVENT_LOW_PRODUCTIVITY => $this->productivityAlerts($now),
            self::EVENT_ABSENT => $this->absentWarnings($now),
            self::EVENT_MISSING_CLOCK_IN => $this->missingClockInWarnings($now),
            self::EVENT_MISSING_CLOCK_OUT => $this->missingClockOutWarnings($now),
            self::EVENT_TCR_ESCALATION => $this->missingTcrEscalations($now),
            default => 0,
        };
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

    /**
     * Near-real-time idle evaluation for ONE employee, called from the
     * desktop interval-sync path (after the batch commits) and from the
     * heartbeat path on the transition into system_idle. This is what
     * makes the alert fire within seconds of the threshold crossing
     * instead of waiting for a scheduler that may not exist in the
     * deployment. Idempotent: re-evaluating the same episode (duplicate
     * sync, heartbeat + sync both firing, scheduler backstop) creates
     * no duplicate notification.
     *
     * @return int Notifications actually created.
     */
    public function evaluateIdleForEmployee(int $employeeId, ?CarbonImmutable $now = null): int
    {
        if (! $this->ruleEnabled(self::EVENT_IDLE)) {
            return 0;
        }

        return $this->idleAlerts(($now ?? CarbonImmutable::now('UTC'))->utc(), $employeeId);
    }

    /**
     * Maximum gap between two idle slices that still counts as the same
     * episode. The companion checkpoints every heartbeat (~15s) and the
     * next slice starts where the previous ended (sample gap a few
     * seconds at most), so 30s bridges checkpoint/sample jitter without
     * merging two genuinely separate idle stretches.
     */
    private const IDLE_EPISODE_GAP_TOLERANCE_SECONDS = 30;

    private function idleAlerts(CarbonImmutable $now, ?int $onlyEmployeeId = null): int
    {
        $threshold = $this->idle->effectiveThresholdSeconds();
        $sent = 0;
        $query = DesktopActivityInterval::query()
            ->where('activity_state', 'system_idle')
            ->where('ended_at_utc', '>=', $now->subHours(48)->format('Y-m-d H:i:s.u'))
            ->where('ended_at_utc', '<=', $now->format('Y-m-d H:i:s.u'));
        if ($onlyEmployeeId !== null) {
            $query->where('employee_id', $onlyEmployeeId);
        }
        // Newest first with a generous cap, then re-sorted ascending for
        // grouping: the old ascending limit(500) silently dropped every
        // recent slice once 500 older ones existed (one idle employee
        // produces ~240 slices/hour at the 15s checkpoint cadence).
        $intervals = $query
            ->orderByDesc('started_at_utc')->orderByDesc('id')->limit(20000)
            ->get(['id', 'employee_id', 'attendance_day_id', 'attendance_session_id', 'started_at_utc', 'ended_at_utc'])
            ->sortBy(fn (DesktopActivityInterval $row): array => [
                (int) $row->employee_id,
                (int) $row->attendance_session_id,
                CarbonImmutable::parse($row->started_at_utc, 'UTC')->getTimestamp(),
                (int) $row->getKey(),
            ])
            ->values();

        // Aggregate contiguous idle slices into episodes. A single slice
        // is capped at 240s by the companion segment limit and usually
        // ~15s (heartbeat checkpoint), so thresholding single intervals
        // could never fire — that was the live bug (2026-12-14 video:
        // Electron idle, no notification, dashboard idle 22s).
        $episodes = [];
        foreach ($intervals as $interval) {
            $started = CarbonImmutable::parse($interval->started_at_utc, 'UTC');
            $ended = CarbonImmutable::parse($interval->ended_at_utc, 'UTC');
            if ($ended->lessThanOrEqualTo($started)) {
                continue;
            }
            $lastIndex = array_key_last($episodes);
            $last = $lastIndex === null ? null : $episodes[$lastIndex];
            if ($last !== null
                && $last['employee_id'] === (int) $interval->employee_id
                && $last['attendance_session_id'] === (int) $interval->attendance_session_id
                && $started->lessThanOrEqualTo($last['ended']->addSeconds(self::IDLE_EPISODE_GAP_TOLERANCE_SECONDS))) {
                // Count only the part past the episode's current end so
                // an overlapping slice can never double-count seconds.
                $countedFrom = $started->greaterThan($last['ended']) ? $started : $last['ended'];
                if ($ended->greaterThan($countedFrom)) {
                    $episodes[$lastIndex]['seconds'] += (int) $countedFrom->diffInSeconds($ended);
                }
                if ($ended->greaterThan($last['ended'])) {
                    $episodes[$lastIndex]['ended'] = $ended;
                }
                $episodes[$lastIndex]['interval_ids'][] = (int) $interval->getKey();
                continue;
            }
            $episodes[] = [
                'employee_id' => (int) $interval->employee_id,
                'attendance_day_id' => $interval->attendance_day_id === null ? null : (int) $interval->attendance_day_id,
                'attendance_session_id' => (int) $interval->attendance_session_id,
                'first_interval_id' => (int) $interval->getKey(),
                'interval_ids' => [(int) $interval->getKey()],
                'started' => $started,
                'ended' => $ended,
                // Carbon 3 diffIn* is signed ($other - $this): started→ended is positive.
                'seconds' => (int) $started->diffInSeconds($ended),
            ];
        }

        $alreadyAlerted = $this->alreadyAlertedIdleEpisodes($now);
        foreach ($episodes as $episode) {
            // Retroactive rule: idle starts only AFTER the threshold
            // (301s of no input at the 300s default), matching the
            // companion classifier (idleSeconds > threshold). An episode
            // of exactly the threshold is not idle yet — no alert.
            if ($episode['seconds'] <= $threshold) {
                continue;
            }
            $employee = $this->employeeRow($episode['employee_id']);
            if ($employee === null) {
                continue;
            }
            $day = $episode['attendance_day_id'] === null
                ? null
                : AttendanceDay::query()->find($episode['attendance_day_id']);
            $timezone = $day?->work_timezone ?? (string) config('app.business_timezone', 'Asia/Kolkata');
            $startedLabel = $episode['started']->setTimezone($timezone)->format('H:i');
            $endedLabel = $episode['ended']->setTimezone($timezone)->format('H:i');
            foreach ($this->recipientsFor($episode['employee_id'], true, false, true, true) as $recipientId) {
                if ($this->idleEpisodeAlreadyAlerted($alreadyAlerted, $recipientId, $episode)) {
                    continue;
                }
                $sent += (int) $this->publisher->publish(
                    $recipientId, self::EVENT_IDLE, 'attendance', 'desktop_activity_interval', $episode['first_interval_id'],
                    'Idle alert — '.$employee['name'],
                    $employee['name'].' was idle for '.$this->formatDuration($episode['seconds'])
                    .' ('.$startedLabel.'–'.$endedLabel.') during the work session; threshold is '
                    .$this->formatDuration($threshold).'.',
                    'idle-alert:episode:'.$episode['attendance_session_id'].':'.$episode['started']->getTimestamp(),
                    null,
                    [
                        'employee_id' => $episode['employee_id'],
                        'employee_name' => $employee['name'],
                        'attendance_session_id' => $episode['attendance_session_id'],
                        'idle_seconds' => $episode['seconds'],
                        'idle_threshold_seconds' => $threshold,
                        'idle_episode_started_at_utc' => $episode['started']->format('Y-m-d\\TH:i:s.u\\Z'),
                        'idle_episode_ended_at_utc' => $episode['ended']->format('Y-m-d\\TH:i:s.u\\Z'),
                    ],
                );
            }
        }

        return $sent;
    }

    /**
     * Idle alerts already sent recently, for the overlap guard. The
     * occurrence key alone is not enough: if earlier slices of an
     * episode sync late (retroactive reclassification), the episode
     * start moves earlier and the key changes, which would re-alert
     * the same episode. Any already-sent alert whose recorded episode
     * range overlaps this episode (or, for pre-aggregation rows, whose
     * reference interval is one of this episode's slices) suppresses
     * a second alert to that recipient.
     *
     * @return list<array{recipient_id: int, employee_id: int|null, reference_id: int|null, started: CarbonImmutable|null, ended: CarbonImmutable|null}>
     */
    private function alreadyAlertedIdleEpisodes(CarbonImmutable $now): array
    {
        if (! RequestMemo::hasTable('notifications')) {
            return [];
        }
        $rows = DB::table('notifications')
            ->where('data->event_key', self::EVENT_IDLE)
            ->where('created_at', '>=', $now->subHours(72)->format('Y-m-d H:i:s'))
            ->orderByDesc('id')->limit(2000)
            ->get(['notifiable_id', 'reference_id', 'data']);
        $alerted = [];
        foreach ($rows as $row) {
            $data = json_decode((string) $row->data, true);
            $data = is_array($data) ? $data : [];
            $parse = static function (mixed $value): ?CarbonImmutable {
                if (! is_string($value) || $value === '') {
                    return null;
                }
                try {
                    return CarbonImmutable::parse($value, 'UTC')->utc();
                } catch (\Throwable) {
                    return null;
                }
            };
            $alerted[] = [
                'recipient_id' => (int) $row->notifiable_id,
                'employee_id' => isset($data['employee_id']) ? (int) $data['employee_id'] : null,
                'reference_id' => $row->reference_id === null ? null : (int) $row->reference_id,
                'started' => $parse($data['idle_episode_started_at_utc'] ?? null),
                'ended' => $parse($data['idle_episode_ended_at_utc'] ?? null),
            ];
        }

        return $alerted;
    }

    /**
     * @param  list<array{recipient_id: int, employee_id: int|null, reference_id: int|null, started: CarbonImmutable|null, ended: CarbonImmutable|null}>  $alreadyAlerted
     * @param  array{employee_id: int, interval_ids: list<int>, started: CarbonImmutable, ended: CarbonImmutable}  $episode
     */
    private function idleEpisodeAlreadyAlerted(array $alreadyAlerted, int $recipientId, array $episode): bool
    {
        foreach ($alreadyAlerted as $alert) {
            if ($alert['recipient_id'] !== $recipientId) {
                continue;
            }
            if ($alert['employee_id'] !== null && $alert['employee_id'] !== $episode['employee_id']) {
                continue;
            }
            if ($alert['reference_id'] !== null && in_array($alert['reference_id'], $episode['interval_ids'], true)) {
                return true;
            }
            if ($alert['started'] !== null && $alert['ended'] !== null
                && $alert['started']->lessThanOrEqualTo($episode['ended'])
                && $alert['ended']->greaterThanOrEqualTo($episode['started'])) {
                return true;
            }
        }

        return false;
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

    // -- Absent / missing clock-in warnings ---------------------------------
    //
    // Absent = a finished working day (yesterday) with no clock-in at
    // all. Missing clock-in = today, still no clock-in well after the
    // common shift start. Weekends, Admin holidays and approved leave
    // are never warned about. One warning per employee per day each.

    private function absentWarnings(CarbonImmutable $now): int
    {
        $tz = (string) config('app.business_timezone', 'Asia/Kolkata');
        $yesterday = $now->setTimezone($tz)->subDay()->toDateString();

        return $this->noClockInWarnings($now, $yesterday, self::EVENT_ABSENT, true, true);
    }

    private function missingClockInWarnings(CarbonImmutable $now): int
    {
        $tz = (string) config('app.business_timezone', 'Asia/Kolkata');
        $today = $now->setTimezone($tz)->toDateString();
        $office = $this->officeHours->effective();
        $warningAt = CarbonImmutable::parse($today.' '.$office['start'], $office['timezone'])
            ->addMinutes(self::MISSING_CLOCK_IN_WARNING_AFTER_START_MINUTES)->utc();
        if ($now->lessThan($warningAt)) {
            return 0;
        }

        return $this->noClockInWarnings($now, $today, self::EVENT_MISSING_CLOCK_IN, true, false);
    }

    private function noClockInWarnings(CarbonImmutable $now, string $date, string $event, bool $includeTeamLeads, bool $includeManager): int
    {
        $tz = (string) config('app.business_timezone', 'Asia/Kolkata');
        // C1: Saturday is a working day; Sunday is the weekly off.
        if (CarbonImmutable::parse($date, $tz)->isSunday() || $this->isHoliday($date)) {
            return 0;
        }

        $employees = $this->activeEmployees();
        if ($employees === []) {
            return 0;
        }
        $employeeIds = array_keys($employees);
        $clockedIn = DB::table('attendance_sessions as sessions')
            ->join('attendance_days as days', 'days.id', '=', 'sessions.attendance_day_id')
            ->whereIn('days.employee_id', $employeeIds)
            ->whereDate('days.work_date', $date)
            ->whereNotNull('sessions.check_in_at_utc')
            ->pluck('days.employee_id')
            ->map(fn ($id): int => (int) $id)->flip()->all();
        $onLeave = $this->employeesOnApprovedLeave($employeeIds, $date);

        $sent = 0;
        foreach ($employees as $employeeId => $employee) {
            if (isset($clockedIn[$employeeId]) || isset($onLeave[$employeeId])) {
                continue;
            }
            $title = $event === self::EVENT_ABSENT
                ? 'Absent — '.$employee['name']
                : 'Missing clock-in — '.$employee['name'];
            $body = $event === self::EVENT_ABSENT
                ? $employee['name'].' did not clock in on '.$date.' and had no approved leave or holiday that day.'
                : $employee['name'].' has not clocked in yet today ('.$date.'). Please check whether they are working, on leave, or need help clocking in.';
            foreach ($this->recipientsFor($employeeId, $includeTeamLeads, $includeManager) as $recipientId) {
                $sent += (int) $this->publisher->publish(
                    $recipientId, $event, 'attendance', 'employee', $employeeId,
                    $title, $body,
                    ($event === self::EVENT_ABSENT ? 'absent:' : 'missing-clock-in:').$employeeId.':'.$date,
                    null,
                    ['employee_id' => $employeeId, 'employee_name' => $employee['name'], 'work_date' => $date],
                );
            }
        }

        return $sent;
    }

    // -- Missing clock-out warnings ------------------------------------------
    //
    // An open session past shift end + the missed-logout grace. The
    // session is NEVER auto-closed (clock-out is the user's own action);
    // this only warns employee + team lead(s) + manager, once per day.

    private function missingClockOutWarnings(CarbonImmutable $now): int
    {
        $grace = $this->policies->attendanceMissedLogoutGraceMinutes();
        $sent = 0;
        $days = AttendanceDay::query()
            ->whereBetween('work_date', [$now->subDays(2)->toDateString(), $now->toDateString()])
            ->get();
        foreach ($days as $day) {
            $open = AttendanceSession::query()->where('attendance_day_id', $day->getKey())
                ->where('status', 'active')->whereNotNull('check_in_at_utc')->whereNull('check_out_at_utc')
                ->exists();
            if (! $open) {
                continue;
            }
            $schedule = $this->scheduleFor($day);
            $end = $schedule !== null && is_string($schedule['end_at_utc'] ?? null)
                ? CarbonImmutable::parse($schedule['end_at_utc'], 'UTC')
                : $this->officeEndUtc($day->work_date->toDateString(), $day->work_timezone);
            if ($now->lessThanOrEqualTo($end->addMinutes($grace))) {
                continue;
            }
            $employee = $this->employeeRow((int) $day->employee_id);
            if ($employee === null) {
                continue;
            }
            $workDate = $day->work_date->toDateString();
            foreach ($this->recipientsFor((int) $day->employee_id, true, true) as $recipientId) {
                $sent += (int) $this->publisher->publish(
                    $recipientId, self::EVENT_MISSING_CLOCK_OUT, 'attendance', 'attendance_day', (int) $day->getKey(),
                    'Missing clock-out — '.$employee['name'],
                    $employee['name'].' is still clocked in from '.$workDate.' past shift end plus the '
                    .$grace.'-minute grace. The session stays open until they clock out themselves.',
                    'missing-clock-out:'.$day->getKey(),
                    null,
                    ['employee_id' => (int) $day->employee_id, 'employee_name' => $employee['name'], 'work_date' => $workDate],
                );
            }
        }

        return $sent;
    }

    // -- Missing-TCR escalation ----------------------------------------------
    //
    // Disabled until Admin sets tcr.missing_escalation_cutoff_hours (no
    // policy value is invented here). Once a worked day's TCR is still
    // missing that many hours after the work day ends, the warning
    // escalates beyond the employee's own reminder: reporting manager
    // and HR are notified, once per employee-day.

    private function missingTcrEscalations(CarbonImmutable $now): int
    {
        $cutoffHours = $this->policies->tcrMissingEscalationCutoffHours();
        if ($cutoffHours <= 0 || ! RequestMemo::hasTable('daily_tcr_reports')) {
            return 0;
        }
        $tz = (string) config('app.business_timezone', 'Asia/Kolkata');
        $today = $now->setTimezone($tz)->toDateString();
        $from = $now->setTimezone($tz)->subDays(14)->toDateString();

        $days = DB::table('attendance_days as days')
            ->whereBetween('days.work_date', [$from, $today])
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('attendance_sessions as sessions')
                ->whereColumn('sessions.attendance_day_id', 'days.id')
                ->whereNotNull('sessions.check_out_at_utc'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('daily_tcr_reports as reports')
                ->whereColumn('reports.employee_id', 'days.employee_id')
                ->whereColumn('reports.work_date', 'days.work_date'))
            ->get(['days.id', 'days.employee_id', 'days.work_date', 'days.work_timezone']);

        $hrUserIds = $this->hrUserIds();
        $sent = 0;
        foreach ($days as $day) {
            $workDate = substr((string) $day->work_date, 0, 10);
            $zone = $day->work_timezone ?: $tz;
            $escalatesAt = CarbonImmutable::parse($workDate, $zone)->endOfDay()->addHours($cutoffHours)->utc();
            if ($now->lessThan($escalatesAt)) {
                continue;
            }
            $employee = $this->employeeRow((int) $day->employee_id);
            if ($employee === null) {
                continue;
            }
            $recipients = array_values(array_unique([
                ...$this->recipientsFor((int) $day->employee_id, false, true, false),
                ...$hrUserIds,
            ]));
            foreach ($recipients as $recipientId) {
                $sent += (int) $this->publisher->publish(
                    $recipientId, self::EVENT_TCR_ESCALATION, 'tcr', 'attendance_day', (int) $day->id,
                    'Missing TCR escalated — '.$employee['name'],
                    $employee['name'].' worked on '.$workDate.' but the logout work report (TCR) is still missing '
                    .$cutoffHours.' hour(s) after that day ended. Escalated to the reporting manager and HR.',
                    'tcr-escalation:'.$day->id,
                    null,
                    ['employee_id' => (int) $day->employee_id, 'employee_name' => $employee['name'], 'work_date' => $workDate],
                );
            }
        }

        return $sent;
    }

    /** @return list<int> User ids holding the HR role (empty when role tables are absent). */
    private function hrUserIds(): array
    {
        if (! RequestMemo::hasTable('roles') || ! RequestMemo::hasTable('model_has_roles')) {
            return [];
        }

        return DB::table('model_has_roles as assignments')
            ->join('roles', 'roles.id', '=', 'assignments.role_id')
            ->join('users', 'users.id', '=', 'assignments.model_id')
            ->where('roles.name', 'HR')
            ->where('assignments.model_type', \App\Models\User::class)
            ->where('users.account_status', 'active')
            ->whereNull('users.deleted_at')
            ->pluck('users.id')
            ->map(fn ($id): int => (int) $id)->unique()->values()->all();
    }

    /** @return array<int, array{name: string, user_id: int|null}> Active employees keyed by employee id. */
    private function activeEmployees(): array
    {
        $query = DB::table('employees as employees')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->where('employees.status', 'active');
        if (RequestMemo::hasColumn('employees', 'archived_at')) {
            $query->whereNull('employees.archived_at');
        }
        if (RequestMemo::hasColumn('employees', 'employment_ended_at')) {
            $query->whereNull('employees.employment_ended_at');
        }

        $employees = [];
        foreach ($query->get(['employees.id', 'employees.user_id', 'users.name']) as $row) {
            $employees[(int) $row->id] = [
                'name' => (string) $row->name,
                'user_id' => $row->user_id === null ? null : (int) $row->user_id,
            ];
        }

        return $employees;
    }

    private function isHoliday(string $date): bool
    {
        // C3: optional holidays never suppress absence alerts.
        return HolidayCalendar::isHolidayAnyOffice($date);
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array<int, true>
     */
    private function employeesOnApprovedLeave(array $employeeIds, string $date): array
    {
        if (! RequestMemo::hasTable('leave_applications')) {
            return [];
        }

        return DB::table('leave_applications')
            ->whereIn('employee_id', $employeeIds)
            ->where('status', 'approved')
            ->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date)
            ->pluck('employee_id')
            ->map(fn ($id): int => (int) $id)->flip()
            ->map(fn (): bool => true)->all();
    }

    private function officeEndUtc(string $workDate, ?string $timezone): CarbonImmutable
    {
        $office = $this->officeHours->effective();

        return CarbonImmutable::parse($workDate.' '.$office['end'], $timezone ?: $office['timezone'])->utc();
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
    private function recipientsFor(int $employeeId, bool $includeTeamLeads, bool $includeManager, bool $includeEmployee = true, bool $teamLeadReportingFallback = false): array
    {
        $employee = $this->employeeRow($employeeId);
        $userIds = $includeEmployee && $employee !== null && $employee['user_id'] !== null ? [(int) $employee['user_id']] : [];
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
            if ($teamLeadReportingFallback && $leads->isEmpty()) {
                // Idle alerts must reach a TL even when the employee has
                // no team/team-lead assignment: fall back to the
                // reporting line — the primary reports-to employee is
                // their immediate lead (same definition as
                // ReportingHierarchy::teamLeadEmployeeId). Without this,
                // unteamed employees' idle alerts went to nobody but
                // themselves.
                $fallbackUserId = DB::table('reporting_relationships as reports')
                    ->join('employees as leaders', 'leaders.id', '=', 'reports.reports_to_employee_id')
                    ->where('reports.employee_id', $employeeId)->where('reports.relationship_type', 'primary')
                    ->where('reports.status', 'active')->where('reports.effective_from', '<=', $at)
                    ->where(fn ($query) => $query->whereNull('reports.effective_to')->orWhere('reports.effective_to', '>', $at))
                    ->where('leaders.status', 'active')->whereNull('leaders.archived_at')
                    ->whereNotNull('leaders.user_id')
                    ->where('leaders.id', '!=', $employeeId)
                    ->orderByDesc('reports.effective_from')->orderByDesc('reports.id')
                    ->value('leaders.user_id');
                if ($fallbackUserId !== null) {
                    $userIds[] = (int) $fallbackUserId;
                }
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
