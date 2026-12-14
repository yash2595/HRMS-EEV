<?php

namespace App\Services\Attendance;

use App\Support\RequestMemo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Shared productivity aggregation (Dec 2026, spec-gaps G1).
 *
 * Single source of truth for "per-day seconds + totals" across the monthly
 * analytics, the weekly score, the team/department comparison and the admin
 * dashboard department widget. The per-day figures come from the SAME
 * calculation as the daily work-mode summary — WorkModeService::activityReport
 * (which calls WorkModeSummaryCalculator::calculateActivity per day) — so a
 * month's / week's / team's totals reconcile exactly with the daily numbers
 * the portal already shows. This is the code that used to live as private
 * helpers in MonthlyAnalyticsService; it was moved here verbatim so every
 * consumer reports identical numbers.
 *
 * Productivity % (the PDF's own formula, NOT a KPI): active / (active+idle)
 * * 100, rounded to the nearest integer; null when no active+idle seconds
 * were recorded. Only COMPLETED sessions (clocked out) are counted — an open
 * session today appears in the live work-mode summary / SSE feed and lands
 * in these figures after clock-out.
 *
 * Backfill caveat (inherited, NOT changed here): the merged tree's server
 * threshold backfill can double-count reclassified-shaped desktop data, so
 * these totals may differ from the raw stored active/idle seconds. That
 * behaviour is intentional per the merged tree and is left exactly as-is.
 */
class ProductivityAggregator
{
    public function __construct(
        private readonly WorkModeService $workModes,
    ) {}

    public static function productivityPercent(int $activeSeconds, int $idleSeconds): ?int
    {
        $denominator = $activeSeconds + $idleSeconds;

        return $denominator > 0 ? (int) round($activeSeconds / $denominator * 100) : null;
    }

    /**
     * @param  Collection<int, \App\Models\Employee>  $employees
     * @return array{days: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function dayTotalsForEmployees(Collection $employees, CarbonImmutable $first, CarbonImmutable $last, string $timezone, \App\Models\User $actor): array
    {
        $days = $this->daysForEmployees($actor, $employees, $first, $last, $timezone);

        return ['days' => $days, 'totals' => $this->sumDays($days)];
    }

    /**
     * @param  Collection<int, \App\Models\Employee>  $employees
     * @return list<array<string, mixed>>
     */
    public function daysForEmployees(\App\Models\User $actor, Collection $employees, CarbonImmutable $first, CarbonImmutable $last, string $timezone): array
    {
        $rowsByEmployee = $this->activityRows($actor, $employees, $first, $last);
        $byDate = [];
        foreach ($employees as $employee) {
            foreach ($rowsByEmployee[(int) $employee->getKey()] ?? [] as $row) {
                $date = $row['work_date'];
                $a = $row['activity'];
                $byDate[$date] ??= $this->emptyDay($date);
                $byDate[$date]['gross_seconds'] += (int) $a['gross_recorded_seconds'];
                $byDate[$date]['active_seconds'] += (int) $a['system_active_seconds'];
                $byDate[$date]['idle_seconds'] += (int) $a['system_idle_seconds'];
                $byDate[$date]['productive_seconds'] += (int) $a['productive_hours_seconds'];
                $byDate[$date]['verified_productive_seconds'] += (int) $a['verified_productive_seconds'];
                $byDate[$date]['break_seconds'] += (int) $a['break_seconds'];
                $byDate[$date]['unknown_seconds'] += (int) $a['unknown_or_unverified_seconds'];
                $byDate[$date]['lock_seconds'] += (int) ($a['system_lock_seconds'] ?? 0);
                $byDate[$date]['worked'] = true;
            }
        }

        $days = [];
        $cursor = $first->copy();
        while ($cursor->lessThanOrEqualTo($last)) {
            $date = $cursor->toDateString();
            $day = $byDate[$date] ?? $this->emptyDay($date);
            $day['productivity_percent'] = self::productivityPercent((int) $day['active_seconds'], (int) $day['idle_seconds']);
            $days[] = $day;
            $cursor = $cursor->addDay();
        }

        return $days;
    }

    /**
     * Pre-fetch (and memoize) activity rows for a whole employee set in
     * one batch, so subsequent per-group daysForEmployees() calls over
     * subsets of the set cost zero queries. Group comparisons
     * (teams/departments) otherwise pay one batch context per group.
     *
     * @param  Collection<int, \App\Models\Employee>  $employees
     */
    public function prime(\App\Models\User $actor, Collection $employees, CarbonImmutable $first, CarbonImmutable $last): void
    {
        if ($employees->isNotEmpty()) {
            $this->activityRows($actor, $employees, $first, $last);
        }
    }

    /**
     * Per-employee activity rows for the range, memoized per request and
     * batch-fetched for whoever is not memoized yet. Monthly analytics
     * asks for the same employee-range up to three times (org totals,
     * per-employee rows, department average) and team/department
     * comparisons overlap heavily; each repeat used to re-run the whole
     * per-employee activity report against the remote DB.
     *
     * @param  Collection<int, \App\Models\Employee>  $employees
     * @return array<int, list<array<string, mixed>>>
     */
    private function activityRows(\App\Models\User $actor, Collection $employees, CarbonImmutable $first, CarbonImmutable $last): array
    {
        $from = $first->toDateString();
        $to = $last->toDateString();
        $key = static fn (int $employeeId): string =>
            'productivity.rows.'.$actor->getKey().'.'.$employeeId.'.'.$from.'.'.$to;

        $rowsByEmployee = [];
        $missing = [];
        foreach ($employees as $employee) {
            $employeeId = (int) $employee->getKey();
            if (RequestMemo::has($key($employeeId))) {
                $rowsByEmployee[$employeeId] = RequestMemo::get($key($employeeId));
            } else {
                $missing[] = $employeeId;
            }
        }
        if ($missing !== []) {
            $fetched = $this->workModes->activityReportBatch($actor, $missing, $from, $to);
            foreach ($missing as $employeeId) {
                $rows = $fetched[$employeeId] ?? [];
                RequestMemo::put($key($employeeId), $rows);
                $rowsByEmployee[$employeeId] = $rows;
            }
        }

        return $rowsByEmployee;
    }

    /** @param list<array<string, mixed>> $days @return array<string, mixed> */
    public function sumDays(array $days): array
    {
        $totals = ['gross_seconds' => 0, 'active_seconds' => 0, 'idle_seconds' => 0,
            'productive_seconds' => 0, 'verified_productive_seconds' => 0, 'break_seconds' => 0,
            'unknown_seconds' => 0, 'lock_seconds' => 0, 'worked_days' => 0];
        foreach ($days as $day) {
            foreach (['gross_seconds', 'active_seconds', 'idle_seconds', 'productive_seconds',
                'verified_productive_seconds', 'break_seconds', 'unknown_seconds', 'lock_seconds'] as $key) {
                $totals[$key] += (int) $day[$key];
            }
            if ($day['worked']) {
                $totals['worked_days']++;
            }
        }
        $totals['productivity_percent'] = self::productivityPercent($totals['active_seconds'], $totals['idle_seconds']);

        return $totals;
    }

    /** @return array<string, mixed> */
    public function emptyDay(string $date): array
    {
        return ['date' => $date, 'gross_seconds' => 0, 'active_seconds' => 0, 'idle_seconds' => 0,
            'productive_seconds' => 0, 'verified_productive_seconds' => 0, 'break_seconds' => 0,
            'unknown_seconds' => 0, 'lock_seconds' => 0, 'worked' => false, 'productivity_percent' => null];
    }
}
