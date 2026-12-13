<?php

namespace Tests\Unit;

use App\Services\Attendance\AttendancePolicyEngine;
use PHPUnit\Framework\TestCase;

class AttendancePolicyEngineTest extends TestCase
{
    public function test_required_login_and_session_boundaries_are_table_driven(): void
    {
        $cases = [
            'pre-shift outside without WFH is denied' => [
                '03:29:59Z', 'OUTSIDE', false, false, false, 'PRE_SHIFT', 'PRE_SHIFT_NO_WFH', false,
            ],
            'shift start is inclusive and outside without WFH is denied' => [
                '03:30:00Z', 'OUTSIDE', false, false, false, 'IN_SHIFT', 'IN_SHIFT_NO_WFH', false,
            ],
            'shift end is exclusive and remote overtime is allowed' => [
                '12:30:00Z', 'OUTSIDE', false, false, false, 'POST_SHIFT', 'BASE_SHIFT_INCOMPLETE', true,
            ],
            'one millisecond before shift end is still in shift' => [
                '12:29:59.999Z', 'OUTSIDE', false, false, false, 'IN_SHIFT', 'IN_SHIFT_NO_WFH', false,
            ],
            'approved WFH permits an outside in-shift login' => [
                '07:00:00Z', 'OUTSIDE', true, false, true, 'IN_SHIFT', null, true,
            ],
            'confirmed walk-out makes the live interval not countable' => [
                '07:00:00Z', 'OUTSIDE', false, true, true, 'IN_SHIFT', 'OUTSIDE_OFFICE', true,
            ],
            'inside early login changes to in-shift at the inclusive boundary' => [
                '03:30:00Z', 'INSIDE', false, false, false, 'IN_SHIFT', null, true,
            ],
        ];

        foreach ($cases as $label => [$time, $location, $wfhActive, $sessionActive, $outsideConfirmed, $window, $reason, $allowed]) {
            $input = $this->input($time, $location, $wfhActive, $sessionActive, $outsideConfirmed);
            $decision = (new AttendancePolicyEngine)->evaluate($input);

            $this->assertSame($allowed, $decision['allowed'], $label);
            $this->assertSame($window, $decision['window_type'], $label);
            $this->assertSame($reason, $decision['count_reason'], $label);
            $this->assertSame('test-v1', $decision['policy_version'], $label);
        }
    }

    public function test_policy_handles_unverifiable_location_and_conflicting_evidence_fail_safely(): void
    {
        $engine = new AttendancePolicyEngine;
        $unverifiable = $engine->evaluate($this->input('07:00:00Z', 'UNVERIFIABLE', false, false, false));
        $this->assertFalse($unverifiable['allowed']);
        $this->assertSame('LOCATION_UNVERIFIABLE', $unverifiable['count_reason']);

        $pending = $engine->evaluate($this->input('07:00:00Z', 'UNVERIFIABLE', false, false, false, [
            'policy_config' => ['pending_login_on_unverifiable' => true],
        ]));
        $this->assertTrue($pending['allowed']);
        $this->assertFalse($pending['countable']);

        $conflict = $engine->evaluate($this->input('07:00:00Z', 'CONFLICT', false, false, false));
        $this->assertFalse($conflict['allowed']);
        $this->assertContains('POSSIBLE_VPN_OR_SPOOF', $conflict['flags']);
    }

    public function test_early_work_and_overtime_are_recorded_separately_from_credit(): void
    {
        $engine = new AttendancePolicyEngine;
        $early = $engine->evaluate($this->input('03:00:00Z', 'INSIDE', false, false, false));
        $this->assertTrue($early['allowed']);
        $this->assertSame('PRE_SHIFT', $early['window_type']);
        $this->assertSame('PRE_SHIFT_EARLY', $early['count_reason']);
        $this->assertSame('pending', $early['overtime_status']);

        $baseComplete = [
            'base_shift_status' => ['required_minutes' => 480, 'countable_minutes' => 480, 'approved_leave' => false],
            'overtime_standing' => ['approved' => true, 'daily_cap_minutes' => 180, 'weekly_cap_minutes' => 900,
                'used_daily_minutes' => 0, 'used_weekly_minutes' => 0],
            'active_minutes' => 270,
        ];
        $overtime = $engine->evaluate($this->input('12:30:00Z', 'OUTSIDE', false, false, false, $baseComplete));
        $this->assertTrue($overtime['allowed']);
        $this->assertTrue($overtime['countable']);
        $this->assertSame('OVERTIME_REMOTE', $overtime['count_reason']);
        $this->assertSame(180, $overtime['overtime_auto_approved_minutes']);
        $this->assertSame(90, $overtime['overtime_pending_minutes']);
        $this->assertSame('pending', $overtime['overtime_status']);
    }

