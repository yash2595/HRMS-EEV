<?php

namespace Tests\Unit;

use App\Services\Attendance\DailyTcrEvidenceCalculator;
use App\Services\Attendance\TaskTimeCalculator;
use App\Services\Attendance\WorkModeSummaryCalculator;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class DailyTcrEvidenceCalculatorTest extends TestCase
{
    public function test_multiple_sessions_break_union_duty_overlap_and_separate_duration_states(): void
    {
        $evidence = $this->base();
        $evidence['sessions'] = [
            ['id' => 1, 'check_in_at_utc' => '2026-12-03 09:00:00', 'check_out_at_utc' => '2026-12-03 11:00:00', 'check_in_punch_id' => 5, 'check_out_punch_id' => null],
            ['id' => 2, 'check_in_at_utc' => '2026-12-03 11:00:00', 'check_out_at_utc' => '2026-12-03 12:00:00', 'check_in_punch_id' => null, 'check_out_punch_id' => 6],
        ];
        $evidence['breaks'] = [
            ['id' => 3, 'started_at_utc' => '2026-12-03 09:30:00', 'ended_at_utc' => '2026-12-03 10:00:00'],
            ['id' => 4, 'started_at_utc' => '2026-12-03 09:45:00', 'ended_at_utc' => '2026-12-03 10:15:00'],
        ];
        $evidence['modes'] = [
            ['id' => 7, 'mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-03 09:00:00', 'ended_at_utc' => '2026-12-03 09:30:00'],
            ['id' => 8, 'mode' => 'NON_SYSTEM_WORK', 'started_at_utc' => '2026-12-03 10:15:00', 'ended_at_utc' => '2026-12-03 11:00:00'],
            ['id' => 9, 'mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-03 11:00:00', 'ended_at_utc' => '2026-12-03 12:00:00'],
        ];
        $evidence['desktop'] = [
            ['id' => 10, 'activity_state' => 'system_active', 'connectivity_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => '2026-12-03 09:00:00', 'ended_at_utc' => '2026-12-03 09:15:00'],
            ['id' => 11, 'activity_state' => 'system_idle', 'connectivity_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => '2026-12-03 09:15:00', 'ended_at_utc' => '2026-12-03 09:30:00'],
            ['id' => 12, 'activity_state' => 'system_active', 'connectivity_state' => 'offline', 'policy_countable' => true, 'started_at_utc' => '2026-12-03 11:00:00', 'ended_at_utc' => '2026-12-03 11:30:00'],
            ['id' => 13, 'activity_state' => 'system_active', 'connectivity_state' => 'unknown', 'started_at_utc' => '2026-12-03 11:30:00', 'ended_at_utc' => '2026-12-03 12:00:00'],
        ];
        $evidence['official_duty'] = [['id' => 14, 'request_id' => 15, 'starts_at_utc' => '2026-12-03 10:30:00', 'ends_at_utc' => '2026-12-03 12:30:00']];
        $evidence['session_summaries'] = [
            ['id' => 16, 'status' => 'submitted', 'regular_minutes' => 60, 'after_hours_minutes' => 0, 'completed_work' => 'Reviewed designs.'],
            ['id' => 17, 'status' => 'submitted', 'regular_minutes' => 30, 'after_hours_minutes' => 30, 'completed_work' => 'Prepared field notes.'],
        ];
        $evidence['overtime'] = [['id' => 18, 'status' => 'approved', 'requested_minutes' => 45, 'approved_minutes' => 30]];
        $evidence['schedule_start_at_utc'] = '2026-12-03 09:00:00';
        $evidence['schedule_end_at_utc'] = '2026-12-03 11:00:00';
        $result = $this->calculator()->calculate($evidence, CarbonImmutable::parse('2026-12-03 18:00:00', 'UTC'));

        self::assertSame(8100, $result['recorded_attendance_seconds']);
        self::assertSame(7200, $result['recorded_duty_seconds']);
        self::assertSame(9900, $result['candidate_covered_seconds']);
        self::assertSame(9900, $result['pending_allocation_seconds']);
        self::assertSame(2700, $result['activity']['break_seconds']);
        self::assertSame(2700, $result['activity']['declared_non_system_seconds']);
        // Backfill-guard fix (Dec 2026, spec-gaps §1 FLAG): the 900s idle
        // [09:15,09:30] is a complete episode from its start, so the 300s
        // before it stay active (was backfilled: active 600, idle 1200).
        self::assertSame(900, $result['activity']['system_active_seconds']);
        self::assertSame(900, $result['activity']['system_idle_seconds']);
        self::assertSame(1800, $result['activity']['offline_seconds']);
        self::assertSame(1800, $result['activity']['unknown_or_unverified_seconds']);
        self::assertSame(1800, $result['approved_overtime_seconds']);
        self::assertSame(2700, $result['requested_overtime_seconds']);
        self::assertNull($result['eligible_work_seconds']);
        self::assertNull($result['task_allocated_seconds']);
        self::assertNull($result['approved_tcr_seconds']);
        self::assertNull($result['disconnected_seconds']);
        self::assertContains('duty_and_attendance_overlap', $result['discrepancies']);
        self::assertSame([5, 6], $result['references']['biometric_punch_ids']);
    }

    public function test_overnight_work_uses_effective_date_and_splits_local_calendar_coverage(): void
    {
        $evidence = $this->base();
        $evidence['work_date'] = '2026-12-01';
        $evidence['sessions'] = [['id' => 1, 'check_in_at_utc' => '2026-12-01 17:30:00', 'check_out_at_utc' => '2026-12-01 19:30:00']];
        $result = $this->calculator()->calculate($evidence, CarbonImmutable::parse('2026-12-02 01:00:00', 'UTC'));
        self::assertSame(7200, $result['candidate_covered_seconds']);
        self::assertSame(['2026-12-01' => 3600, '2026-12-02' => 3600], $result['local_calendar_coverage_seconds']);
        self::assertSame('2026-12-01', $result['work_date']);
        self::assertContains('session_summary_pending', $result['discrepancies']);
    }

    public function test_daylight_saving_and_official_duty_without_attendance_remain_distinct(): void
    {
        $evidence = $this->base();
        $evidence['work_date'] = '2026-03-08';
        $evidence['work_timezone'] = 'America/New_York';
        $evidence['official_duty'] = [['id' => 4, 'request_id' => 2, 'starts_at_utc' => '2026-03-08 06:30:00', 'ends_at_utc' => '2026-03-08 08:30:00']];
        $result = $this->calculator()->calculate($evidence, CarbonImmutable::parse('2026-03-08 10:00:00', 'UTC'));
        self::assertSame(0, $result['recorded_attendance_seconds']);
        self::assertSame(7200, $result['recorded_duty_seconds']);
        self::assertSame(7200, $result['candidate_covered_seconds']);
        self::assertSame(['2026-03-08' => 7200], $result['local_calendar_coverage_seconds']);
        self::assertNotContains('work_evidence_missing', $result['discrepancies']);
    }

    public function test_recalculation_is_deterministic_and_late_evidence_changes_fingerprint(): void
    {
        $evidence = $this->base();
        $evidence['sessions'] = [
            ['id' => 2, 'check_in_at_utc' => '2026-12-03 11:00:00', 'check_out_at_utc' => '2026-12-03 12:00:00'],
            ['id' => 1, 'check_in_at_utc' => '2026-12-03 09:00:00', 'check_out_at_utc' => '2026-12-03 10:00:00'],
        ];
        $asOf = CarbonImmutable::parse('2026-12-03 18:00:00', 'UTC');
        $first = $this->calculator()->calculate($evidence, $asOf);
        $evidence['sessions'] = array_reverse($evidence['sessions']);
        $second = $this->calculator()->calculate($evidence, $asOf);
        self::assertSame($first, $second);
        $evidence['biometric_punches'] = [['id' => 7, 'occurred_at_utc' => '2026-12-03 09:00:00', 'classification' => 'accepted']];
        $later = $this->calculator()->calculate($evidence, $asOf);
        self::assertNotSame($first['evidence_fingerprint'], $later['evidence_fingerprint']);
        self::assertSame($first['candidate_covered_seconds'], $later['candidate_covered_seconds']);
    }

    public function test_invalid_boundaries_and_outside_breaks_fail_closed(): void
    {
        $evidence = $this->base();
        $evidence['sessions'] = [['id' => 1, 'check_in_at_utc' => '2026-12-03 09:00:00', 'check_out_at_utc' => '2026-12-03 09:00:00']];
        $this->expectException(InvalidArgumentException::class);
        $this->calculator()->calculate($evidence, CarbonImmutable::parse('2026-12-03 18:00:00', 'UTC'));
    }

    public function test_break_outside_work_is_rejected(): void
    {
        $evidence = $this->base();
        $evidence['sessions'] = [['id' => 1, 'check_in_at_utc' => '2026-12-03 09:00:00', 'check_out_at_utc' => '2026-12-03 10:00:00']];
        $evidence['breaks'] = [['id' => 2, 'started_at_utc' => '2026-12-03 10:00:00', 'ended_at_utc' => '2026-12-03 10:15:00']];
        $this->expectException(InvalidArgumentException::class);
        $this->calculator()->calculate($evidence, CarbonImmutable::parse('2026-12-03 18:00:00', 'UTC'));
    }

    public function test_missing_evidence_does_not_invent_work_or_disconnected_time(): void
    {
        $result = $this->calculator()->calculate($this->base(), CarbonImmutable::parse('2026-12-03 18:00:00', 'UTC'));
        self::assertSame(0, $result['candidate_covered_seconds']);
        self::assertSame(0, $result['pending_allocation_seconds']);
        self::assertNull($result['disconnected_seconds']);
        self::assertNull($result['approved_tcr_seconds']);
        self::assertContains('work_evidence_missing', $result['discrepancies']);
    }

    public function test_malformed_tcr_evidence_is_rejected(): void
    {
        $evidence = $this->base();
        $evidence['tcr'] = 'not-a-record';
        $this->expectException(InvalidArgumentException::class);
        $this->calculator()->calculate($evidence, CarbonImmutable::parse('2026-12-03 18:00:00', 'UTC'));
    }

    public function test_approved_tcr_minutes_must_be_a_non_negative_integer(): void
    {
        $evidence = $this->base();
        $evidence['tcr'] = ['approved_minutes' => -1];
        $this->expectException(InvalidArgumentException::class);
        $this->calculator()->calculate($evidence, CarbonImmutable::parse('2026-12-03 18:00:00', 'UTC'));
    }

    public function test_missing_timezone_is_rejected(): void
    {
        $evidence = $this->base();
        $evidence['work_timezone'] = '';
        $this->expectException(InvalidArgumentException::class);
        $this->calculator()->calculate($evidence, CarbonImmutable::parse('2026-12-03 18:00:00', 'UTC'));
    }

    /** @return array<string, mixed> */
    private function base(): array
    {
        return ['employee_id' => 1, 'work_date' => '2026-12-03', 'work_timezone' => 'Asia/Kolkata',
            'sessions' => [], 'breaks' => [], 'modes' => [], 'desktop' => [], 'official_duty' => [],
            'session_summaries' => [], 'overtime' => []];
    }

    private function calculator(): DailyTcrEvidenceCalculator
    {
        return new DailyTcrEvidenceCalculator(new TaskTimeCalculator, new WorkModeSummaryCalculator);
    }
}
