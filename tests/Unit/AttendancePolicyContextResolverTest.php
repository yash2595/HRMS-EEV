<?php

namespace Tests\Unit;

use App\Models\Employee;
use App\Services\Attendance\AttendancePolicyContextResolver;
use App\Services\Attendance\AttendanceScheduleContextResolver;
use App\Services\Employees\EmployeeOfficeAssignmentResolver;
use App\Services\Employees\WfhEligibilityResolver;
use App\Services\Shifts\WorkScheduleResolver;
use App\Support\HolidayCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class AttendancePolicyContextResolverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('holidays', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('office_id')->nullable();
            // Stored generated column in production: COALESCE(office_id, 0).
            $table->unsignedBigInteger('scope_office_id')->default(0);
            $table->date('holiday_date');
            $table->string('holiday_type')->default('company');
            $table->string('status')->default('active');
        });
        Schema::create('attendance_days', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->date('work_date');
            $table->string('leave_status')->nullable();
        });
    }

    public function test_global_holiday_matches_and_optional_does_not(): void
    {
        // C2: global holiday (office_id null, scope_office_id 0) must
        // match any office; the old whereNull(scope_office_id) never did.
        DB::table('holidays')->insert([
            'office_id' => null, 'scope_office_id' => 0, 'holiday_date' => '2026-12-25',
            'holiday_type' => 'public', 'status' => 'active',
        ]);
        $this->assertTrue(HolidayCalendar::isHolidayForOffice('2026-12-25', 7));
        $this->assertTrue(HolidayCalendar::isHolidayForOffice('2026-12-25', null));

        // Office-specific holiday matches only that office.
        DB::table('holidays')->insert([
            'office_id' => 7, 'scope_office_id' => 7, 'holiday_date' => '2026-12-26',
            'holiday_type' => 'company', 'status' => 'active',
        ]);
        $this->assertTrue(HolidayCalendar::isHolidayForOffice('2026-12-26', 7));
        $this->assertFalse(HolidayCalendar::isHolidayForOffice('2026-12-26', 8));
        $this->assertFalse(HolidayCalendar::isHolidayForOffice('2026-12-26', null));

        // C3: optional holiday is a working day everywhere.
        DB::table('holidays')->insert([
            'office_id' => null, 'scope_office_id' => 0, 'holiday_date' => '2026-12-27',
            'holiday_type' => 'optional', 'status' => 'active',
        ]);
        $this->assertFalse(HolidayCalendar::isHolidayForOffice('2026-12-27', 7));
        $this->assertFalse(HolidayCalendar::isHolidayAnyOffice('2026-12-27'));
        $this->assertArrayNotHasKey('2026-12-27', HolidayCalendar::holidayDateSetBetween('2026-12-25', '2026-12-27'));
        $this->assertArrayHasKey('2026-12-25', HolidayCalendar::holidayDateSetBetween('2026-12-25', '2026-12-27'));
    }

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

        // A global optional holiday must NOT make the day non-working.
        DB::table('holidays')->insert([
            'office_id' => null, 'scope_office_id' => 0, 'holiday_date' => '2026-12-11',
            'holiday_type' => 'optional', 'status' => 'active',
        ]);

        $resolver = new AttendancePolicyContextResolver(
            $attendanceSchedules,
            $schedules,
            $officeAssignments,
            $wfhEligibility,
        );

        $context = $resolver->forLogin($employee, $now, 'INSIDE');

        $this->assertTrue($context['working_day_info']['is_working_day']);
        $this->assertFalse($context['working_day_info']['is_holiday']);
        $this->assertSame('NO_SHIFT_ASSIGNED', (new \App\Services\Attendance\AttendancePolicyEngine)
            ->evaluate($context + ['policy_config' => config('attendance_policy')])['count_reason']);
        $this->assertSame(0, $context['base_shift_status']['countable_minutes']);
        $this->assertFalse($context['wfh_active']);
    }

    public function test_global_company_holiday_makes_policy_context_non_working(): void
    {
        $employee = new Employee;
        $employee->setAttribute('id', 11);
        $employee->setAttribute('office_id', 7);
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
        $schedules->shouldReceive('resolve')->andReturn(['start_at_utc' => null]);
        $officeAssignments = Mockery::mock(EmployeeOfficeAssignmentResolver::class);
        $officeAssignments->shouldReceive('officeIdAt')->once()->andReturn(7);
        $wfhEligibility = Mockery::mock(WfhEligibilityResolver::class);
        $wfhEligibility->shouldReceive('isEligible')->andReturn(false);

        // C2 regression: global holiday previously never matched here.
        DB::table('holidays')->insert([
            'office_id' => null, 'scope_office_id' => 0, 'holiday_date' => '2026-12-11',
            'holiday_type' => 'company', 'status' => 'active',
        ]);

        $context = (new AttendancePolicyContextResolver(
            $attendanceSchedules, $schedules, $officeAssignments, $wfhEligibility,
        ))->forLogin($employee, $now, 'INSIDE');

        $this->assertTrue($context['working_day_info']['is_holiday']);
        $this->assertFalse($context['working_day_info']['is_working_day']);
    }
}
