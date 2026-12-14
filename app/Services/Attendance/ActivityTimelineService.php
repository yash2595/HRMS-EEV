<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Models\User;
use App\Support\RequestMemo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Per-employee day activity timeline (spec-compliance gap, worker 3).
 *
 * The existing activity report returns exact per-day buckets but no
 * segments, so this additive service derives Gantt-style segments for
 * one work date from the same source intervals the buckets are computed
 * from (sessions, breaks, work-mode intervals, desktop activity
 * intervals + their latest policy decision).
 *
 * Segment classification mirrors WorkModeSummaryCalculator precedence:
 * break > non-system work mode > offline > counted active/idle >
 * unknown/unverified, with system-lock gaps (a lock/suspend-ended
 * interval until the next interval or session end) carved out of
 * unknown. Totals in the response are the activity report's buckets
 * verbatim — the single source of truth — and `reconciliation` reports
 * the exact per-bucket delta between segment sums and those buckets.
 * The delta is zero unless a retroactive-idle backfill projection, a
 * manual idle adjustment or an approved idle exclusion moved seconds
 * between buckets after the raw intervals were recorded; those moves
 * are bucket-level and have no segment of their own, so they are
 * surfaced, never hidden.
 *
 * Visibility: assertCanViewActivityEmployee — self, or the same
 * hierarchy that may view the employee's activity report.
 */
class ActivityTimelineService
{
    public const SEGMENT_TYPES = ['active', 'idle', 'break', 'non_system', 'lock', 'offline', 'unknown'];

    public function __construct(
        private readonly WorkModeService $workModes,
        private readonly AttendanceAuthorization $attendance,
    ) {}

    /** @return array<string, mixed> */
    public function timeline(User $actor, int $employeeId, string $date): array
    {
        $employee = Employee::query()->whereKey($employeeId)->firstOrFail();
        $this->attendance->assertCanViewActivityEmployee($actor, $employee);
        $employee->loadMissing('user');

        $page = $this->workModes->activityReport($actor, $employeeId, $date, $date, 1);
        $row = $page->items()[0] ?? null;
        $activity = is_array($row) ? ($row['activity'] ?? []) : [];
        $timezone = is_array($row) && is_string($row['work_timezone'] ?? null)
            ? $row['work_timezone']
            : (string) config('app.business_timezone', 'Asia/Kolkata');

        $segments = $row === null ? [] : $this->segments($employeeId, $date);
        $segmentTotals = array_fill_keys(self::SEGMENT_TYPES, 0);
        foreach ($segments as $segment) {
            $segmentTotals[$segment['type']] += $segment['seconds'];
        }

        $totals = [
            'gross_seconds' => (int) ($activity['gross_recorded_seconds'] ?? 0),
            'active_seconds' => (int) ($activity['system_active_seconds'] ?? 0),
            'idle_seconds' => (int) ($activity['system_idle_seconds'] ?? 0),
            'break_seconds' => (int) ($activity['break_seconds'] ?? 0),
            'non_system_seconds' => (int) ($activity['declared_non_system_seconds'] ?? 0),
            'lock_seconds' => (int) ($activity['system_lock_seconds'] ?? 0),
            'offline_seconds' => (int) ($activity['offline_seconds'] ?? 0),
            'unknown_seconds' => (int) ($activity['unknown_or_unverified_seconds'] ?? 0),
            'productive_seconds' => (int) ($activity['productive_hours_seconds'] ?? 0),
            'verified_productive_seconds' => (int) ($activity['verified_productive_seconds'] ?? 0),
            'productivity_percent' => $activity['productivity_percent'] ?? null,
        ];

        // Segment unknown excludes the lock carve-out; bucket unknown
        // includes it (lock is a subset of unknown in the calculator).
        $reconciliation = [
            'active_seconds' => $segmentTotals['active'] - $totals['active_seconds'],
            'idle_seconds' => $segmentTotals['idle'] - $totals['idle_seconds'],
            'break_seconds' => $segmentTotals['break'] - $totals['break_seconds'],
            'non_system_seconds' => $segmentTotals['non_system'] - $totals['non_system_seconds'],
            'offline_seconds' => $segmentTotals['offline'] - $totals['offline_seconds'],
            'lock_seconds' => $segmentTotals['lock'] - $totals['lock_seconds'],
            'unknown_seconds' => ($segmentTotals['unknown'] + $segmentTotals['lock']) - $totals['unknown_seconds'],
        ];

        return [
            'employee_id' => $employeeId,
            'employee_number' => $employee->employee_number,
            'full_name' => trim(($employee->first_name ?? '').' '.($employee->last_name ?? ''))
                ?: ($employee->user?->name ?? $employee->employee_number),
            'work_date' => $date,
            'work_timezone' => $timezone,
            'has_attendance_day' => $row !== null,
            'segments' => $segments,
            'segment_totals' => $segmentTotals,
            'totals' => $totals,
            'reconciliation' => $reconciliation,
            'notes' => [
                'Totals are the activity-report buckets verbatim; segments are derived from the same source intervals.',
                'A non-zero reconciliation delta means a retroactive-idle projection, manual idle adjustment or approved idle exclusion moved seconds between buckets.',
            ],
        ];
    }

