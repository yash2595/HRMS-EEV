<?php

namespace Tests\Unit;

use App\Services\Employees\OrientationSegmentValidator;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class OrientationSegmentValidatorTest extends TestCase
{
    public function test_normal_and_fast_playback_credit_and_wall_floor_row_1_2_22(): void
    {
        $validator = new OrientationSegmentValidator();
        $config = [
            'duration_seconds' => 4500, // 75 min
            'max_playback_rate' => 1.5,
            'completion_coverage_pct' => 98.0,
            'end_tail_seconds' => 30,
            'heartbeat_gap_seconds' => 30,
            'muted_credit_limit_seconds' => 60,
            'hidden_pause_seconds' => 10,
        ];

        // Row 1: 100% watched at 1x -> 4500s wall time -> completed
        $fullEval = $validator->evaluateCompletion([[0, 4500]], 4500, 4500, $config);
        $this->assertTrue($fullEval['completed']);
        $this->assertSame(100.0, $fullEval['coverage_pct']);

        // Row 2: 75 min watched at 1.5x -> wall floor = 4500 / 1.5 * 0.95 = 2850s -> 3000s passes
        $fastEval = $validator->evaluateCompletion([[0, 4500]], 4500, 3000, $config);
        $this->assertTrue($fastEval['completed']);
        $this->assertTrue($fastEval['wall_floor_met']);

        // Row 22: 98% + tail watched, but wall time too low (fake speed) -> NOT completed
        $tooFastEval = $validator->evaluateCompletion([[0, 4500]], 4500, 1200, $config);
        $this->assertFalse($tooFastEval['completed']);
        $this->assertFalse($tooFastEval['wall_floor_met']);
    }

    public function test_rate_tamper_and_forged_heartbeat_jump_are_blocked_rows_3_5_6_10(): void
    {
        $validator = new OrientationSegmentValidator();
        $t0 = CarbonImmutable::parse('2026-12-09T10:00:00Z');
        $state = [
            'segments' => [[0, 60]],
            'last_position' => 60,
            'verified_up_to' => 60,
            'last_heartbeat_at' => $t0,
            'total_wall_seconds' => 60,
            'muted_seconds' => 0,
            'hidden_seconds' => 0,
            'max_rate_used' => 1.0,
            'flags' => [],
        ];
        $config = [
            'duration_seconds' => 4500,
            'max_playback_rate' => 1.5,
            'heartbeat_gap_seconds' => 30,
            'muted_credit_limit_seconds' => 60,
            'hidden_pause_seconds' => 10,
            'tolerance' => 1.15,
            'slack_seconds' => 2,
        ];

        // Row 3: DevTools sets playbackRate = 16 for 10s wall time -> capped at <= 1.5x, RATE_TAMPER flagged
        $resRate = $validator->processHeartbeat($state, [
            'media_position' => 220,
            'playback_rate' => 16.0,
            'state' => 'playing',
            'visible' => true,
            'muted' => false,
            'captions_only' => false,
            'buffered_stall' => false,
        ], $t0->addSeconds(10), $config);

        $this->assertContains('RATE_TAMPER', $resRate['flags']);
        $this->assertLessThanOrEqual(80, $resRate['verified_up_to']); // 60 + <= 10*1.5*1.15+2
        $this->assertSame('REWIND_TO', $resRate['action']);

        // Row 5 & 6: Forged heartbeat jumps to 3600s in 10s wall time -> uncredited gap, REWIND_TO
        $resJump = $validator->processHeartbeat($state, [
            'media_position' => 3600,
            'playback_rate' => 1.0,
            'state' => 'playing',
            'visible' => true,
            'muted' => false,
            'captions_only' => false,
            'buffered_stall' => false,
        ], $t0->addSeconds(10), $config);

        $this->assertContains('SEEK_JUMP_ATTEMPT', $resJump['flags']);
        $this->assertSame(60, $resJump['verified_up_to']);
        $this->assertSame('REWIND_TO', $resJump['action']);
    }

    public function test_tail_and_coverage_thresholds_rows_20_21_9(): void
    {
        $validator = new OrientationSegmentValidator();
        $config = [
            'duration_seconds' => 1000,
            'max_playback_rate' => 1.5,
            'completion_coverage_pct' => 98.0,
            'end_tail_seconds' => 30,
        ];

        // Row 20: Final 30s skipped (0..970 = 97%, or 10..990 = 98% missing final 10s)
        $noTail = $validator->evaluateCompletion([[10, 990]], 1000, 1000, $config);
        $this->assertFalse($noTail['completed']);
        $this->assertFalse($noTail['tail_covered']);

        // Row 21: 97.9% coverage with tail covered -> NOT complete
        $underPct = $validator->evaluateCompletion([[21, 1000]], 1000, 1000, $config);
        $this->assertFalse($underPct['completed']);
        $this->assertLessThan(98.0, $underPct['coverage_pct']);
        $this->assertNotEmpty($underPct['remaining_ranges']);

        // Row 9: Overlapping backward rewatch segments merge cleanly without double counting
        $merged = $validator->mergeSegments([[0, 100], [50, 200], [201, 1000]]);
        $this->assertSame([[0, 1000]], $merged);
        $this->assertSame(1000, $validator->coveredSeconds($merged, 1000));
    }
}
