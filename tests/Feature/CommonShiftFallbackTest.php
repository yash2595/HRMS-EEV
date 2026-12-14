<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\OrganizationAudit;
use App\Services\Shifts\WorkScheduleResolver;
use App\Services\Shifts\WorkScheduleService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class CommonShiftFallbackTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite']);
        config(['database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('account_status')->default('active');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('designations', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('designation_id')->nullable();
            $table->string('name')->nullable();
            $table->string('status')->default('active');
            $table->date('employment_started_at')->nullable();
            $table->date('employment_ended_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('shifts', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->unsignedInteger('version')->default(1);
            $table->string('name');
            $table->string('start_time');
            $table->string('end_time');
            $table->unsignedInteger('break_duration_minutes')->default(45);
            $table->unsignedInteger('arrival_grace_minutes')->default(0);
            $table->unsignedInteger('departure_grace_minutes')->default(0);
            $table->string('status')->default('published');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('weekly_work_schedules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('code');
            $table->unsignedInteger('version')->default(1);
            $table->string('name');
            $table->string('timezone')->default('Asia/Kolkata');
            $table->string('status')->default('published');
            $table->boolean('is_default')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('weekly_work_schedule_days', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('weekly_work_schedule_id');
            $table->unsignedTinyInteger('day_of_week');
            $table->boolean('is_weekly_off')->default(false);
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->timestamps();
        });
        Schema::create('weekly_work_schedule_day_shifts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('weekly_work_schedule_day_id');
            $table->unsignedBigInteger('shift_id');
            $table->timestamps();
        });
        Schema::create('employee_shift_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('weekly_work_schedule_id');
            $table->unsignedBigInteger('assigned_by_user_id')->nullable();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });

        $now = now();
        DB::table('users')->insert([
            'id' => 1,
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'password' => 'not-used',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('shifts')->insert([
            [
                'id' => 1, 'code' => 'GENERAL-09-18', 'version' => 1, 'name' => 'General',
                'start_time' => '09:00:00', 'end_time' => '18:00:00', 'break_duration_minutes' => 45,
                'status' => 'published', 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ],
            [
                'id' => 2, 'code' => 'ASSIGNED-10-19', 'version' => 1, 'name' => 'Assigned',
                'start_time' => '10:00:00', 'end_time' => '19:00:00', 'break_duration_minutes' => 45,
                'status' => 'published', 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ],
        ]);
        DB::table('weekly_work_schedules')->insert([
            [
                'id' => 1, 'department_id' => null, 'team_id' => 99, 'code' => 'STD-WEEK', 'version' => 1,
                'name' => 'Standard week', 'timezone' => 'Asia/Kolkata', 'status' => 'published',
                'is_default' => true, 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ],
            [
                'id' => 2, 'department_id' => null, 'team_id' => null, 'code' => 'ASSIGNED-WEEK', 'version' => 1,
                'name' => 'Assigned week', 'timezone' => 'Asia/Kolkata', 'status' => 'published',
                'is_default' => false, 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ],
        ]);

        foreach ([1 => 1, 2 => 2] as $scheduleId => $shiftId) {
            for ($day = 0; $day <= 6; $day++) {
                DB::table('weekly_work_schedule_days')->insert([
                    'weekly_work_schedule_id' => $scheduleId,
                    'day_of_week' => $day,
                    'is_weekly_off' => false,
                    'shift_id' => $shiftId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_unassigned_employee_resolves_common_shift_bounds(): void
    {
        $employee = $this->employee(10, '2026-12-01');

        $resolved = app(WorkScheduleResolver::class)->resolve($employee, '2026-12-14');

        $this->assertNotNull($resolved);
        $this->assertTrue($resolved['is_common_shift']);
        $this->assertNull($resolved['assignment']);
        $this->assertSame('STD-WEEK', $resolved['schedule']['code']);
        $this->assertSame('09:00', $resolved['shift']['start_time']);
        $this->assertSame('18:00', $resolved['shift']['end_time']);
        $this->assertSame('2026-12-14T03:30:00+00:00', $resolved['start_at_utc']);
        $this->assertSame('2026-12-14T12:30:00+00:00', $resolved['end_at_utc']);

        // An explicitly requested assignment must not silently fall back.
        $this->assertNull(app(WorkScheduleResolver::class)->resolve($employee, '2026-12-14', 999));
    }

    public function test_assigned_employee_is_unaffected_by_common_shift(): void
    {
        $employee = $this->employee(11, '2026-12-01');
        DB::table('employee_shift_assignments')->insert([
            'employee_id' => 11,
            'weekly_work_schedule_id' => 2,
            'assigned_by_user_id' => 1,
            'effective_from' => '2026-12-01',
            'effective_to' => null,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $resolved = app(WorkScheduleResolver::class)->resolve($employee, '2026-12-14');

        $this->assertNotNull($resolved);
        $this->assertFalse($resolved['is_common_shift']);
        $this->assertSame('ASSIGNED-WEEK', $resolved['schedule']['code']);
        $this->assertSame('10:00', $resolved['shift']['start_time']);
        $this->assertSame('2026-12-14T04:30:00+00:00', $resolved['start_at_utc']);
        $this->assertSame('2026-12-14T13:30:00+00:00', $resolved['end_at_utc']);
    }

    public function test_common_shift_still_respects_employment_window(): void
    {
        $notYetJoined = $this->employee(12, '2026-12-15');
        $this->assertNull(app(WorkScheduleResolver::class)->resolve($notYetJoined, '2026-12-14'));

        $inactive = $this->employee(13, '2026-12-01', 'inactive');
        $this->assertNull(app(WorkScheduleResolver::class)->resolve($inactive, '2027-01-04'));
    }

    public function test_no_default_schedule_returns_null(): void
    {
        DB::table('weekly_work_schedules')->update(['is_default' => false]);
        $employee = $this->employee(14, '2026-12-01');

        $this->assertNull(app(WorkScheduleResolver::class)->resolve($employee, '2026-12-14'));
    }

    public function test_setting_a_second_default_unsets_the_first(): void
    {
        $authorization = Mockery::mock(EmployeeScopedAuthorization::class);
        $authorization->shouldReceive('hasPermission')->andReturnTrue();
        $this->app->instance(EmployeeScopedAuthorization::class, $authorization);

        $audit = Mockery::mock(OrganizationAudit::class);
        $audit->shouldIgnoreMissing();
        $service = new WorkScheduleService($audit);
        $actor = User::query()->findOrFail(1);

        $updated = $service->updateDraftSchedule($actor, 2, ['is_default' => true]);

        $this->assertTrue($updated->is_default);
        $this->assertFalse((bool) DB::table('weekly_work_schedules')->where('id', 1)->value('is_default'));
        $this->assertTrue((bool) DB::table('weekly_work_schedules')->where('id', 2)->value('is_default'));
        $this->assertSame(1, DB::table('weekly_work_schedules')->where('is_default', true)->count());

        $created = $service->createSchedule($actor, [
            'code' => 'NEXT-COMMON',
            'version' => 1,
            'name' => 'Next common',
            'timezone' => 'Asia/Kolkata',
            'is_default' => true,
        ]);

        $this->assertTrue($created->is_default);
        $this->assertFalse((bool) DB::table('weekly_work_schedules')->where('id', 2)->value('is_default'));
        $this->assertSame(1, DB::table('weekly_work_schedules')->where('is_default', true)->count());
    }


    public function test_employee_can_view_own_resolved_schedule_but_not_others(): void
    {
        $authorization = Mockery::mock(EmployeeScopedAuthorization::class);
        $authorization->shouldReceive('hasPermission')->andReturnFalse();
        $this->app->instance(EmployeeScopedAuthorization::class, $authorization);
        $audit = Mockery::mock(OrganizationAudit::class);
        $audit->shouldIgnoreMissing();
        $service = new WorkScheduleService($audit);

        DB::table('users')->insert([
            'id' => 2, 'name' => 'Worker', 'email' => 'worker@example.test',
            'password' => 'not-used', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $self = $this->employee(20, '2026-12-01');
        DB::table('employees')->where('id', 20)->update(['user_id' => 2]);
        $other = $this->employee(21, '2026-12-01');
        $actor = User::query()->findOrFail(2);

        $this->assertSame(20, (int) $service->employeeForScheduleAccess($actor, 20)->getKey());
        $this->assertNull($service->assignmentForWorkDate($actor, 20, '2026-12-14'));
        $this->assertSame(0, $service->assignmentsForEmployee($actor, 20)->total());
        $resolved = app(WorkScheduleResolver::class)->resolve($self->fresh(), '2026-12-14');
        $this->assertTrue($resolved['is_common_shift']);

        try {
            $service->employeeForScheduleAccess($actor, 21);
            $this->fail('Employee must not view another employee schedule');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertTrue(true);
        }
    }

    private function employee(int $id, string $startedAt, string $status = 'active'): Employee
    {
        DB::table('employees')->insert([
            'id' => $id,
            'user_id' => null,
            'designation_id' => null,
            'name' => 'Employee '.$id,
            'status' => $status,
            'employment_started_at' => $startedAt,
            'employment_ended_at' => null,
            'archived_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Employee::query()->findOrFail($id);
    }
}
