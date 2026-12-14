<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Attendance\AdminDashboardLiveService;
use App\Services\Desktop\DesktopPresenceService;
use App\Services\Desktop\LiveUpdatesService;
use App\Services\Employees\CentralApprovalService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Round-2 load sweep (worker D): query-count budgets on the hot paths
 * with seeded volume (200 employees, each clocked in late with a fresh
 * device, 10 activity intervals, a submitted TCR and a submitted
 * overtime request), plus race-condition regression tests.
 *
 * Measured before the fix (2026-12-14, scratch SQLite, memo forced on
 * to match HTTP): admin-dashboard/live = 1,423 queries (~7/employee
 * from per-employee schedule resolution). After: 28.
 * Desktop presence = 9, org snapshot = 5, approvals queue = 3,
 * approvals counts = 2 (already healthy; budgets lock that in).
 */
class HotPathQueryCountTest extends TestCase
{
    private const EMPLOYEES = 200;

    protected function setUp(): void
    {
        parent::setUp();
        putenv('REQUEST_MEMO_FORCE=1');
        $_ENV['REQUEST_MEMO_FORCE'] = '1';
        $_SERVER['REQUEST_MEMO_FORCE'] = '1';
        config(['app.business_timezone' => 'Asia/Kolkata', 'cache.default' => 'array', 'session.driver' => 'array']);
        $this->createSchema();
        // Monday 2026-12-14 12:00 IST.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 12:00:00+05:30'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        putenv('REQUEST_MEMO_FORCE');
        unset($_ENV['REQUEST_MEMO_FORCE'], $_SERVER['REQUEST_MEMO_FORCE']);
        parent::tearDown();
    }

    private function countQueries(callable $fn): array
    {
        // Fresh request attributes so RequestMemo does not leak between probes.
        $keep = [];
        foreach (app('request')->attributes->all() as $key => $value) {
            if (str_starts_with((string) $key, 'workspace.')) {
                $keep[$key] = $value;
            }
        }
        app('request')->attributes->replace($keep);
        $count = 0;
        $byTable = [];
        DB::listen(function ($query) use (&$count, &$byTable): void {
            $count++;
            if (preg_match('/\b(?:from|join|into|update)\s+"?([a-z_]+)"?/i', $query->sql, $m)) {
                $byTable[$m[1]] = ($byTable[$m[1]] ?? 0) + 1;
            }
        });
        $start = microtime(true);
        $result = $fn();
        $ms = (microtime(true) - $start) * 1000;
        arsort($byTable);

        return [$result, $count, $ms, $byTable];
    }

    public function test_hot_path_query_counts_stay_bounded_at_volume(): void
    {
        $admin = $this->makeAdmin();
        $this->seedVolume();

        $this->selectWorkspaceForTest($admin, 'Admin');
        [$live, $q] = $this->countQueries(fn () => app(AdminDashboardLiveService::class)->live($admin));
        // Was 1,423 before resolveMany + office-hours/common-schedule
        // memoization; budget leaves headroom for schema probes.
        $this->assertLessThanOrEqual(60, $q, "admin-dashboard/live issued $q queries at ".self::EMPLOYEES.' employees');
        $this->assertSame(['active' => self::EMPLOYEES, 'idle' => 0, 'offline' => 1], $live['presence']['counts']);
        $this->assertSame(self::EMPLOYEES, $live['late_logins']['count']);

        $this->selectWorkspaceForTest($admin, 'Admin');
        [, $q2] = $this->countQueries(fn () => app(DesktopPresenceService::class)->forActor($admin, 50));
        $this->assertLessThanOrEqual(15, $q2, "desktop/presence issued $q2 queries");

        $this->selectWorkspaceForTest($admin, 'Admin');
        [, $q3] = $this->countQueries(fn () => app(LiveUpdatesService::class)->orgSnapshot($admin));
        $this->assertLessThanOrEqual(10, $q3, "orgSnapshot issued $q3 queries");

        $this->selectWorkspaceForTest($admin, 'Admin');
        [, $q4] = $this->countQueries(fn () => app(CentralApprovalService::class)->queue($admin, ['per_page' => 20]));
        $this->assertLessThanOrEqual(10, $q4, "approvals queue issued $q4 queries");

        $this->selectWorkspaceForTest($admin, 'Admin');
        [, $q5] = $this->countQueries(fn () => app(CentralApprovalService::class)->counts($admin));
        $this->assertLessThanOrEqual(10, $q5, "approvals counts issued $q5 queries");
    }

