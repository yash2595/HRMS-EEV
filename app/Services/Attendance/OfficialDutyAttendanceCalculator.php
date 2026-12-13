<?php

namespace App\Services\Attendance;

use Carbon\CarbonImmutable;

class OfficialDutyAttendanceCalculator
{
    /**
     * @param  list<array{start: CarbonImmutable, end: CarbonImmutable}>  $duty
     * @param  list<array{start: CarbonImmutable, end: CarbonImmutable}>  $sessions
     * @param  list<array{start: CarbonImmutable, end: CarbonImmutable}>  $breaks
     * @return array{duty_minutes: int, recognized_minutes: int, break_minutes: int}
     */
    public function calculate(array $duty, array $sessions, array $breaks, CarbonImmutable $asOf): array
    {
        $duty = $this->bounded($duty, $asOf);
        $sessions = $this->bounded($sessions, $asOf);
        $breaks = $this->bounded($breaks, $asOf);
        $work = array_merge($duty, $sessions);
        $breakSeconds = $this->intersectionSeconds($work, $breaks);

        return [
            'duty_minutes' => intdiv($this->unionSeconds($duty), 60),
            'recognized_minutes' => intdiv(max(0, $this->unionSeconds($work) - $breakSeconds), 60),
            'break_minutes' => intdiv($breakSeconds, 60),
        ];
    }

    private function bounded(array $periods, CarbonImmutable $asOf): array
    {
        $result = [];
        foreach ($periods as $period) {
            $end = $period['end']->lessThan($asOf) ? $period['end'] : $asOf;
            if ($end->greaterThan($period['start'])) {
                $result[] = ['start' => $period['start'], 'end' => $end];
            }
        }

        return $result;
    }

    private function intersectionSeconds(array $work, array $breaks): int
    {
        $intersections = [];
        foreach ($work as $period) {
            foreach ($breaks as $break) {
                $start = $period['start']->greaterThan($break['start']) ? $period['start'] : $break['start'];
                $end = $period['end']->lessThan($break['end']) ? $period['end'] : $break['end'];
                if ($end->greaterThan($start)) {
                    $intersections[] = ['start' => $start, 'end' => $end];
                }
            }
        }

        return $this->unionSeconds($intersections);
    }

    private function unionSeconds(array $periods): int
    {
        usort($periods, fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $seconds = 0;
        $start = null;
        $end = null;
        foreach ($periods as $period) {
            if ($start === null) {
                $start = $period['start'];
                $end = $period['end'];
            } elseif ($period['start']->lessThanOrEqualTo($end)) {
                if ($period['end']->greaterThan($end)) {
                    $end = $period['end'];
                }
            } else {
                $seconds += $start->diffInSeconds($end);
                $start = $period['start'];
                $end = $period['end'];
            }
        }
        if ($start !== null) {
            $seconds += $start->diffInSeconds($end);
        }

        return (int) $seconds;
    }
}
