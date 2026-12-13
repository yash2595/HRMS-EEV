<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\Shift;
use App\Models\Team;
use App\Models\User;
use App\Models\WeeklyWorkSchedule;
use App\Services\Shifts\WorkScheduleResolver;
use App\Services\Shifts\WorkScheduleService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use PDO;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ShiftScheduleFoundationTest extends TestCase
{
    private ?object $connection = null;

    private ?string $previousConnection = null;

    private array $created = ['employees' => [], 'users' => [], 'departments' => [], 'designations' => [], 'teams' => [], 'shifts' => [], 'schedules' => [], 'assignments' => [], 'team_members' => [], 'roles' => [], 'permissions' => []];

    protected function setUp(): void
    {
        parent::setUp();
        $settings = [
            'host' => getenv('ORG_TEST_DB_HOST') ?: null,
            'port' => getenv('ORG_TEST_DB_PORT') ?: null,
            'database' => getenv('ORG_TEST_DB_DATABASE') ?: null,
            'username' => getenv('ORG_TEST_DB_USERNAME') ?: null,
            'password' => getenv('ORG_TEST_DB_PASSWORD') ?: null,
            'ssl_ca' => getenv('ORG_TEST_DB_SSL_CA') ?: null,
        ];
        if (in_array(null, $settings, true)) {
            $this->markTestSkipped('A dedicated isolated MySQL test database is required.');
        }

        $this->previousConnection = config('database.default');
        config(['database.connections.shift_test' => [
            'driver' => 'mysql', 'host' => $settings['host'], 'port' => $settings['port'],
            'database' => $settings['database'], 'username' => $settings['username'], 'password' => $settings['password'],
            'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
            'engine' => 'InnoDB', 'timezone' => '+00:00',
            'options' => [PDO::MYSQL_ATTR_SSL_CA => $settings['ssl_ca'], PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
        ]]);
        DB::purge('shift_test');
        DB::setDefaultConnection('shift_test');
        $this->connection = DB::connection('shift_test');

        $identity = $this->connection->selectOne('SELECT DATABASE() db, CURRENT_USER() account');
        $this->assertSame($settings['database'], $identity->db);
        $this->assertNotSame('eev_workforce', $identity->db);
        $this->assertNotSame('eev_app', explode('@', $identity->account)[0]);
        $cipher = $this->connection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        $this->assertNotEmpty($cipher->Value ?? null);
        $this->seed(DatabaseSeeder::class);
        foreach (['shifts', 'weekly_work_schedules', 'weekly_work_schedule_days', 'employee_shift_assignments'] as $table) {
            $this->assertTrue(Schema::connection('shift_test')->hasTable($table), "Missing isolated test table {$table}.");
        }
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            if ($this->created['users'] !== []) {
                $this->connection->table('audit_logs')->whereIn('actor_user_id', $this->created['users'])->delete();
            }
            if ($this->created['employees'] !== []) {
                $this->connection->table('employee_shift_assignments')->whereIn('employee_id', $this->created['employees'])->delete();
            }
            if ($this->created['assignments'] !== []) {
                $this->connection->table('employee_shift_assignments')->whereIn('id', $this->created['assignments'])->delete();
            }
            if ($this->created['schedules'] !== []) {
                $this->connection->table('weekly_work_schedule_days')->whereIn('weekly_work_schedule_id', $this->created['schedules'])->delete();
                $this->connection->table('weekly_work_schedules')->whereIn('id', $this->created['schedules'])->delete();
            }
            if ($this->created['shifts'] !== []) {
                $this->connection->table('shifts')->whereIn('id', $this->created['shifts'])->delete();
            }
            if ($this->created['employees'] !== []) {
                $this->connection->table('team_members')->whereIn('employee_id', $this->created['employees'])->delete();
                $this->connection->table('employees')->whereIn('id', $this->created['employees'])->delete();
            }
            foreach (['teams', 'designations', 'departments', 'users', 'roles', 'permissions'] as $table) {
                if ($this->created[$table] !== []) {
                    $this->connection->table($table)->whereIn('id', $this->created[$table])->delete();
                }
            }
        }
        DB::setDefaultConnection($this->previousConnection ?? 'sqlite');
        DB::purge('shift_test');
        parent::tearDown();
    }

    public function test_shift_versions_weekly_offs_history_and_assignment_validation(): void
    {
        $service = app(WorkScheduleService::class);
        $admin = $this->createAuthorizedUser(['schedules.manage.all']);
        $department = $this->createDepartment('north');
        $employee = $this->createEmployee($department['designation'], 'shift-target');

        $shift = $service->createShift($admin, [
            'code' => 'DAY', 'version' => 1, 'name' => 'Day shift', 'start_time' => '09:00', 'end_time' => '17:00',
            'break_duration_minutes' => 30, 'arrival_grace_minutes' => 10, 'departure_grace_minutes' => 5,
        ]);
        $this->created['shifts'][] = $shift->id;
        $shift = $service->publishShift($admin, $shift->id);
        $this->assertSame('published', $shift->status);

        $overnight = $service->createShift($admin, [
            'code' => 'NIGHT', 'version' => 1, 'name' => 'Night shift', 'start_time' => '22:00', 'end_time' => '06:00',
            'break_duration_minutes' => 45, 'arrival_grace_minutes' => 0, 'departure_grace_minutes' => 0,
        ]);
        $this->created['shifts'][] = $overnight->id;
        $this->assertSame('published', $service->publishShift($admin, $overnight->id)->status);

        foreach ([
            ['code' => 'BAD-EQUAL', 'start_time' => '08:00', 'end_time' => '08:00', 'break_duration_minutes' => 0],
            ['code' => 'BAD-BREAK', 'start_time' => '09:00', 'end_time' => '10:00', 'break_duration_minutes' => 60],
        ] as $invalid) {
            try {
                $service->createShift($admin, $invalid + ['version' => 1, 'name' => $invalid['code'], 'arrival_grace_minutes' => 0, 'departure_grace_minutes' => 0]);
                $this->fail('Invalid shift timing must be rejected.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $schedule = $service->createSchedule($admin, [
            'department_id' => $department['department']->id, 'code' => 'WEEK-A', 'version' => 1,
            'name' => 'North weekly schedule', 'timezone' => 'Asia/Kolkata',
        ]);
        $this->created['schedules'][] = $schedule->id;
        foreach (range(0, 6) as $day) {
            $off = in_array($day, [0, 6], true);
            $service->setDay($admin, $schedule->id, $day, $off, $off ? null : $shift->id);
        }
        $schedule = $service->publishSchedule($admin, $schedule->id);
        $this->assertSame(7, $schedule->days()->count());
        $this->assertSame(2, $schedule->days()->where('is_weekly_off', true)->count());

        $incomplete = $service->createSchedule($admin, [
            'department_id' => $department['department']->id, 'code' => 'WEEK-B', 'version' => 1,
            'name' => 'Incomplete schedule', 'timezone' => 'UTC',
        ]);
        $this->created['schedules'][] = $incomplete->id;
        try {
            $service->publishSchedule($admin, $incomplete->id);
            $this->fail('A schedule with missing weekdays must not publish.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
        try {
            $service->createSchedule($admin, ['department_id' => $department['department']->id, 'code' => 'BAD-TZ', 'version' => 1, 'name' => 'Bad timezone', 'timezone' => 'Mars/Olympus']);
            $this->fail('Unknown timezone must be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $from = CarbonImmutable::now('Asia/Kolkata')->addDays(30)->toDateString();
        $to = CarbonImmutable::parse($from, 'Asia/Kolkata')->addDays(30)->toDateString();
        $assignment = $service->assignEmployee($admin, $employee->id, $schedule->id, $from, $to);
        $this->created['assignments'][] = $assignment->id;
        $this->assertSame('scheduled', $assignment->status);
        $this->assertTrue($assignment->schedule->is($schedule));

        try {
            $service->assignEmployee($admin, $employee->id, $schedule->id, $from, $to);
            $this->fail('Duplicate overlapping assignment must be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame('archived', $service->archiveShift($admin, $shift->id)->status);
        $this->assertSame($shift->id, $schedule->days()->where('day_of_week', 1)->firstOrFail()->shift_id);
        $archivedShiftTarget = $this->createEmployee($department['designation'], 'archived-shift-target');
        try {
            $service->assignEmployee($admin, $archivedShiftTarget->id, $schedule->id, $from);
            $this->fail('A schedule that references an archived shift cannot receive new assignments.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
        $inactiveTarget = $this->createEmployee($department['designation'], 'inactive-shift-target');
        $inactiveTarget->status = 'inactive';
        $inactiveTarget->save();
        try {
            $service->assignEmployee($admin, $inactiveTarget->id, $schedule->id, $from);
            $this->fail('Inactive employees cannot receive shift assignments.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
        try {
            $service->setDay($admin, $schedule->id, 1, false, $overnight->id);
            $this->fail('Published schedule history must be immutable.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_api_enforces_active_workspace_permissions_and_preserves_shift_versions(): void
    {
        $admin = $this->createAuthorizedUser(['schedules.manage.all']);
        $this->authenticateForApi($admin, $admin->roles()->firstOrFail()->name);

        $shiftResponse = $this->postJson('/api/v1/shifts', [
            'code' => 'API-'.strtoupper(bin2hex(random_bytes(3))),
            'version' => 1,
            'name' => 'API draft shift',
            'start_time' => '09:00',
            'end_time' => '17:00',
            'break_duration_minutes' => 30,
            'arrival_grace_minutes' => 10,
            'departure_grace_minutes' => 5,
        ]);
        $this->assertSame(201, $shiftResponse->status(), $shiftResponse->getContent());
        $versionOne = $shiftResponse->json('data');
        $this->assertSame(450, $versionOne['expected_working_minutes']);

        $this->patchJson('/api/v1/shifts/'.$versionOne['id'], ['name' => 'Updated draft shift'])
            ->assertOk()->assertJsonPath('data.name', 'Updated draft shift');
        $this->postJson('/api/v1/shifts/'.$versionOne['id'].'/publish')->assertOk()->assertJsonPath('data.status', 'published');
        $this->patchJson('/api/v1/shifts/'.$versionOne['id'], ['name' => 'Retroactive edit'])
            ->assertUnprocessable()->assertJsonValidationErrors('shift');

        $versionTwo = $this->postJson('/api/v1/shifts', [
            'code' => $versionOne['code'],
            'version' => 2,
            'name' => 'Replacement shift version',
            'start_time' => '10:00',
            'end_time' => '18:00',
            'break_duration_minutes' => 30,
            'arrival_grace_minutes' => 5,
            'departure_grace_minutes' => 5,
        ])->assertCreated()->json('data');
        $this->assertSame('09:00:00', $this->getJson('/api/v1/shifts/'.$versionOne['id'])->assertOk()->json('data.start_time'));
        $this->assertSame(2, (int) $versionTwo['version']);
        $this->assertSame(2, (int) $this->getJson('/api/v1/shifts?code='.$versionOne['code'])->assertOk()->json('meta.total'));
        $this->assertGreaterThanOrEqual(4, $this->connection->table('audit_logs')->where('actor_user_id', $admin->id)->where('entity_type', 'shift')->count());

        $department = $this->createDepartment('api-schedule');
        $employee = $this->createEmployee($department['designation'], 'api-schedule');
        $schedule = $this->postJson('/api/v1/work-schedules', [
            'department_id' => $department['department']->id,
            'code' => 'API-WEEK-'.strtoupper(bin2hex(random_bytes(2))), 'version' => 1,
            'name' => 'API weekly schedule', 'timezone' => 'Asia/Kolkata',
        ])->assertCreated()->json('data');
        $this->created['schedules'][] = $schedule['id'];
        foreach (range(0, 6) as $dayOfWeek) {
            $this->putJson('/api/v1/work-schedules/'.$schedule['id'].'/days/'.$dayOfWeek, [
                'is_weekly_off' => false,
                'shift_id' => $versionOne['id'],
            ])->assertOk();
        }
        $this->postJson('/api/v1/work-schedules/'.$schedule['id'].'/publish')->assertOk()->assertJsonPath('data.status', 'published');
        $this->patchJson('/api/v1/work-schedules/'.$schedule['id'], ['name' => 'Published schedule edit'])
            ->assertUnprocessable()->assertJsonValidationErrors('schedule');
        $assignmentDate = CarbonImmutable::now('Asia/Kolkata')->addDays(30)->toDateString();
        $assignment = $this->postJson('/api/v1/employees/'.$employee->id.'/shift-assignments', [
            'weekly_work_schedule_id' => $schedule['id'],
            'effective_from' => $assignmentDate,
        ])->assertCreated()->json('data');
        $this->created['assignments'][] = $assignment['id'];
        $this->getJson('/api/v1/employees/'.$employee->id.'/shift-assignments')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/employees/'.$employee->id.'/resolved-schedule?work_date='.$assignmentDate)
            ->assertOk()->assertJsonPath('data.schedule.id', $schedule['id'])->assertJsonPath('data.shift.expected_working_minutes', 450);
        $this->postJson('/api/v1/shift-assignments/'.$assignment['id'].'/cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson('/api/v1/work-schedules/'.$schedule['id'].'/archive')->assertOk()->assertJsonPath('data.status', 'archived');

        $limitedWorkspace = Role::query()->create(['name' => 'Limited schedule workspace '.bin2hex(random_bytes(3)), 'guard_name' => 'web']);
        $this->created['roles'][] = $limitedWorkspace->id;
        $reader = $this->createAuthorizedUser([]);
        $reader->assignRole($limitedWorkspace);
        $limitedWorkspace->givePermissionTo(Permission::findByName('schedules.manage.all', 'web'));
        $this->authenticateForApi($reader, $reader->roles()->firstOrFail()->name);
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => $limitedWorkspace->id])->assertNotFound();
        $this->getJson('/api/v1/shifts')->assertForbidden();
        Auth::forgetGuards();
        $this->getJson('/api/v1/shifts')->assertUnauthorized();
    }

    public function test_schedule_resolver_applies_local_weekday_timezone_and_overnight_boundaries(): void
    {
        $service = app(WorkScheduleService::class);
        $admin = $this->createAuthorizedUser(['schedules.manage.all']);
        $department = $this->createDepartment('resolver');
        $employee = $this->createEmployee($department['designation'], 'resolver');
        $shift = $service->createShift($admin, [
            'code' => 'RESOLVE-'.strtoupper(bin2hex(random_bytes(3))), 'version' => 1, 'name' => 'Overnight resolver shift',
            'start_time' => '22:00', 'end_time' => '06:00', 'break_duration_minutes' => 45,
            'arrival_grace_minutes' => 5, 'departure_grace_minutes' => 5,
        ]);
        $this->created['shifts'][] = $shift->id;
        $service->publishShift($admin, $shift->id);

        $schedule = $service->createSchedule($admin, [
            'department_id' => $department['department']->id,
            'code' => 'RESOLVE-'.strtoupper(bin2hex(random_bytes(3))), 'version' => 1,
            'name' => 'Local overnight schedule', 'timezone' => 'Asia/Kolkata',
        ]);
        $this->created['schedules'][] = $schedule->id;
        $workDate = CarbonImmutable::now('Asia/Kolkata')->addWeeks(3)->toDateString();
        $workingDay = CarbonImmutable::parse($workDate, 'Asia/Kolkata')->dayOfWeek;
        foreach (range(0, 6) as $dayOfWeek) {
            $isOff = $dayOfWeek !== $workingDay;
            $service->setDay($admin, $schedule->id, $dayOfWeek, $isOff, $isOff ? null : $shift->id);
        }
        $service->publishSchedule($admin, $schedule->id);
        $assignment = $service->assignEmployee($admin, $employee->id, $schedule->id, $workDate, CarbonImmutable::parse($workDate, 'Asia/Kolkata')->addDays(6)->toDateString());
        $this->created['assignments'][] = $assignment->id;
        $this->assertSame(1, DB::table('employee_shift_assignments')->where('employee_id', $employee->id)->where('effective_from', '<=', $workDate)->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $workDate))->count());
        $this->assertSame(1, EmployeeShiftAssignment::query()->where('employee_id', $employee->id)->where('effective_from', '<=', $workDate)->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $workDate))->count());

        $resolver = app(WorkScheduleResolver::class);
        $resolved = $resolver->resolve($employee, $workDate);
        $this->assertNotNull($resolved, 'Expected the effective published employee schedule to resolve.');
        $expectedStart = CarbonImmutable::createFromFormat('!Y-m-d H:i', $workDate.' 22:00', 'Asia/Kolkata')->utc()->toIso8601String();
        $expectedEnd = CarbonImmutable::createFromFormat('!Y-m-d H:i', CarbonImmutable::parse($workDate, 'Asia/Kolkata')->addDay()->toDateString().' 06:00', 'Asia/Kolkata')->utc()->toIso8601String();

        $this->assertSame($expectedStart, $resolved['start_at_utc']);
        $this->assertSame($expectedEnd, $resolved['end_at_utc']);
        $this->assertTrue($resolved['overnight']);
        $this->assertSame(435, $resolved['shift']['expected_working_minutes']);
        $weeklyOff = $resolver->resolve($employee, CarbonImmutable::parse($workDate, 'Asia/Kolkata')->addDay()->toDateString());
        $this->assertTrue($weeklyOff['is_weekly_off']);
        $this->assertNull($weeklyOff['shift']);
        $this->assertNull($weeklyOff['end_at_utc']);
        $defaultScheduleIds = Schema::hasColumn('weekly_work_schedules', 'is_default')
            ? DB::table('weekly_work_schedules')->where('is_default', true)->pluck('id')->all()
            : [];
        if ($defaultScheduleIds !== []) {
            DB::table('weekly_work_schedules')->whereIn('id', $defaultScheduleIds)->update(['is_default' => false]);
        }
        try {
            $this->assertNull($resolver->resolve($employee, CarbonImmutable::parse($workDate, 'Asia/Kolkata')->subDay()->toDateString()));
            $this->assertNull($resolver->resolve($employee, CarbonImmutable::parse($workDate, 'Asia/Kolkata')->addDays(7)->toDateString()));
        } finally {
            if ($defaultScheduleIds !== []) {
                DB::table('weekly_work_schedules')->whereIn('id', $defaultScheduleIds)->update(['is_default' => true]);
            }
        }

        $employee->status = 'inactive';
        $employee->save();
        $this->assertNull($resolver->resolve($employee->fresh(), $workDate));
        $this->expectException(ValidationException::class);
        $resolver->resolve($employee, '2026-02-30');
    }

    public function test_replacement_preserves_history_and_bulk_scope_failure_is_atomic(): void
    {
        $service = app(WorkScheduleService::class);
        $globalAdmin = $this->createAuthorizedUser(['schedules.manage.all']);
        $department = $this->createDepartment('replace');
        $employee = $this->createEmployee($department['designation'], 'replace-target');
        $firstShift = $service->createShift($globalAdmin, [
            'code' => 'REPLACE-A-'.strtoupper(bin2hex(random_bytes(2))), 'version' => 1, 'name' => 'First version',
            'start_time' => '08:00', 'end_time' => '16:00', 'break_duration_minutes' => 30,
            'arrival_grace_minutes' => 0, 'departure_grace_minutes' => 0,
        ]);
        $secondShift = $service->createShift($globalAdmin, [
            'code' => 'REPLACE-B-'.strtoupper(bin2hex(random_bytes(2))), 'version' => 1, 'name' => 'Second version',
            'start_time' => '10:00', 'end_time' => '18:00', 'break_duration_minutes' => 30,
            'arrival_grace_minutes' => 0, 'departure_grace_minutes' => 0,
        ]);
        $this->created['shifts'] = [$firstShift->id, $secondShift->id];
        $service->publishShift($globalAdmin, $firstShift->id);
        $service->publishShift($globalAdmin, $secondShift->id);
        $firstSchedule = $this->createPublishedSchedule($service, $globalAdmin, $department['department']->id, null, 'REPLACE-A', $firstShift);
        $secondSchedule = $this->createPublishedSchedule($service, $globalAdmin, $department['department']->id, null, 'REPLACE-B', $secondShift);

        $today = CarbonImmutable::now('UTC')->toDateString();
        $from = CarbonImmutable::now('UTC')->addDays(30)->toDateString();
        $firstAssignment = $service->assignEmployee($globalAdmin, $employee->id, $firstSchedule->id, $today, CarbonImmutable::now('UTC')->addDays(90)->toDateString());
        $this->created['assignments'][] = $firstAssignment->id;
        $replacement = $service->replaceAssignment($globalAdmin, $firstAssignment->id, $secondSchedule->id, $from);
        $this->created['assignments'][] = $replacement->id;

        $this->assertSame('ended', $firstAssignment->fresh()->status);
        $this->assertSame(CarbonImmutable::parse($from, 'UTC')->subDay()->toDateString(), $firstAssignment->fresh()->effective_to->toDateString());
        $this->assertSame('scheduled', $replacement->status);
        $this->assertSame($firstSchedule->id, $service->assignmentForWorkDate($globalAdmin, $employee->id, $today)->weekly_work_schedule_id);
        $this->assertSame($secondSchedule->id, $service->assignmentForWorkDate($globalAdmin, $employee->id, $from)->weekly_work_schedule_id);
        $this->assertCount(2, $service->assignmentsForEmployee($globalAdmin, $employee->id)->items());

        $teamOne = $this->createTeam($department['department'], 'bulk-one');
        $teamTwo = $this->createTeam($department['department'], 'bulk-two');
        $teamLeadEmployee = $this->createEmployee($department['designation'], 'bulk-lead');
        $validTarget = $this->createEmployee($department['designation'], 'bulk-valid');
        $outsideTarget = $this->createEmployee($department['designation'], 'bulk-outside');
        $this->addToTeam($teamLeadEmployee, $teamOne);
        $this->addToTeam($validTarget, $teamOne);
        $this->addToTeam($outsideTarget, $teamTwo);
        $teamLead = $this->createAuthorizedUser(['schedules.manage.team'], $teamLeadEmployee->user);
        $this->selectWorkspaceForTest($teamLead, $teamLead->roles()->firstOrFail()->name);
        $teamSchedule = $this->createPublishedSchedule($service, $teamLead, $department['department']->id, $teamOne->id, 'BULK-TEAM', $firstShift, 'Asia/Kolkata');
        $teamWorkDate = CarbonImmutable::now('Asia/Kolkata')->toDateString();
        $teamWorkDateStart = CarbonImmutable::createFromFormat('!Y-m-d', $teamWorkDate, 'Asia/Kolkata');
        $this->connection->table('team_members')->where('employee_id', $validTarget->id)->where('team_id', $teamOne->id)
            ->update(['effective_from' => $teamWorkDateStart->utc()->addMinute()]);
        try {
            $service->assignEmployee($teamLead, $validTarget->id, $teamSchedule->id, $teamWorkDate);
            $this->fail('A team membership beginning after local work-date start must not cover that full work date.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
        $this->connection->table('team_members')->where('employee_id', $validTarget->id)->where('team_id', $teamOne->id)
            ->update(['effective_from' => $teamWorkDateStart->utc()]);

        try {
            $service->assignEmployees($teamLead, [$validTarget->id, $outsideTarget->id], $teamSchedule->id, $teamWorkDate);
            $this->fail('Cross-team bulk assignment must fail.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(0, EmployeeShiftAssignment::query()->whereIn('employee_id', [$validTarget->id, $outsideTarget->id])->count());

        $bulk = $service->assignEmployees($teamLead, [$validTarget->id], $teamSchedule->id, $teamWorkDate);
        $this->created['assignments'][] = $bulk[0]->id;
        $this->assertCount(1, $bulk);

        $this->selectWorkspaceForTest($globalAdmin, $globalAdmin->roles()->firstOrFail()->name);
        $outsideSchedule = $this->createPublishedSchedule($service, $globalAdmin, $department['department']->id, $teamTwo->id, 'BULK-OUTSIDE', $firstShift);
        $this->selectWorkspaceForTest($teamLead, $teamLead->roles()->firstOrFail()->name);
        Sanctum::actingAs($teamLead, [], 'web');
        $this->getJson('/api/v1/work-schedules/'.$outsideSchedule->id)->assertForbidden();

        $anotherValidTarget = $this->createEmployee($department['designation'], 'bulk-api-valid');
        $this->addToTeam($anotherValidTarget, $teamOne);
        $bulkResponse = $this->postJson('/api/v1/shift-assignments/bulk', [
            'employee_ids' => [$anotherValidTarget->id],
            'weekly_work_schedule_id' => $teamSchedule->id,
            'effective_from' => $from,
        ])->assertCreated();
        $this->created['assignments'][] = $bulkResponse->json('data.0.id');
        $this->assertSame($anotherValidTarget->id, $bulkResponse->json('data.0.employee_id'));
    }

    public function test_same_day_replacement_updates_assignment_in_place(): void
    {
        $service = app(WorkScheduleService::class);
        $globalAdmin = $this->createAuthorizedUser(['schedules.manage.all']);
        $department = $this->createDepartment('sameday');
        $employee = $this->createEmployee($department['designation'], 'sameday-target');
        $firstShift = $service->createShift($globalAdmin, [
            'code' => 'SAMEDAY-A-'.strtoupper(bin2hex(random_bytes(2))), 'version' => 1, 'name' => 'First version',
            'start_time' => '08:00', 'end_time' => '16:00', 'break_duration_minutes' => 30,
            'arrival_grace_minutes' => 0, 'departure_grace_minutes' => 0,
        ]);
        $secondShift = $service->createShift($globalAdmin, [
            'code' => 'SAMEDAY-B-'.strtoupper(bin2hex(random_bytes(2))), 'version' => 1, 'name' => 'Second version',
            'start_time' => '09:00', 'end_time' => '12:00', 'break_duration_minutes' => 0,
            'arrival_grace_minutes' => 0, 'departure_grace_minutes' => 0,
        ]);
        $service->publishShift($globalAdmin, $firstShift->id);
        $service->publishShift($globalAdmin, $secondShift->id);
        $firstSchedule = $this->createPublishedSchedule($service, $globalAdmin, $department['department']->id, null, 'SAMEDAY-A', $firstShift);
        $secondSchedule = $this->createPublishedSchedule($service, $globalAdmin, $department['department']->id, null, 'SAMEDAY-B', $secondShift);

        $today = CarbonImmutable::now('UTC')->toDateString();
        $firstAssignment = $service->assignEmployee($globalAdmin, $employee->id, $firstSchedule->id, $today, null);
        $this->created['assignments'][] = $firstAssignment->id;

        // Same start date previously 422d: (employee_id, effective_from) is
        // unique, so cancel + re-insert can never succeed for the same date.
        $replacement = $service->replaceAssignment($globalAdmin, $firstAssignment->id, $secondSchedule->id, $today);

        $this->assertSame($firstAssignment->id, $replacement->id);
        $this->assertSame('active', $replacement->status);
        $this->assertSame($secondSchedule->id, $replacement->weekly_work_schedule_id);
        $this->assertSame($today, $replacement->effective_from->toDateString());
        $this->assertSame($secondSchedule->id, $service->assignmentForWorkDate($globalAdmin, $employee->id, $today)->weekly_work_schedule_id);
        $this->assertCount(1, $service->assignmentsForEmployee($globalAdmin, $employee->id)->items());
    }

    public function test_team_permissions_cannot_configure_or_assign_across_teams(): void
    {
        $service = app(WorkScheduleService::class);
        $department = $this->createDepartment('shared');
        $actor = $this->createEmployee($department['designation'], 'team-actor');
        $inTeam = $this->createEmployee($department['designation'], 'team-target');
        $otherTeam = $this->createEmployee($department['designation'], 'other-target');
        $teamOne = $this->createTeam($department['department'], 'one');
        $teamTwo = $this->createTeam($department['department'], 'two');
        $this->addToTeam($actor, $teamOne);
        $this->addToTeam($inTeam, $teamOne);
        $this->addToTeam($otherTeam, $teamTwo);
        $actorUser = $this->createAuthorizedUser(['schedules.manage.team'], $actor->user);

        $shift = $service->createShift($this->createAuthorizedUser(['schedules.manage.all']), [
            'code' => 'TEAM-DAY', 'version' => 1, 'name' => 'Team day', 'start_time' => '08:00', 'end_time' => '16:00',
            'break_duration_minutes' => 30, 'arrival_grace_minutes' => 0, 'departure_grace_minutes' => 0,
        ]);
        $this->created['shifts'][] = $shift->id;
        $globalShiftAdmin = $this->createAuthorizedUser(['schedules.manage.all']);
        $service->publishShift($globalShiftAdmin, $shift->id);

        $this->selectWorkspaceForTest($actorUser, $actorUser->roles()->firstOrFail()->name);
        $schedule = $service->createSchedule($actorUser, [
            'department_id' => $department['department']->id, 'team_id' => $teamOne->id, 'code' => 'TEAM-ONLY', 'version' => 1,
            'name' => 'Team one schedule', 'timezone' => 'UTC',
        ]);
        $this->created['schedules'][] = $schedule->id;
        foreach (range(0, 6) as $day) {
            $off = $day === 0 || $day === 6;
            $service->setDay($actorUser, $schedule->id, $day, $off, $off ? null : $shift->id);
        }
        $service->publishSchedule($actorUser, $schedule->id);

        $from = CarbonImmutable::now('UTC')->addDays(20)->toDateString();
        $assignment = $service->assignEmployee($actorUser, $inTeam->id, $schedule->id, $from);
        $this->created['assignments'][] = $assignment->id;
        try {
            $service->assignEmployee($actorUser, $otherTeam->id, $schedule->id, $from);
            $this->fail('Team scoped manager must not assign outside the configured team.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $globalAdmin = $this->createAuthorizedUser(['schedules.manage.all']);
        $teamTwoSchedule = $service->createSchedule($globalAdmin, [
            'department_id' => $department['department']->id, 'team_id' => $teamTwo->id, 'code' => 'TEAM-TWO', 'version' => 1,
            'name' => 'Team two schedule', 'timezone' => 'UTC',
        ]);
        $this->created['schedules'][] = $teamTwoSchedule->id;
        $this->selectWorkspaceForTest($actorUser, $actorUser->roles()->firstOrFail()->name);
        try {
            $service->setDay($actorUser, $teamTwoSchedule->id, 0, true, null);
            $this->fail('Team scoped manager must not modify another team schedule.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_concurrent_overlapping_assignments_are_serialized(): void
    {
        $service = app(WorkScheduleService::class);
        $suffix = bin2hex(random_bytes(4));
        $admin = $this->createAuthorizedUser(['schedules.manage.all']);
        $department = $this->createDepartment('concurrent-'.$suffix);
        $employee = $this->createEmployee($department['designation'], 'concurrent-'.$suffix);
        $shift = $service->createShift($admin, [
            'code' => 'CONCURRENT-'.$suffix, 'version' => 1, 'name' => 'Concurrent test shift', 'start_time' => '09:00', 'end_time' => '17:00',
            'break_duration_minutes' => 30, 'arrival_grace_minutes' => 0, 'departure_grace_minutes' => 0,
        ]);
        $this->created['shifts'][] = $shift->id;
        $service->publishShift($admin, $shift->id);
        $schedule = $service->createSchedule($admin, ['department_id' => $department['department']->id, 'code' => 'CONCURRENT-'.$suffix, 'version' => 1, 'name' => 'Concurrent schedule', 'timezone' => 'UTC']);
        $this->created['schedules'][] = $schedule->id;
        foreach (range(0, 6) as $day) {
            $off = $day === 0 || $day === 6;
            $service->setDay($admin, $schedule->id, $day, $off, $off ? null : $shift->id);
        }
        $service->publishSchedule($admin, $schedule->id);

        $env = getenv();
        $this->assertIsArray($env);
        $projectRoot = dirname(__DIR__, 2);
        $env['TEST_SHIFT_EMPLOYEE_ID'] = (string) $employee->id;
        $env['TEST_SHIFT_SCHEDULE_ID'] = (string) $schedule->id;
        $env['TEST_SHIFT_ACTOR_ID'] = (string) $admin->id;
        $env['TEST_SHIFT_ROLE_ID'] = (string) $admin->roles()->where('roles.guard_name', 'web')->value('roles.id');
        $env['TEST_SHIFT_DATE'] = CarbonImmutable::now('UTC')->addDays(40)->toDateString();
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            spl_autoload_register(function ($class) {
                foreach (['App\\' => __DIR__.'/app/', 'Tests\\' => __DIR__.'/tests/'] as $prefix => $base) {
                    if (str_starts_with($class, $prefix)) {
                        $file = $base.str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))).'.php';
                        if (is_file($file)) {
                            require_once $file;
                        }
                        return;
                    }
                }
            }, true, true);
            $projectRoot = getcwd();
            foreach ([
                'app/Models/User.php',
                'app/Models/Employee.php',
                'app/Models/Shift.php',
                'app/Models/WeeklyWorkSchedule.php',
                'app/Models/WeeklyWorkScheduleDay.php',
                'app/Models/EmployeeShiftAssignment.php',
                'app/Services/Shifts/ShiftTiming.php',
                'app/Services/Shifts/WorkScheduleService.php',
            ] as $relativePath) {
                require_once $projectRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
            }
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $request = Illuminate\Http\Request::create('/api/v1/test', 'POST');
            $request->attributes->set('workspace.user_id', (int) getenv('TEST_SHIFT_ACTOR_ID'));
            $request->attributes->set('workspace.role_id', (int) getenv('TEST_SHIFT_ROLE_ID'));
            $request->attributes->set('workspace.role_name', 'Schedule test');
            $request->attributes->set('workspace.invalidated', false);
            $app->instance('request', $request);
            $connection = config('database.connections.mysql');
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'][PDO::MYSQL_ATTR_SSL_CA] = getenv('ORG_TEST_DB_SSL_CA');
            $connection['options'][PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
            config(['database.default' => 'mysql', 'database.connections.mysql' => $connection]);
            Illuminate\Support\Facades\DB::purge('mysql');
            try {
                app(App\Services\Shifts\WorkScheduleService::class)->assignEmployee(
                    App\Models\User::findOrFail((int) getenv('TEST_SHIFT_ACTOR_ID')),
                    (int) getenv('TEST_SHIFT_EMPLOYEE_ID'),
                    (int) getenv('TEST_SHIFT_SCHEDULE_ID'),
                    getenv('TEST_SHIFT_DATE'),
                );
                echo 'created';
            } catch (Illuminate\Validation\ValidationException) {
                echo 'rejected';
            } catch (Throwable $exception) {
                echo 'error:'.get_class($exception);
                exit(1);
            }
            PHP;

        $processes = [];
        for ($index = 0; $index < 2; $index++) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $projectRoot, $env);
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }

        $outcomes = [];
        foreach ($processes as [$process, $pipes]) {
            $outcomes[] = trim(stream_get_contents($pipes[1]));
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame('', $stderr);
            $exitCode = proc_close($process);
            $this->assertSame(0, $exitCode, 'Concurrent worker failed: '.trim($stderr).' '.trim(end($outcomes)));
        }
        $this->assertEqualsCanonicalizing(['created', 'rejected'], $outcomes);
        $this->assertSame(1, EmployeeShiftAssignment::query()->where('employee_id', $employee->id)->whereIn('status', ['active', 'scheduled'])->count());
    }

    private function createDepartment(string $suffix): array
    {
        $department = Department::query()->create(['code' => 'DEP-'.strtoupper($suffix), 'name' => 'Department '.$suffix]);
        $designation = $department->designations()->create(['code' => 'DSG-'.strtoupper($suffix), 'name' => 'Designation '.$suffix]);
        $this->created['departments'][] = $department->id;
        $this->created['designations'][] = $designation->id;

        return compact('department', 'designation');
    }

    private function createTeam(Department $department, string $suffix): Team
    {
        $team = $department->teams()->create(['code' => 'TEAM-'.strtoupper($suffix), 'name' => 'Team '.$suffix]);
        $this->created['teams'][] = $team->id;

        return $team;
    }

    private function createEmployee(Designation $designation, string $suffix): Employee
    {
        $user = User::query()->create(['name' => 'Schedule test '.$suffix, 'email' => $suffix.'-'.bin2hex(random_bytes(3)).'@example.test', 'password' => bin2hex(random_bytes(16))]);
        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'designation_id' => $designation->id,
            'employee_number' => 'EMP-'.strtoupper(bin2hex(random_bytes(4))),
            'employment_started_at' => CarbonImmutable::now('UTC')->subMonths(6)->toDateString(),
        ]);
        $this->created['users'][] = $user->id;
        $this->created['employees'][] = $employee->id;

        return $employee;
    }

    private function addToTeam(Employee $employee, Team $team): void
    {
        $this->connection->table('team_members')->insert([
            'employee_id' => $employee->id, 'team_id' => $team->id, 'membership_type' => 'primary', 'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDays(30), 'effective_to' => null,
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->created['team_members'][] = $employee->id;
    }

    private function createPublishedSchedule(WorkScheduleService $service, User $actor, int $departmentId, ?int $teamId, string $code, Shift $shift, string $timezone = 'UTC'): WeeklyWorkSchedule
    {
        $schedule = $service->createSchedule($actor, [
            'department_id' => $departmentId,
            'team_id' => $teamId,
            'code' => $code.'-'.strtoupper(bin2hex(random_bytes(2))),
            'version' => 1,
            'name' => $code.' schedule',
            'timezone' => $timezone,
        ]);
        $this->created['schedules'][] = $schedule->id;

        foreach (range(0, 6) as $dayOfWeek) {
            $isWeeklyOff = in_array($dayOfWeek, [0, 6], true);
            $service->setDay($actor, $schedule->id, $dayOfWeek, $isWeeklyOff, $isWeeklyOff ? null : $shift->id);
        }

        return $service->publishSchedule($actor, $schedule->id);
    }

    private function authenticateForApi(User $user, string $roleName): void
    {
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($user, $roleName);
        Sanctum::actingAs($user, [], 'web');
    }

    private function createAuthorizedUser(array $permissions, ?User $user = null): User
    {
        if ($user === null) {
            $user = User::query()->create(['name' => 'Schedule admin', 'email' => 'admin-'.bin2hex(random_bytes(4)).'@example.test', 'password' => bin2hex(random_bytes(16))]);
            $this->created['users'][] = $user->id;
            $department = $this->createDepartment('actor-'.bin2hex(random_bytes(3)));
            $employee = Employee::query()->create([
                'user_id' => $user->id,
                'designation_id' => $department['designation']->id,
                'employee_number' => 'EMP-'.strtoupper(bin2hex(random_bytes(4))),
                'employment_started_at' => CarbonImmutable::now('UTC')->subYear()->toDateString(),
            ]);
            $this->created['employees'][] = $employee->id;
        }
        $user->account_status = 'active';
        $user->email_verified_at ??= CarbonImmutable::now('UTC');
        $user->must_change_password = false;
        $user->password_changed_at ??= CarbonImmutable::now('UTC');
        $user->save();
        $roleName = in_array('schedules.manage.all', $permissions, true)
            ? 'Admin'
            : (in_array('schedules.manage.team', $permissions, true)
                ? 'Team Leader'
                : (in_array('schedules.manage.department', $permissions, true) ? 'Manager' : 'Employee'));
        $role = Role::findByName($roleName, 'web');
        $user->assignRole($role);
        $this->selectWorkspaceForTest($user, $roleName);

        return $user->fresh();
    }
}