    public function test_resolve_many_matches_resolve_for_eligible_and_ineligible_employees(): void
    {
        $this->makeAdmin();
        $this->seedVolume();
        $resolver = app(\App\Services\Shifts\WorkScheduleResolver::class);
        $today = '2026-12-14';

        $eligible = \App\Models\Employee::query()->where('employee_number', 'EEV-1')->firstOrFail();
        $futureStart = \App\Models\Employee::query()->where('employee_number', 'EEV-2')->firstOrFail();
        $futureStart->forceFill(['employment_started_at' => '2027-01-01'])->save();
        $ended = \App\Models\Employee::query()->where('employee_number', 'EEV-3')->firstOrFail();
        $ended->forceFill(['employment_ended_at' => '2026-12-01'])->save();

        $many = $resolver->resolveMany([$eligible, $futureStart->fresh(), $ended->fresh()], $today);

        $single = $resolver->resolve($eligible, $today);
        $this->assertNotNull($single);
        $this->assertSame($single['start_at_utc'], $many[(int) $eligible->getKey()]['start_at_utc']);
        $this->assertSame($single['end_at_utc'], $many[(int) $eligible->getKey()]['end_at_utc']);
        $this->assertSame($single['shift'], $many[(int) $eligible->getKey()]['shift']);
        $this->assertSame((int) $eligible->getKey(), $many[(int) $eligible->getKey()]['employee_id']);
        $this->assertNull($many[(int) $futureStart->getKey()]);
        $this->assertNull($resolver->resolve($futureStart, $today));
        $this->assertNull($many[(int) $ended->getKey()]);
        $this->assertNull($resolver->resolve($ended, $today));
    }

    public function test_hot_path_index_migration_is_idempotent(): void
    {
        $migration = require base_path('database/migrations/2026_12_14_190000_add_hot_path_org_query_indexes.php');
        $migration->up();
        $migration->up();

        foreach ([
            ['desktop_devices', 'desktop_device_status_heartbeat_index'],
            ['attendance_days', 'attendance_day_work_date_employee_index'],
            ['overtime_requests', 'overtime_work_date_status_index'],
            ['daily_tcr_reports', 'tcr_status_submitted_index'],
            ['attendance_sessions', 'attendance_session_employee_status_checkin_index'],
        ] as [$table, $index]) {
            $this->assertTrue(Schema::hasIndex($table, $index), "$table.$index missing");
        }

        $migration->down();
        $this->assertFalse(Schema::hasIndex('desktop_devices', 'desktop_device_status_heartbeat_index'));
    }