    /**
     * Sweep-line over every interval boundary inside the day's sessions,
     * classifying each elementary slice, then merging neighbours of the
     * same type. Open sessions (no check-out) are capped at now so the
     * timeline can render today live; their bucket totals still come
     * from the activity report.
     *
     * @return list<array{type: string, started_at_utc: string, ended_at_utc: string, seconds: int}>
     */
    private function segments(int $employeeId, string $date): array
    {
        $day = DB::table('attendance_days')->where('employee_id', $employeeId)
            ->where('work_date', $date)->first(['id']);
        if ($day === null) {
            return [];
        }
        $now = CarbonImmutable::now('UTC')->getTimestamp();
        $sessions = DB::table('attendance_sessions')->where('attendance_day_id', $day->id)
            ->whereNotNull('check_in_at_utc')->orderBy('check_in_at_utc')
            ->get(['id', 'check_in_at_utc', 'check_out_at_utc']);
        if ($sessions->isEmpty()) {
            return [];
        }
        $sessionIds = $sessions->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $sessionRanges = [];
        foreach ($sessions as $session) {
            $start = CarbonImmutable::parse((string) $session->check_in_at_utc, 'UTC')->getTimestamp();
            $end = $session->check_out_at_utc !== null
                ? CarbonImmutable::parse((string) $session->check_out_at_utc, 'UTC')->getTimestamp()
                : $now;
            if ($end > $start) {
                $sessionRanges[] = [$start, $end];
            }
        }
        if ($sessionRanges === []) {
            return [];
        }

        $breaks = $this->ranges('attendance_break_sessions', $sessionIds, $now);
        $modes = [];
        if (RequestMemo::hasTable('attendance_work_mode_intervals')) {
            foreach (DB::table('attendance_work_mode_intervals')->whereIn('attendance_session_id', $sessionIds)
                ->get(['mode', 'started_at_utc', 'ended_at_utc']) as $mode) {
                $range = $this->range($mode->started_at_utc, $mode->ended_at_utc, $now);
                if ($range !== null) {
                    $modes[] = [...$range, (string) $mode->mode];
                }
            }
        }

        $activity = [];
        if (RequestMemo::hasTable('desktop_activity_intervals')) {
            $query = DB::table('desktop_activity_intervals as intervals')
                ->whereIn('intervals.attendance_session_id', $sessionIds);
            if (RequestMemo::hasTable('attendance_policy_decisions')) {
                // Latest decision per interval, same rule as the activity
                // report context (max id per interval).
                $query->leftJoin('attendance_policy_decisions as decisions', function ($join): void {
                    $join->on('decisions.desktop_activity_interval_id', '=', 'intervals.id')
                        ->whereRaw('decisions.id = (select max(d2.id) from attendance_policy_decisions as d2 where d2.desktop_activity_interval_id = intervals.id)');
                })->select('intervals.activity_state', 'intervals.connectivity_state',
                    'intervals.client_end_reason', 'intervals.started_at_utc', 'intervals.ended_at_utc',
                    'decisions.countable as policy_countable');
            } else {
                $query->select('intervals.activity_state', 'intervals.connectivity_state',
                    'intervals.client_end_reason', 'intervals.started_at_utc', 'intervals.ended_at_utc');
            }
            foreach ($query->orderBy('intervals.started_at_utc')->get() as $interval) {
                $range = $this->range($interval->started_at_utc, $interval->ended_at_utc, $now);
                if ($range !== null) {
                    $activity[] = [
                        'start' => $range[0], 'end' => $range[1],
                        'state' => (string) $interval->activity_state,
                        'connectivity' => (string) ($interval->connectivity_state ?? 'unknown'),
                        'end_reason' => (string) ($interval->client_end_reason ?? ''),
                        'countable' => isset($interval->policy_countable) && (bool) $interval->policy_countable,
                    ];
                }
            }
        }

        $lockRanges = $this->lockRanges($activity, $sessionRanges);

        $points = [];
        foreach ([$sessionRanges, $breaks, $lockRanges] as $ranges) {
            foreach ($ranges as [$start, $end]) {
                $points[$start] = true;
                $points[$end] = true;
            }
        }
        foreach ($modes as [$start, $end]) {
            $points[$start] = true;
            $points[$end] = true;
        }
        foreach ($activity as $interval) {
            $points[$interval['start']] = true;
            $points[$interval['end']] = true;
        }
        $points = array_keys($points);
        sort($points, SORT_NUMERIC);

        $covers = static function (array $ranges, int $start, int $end): bool {
            foreach ($ranges as $range) {
                if ($range[0] <= $start && $range[1] >= $end) {
                    return true;
                }
            }

            return false;
        };

        $segments = [];
        for ($i = 1; $i < count($points); $i++) {
            $start = (int) $points[$i - 1];
            $end = (int) $points[$i];
            if ($end <= $start || ! $covers($sessionRanges, $start, $end)) {
                continue;
            }
            $type = $this->classify($start, $end, $breaks, $modes, $activity, $lockRanges, $covers);
            $last = count($segments) - 1;
            if ($last >= 0 && $segments[$last]['type'] === $type && $segments[$last]['_end'] === $start) {
                $segments[$last]['_end'] = $end;
                $segments[$last]['seconds'] += $end - $start;
            } else {
                $segments[] = ['type' => $type, '_start' => $start, '_end' => $end, 'seconds' => $end - $start];
            }
        }

        return array_map(static fn (array $segment): array => [
            'type' => $segment['type'],
            'started_at_utc' => CarbonImmutable::createFromTimestamp($segment['_start'], 'UTC')->toIso8601String(),
            'ended_at_utc' => CarbonImmutable::createFromTimestamp($segment['_end'], 'UTC')->toIso8601String(),
            'seconds' => $segment['seconds'],
        ], $segments);
    }

