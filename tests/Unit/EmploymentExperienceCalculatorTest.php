<?php

namespace Tests\Unit;

use App\Services\Employees\EmploymentExperienceCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EmploymentExperienceCalculatorTest extends TestCase
{
    public static function calendarCases(): array
    {
        return [
            'ordinary February' => ['2025-02-01', '2025-02-28', 28, 1, 0],
            'leap February' => ['2024-02-01', '2024-02-29', 29, 1, 0],
            'inclusive leap day' => ['2024-02-29', '2024-02-29', 1, 0, 1],
            'whole leap year' => ['2024-01-01', '2024-12-31', 366, 12, 0],
            'month end clamps' => ['2025-01-31', '2025-02-27', 28, 1, 0],
            'thirty days do not become a month' => ['2025-01-01', '2025-01-30', 30, 0, 30],
            'minimum supported date' => ['1000-01-01', '1000-01-01', 1, 0, 1],
        ];
    }

    #[DataProvider('calendarCases')]
    public function test_actual_days_and_approved_calendar_month_boundaries(string $start, string $end, int $days, int $months, int $remainder): void
    {
        $result = $this->analyze([$this->row(1, $start, $end)]);
        $this->assertTrue($result['is_complete']);
        $this->assertSame($days, $result['professional']['actual_days']);
        $this->assertSame($months, $result['professional']['whole_months']);
        $this->assertSame($remainder, $result['professional']['remainder_days']);
    }

    public function test_nested_and_duplicate_ranges_count_each_actual_day_once(): void
    {
        $result = $this->analyze([
            $this->row(1, '2024-01-01', '2024-12-31'),
            $this->row(2, '2024-02-01', '2024-02-29'),
            $this->row(3, '2024-01-01', '2024-12-31'),
        ]);
        $this->assertSame(366, $result['professional']['actual_days']);
        $this->assertSame(395, $result['professional']['double_counted_days_removed']);
        $this->assertCount(3, $result['overlaps']);
        $this->assertSame([1, 3], $result['latest_employer_candidates']);
    }

    public function test_gaps_and_reemployment_stints_are_not_credited_or_merged_by_name(): void
    {
        $result = $this->analyze([$this->row(1, '2025-01-01', '2025-01-10'), $this->row(2, '2025-03-01', '2025-03-10')]);
        $this->assertSame(20, $result['professional']['actual_days']);
        $this->assertSame(49, $result['professional']['gaps_excluded_days']);
        $this->assertSame(0, $result['professional']['whole_months']);
        $this->assertSame(20, $result['professional']['remainder_days']);
        $this->assertSame([2], $result['latest_employer_candidates']);
    }

    public function test_adjacent_stints_form_a_continuous_month_without_an_overlap_flag(): void
    {
        $result = $this->analyze([$this->row(1, '2025-01-01', '2025-01-15'), $this->row(2, '2025-01-16', '2025-01-31')]);
        $this->assertSame(31, $result['professional']['actual_days']);
        $this->assertSame(1, $result['professional']['whole_months']);
        $this->assertSame([], $result['overlaps']);
    }

    public function test_remainder_days_from_separated_stints_never_become_fixed_length_months(): void
    {
        $result = $this->analyze([$this->row(1, '2025-01-01', '2025-01-20'), $this->row(2, '2025-03-01', '2025-03-20')]);
        $this->assertSame(40, $result['professional']['actual_days']);
        $this->assertSame(0, $result['professional']['whole_months']);
        $this->assertSame(40, $result['professional']['remainder_days']);
    }

    public function test_analysis_does_not_silently_truncate_records_beyond_the_approved_limit(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->analyze(array_fill(0, 101, $this->row(1, '2025-01-01', '2025-01-02')));
    }

    public function test_internship_days_remain_separate_even_when_they_overlap_professional_days(): void
    {
        $result = $this->analyze([
            $this->row(1, '2025-01-01', '2025-01-31'),
            $this->row(2, '2025-01-15', '2025-02-28', 'internship'),
        ]);
        $this->assertSame(31, $result['professional']['actual_days']);
        $this->assertSame(45, $result['internship']['actual_days']);
        $this->assertSame(17, $result['overlaps'][0]['days']);
        $this->assertSame([2], $result['latest_employer_candidates']);
        $this->assertSame([1], $result['latest_professional_employer_candidates']);
    }

    public static function invalidCases(): array
    {
        return [
            'impossible date' => ['2025-02-30', '2025-03-01', 'professional', 'invalid_joining_date'],
            'century is not a leap year' => ['1900-02-29', '1900-03-01', 'professional', 'invalid_joining_date'],
            'missing end remains a draft' => ['2025-01-01', null, 'professional', 'missing_last_working_date'],
            'reversed dates' => ['2025-02-01', '2025-01-01', 'professional', 'reversed_dates'],
            'future dates' => ['2027-01-01', '2027-02-01', 'professional', 'future_dates'],
            'unclassified record is not guessed' => ['2025-01-01', '2025-01-31', null, 'unclassified_experience'],
        ];
    }

    #[DataProvider('invalidCases')]
    public function test_invalid_or_incomplete_records_cannot_produce_a_complete_total(string $start, ?string $end, ?string $kind, string $issue): void
    {
        $result = $this->analyze([$this->row(1, $start, $end, $kind)]);
        $this->assertFalse($result['is_complete']);
        $this->assertTrue($result['totals_are_partial']);
        $this->assertContains($issue, $result['record_durations'][0]['issues']);
        $this->assertSame(0, $result['professional']['actual_days']);
    }

    private function row(int $id, string $start, ?string $end, ?string $kind = 'professional'): array
    {
        return ['id' => $id, 'joined_on' => $start, 'left_on' => $end, 'experience_kind' => $kind];
    }

    private function analyze(array $records): array
    {
        return (new EmploymentExperienceCalculator)->analyze($records, '2026-12-03');
    }
}
