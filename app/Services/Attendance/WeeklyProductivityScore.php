<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Weekly productivity SCORE (Dec 2026, spec-gaps G1, PDF §3 + §9).
 *
 * A single weekly score (0–100) per employee, derived from the PDF's own
 * daily productivity % — this is NOT a KPI and no KPI scoring is invented.
 *
 * Formula (defined here, in code, and tested in WeeklyProductivityScoreTest):
 *   score = round(100 * Σ active_seconds / (Σ active_seconds + Σ idle_seconds))
 * over the worked days of the week (Mon–Sun, business timezone), or null
 * when no active+idle seconds were recorded that week.
 *
 * This is exactly the worked-seconds-weighted mean of the daily productivity
 * percentages: daily % is active_d / (active_d + idle_d), and weighting each
 * day by its worked seconds (active_d + idle_d) cancels the denominators,
 * leaving Σ active / Σ (active+idle). So the score is the same number the
 * monthly analytics already reports as `weekly.score` — this service just
 * makes it a named, per-employee, directly addressable value with a per-day
 * breakdown and a previous-week comparison.
 *
 * Basis: completed (clocked-out) sessions only, same as the monthly
 * analytics. An open session today lands in the score after clock-out.
 */
class WeeklyProductivityScore
{
    public function __construct(
        private readonly ProductivityAggregator $aggregator,
        private readonly AttendanceAuthorization $attendance,
    ) {}

    /**
     * Pure formula: weekly score from per-day active/idle seconds.
     *
     * @param  list<array{active_seconds: int, idle_seconds: int}>  $days
     */
    public static function score(array $days): ?int
    {
        $active = 0;
        $idle = 0;
        foreach ($days as $day) {
            $active += (int) ($day['active_seconds'] ?? 0);
            $idle += (int) ($day['idle_seconds'] ?? 0);
        }

        return ProductivityAggregator::productivityPercent($active, $idle);
    }

    /**
     * Week Mon–Sun containing $weekStart (any date in the week snaps to its
     * Monday); null $weekStart means the current week in the business tz.
     *
     * @return array{week_start: string, week_end: string}
     */
    public static function weekBounds(?string $weekStart, string $timezone): array
    {
        $anchor = $weekStart !== null
            ? CarbonImmutable::createFromFormat('!Y-m-d', $weekStart, $timezone)
            : CarbonImmutable::now($timezone);
        if ($anchor === false) {
            $anchor = CarbonImmutable::now($timezone);
        }
        $monday = $anchor->startOfWeek(CarbonImmutable::MONDAY);
        $sunday = $monday->endOfWeek(CarbonImmutable::SUNDAY);

        return ['week_start' => $monday->toDateString(), 'week_end' => $sunday->toDateString()];
    }

    /** @return array<string, mixed> */
    public function forEmployee(User $actor, int $employeeId, ?string $weekStart): array
    {
        $employee = Employee::query()->whereKey($employeeId)->firstOrFail();
        $this->attendance->assertCanViewActivityEmployee($actor, $employee);

        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        $bounds = self::weekBounds($weekStart, $timezone);
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $bounds['week_start'], $timezone);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $bounds['week_end'], $timezone);
        $week = $this->buildWeek($actor, collect([$employee]), $start, $end, $timezone);

        $prevStart = $start->subWeek();
        $prevEnd = $end->subWeek();
        $previous = $this->buildWeek($actor, collect([$employee]), $prevStart, $prevEnd, $timezone);

        return $week + [
            'employee_id' => $employeeId,
            'previous_week' => [
                'week_start' => $prevStart->toDateString(),
                'week_end' => $prevEnd->toDateString(),
                'score' => $previous['score'],
                'productive_seconds' => $previous['totals']['productive_seconds'],
                'worked_days' => $previous['totals']['worked_days'],
            ],
            'formula' => 'round(100 * sum(active_seconds) / sum(active_seconds + idle_seconds)) over worked days Mon–Sun; null when no active+idle seconds',
            'basis' => 'completed_sessions',
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Employee>  $employees
     * @return array<string, mixed>
     */
    public function buildWeek(User $actor, \Illuminate\Support\Collection $employees, CarbonImmutable $start, CarbonImmutable $end, string $timezone): array
    {
        $result = $this->aggregator->dayTotalsForEmployees($employees, $start, $end, $timezone, $actor);
        $totals = $result['totals'];

        return [
            'week_start' => $start->toDateString(),
            'week_end' => $end->toDateString(),
            'score' => self::score($result['days']),
            'active_seconds' => $totals['active_seconds'],
            'idle_seconds' => $totals['idle_seconds'],
            'productive_seconds' => $totals['productive_seconds'],
            'verified_productive_seconds' => $totals['verified_productive_seconds'],
            'break_seconds' => $totals['break_seconds'],
            'unknown_seconds' => $totals['unknown_seconds'],
            'worked_days' => $totals['worked_days'],
            'productivity_percent' => $totals['productivity_percent'],
            'days' => $result['days'],
            'totals' => $totals,
        ];
    }
}