    /**
     * @param  list<array{0: int, 1: int}>  $breaks
     * @param  list<array{0: int, 1: int, 2: string}>  $modes
     * @param  list<array<string, mixed>>  $activity
     * @param  list<array{0: int, 1: int}>  $lockRanges
     */
    private function classify(int $start, int $end, array $breaks, array $modes, array $activity, array $lockRanges, \Closure $covers): string
    {
        if ($covers($breaks, $start, $end)) {
            return 'break';
        }
        $modeStates = [];
        foreach ($modes as [$from, $to, $mode]) {
            if ($from <= $start && $to >= $end) {
                $modeStates[$mode] = true;
            }
        }
        if (array_keys($modeStates) === ['NON_SYSTEM_WORK']) {
            return 'non_system';
        }
        if ($covers($lockRanges, $start, $end)) {
            return 'lock';
        }
        if (array_keys($modeStates) === ['SYSTEM_WORK']) {
            $covering = array_values(array_filter($activity,
                static fn (array $interval): bool => $interval['start'] <= $start && $interval['end'] >= $end));
            $connectivity = array_values(array_unique(array_column($covering, 'connectivity')));
            $states = array_values(array_unique(array_column($covering, 'state')));
            $allCountable = $covering !== [] && array_reduce($covering,
                static fn (bool $carry, array $interval): bool => $carry && $interval['countable'], true);
            if ($connectivity === ['offline'] && $allCountable) {
                return 'offline';
            }
            if ($connectivity === ['connected'] && $allCountable && count($states) === 1) {
                return $states[0] === 'system_idle' ? 'idle' : 'active';
            }
        }

        return 'unknown';
    }

    /**
     * Lock gaps exactly as WorkModeSummaryCalculator::systemLockSeconds:
     * from a screen_locked/system_suspend-ended interval's end until the
     * next interval starts or the enclosing session ends.
     *
     * @param  list<array<string, mixed>>  $activity
     * @param  list<array{0: int, 1: int}>  $sessionRanges
     * @return list<array{0: int, 1: int}>
     */
    private function lockRanges(array $activity, array $sessionRanges): array
    {
        $sorted = $activity;
        usort($sorted, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $sessionEnds = array_column($sessionRanges, 1);
        sort($sessionEnds);
        $ranges = [];
        foreach ($sorted as $index => $interval) {
            if (! in_array($interval['end_reason'], ['screen_locked', 'system_suspend'], true)) {
                continue;
            }
            $bound = $sorted[$index + 1]['start'] ?? null;
            if ($bound === null) {
                foreach ($sessionEnds as $sessionEnd) {
                    if ($sessionEnd >= $interval['end']) {
                        $bound = $sessionEnd;
                        break;
                    }
                }
            }
            if ($bound !== null && $bound > $interval['end']) {
                $ranges[] = [$interval['end'], $bound];
            }
        }

        return $ranges;
    }

    /**
     * @param  list<int>  $sessionIds
     * @return list<array{0: int, 1: int}>
     */
    private function ranges(string $table, array $sessionIds, int $now): array
    {
        if (! RequestMemo::hasTable($table)) {
            return [];
        }
        $ranges = [];
        foreach (DB::table($table)->whereIn('attendance_session_id', $sessionIds)
            ->get(['started_at_utc', 'ended_at_utc']) as $row) {
            $range = $this->range($row->started_at_utc, $row->ended_at_utc, $now);
            if ($range !== null) {
                $ranges[] = $range;
            }
        }

        return $ranges;
    }

    /** @return array{0: int, 1: int}|null */
    private function range(mixed $start, mixed $end, int $now): ?array
    {
        if ($start === null) {
            return null;
        }
        $from = CarbonImmutable::parse((string) $start, 'UTC')->getTimestamp();
        $to = $end !== null ? CarbonImmutable::parse((string) $end, 'UTC')->getTimestamp() : $now;

        return $to > $from ? [$from, $to] : null;
    }
}