    /**
     * Decide race, sequential simulation: two reviewers (or a double
     * click / retry) deciding the same overtime request — exactly one
     * decision lands, the loser gets a clean 409 conflict, and the
     * approval history records one decision event.
     */
    public function test_overtime_double_decide_second_attempt_conflicts(): void
    {
        $admin = $this->makeAdmin();
        $this->seedVolume();
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_role')->nullable(); $table->string('action');
            $table->string('entity_type'); $table->unsignedBigInteger('entity_id')->nullable();
            $table->text('before_state')->nullable(); $table->text('after_state')->nullable();
            $table->string('ip_address', 45)->nullable(); $table->dateTime('occurred_at_utc', 6);
        });
        Schema::create('approval_record_history', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('approval_record_id');
            $table->unsignedInteger('event_number'); $table->unsignedBigInteger('acted_by_user_id');
            $table->unsignedBigInteger('assigned_to_user_id')->nullable();
            $table->string('event_type'); $table->string('from_decision')->nullable();
            $table->string('to_decision')->nullable(); $table->text('reason')->nullable();
            $table->text('metadata')->nullable(); $table->dateTime('occurred_at_utc', 6)->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::table('approval_records', function (Blueprint $table): void {
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->text('reason')->nullable();
            $table->text('decision_metadata')->nullable();
            $table->dateTime('decided_at_utc', 6)->nullable();
        });

        $requestId = (int) DB::table('overtime_requests')->orderBy('id')->value('id');
        $service = app(\App\Services\Attendance\OvertimeRequestService::class);

        $this->selectWorkspaceForTest($admin, 'Admin');
        $decided = $service->decide($admin, $requestId, 'approved', 60, null);
        $this->assertSame('approved', $decided->status);

        $this->selectWorkspaceForTest($admin, 'Admin');
        try {
            $service->decide($admin, $requestId, 'approved', 60, null);
            $this->fail('Second decide must conflict.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->selectWorkspaceForTest($admin, 'Admin');
        try {
            $service->decide($admin, $requestId, 'rejected', null, 'too late');
            $this->fail('Reject after approve must conflict.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertSame('approved', DB::table('overtime_requests')->where('id', $requestId)->value('status'));
        $this->assertSame(1, DB::table('approval_record_history')->where('event_type', 'approved')->count());
    }

    private function makeAdmin(): User
    {
        foreach (['organization.dashboard.view', 'attendance.history.view.all', 'desktop.presence.view.all', 'tcr.review.all', 'overtime.requests.review.all'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $role = Role::findOrCreate('Admin', 'web');
        $role->syncPermissions(['organization.dashboard.view', 'attendance.history.view.all', 'desktop.presence.view.all', 'tcr.review.all', 'overtime.requests.review.all']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $admin = User::factory()->create([
            'name' => 'Admin Probe', 'email' => 'admin-probe@example.test', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $admin->assignRole($role);
        DB::table('employees')->insert([
            'user_id' => $admin->id, 'employee_number' => 'EEV-ADM-0', 'status' => 'active',
            'first_name' => 'Admin', 'last_name' => 'Probe', 'employment_started_at' => '2026-01-01',
        ]);

        return $admin->fresh();
    }

    private function seedVolume(): void
    {
        $deptId = DB::table('departments')->insertGetId(['code' => 'ENG', 'name' => 'Engineering', 'status' => 'active']);
        $desigId = DB::table('designations')->insertGetId(['department_id' => $deptId, 'code' => 'SDE', 'name' => 'Developer', 'status' => 'active']);
        $shiftId = DB::table('shifts')->insertGetId([
            'code' => 'COMMON-0900-1800', 'version' => 1, 'name' => 'Common', 'start_time' => '09:00:00', 'end_time' => '18:00:00',
            'break_duration_minutes' => 45, 'arrival_grace_minutes' => 10, 'departure_grace_minutes' => 0, 'status' => 'published',
        ]);
        $scheduleId = DB::table('weekly_work_schedules')->insertGetId([
            'code' => 'COMMON-WEEK', 'version' => 1, 'name' => 'Common Week', 'timezone' => 'Asia/Kolkata',
            'status' => 'published', 'is_default' => true,
        ]);
        for ($dow = 0; $dow <= 6; $dow++) {
            DB::table('weekly_work_schedule_days')->insert([
                'weekly_work_schedule_id' => $scheduleId, 'day_of_week' => $dow,
                'shift_id' => $shiftId, 'is_weekly_off' => $dow === 0,
            ]);
        }

        $now = CarbonImmutable::now('UTC');
        $users = $employees = $days = $sessions = $devices = $intervals = $decisions = $tcr = $overtime = $approvals = [];
        for ($i = 1; $i <= self::EMPLOYEES; $i++) {
            $users[] = ['name' => "Emp $i", 'email' => "emp$i@example.test", 'password' => 'x', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => $now, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($users, 100) as $chunk) {
            DB::table('users')->insert($chunk);
        }
        $userIds = DB::table('users')->where('email', 'like', 'emp%@example.test')->orderBy('id')->pluck('id')->all();
        foreach ($userIds as $idx => $userId) {
            $i = $idx + 1;
            $employees[] = [
                'user_id' => $userId, 'designation_id' => $desigId, 'employee_number' => "EEV-$i", 'status' => 'active',
                'first_name' => "Emp$i", 'last_name' => 'Probe', 'employment_started_at' => '2026-01-01',
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($employees, 100) as $chunk) {
            DB::table('employees')->insert($chunk);
        }
        $employeeIds = DB::table('employees')->where('employee_number', '!=', 'EEV-ADM-0')->orderBy('id')->pluck('id')->all();
        foreach ($employeeIds as $employeeId) {
            $days[] = ['employee_id' => $employeeId, 'shift_id' => $shiftId, 'work_date' => '2026-12-14', 'work_timezone' => 'Asia/Kolkata', 'status' => 'open', 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($days, 100) as $chunk) {
            DB::table('attendance_days')->insert($chunk);
        }
        $dayIds = DB::table('attendance_days')->orderBy('id')->pluck('id')->all();
        foreach ($employeeIds as $idx => $employeeId) {
            // Clock-in 09:30 IST = 04:00 UTC (late past grace).
            $sessions[] = ['attendance_day_id' => $dayIds[$idx], 'employee_id' => $employeeId, 'check_in_at_utc' => '2026-12-14 04:00:00.000000', 'check_out_at_utc' => null, 'check_in_source' => 'manual_entry', 'work_mode' => 'office', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now];
            $devices[] = ['employee_id' => $employeeId, 'device_name' => "Laptop $employeeId", 'platform' => 'windows', 'status' => 'active', 'access_token_id' => 1000 + $employeeId, 'credential_expires_at_utc' => $now->addDay()->format('Y-m-d H:i:s.u'), 'last_heartbeat_at_utc' => $now->subSeconds(10)->format('Y-m-d H:i:s.u'), 'last_activity_state' => 'system_active', 'last_work_state' => 'system_work', 'app_version' => '0.1.18', 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($sessions, 100) as $chunk) {
            DB::table('attendance_sessions')->insert($chunk);
        }
        foreach (array_chunk($devices, 100) as $chunk) {
            DB::table('desktop_devices')->insert($chunk);
        }
        $sessionIds = DB::table('attendance_sessions')->orderBy('id')->pluck('id')->all();
        $deviceIds = DB::table('desktop_devices')->orderBy('id')->pluck('id')->all();
        foreach ($employeeIds as $idx => $employeeId) {
            for ($k = 0; $k < 10; $k++) {
                $start = CarbonImmutable::parse('2026-12-14 04:00:00', 'UTC')->addMinutes($k * 10);
                $intervals[] = [
                    'desktop_device_id' => $deviceIds[$idx], 'employee_id' => $employeeId,
                    'attendance_session_id' => $sessionIds[$idx], 'attendance_day_id' => $dayIds[$idx],
                    'activity_state' => $k % 3 === 0 ? 'system_idle' : 'system_active', 'connectivity_state' => 'online',
                    'started_at_utc' => $start->format('Y-m-d H:i:s.u'), 'ended_at_utc' => $start->addMinutes(10)->format('Y-m-d H:i:s.u'),
                    'created_at' => $now, 'updated_at' => $now,
                ];
            }
            $tcr[] = ['employee_id' => $employeeId, 'work_date' => '2026-12-14', 'work_timezone' => 'Asia/Kolkata', 'version' => 1, 'status' => 'submitted', 'submitted_by_user_id' => $userIds[$idx], 'submitted_at_utc' => $now->format('Y-m-d H:i:s.u'), 'created_at' => $now, 'updated_at' => $now];
            $overtime[] = ['employee_id' => $employeeId, 'attendance_day_id' => $dayIds[$idx], 'requested_by_user_id' => $userIds[$idx], 'work_date' => '2026-12-14', 'planned_start_at_utc' => '2026-12-14 12:30:00.000000', 'planned_end_at_utc' => '2026-12-14 14:30:00.000000', 'requested_minutes' => 120, 'reason' => 'probe', 'status' => 'submitted', 'eligible_minutes' => 120, 'approved_minutes' => null, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($intervals, 200) as $chunk) {
            DB::table('desktop_activity_intervals')->insert($chunk);
        }
        $intervalIds = DB::table('desktop_activity_intervals')->orderBy('id')->pluck('id')->all();
        foreach ($intervalIds as $intervalId) {
            $decisions[] = ['employee_id' => 1, 'attendance_session_id' => null, 'desktop_activity_interval_id' => $intervalId, 'decision_source' => 'probe', 'allowed' => true, 'window_type' => 'office', 'location_status' => 'verified', 'countable' => true, 'policy_version' => 'probe', 'evaluated_at_utc' => '2026-12-14 06:00:00.000000', 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($decisions, 200) as $chunk) {
            DB::table('attendance_policy_decisions')->insert($chunk);
        }
        foreach (array_chunk($tcr, 100) as $chunk) {
            DB::table('daily_tcr_reports')->insert($chunk);
        }
        foreach (array_chunk($overtime, 100) as $chunk) {
            DB::table('overtime_requests')->insert($chunk);
        }
        $overtimeIds = DB::table('overtime_requests')->orderBy('id')->pluck('id')->all();
        foreach ($overtimeIds as $idx => $overtimeId) {
            $approvals[] = ['request_type' => 'overtime_request', 'request_id' => $overtimeId, 'step_number' => 1, 'requested_by_user_id' => $userIds[$idx], 'assigned_to_user_id' => null, 'decision' => 'pending', 'requested_at_utc' => $now->format('Y-m-d H:i:s.u'), 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($approvals, 100) as $chunk) {
            DB::table('approval_records')->insert($chunk);
        }
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable(); $table->string('password');
            $table->string('account_status')->default('active'); $table->boolean('must_change_password')->default(false);
            $table->rememberToken(); $table->boolean('initial_setup_required')->default(false);
            $table->softDeletes(); $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void { $table->id(); $table->string('name'); $table->string('guard_name'); $table->timestamps(); });
        Schema::create('permissions', function (Blueprint $table): void { $table->id(); $table->string('name'); $table->string('guard_name'); $table->timestamps(); });
        Schema::create('model_has_roles', function (Blueprint $table): void { $table->unsignedBigInteger('role_id'); $table->string('model_type'); $table->unsignedBigInteger('model_id'); });
        Schema::create('model_has_permissions', function (Blueprint $table): void { $table->unsignedBigInteger('permission_id'); $table->string('model_type'); $table->unsignedBigInteger('model_id'); });
        Schema::create('role_has_permissions', function (Blueprint $table): void { $table->unsignedBigInteger('permission_id'); $table->unsignedBigInteger('role_id'); });
        Schema::create('departments', function (Blueprint $table): void { $table->id(); $table->string('code', 32)->unique(); $table->string('name', 120); $table->string('status')->default('active'); $table->softDeletes(); $table->timestamps(); });
        Schema::create('designations', function (Blueprint $table): void { $table->id(); $table->unsignedBigInteger('department_id'); $table->string('code', 32); $table->string('name', 120); $table->string('status')->default('active'); $table->softDeletes(); $table->timestamps(); });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('user_id')->nullable(); $table->unsignedBigInteger('designation_id')->nullable();
            $table->string('employee_number')->unique(); $table->string('first_name')->nullable(); $table->string('last_name')->nullable();
            $table->date('employment_started_at')->nullable(); $table->date('employment_ended_at')->nullable();
            $table->string('status')->default('active'); $table->timestamp('archived_at')->nullable(); $table->timestamps();
        });
        Schema::create('employee_onboarding_records', function (Blueprint $table): void { $table->id(); $table->unsignedBigInteger('employee_id'); $table->unsignedInteger('submission_version')->default(1); $table->string('status')->default('approved'); $table->timestamps(); });
        Schema::create('system_settings', function (Blueprint $table): void { $table->id(); $table->string('category')->nullable(); $table->string('setting_key')->unique(); $table->text('setting_value')->nullable(); $table->timestamps(); });
        Schema::create('shifts', function (Blueprint $table): void {
            $table->id(); $table->string('code', 32); $table->unsignedSmallInteger('version')->default(1); $table->string('name', 120);
            $table->time('start_time'); $table->time('end_time'); $table->unsignedSmallInteger('break_duration_minutes')->default(0);
            $table->unsignedSmallInteger('arrival_grace_minutes')->default(0); $table->unsignedSmallInteger('departure_grace_minutes')->default(0);
            $table->string('status')->default('active'); $table->timestamps();
        });
        Schema::create('weekly_work_schedules', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('department_id')->nullable(); $table->unsignedBigInteger('team_id')->nullable();
            $table->string('code', 32); $table->unsignedSmallInteger('version')->default(1); $table->string('name', 120);
            $table->string('timezone', 64); $table->string('status')->default('draft'); $table->boolean('is_default')->default(false); $table->timestamps();
        });
        Schema::create('weekly_work_schedule_days', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('weekly_work_schedule_id'); $table->unsignedTinyInteger('day_of_week');
            $table->unsignedBigInteger('shift_id')->nullable(); $table->boolean('is_weekly_off')->default(false); $table->timestamps();
        });
        Schema::create('weekly_work_schedule_day_shifts', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('weekly_work_schedule_day_id'); $table->unsignedBigInteger('shift_id'); $table->timestamps();
        });
        Schema::create('employee_shift_assignments', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id'); $table->unsignedBigInteger('weekly_work_schedule_id');
            $table->unsignedBigInteger('assigned_by_user_id'); $table->date('effective_from'); $table->date('effective_to')->nullable();
            $table->string('status')->default('scheduled'); $table->timestamps();
        });
        Schema::create('attendance_days', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id'); $table->unsignedBigInteger('shift_id')->nullable();
            $table->date('work_date'); $table->string('work_timezone')->default('Asia/Kolkata'); $table->string('status')->default('open'); $table->timestamps();
            $table->unique(['employee_id', 'work_date']);
        });
        Schema::create('attendance_sessions', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('attendance_day_id'); $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('desktop_device_id')->nullable(); $table->timestamp('check_in_at_utc')->nullable();
            $table->timestamp('check_out_at_utc')->nullable(); $table->string('check_in_source')->default('manual_entry');
            $table->string('work_mode')->default('office'); $table->string('status')->default('active'); $table->timestamps();
        });
        Schema::create('attendance_break_sessions', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('attendance_day_id'); $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('employee_id'); $table->dateTime('started_at_utc', 6); $table->dateTime('ended_at_utc', 6)->nullable();
            $table->string('status')->default('active'); $table->timestamps();
        });
        Schema::create('desktop_devices', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id'); $table->string('device_name')->nullable();
            $table->string('platform')->nullable(); $table->string('status')->default('active');
            $table->unsignedBigInteger('access_token_id')->nullable(); $table->timestamp('credential_expires_at_utc')->nullable();
            $table->timestamp('last_heartbeat_at_utc')->nullable(); $table->string('last_activity_state')->nullable();
            $table->string('last_work_state')->nullable(); $table->string('app_version')->nullable(); $table->timestamps();
        });
        Schema::create('desktop_activity_intervals', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('desktop_device_id'); $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_session_id'); $table->unsignedBigInteger('attendance_day_id');
            $table->string('activity_state'); $table->string('connectivity_state')->nullable();
            $table->dateTime('started_at_utc', 6); $table->dateTime('ended_at_utc', 6); $table->timestamps();
        });
        Schema::create('attendance_policy_decisions', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id'); $table->unsignedBigInteger('attendance_session_id')->nullable();
            $table->unsignedBigInteger('desktop_activity_interval_id')->nullable(); $table->string('decision_source', 32);
            $table->boolean('allowed'); $table->string('window_type', 32); $table->string('location_status', 48);
            $table->boolean('countable'); $table->string('count_reason', 64)->nullable(); $table->string('policy_version', 64);
            $table->dateTime('evaluated_at_utc', 6); $table->timestamps();
        });
        Schema::create('overtime_requests', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id'); $table->unsignedBigInteger('attendance_day_id')->nullable();
            $table->unsignedBigInteger('requested_by_user_id'); $table->date('work_date');
            $table->dateTime('planned_start_at_utc', 6); $table->dateTime('planned_end_at_utc', 6);
            $table->unsignedSmallInteger('requested_minutes'); $table->text('reason'); $table->string('status')->default('draft');
            $table->unsignedSmallInteger('eligible_minutes')->nullable(); $table->unsignedSmallInteger('approved_minutes')->nullable(); $table->timestamps();
        });
        Schema::create('daily_tcr_reports', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id'); $table->date('work_date'); $table->string('work_timezone')->default('Asia/Kolkata');
            $table->unsignedSmallInteger('version')->default(1); $table->string('status')->default('draft');
            $table->unsignedBigInteger('submitted_by_user_id')->nullable(); $table->dateTime('submitted_at_utc', 6)->nullable(); $table->timestamps();
        });
        Schema::create('approval_records', function (Blueprint $table): void {
            $table->id(); $table->string('request_type'); $table->unsignedBigInteger('request_id'); $table->unsignedSmallInteger('step_number')->default(1);
            $table->unsignedBigInteger('requested_by_user_id'); $table->unsignedBigInteger('assigned_to_user_id')->nullable();
            $table->string('decision')->default('pending'); $table->dateTime('requested_at_utc', 6)->nullable(); $table->timestamps();
        });
    }
}
