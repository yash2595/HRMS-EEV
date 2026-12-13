<?php

namespace Tests\Unit;

use App\Models\Employee;
use App\Services\Attendance\AttendancePolicyContextResolver;
use App\Services\Attendance\AttendanceScheduleContextResolver;
use App\Services\Employees\EmployeeOfficeAssignmentResolver;
use App\Services\Employees\WfhEligibilityResolver;
use App\Services\Shifts\WorkScheduleResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class AttendancePolicyContextResolverTest extends TestCase
{
    public function test_working_day_without_shift_skips_unused_schedule_and_wfh_lookups(): void
    {
        $employee = new Employee;
        $employee->setAttribute('id', 11);
        $employee->setAttribute('office_id', null);
        $now = CarbonImmutable::parse('2026-12-11T10:00:00Z');

        $attendanceSchedules = Mockery::mock(AttendanceScheduleContextResolver::class);
        $attendanceSchedules->shouldReceive('forInstant')->once()->andReturn([
            'work_date' => '2026-12-11',
            'work_timezone' => 'Asia/Kolkata',
            'is_weekly_off' => false,
            'shift' => null,
            'start_at_utc' => null,
            'end_at_utc' => null,
        ]);

        $schedules = Mockery::mock(WorkScheduleResolver::class);
        $schedules->shouldNotReceive('resolve');

        $officeAssignments = Mockery::mock(EmployeeOfficeAssignmentResolver::class);
        $officeAssignments->shouldReceive('officeIdAt')->once()->andReturn(null);

        $wfhEligibility = Mockery::mock(WfhEligibilityResolver::class);
        $wfhEligibility->shouldNotReceive('isEligible');

        $holidayQuery = Mockery::mock();
        $holidayQuery->shouldReceive('where')->with('holiday_date', '2026-12-11')->andReturnSelf();
        $holidayQuery->shouldReceive('where')->with('status', 'active')->andReturnSelf();
        $holidayQuery->shouldReceive('where')->with(Mockery::type(\Closure::class))
            ->andReturnUsing(function (\Closure $scope) use ($holidayQuery) {
                $scope($holidayQuery);

                return $holidayQuery;
            });
        $holidayQuery->shouldReceive('whereNull')->with('scope_office_id')->andReturnSelf();
        $holidayQuery->shouldReceive('orWhere')->with('scope_office_id', null)->andReturnSelf();
        $holidayQuery->shouldReceive('exists')->once()->andReturn(false);

        $attendanceDayQuery = Mockery::mock();
        $attendanceDayQuery->shouldReceive('where')->with('employee_id', 11)->andReturnSelf();
        $attendanceDayQuery->shouldReceive('where')->with('work_date', '2026-12-11')->andReturnSelf();
        $attendanceDayQuery->shouldReceive('value')->with('leave_status')->once()->andReturn(null);

        DB::shouldReceive('table')->once()->with('holidays')->andReturn($holidayQuery);
        DB::shouldReceive('table')->once()->with('attendance_days')->andReturn($attendanceDayQuery);

        $resolver = new AttendancePolicyContextResolver(
            $attendanceSchedules,
            $schedules,
            $officeAssignments,
            $wfhEligibility,
        );

        $context = $resolver->forLogin($employee, $now, 'INSIDE');

        $this->assertSame('NO_SHIFT_ASSIGNED', (new \App\Services\Attendance\AttendancePolicyEngine)
            ->evaluate($context + ['policy_config' => config('attendance_policy')])['count_reason']);
        $this->assertSame(0, $context['base_shift_status']['countable_minutes']);
        $this->assertFalse($context['wfh_active']);
    }
}
