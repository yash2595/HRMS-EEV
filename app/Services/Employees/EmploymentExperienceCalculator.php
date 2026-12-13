<?php

namespace App\Services\Employees;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

class EmploymentExperienceCalculator
{
    public const CONVENTION = 'inclusive_calendar_anniversary_v1';

    /**
     * Actual days are authoritative. Calendar remainders from separated ranges
     * are summed as days and are never converted to fixed-length months.
     *
     * @param  list<array{id: int, joined_on: ?string, left_on: ?string, experience_kind: ?string}>  $records
     */
    public function analyze(array $records, string $asOf): array
    {
        if (count($records) > 100 || $this->date($asOf) === null) {
            throw new InvalidArgumentException('Experience analysis requires a valid cutoff and at most 100 records.');
        }
        $valid = [];
        $durations = [];
        $complete = true;
        foreach ($records as $record) {
            $issues = [];
            $start = $this->date($record['joined_on']);
            $last = $this->date($record['left_on']);
            if ($start === null) {
                $issues[] = 'invalid_joining_date';
            }
            if ($record['left_on'] === null) {
                $issues[] = 'missing_last_working_date';
            } elseif ($last === null) {
                $issues[] = 'invalid_last_working_date';
            }
            if ($start !== null && $last !== null && $last < $start) {
                $issues[] = 'reversed_dates';
            }
            if (($start !== null && $start->format('Y-m-d') > $asOf)
                || ($last !== null && $last->format('Y-m-d') > $asOf)) {
                $issues[] = 'future_dates';
            }
            $kind = $record['experience_kind'];
            $dateComplete = $issues === [];
            $dateStatus = $dateComplete ? 'complete' : ($issues === ['missing_last_working_date'] ? 'incomplete' : 'invalid');
            if (! in_array($kind, ['professional', 'internship'], true)) {
                $issues[] = 'unclassified_experience';
            }
            $complete = $complete && $issues === [];
            $range = $dateComplete ? [$start, $last->modify('+1 day')] : null;
            $durations[] = [
                'id' => $record['id'],
                'experience_kind' => $kind,
                'date_status' => $dateStatus,
                'issues' => $issues,
                'duration' => $range === null ? null : $this->duration([$range]),
            ];
            if ($range !== null) {
                $valid[] = ['id' => $record['id'], 'kind' => $kind, 'range' => $range];
            }
        }
        $professional = array_values(array_filter($valid, static fn (array $row): bool => $row['kind'] === 'professional'));
        $internships = array_values(array_filter($valid, static fn (array $row): bool => $row['kind'] === 'internship'));
        $overlaps = [];
        foreach ($valid as $index => $a) {
            foreach (array_slice($valid, $index + 1) as $b) {
                $start = max($a['range'][0], $b['range'][0]);
                $end = min($a['range'][1], $b['range'][1]);
                if ($start < $end) {
                    $ids = [$a['id'], $b['id']];
                    sort($ids);
                    $overlaps[] = ['record_ids' => $ids, 'days' => (int) $start->diff($end)->format('%a')];
                }
            }
        }
        usort($overlaps, static fn (array $a, array $b): int => $a['record_ids'] <=> $b['record_ids']);

        return [
            'convention' => self::CONVENTION,
            'as_of' => $asOf,
            'is_complete' => $complete,
            'totals_are_partial' => ! $complete,
            'record_durations' => $durations,
            'professional' => $this->duration(array_column($professional, 'range')),
            'internship' => $this->duration(array_column($internships, 'range')),
            'overlaps' => $overlaps,
            'latest_employer_candidates' => $this->latest($valid),
            'latest_professional_employer_candidates' => $this->latest($professional),
        ];
    }

    private function date(?string $value): ?DateTimeImmutable
    {
        if ($value === null || preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', $value) !== 1) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    /** @param list<array{0: DateTimeImmutable, 1: DateTimeImmutable}> $ranges */
    private function duration(array $ranges): array
    {
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];
        $rawDays = 0;
        foreach ($ranges as [$start, $end]) {
            $rawDays += (int) $start->diff($end)->format('%a');
            $last = count($merged) - 1;
            if ($last >= 0 && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($end, $merged[$last][1]);
            } else {
                $merged[] = [$start, $end];
            }
        }
        $days = $months = $remainders = 0;
        foreach ($merged as [$start, $end]) {
            $days += (int) $start->diff($end)->format('%a');
            $wholeMonths = ((int) $end->format('Y') - (int) $start->format('Y')) * 12
                + (int) $end->format('n') - (int) $start->format('n');
            $anniversary = $this->anniversary($start, $wholeMonths);
            if ($anniversary > $end) {
                $wholeMonths--;
                $anniversary = $this->anniversary($start, $wholeMonths);
            }
            $months += $wholeMonths;
            $remainders += (int) $anniversary->diff($end)->format('%a');
        }
        $spanDays = $merged === [] ? 0 : (int) $merged[0][0]->diff($merged[count($merged) - 1][1])->format('%a');

        return [
            'actual_days' => $days, 'whole_months' => $months,
            'years' => intdiv($months, 12), 'months' => $months % 12,
            'remainder_days' => $remainders,
            'double_counted_days_removed' => $rawDays - $days,
            'gaps_excluded_days' => $spanDays - $days,
        ];
    }

    private function anniversary(DateTimeImmutable $start, int $months): DateTimeImmutable
    {
        $target = $start->modify('first day of this month')->modify('+'.$months.' months');

        return $target->setDate((int) $target->format('Y'), (int) $target->format('n'),
            min((int) $start->format('j'), (int) $target->format('t')));
    }

    private function latest(array $records): array
    {
        if ($records === []) {
            return [];
        }
        $end = max(array_map(static fn (array $row): DateTimeImmutable => $row['range'][1], $records));
        $ids = array_column(array_filter($records, static fn (array $row): bool => $row['range'][1] == $end), 'id');
        sort($ids);

        return array_values($ids);
    }
}