    public function test_missing_shift_is_denied_and_nonworking_overtime_is_pending_by_default(): void
    {
        $engine = new AttendancePolicyEngine;
        $missingShift = $engine->evaluate($this->input('07:00:00Z', 'INSIDE', false, false, false, [
            'shift_instance' => ['start_at_utc' => null, 'end_at_utc' => null],
        ]));
        $this->assertFalse($missingShift['allowed']);
        $this->assertSame('NO_SHIFT_ASSIGNED', $missingShift['count_reason']);

        $pendingOfficeCheckIn = $engine->evaluate($this->input('07:00:00Z', 'INSIDE', false, false, false, [
            'shift_instance' => ['start_at_utc' => null, 'end_at_utc' => null],
            'attendance_session_start' => true,
            'policy_config' => ['pending_login_on_missing_shift' => true],
        ]));
        $this->assertTrue($pendingOfficeCheckIn['allowed']);
        $this->assertFalse($pendingOfficeCheckIn['countable']);
        $this->assertSame('NO_SHIFT_ASSIGNED', $pendingOfficeCheckIn['count_reason']);
        $this->assertSame('ASSIGN_SHIFT', $pendingOfficeCheckIn['required_action']);

        $unverifiedOfficeCheckIn = $engine->evaluate($this->input('07:00:00Z', 'UNVERIFIABLE', false, false, false, [
            'shift_instance' => ['start_at_utc' => null, 'end_at_utc' => null],
            'attendance_session_start' => true,
            'policy_config' => ['pending_login_on_missing_shift' => true],
        ]));
        $this->assertFalse($unverifiedOfficeCheckIn['allowed']);

        $holiday = $engine->evaluate($this->input('07:00:00Z', 'OUTSIDE', false, false, false, [
            'working_day_info' => ['is_working_day' => false, 'is_holiday' => true, 'approved_leave' => false],
            'base_shift_status' => ['required_minutes' => 0, 'countable_minutes' => 0, 'approved_leave' => true],
            'active_minutes' => 120,
        ]));
        $this->assertTrue($holiday['allowed']);
        $this->assertSame('NON_WORKING_DAY', $holiday['window_type']);
        $this->assertSame('pending', $holiday['overtime_status']);
        $this->assertSame(120, $holiday['overtime_pending_minutes']);
    }

    public function test_interval_crossing_a_shift_boundary_is_retained_but_not_countable(): void
    {
        $input = $this->input('03:29:00Z', 'INSIDE', false, true, false, [
            'interval_start_at_utc' => '2026-12-09T03:29:00Z',
            'interval_end_at_utc' => '2026-12-09T03:31:00Z',
        ]);

        $decision = (new AttendancePolicyEngine)->evaluate($input);

        $this->assertTrue($decision['allowed']);
        $this->assertFalse($decision['countable']);
        $this->assertSame('POLICY_BOUNDARY_CROSSED', $decision['count_reason']);
        $this->assertSame('REVIEW_TIME_INTERVAL', $decision['required_action']);
    }

    private function input(
        string $time,
        string $location,
        bool $wfhActive,
        bool $sessionActive,
        bool $outsideConfirmed,
        array $overrides = [],
    ): array {
        return array_replace_recursive([
            'server_time_utc' => '2026-12-09T'.$time,
            'shift_instance' => [
                'start_at_utc' => '2026-12-09T03:30:00Z',
                'end_at_utc' => '2026-12-09T12:30:00Z',
                'previous_overtime_cutoff_at_utc' => '2026-12-09T03:00:00Z',
            ],
            'working_day_info' => [
                'is_working_day' => true,
                'is_holiday' => false,
                'approved_leave' => false,
            ],
            'evidence' => ['location_status' => $location],
            'wfh_active' => $wfhActive,
            'outing_active' => false,
            'base_shift_status' => [
                'required_minutes' => 480,
                'countable_minutes' => 0,
                'approved_leave' => false,
            ],
            'overtime_standing' => [
                'approved' => false,
                'daily_cap_minutes' => 180,
                'weekly_cap_minutes' => 900,
            ],
            'device_info' => ['session_active' => $sessionActive],
            'session_state' => ['outside_confirmation_complete' => $outsideConfirmed],
            'policy_config' => [
                'policy_version' => 'test-v1',
                'pending_login_on_unverifiable' => false,
                'pending_login_on_missing_shift' => false,
                'min_base_shift_percent' => 100,
                'max_ot_per_day_minutes' => 180,
                'max_ot_per_week_minutes' => 900,
            ],
        ], $overrides);
    }
}
