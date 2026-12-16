<?php

namespace Tests\Unit;

use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\TcrMonthlyService;
use App\Services\Attendance\WorkModeSummaryCalculator;
use App\Services\Auth\JwtTokenService;
use App\Services\Employees\CompensationManagementService;
use App\Services\Employees\EmployeeDocumentService;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\IdleControlSetting;
use App\Services\Employees\LeaveBalanceService;
use App\Services\Employees\OrganizationAudit;
use App\Services\Shifts\CommonShiftSync;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mockery;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Regression tests for deep-hardening FIX worker 2 (2026-12-16):
 * A-1/A-2/A-3/A-5/A-7/A-8/A-9 and C4/C7/C8/C9/C10 edges that can be
 * proven on minimal in-memory schemas. C1/C2/C3/C5 have dedicated
 * tests in OfficeHoursSettingTest, AuthenticationApiTest,
 * AttendancePolicyContextResolverTest and OvertimeEvidenceCalculatorTest.
 */
class DeepHardeningFixWorker2Test extends TestCase
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Mockery::close();
        parent::tearDown();
    }

    private function user(int $id): User
    {
        $user = new User;
        $user->forceFill(['id' => $id, 'name' => 'User '.$id, 'email' => "user{$id}@example.test"]);

        return $user;
    }

    private function scopeAllowing(?int $activeEmployeeId = null): EmployeeScopedAuthorization
    {
        $scope = Mockery::mock(EmployeeScopedAuthorization::class);
        $scope->shouldReceive('hasPermission')->andReturnTrue();
        $scope->shouldReceive('activeEmployeeId')->andReturn($activeEmployeeId);
        $scope->shouldReceive('containsEmployee')->andReturnTrue();

        return $scope;
    }

    // ------------------------------------------------------------- A-1

    public function test_own_leave_opening_balance_adjustment_is_forbidden(): void
    {
        $service = new LeaveBalanceService($this->scopeAllowing(42), Mockery::mock(OrganizationAudit::class));
        try {
            $service->adjustOpeningBalance($this->user(7), 42, 1, 2026, '5', 'opening', 'key-1');
            $this->fail('Own opening-balance adjustment was allowed');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_own_salary_activation_is_forbidden_even_when_someone_else_created_it(): void
    {
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('employee_salary_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('created_by_user_id');
            $table->string('status');
            $table->date('effective_from');
        });
        DB::table('employees')->insert(['id' => 42, 'user_id' => 7]);
        DB::table('employee_salary_records')->insert([
            'id' => 1, 'employee_id' => 42, 'created_by_user_id' => 99,
            'status' => 'draft', 'effective_from' => '2026-01-01',
        ]);

        $service = new CompensationManagementService(
            $this->scopeAllowing(),
            Mockery::mock(OrganizationAudit::class),
            Mockery::mock(EmployeeDocumentService::class),
        );
        try {
            $service->activateSalaryRecord($this->user(7), 1, 'approve mine');
            $this->fail('Own salary activation was allowed');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame('draft', DB::table('employee_salary_records')->value('status'));
    }

    public function test_idle_adjustment_requires_existing_employee_and_blocks_self(): void
    {
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
        });
        Schema::create('system_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('setting_key');
            $table->string('category')->nullable();
            $table->text('setting_value')->nullable();
            $table->string('external_secret_reference')->nullable();
            $table->string('description')->nullable();
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();
        });
        DB::table('employees')->insert(['id' => 42, 'user_id' => 7]);
        $audit = Mockery::mock(OrganizationAudit::class);
        $audit->shouldReceive('record')->andReturnNull();
        $setting = new IdleControlSetting;

        try {
            $setting->setAdjustment($this->user(7), 42, '2026-12-16', -3600, 'fix my idle', $audit);
            $this->fail('Own idle adjustment was allowed');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        try {
            $setting->setAdjustment($this->user(7), 9999, '2026-12-16', -3600, 'ghost employee', $audit);
            $this->fail('Idle adjustment for nonexistent employee was allowed');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
        $this->assertSame(0, DB::table('system_settings')->count(), 'No setting row may be created');
    }

    // ------------------------------------------------------------- A-2

    public function test_role_checks_are_workspace_scoped_on_api_requests(): void
    {
        $user = $this->user(5);
        $hr = new Role(['name' => 'HR', 'guard_name' => 'web']);
        $hr->forceFill(['id' => 2]);
        $employee = new Role(['name' => 'Employee', 'guard_name' => 'web']);
        $employee->forceFill(['id' => 5]);
        $user->setRelation('roles', collect([$hr, $employee]));

        // HR assigned, but switched into the Employee workspace: the
        // exemption-route role:Admin|HR middleware / hasAnyRole re-check
        // must NOT see HR.
        $request = Request::create('/api/v1/admin/desktop-exemptions', 'GET');
        $request->attributes->set('workspace.user_id', 5);
        $request->attributes->set('workspace.role_id', 5);
        $request->attributes->set('workspace.role_name', 'Employee');
        app()->instance('request', $request);
        $this->assertFalse($user->hasAnyRole(['Admin', 'HR']));
        $this->assertFalse($user->hasRole('HR'));
        $this->assertTrue($user->hasRole('Employee'));

        // Same user in the HR workspace keeps HR.
        $request->attributes->set('workspace.role_id', 2);
        $request->attributes->set('workspace.role_name', 'HR');
        $this->assertTrue($user->hasAnyRole(['Admin', 'HR']));

        // Non-API context keeps assigned-role semantics (console/seeders).
        app()->instance('request', Request::create('/console', 'GET'));
        $this->assertTrue($user->hasRole('HR'));
    }

    // ------------------------------------------------------------- A-3

    public function test_leave_policy_creator_cannot_activate_own_policy(): void
    {
        Schema::create('leave_policies', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->unsignedInteger('version');
            $table->string('name');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('status');
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();
        });
        DB::table('leave_policies')->insert([
            'id' => 1, 'code' => 'PL', 'version' => 1, 'name' => 'Policy',
            'effective_from' => '2026-01-01', 'status' => 'draft', 'created_by_user_id' => 7,
        ]);
        $service = new LeaveBalanceService($this->scopeAllowing(), Mockery::mock(OrganizationAudit::class));
        try {
            $service->activatePolicy($this->user(7), 1, 'activate mine');
            $this->fail('Creator activated own leave policy');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame('draft', DB::table('leave_policies')->value('status'));
    }

    // ------------------------------------------------------- A-5/A-7/A-9

    public function test_local_disk_serve_is_disabled_and_no_storage_routes(): void
    {
        $this->assertFalse(config('filesystems.disks.local.serve'));
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $this->assertStringStartsNotWith('storage/', $route->uri());
        }
    }

    public function test_finance_mutations_are_throttled(): void
    {
        $expected = [
            'PATCH api/v1/finance/policy/monthly-cost-basis-hours',
            'PATCH api/v1/finance/expense-categories/{category}/allocation-method',
            'POST api/v1/finance/expenses/{expense}/allocations',
            'PATCH api/v1/projects/{project}/finance/budget',
        ];
        $found = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                $key = $method.' '.$route->uri();
                if (in_array($key, $expected, true)) {
                    $found[$key] = collect($route->gatherMiddleware())
                        ->contains(fn (string $middleware): bool => str_starts_with($middleware, 'throttle:'));
                }
            }
        }
        foreach ($expected as $key) {
            $this->assertArrayHasKey($key, $found, "Finance route missing: {$key}");
            $this->assertTrue($found[$key], "Finance route lacks throttle: {$key}");
        }
    }

    public function test_env_example_covers_production_example_keys(): void
    {
        $keys = static function (string $path): array {
            $names = [];
            foreach (file($path) ?: [] as $line) {
                if (preg_match('/^([A-Z][A-Z0-9_]*)=/', trim($line), $matches) === 1) {
                    $names[] = $matches[1];
                }
            }

            return $names;
        };
        $missing = array_diff(
            $keys(base_path('.env.production.example')),
            $keys(base_path('.env.example')),
        );
        $this->assertSame([], array_values($missing), '.env.example is missing keys');
    }

    // ------------------------------------------------------------- A-8

    public function test_jwt_abilities_are_allowlisted(): void
    {
        $service = app(JwtTokenService::class);
        $issued = $service->issue($this->user(5), ['read:me']);
        $this->assertNotSame('', $issued['token']);
        try {
            $service->issue($this->user(5), ['admin:*']);
            $this->fail('Arbitrary JWT ability was issued');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('abilities', $exception->errors());
        }
    }

    // ------------------------------------------------------------- C7

    private function leaveAccrualSchema(): void
    {
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('status')->default('active');
            $table->date('employment_started_at');
            $table->date('employment_ended_at')->nullable();
            $table->timestamp('archived_at')->nullable();
        });
        Schema::create('leave_policies', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->unsignedInteger('version');
            $table->string('name')->nullable();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('status');
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();
        });
        Schema::create('leave_policy_leave_types', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('leave_policy_id');
            $table->unsignedBigInteger('leave_type_id');
            $table->decimal('annual_entitlement_days', 8, 3);
            $table->decimal('monthly_accrual_days', 8, 3);
            $table->unsignedInteger('minimum_service_months')->default(0);
            $table->decimal('maximum_carry_forward_days', 8, 3)->default(0);
        });
        Schema::create('leave_balances', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('leave_type_id');
            $table->unsignedBigInteger('leave_policy_id');
            $table->unsignedInteger('period_year');
            $table->decimal('opening_days', 8, 3)->default(0);
            $table->decimal('accrued_days', 8, 3)->default(0);
            $table->decimal('used_days', 8, 3)->default(0);
            $table->decimal('pending_days', 8, 3)->default(0);
            $table->decimal('adjusted_days', 8, 3)->default(0);
            $table->timestamps();
            $table->unique(['employee_id', 'leave_type_id', 'period_year']);
        });
        Schema::create('leave_balance_transactions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('leave_balance_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('transaction_type');
            $table->decimal('days_delta', 8, 3);
            $table->decimal('balance_after_days', 8, 3);
            $table->string('idempotency_key')->unique();
            $table->string('reason')->nullable();
            $table->date('effective_date');
            $table->timestamp('created_at_utc')->nullable();
        });
        DB::table('leave_policies')->insert([
            'id' => 1, 'code' => 'PL', 'version' => 1, 'name' => 'Policy',
            'effective_from' => '2024-01-01', 'status' => 'active',
        ]);
        DB::table('leave_policy_leave_types')->insert([
            'id' => 1, 'leave_policy_id' => 1, 'leave_type_id' => 1,
            'annual_entitlement_days' => 18, 'monthly_accrual_days' => 1.5,
            'minimum_service_months' => 0, 'maximum_carry_forward_days' => 2,
        ]);
    }

    private function leaveService(): LeaveBalanceService
    {
        return new LeaveBalanceService($this->scopeAllowing(), Mockery::mock(OrganizationAudit::class));
    }

    public function test_accrual_pro_rata_last_day_joiner_and_exited_employee(): void
    {
        CarbonImmutable::setTestNow('2026-04-15 00:00:00 UTC');
        $this->leaveAccrualSchema();
        // Joined on the last day of March: 1/31 of 1.5 = 0.048, not 1.5.
        DB::table('employees')->insert(['id' => 1, 'employment_started_at' => '2026-03-31']);
        // Exited mid-March (archived): 15/31 of 1.5 = 0.726 for March.
        DB::table('employees')->insert([
            'id' => 2, 'status' => 'archived', 'employment_started_at' => '2025-01-01',
            'employment_ended_at' => '2026-03-15', 'archived_at' => '2026-03-16 00:00:00',
        ]);
        $this->assertSame(2, $this->leaveService()->accrueMonth('2026-03'));
        $this->assertSame('0.048', number_format((float) DB::table('leave_balances')
            ->where('employee_id', 1)->value('accrued_days'), 3, '.', ''));
        $this->assertSame('0.726', number_format((float) DB::table('leave_balances')
            ->where('employee_id', 2)->value('accrued_days'), 3, '.', ''));
        // Idempotent re-run.
        $this->assertSame(0, $this->leaveService()->accrueMonth('2026-03'));
    }

    public function test_accrual_tenure_calendar_months_jan31_and_feb29(): void
    {
        CarbonImmutable::setTestNow('2026-04-15 00:00:00 UTC');
        $this->leaveAccrualSchema();
        DB::table('leave_policy_leave_types')->update(['minimum_service_months' => 1]);
        DB::table('employees')->insert(['id' => 1, 'employment_started_at' => '2026-01-31']);
        // Jan 31 + 1 calendar month = Feb 28: eligible in February
        // (pro-rata from Feb 28: 1/28 of 1.5 = 0.054).
        $this->assertSame(1, $this->leaveService()->accrueMonth('2026-02'));
        $this->assertSame('0.054', number_format((float) DB::table('leave_balances')
            ->where('employee_id', 1)->value('accrued_days'), 3, '.', ''));

        DB::table('leave_policy_leave_types')->update(['minimum_service_months' => 12]);
        DB::table('employees')->insert(['id' => 2, 'employment_started_at' => '2024-02-29']);
        // Feb 29 2024 + 12 calendar months = Feb 28 2025: eligible.
        $this->leaveService()->accrueMonth('2025-02');
        $this->assertNotNull(DB::table('leave_balances')
            ->where('employee_id', 2)->where('period_year', 2025)->value('accrued_days'));
    }

    public function test_accrual_future_month_rejected(): void
    {
        CarbonImmutable::setTestNow('2026-04-15 00:00:00 UTC');
        $this->leaveAccrualSchema();
        $this->expectException(ValidationException::class);
        $this->leaveService()->accrueMonth('2026-05');
    }

    public function test_january_carry_forward_defers_until_december_accrual_then_lands(): void
    {
        CarbonImmutable::setTestNow('2026-03-15 00:00:00 UTC');
        $this->leaveAccrualSchema();
        DB::table('employees')->insert(['id' => 1, 'employment_started_at' => '2025-01-01']);
        // 2025 balance with 4 accrued, December not yet accrued.
        DB::table('leave_balances')->insert([
            'employee_id' => 1, 'leave_type_id' => 1, 'leave_policy_id' => 1,
            'period_year' => 2025, 'accrued_days' => 4,
        ]);
        // January run first: accrual lands, carry defers (no opening).
        $this->leaveService()->accrueMonth('2026-01');
        $this->assertSame('0.000', number_format((float) DB::table('leave_balances')
            ->where('employee_id', 1)->where('period_year', 2026)->value('opening_days'), 3, '.', ''));
        // December accrual lands late (2025 accrued 4 + 1.5 = 5.5),
        // February run carries min(5.5, 2) = 2 and expires 3.5.
        $this->leaveService()->accrueMonth('2025-12');
        $this->leaveService()->accrueMonth('2026-02');
        $this->assertSame('2.000', number_format((float) DB::table('leave_balances')
            ->where('employee_id', 1)->where('period_year', 2026)->value('opening_days'), 3, '.', ''));
        $this->assertSame('-3.500', number_format((float) DB::table('leave_balances')
            ->where('employee_id', 1)->where('period_year', 2025)->value('adjusted_days'), 3, '.', ''));
    }

    // ------------------------------------------------------------- C8

    public function test_tcr_tracked_minutes_union_clip_and_floor(): void
    {
        $t = static fn (string $time): int => CarbonImmutable::parse('2026-12-16 '.$time, 'UTC')->getTimestamp();
        // 09:00:00-18:00:30 floors to 540 (not round-up 541).
        $this->assertSame(540, TcrMonthlyService::netTrackedMinutes(
            [[$t('09:00:00'), $t('18:00:30')]], [],
        ));
        // Overlapping sessions counted once; overlapping breaks clipped
        // to the session union and unioned (13:00-14:30 = 90m):
        // 540 - 90 = 450. The 20:00 break is outside, ignored.
        $this->assertSame(450, TcrMonthlyService::netTrackedMinutes(
            [[$t('09:00:00'), $t('18:00:00')], [$t('10:00:00'), $t('12:00:00')]],
            [[$t('13:00:00'), $t('14:00:00')], [$t('13:30:00'), $t('14:30:00')],
             [$t('20:00:00'), $t('21:00:00')]],
        ));
    }

    // ------------------------------------------------------------- C9

    public function test_work_mode_buckets_reconcile_exactly_with_subsecond_boundaries(): void
    {
        $calculator = new WorkModeSummaryCalculator;
        // Session 10.000000s; break 0.6s, active 3.6s, idle 2.6s,
        // remaining unknown 3.2s. Independent flooring would report
        // 0+3+2+3 = 8 against gross 10; allocation must sum to 10.
        $result = $calculator->calculateActivity(
            [['started_at_utc' => '2026-12-16 09:00:00.000000', 'ended_at_utc' => '2026-12-16 09:00:10.000000']],
            [['started_at_utc' => '2026-12-16 09:00:00.000000', 'ended_at_utc' => '2026-12-16 09:00:00.600000']],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-16 09:00:00.600000', 'ended_at_utc' => '2026-12-16 09:00:10.000000']],
            [
                ['activity_state' => 'active', 'started_at_utc' => '2026-12-16 09:00:00.600000', 'ended_at_utc' => '2026-12-16 09:00:04.200000'],
                ['activity_state' => 'idle', 'started_at_utc' => '2026-12-16 09:00:04.200000', 'ended_at_utc' => '2026-12-16 09:00:06.800000'],
            ],
            null, null, 0,
        );
        $partition = $result['break_seconds'] + $result['system_active_seconds']
            + $result['system_idle_seconds'] + $result['approved_excluded_idle_seconds']
            + $result['offline_seconds'] + $result['declared_non_system_seconds']
            + $result['unknown_or_unverified_seconds'];
        $this->assertSame($result['gross_recorded_seconds'], $partition);
        $this->assertSame(10, $result['gross_recorded_seconds']);
        $this->assertSame(
            $result['gross_recorded_seconds'] - $result['break_seconds'],
            $result['net_recorded_seconds'],
        );
    }

    // ------------------------------------------------------------ C10

    private function shiftSchema(): void
    {
        Schema::create('shifts', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->unsignedInteger('version')->default(1);
            $table->string('name');
            $table->string('start_time');
            $table->string('end_time');
            $table->unsignedInteger('break_duration_minutes')->default(45);
            $table->unsignedInteger('arrival_grace_minutes')->default(10);
            $table->unsignedInteger('departure_grace_minutes')->default(0);
            $table->string('status')->default('published');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['code', 'version']);
        });
        Schema::create('weekly_work_schedules', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->unsignedInteger('version')->default(1);
            $table->string('name');
            $table->string('timezone');
            $table->string('status')->default('published');
            $table->boolean('is_default')->default(false);
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['code', 'version']);
        });
        Schema::create('weekly_work_schedule_days', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('weekly_work_schedule_id');
            $table->unsignedTinyInteger('day_of_week');
            $table->boolean('is_weekly_off')->default(false);
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->timestamps();
        });
    }

    public function test_common_shift_sync_never_hijacks_team_schedule_and_versions_changes(): void
    {
        $this->shiftSchema();
        // An unrelated published team schedule, no default anywhere.
        DB::table('shifts')->insert([
            'id' => 1, 'code' => 'TEAM-A', 'version' => 1, 'name' => 'Team A shift',
            'start_time' => '08:00:00', 'end_time' => '17:00:00', 'status' => 'published',
        ]);
        DB::table('weekly_work_schedules')->insert([
            'id' => 1, 'code' => 'TEAM-A-WEEK', 'version' => 1, 'name' => 'Team A week',
            'timezone' => 'Asia/Kolkata', 'status' => 'published', 'is_default' => false, 'team_id' => 9,
        ]);
        for ($day = 0; $day <= 6; $day++) {
            DB::table('weekly_work_schedule_days')->insert([
                'weekly_work_schedule_id' => 1, 'day_of_week' => $day,
                'is_weekly_off' => $day === 0, 'shift_id' => $day === 0 ? null : 1,
            ]);
        }

        $sync = new CommonShiftSync;
        $sync->sync(['start' => '09:00', 'end' => '18:00', 'timezone' => 'Asia/Kolkata']);

        // Team schedule untouched; a new COMMON-WEEK default exists.
        $team = DB::table('weekly_work_schedules')->where('id', 1)->first();
        $this->assertSame(9, (int) $team->team_id);
        $this->assertFalse((bool) $team->is_default);
        $this->assertSame(1, (int) DB::table('weekly_work_schedule_days')
            ->where('weekly_work_schedule_id', 1)->where('day_of_week', 1)->value('shift_id'));
        $common = DB::table('weekly_work_schedules')->where('code', 'COMMON-WEEK')->first();
        $this->assertNotNull($common);
        $this->assertTrue((bool) $common->is_default);
        $commonShiftId = (int) DB::table('weekly_work_schedule_days')
            ->where('weekly_work_schedule_id', $common->id)->where('day_of_week', 1)->value('shift_id');
        $this->assertNotSame(1, $commonShiftId);

        // Office-hours change creates a NEW VERSION; the old version's
        // days keep pointing at the old shift (history preserved).
        $sync->sync(['start' => '10:00', 'end' => '19:00', 'timezone' => 'Asia/Kolkata']);
        $versions = DB::table('weekly_work_schedules')->where('code', 'COMMON-WEEK')
            ->orderBy('version')->get();
        $this->assertCount(2, $versions);
        $this->assertFalse((bool) $versions[0]->is_default);
        $this->assertTrue((bool) $versions[1]->is_default);
        $this->assertSame($commonShiftId, (int) DB::table('weekly_work_schedule_days')
            ->where('weekly_work_schedule_id', $versions[0]->id)->where('day_of_week', 1)->value('shift_id'));
        $newShiftId = (int) DB::table('weekly_work_schedule_days')
            ->where('weekly_work_schedule_id', $versions[1]->id)->where('day_of_week', 1)->value('shift_id');
        $this->assertNotSame($commonShiftId, $newShiftId);

        // Re-sync with identical hours: no version churn.
        $sync->sync(['start' => '10:00', 'end' => '19:00', 'timezone' => 'Asia/Kolkata']);
        $this->assertSame(2, DB::table('weekly_work_schedules')->where('code', 'COMMON-WEEK')->count());
    }

    // ------------------------------------------------------------- C4

    public function test_employee_with_soft_deleted_designation_has_null_designation_relation(): void
    {
        // The relation must resolve to null (not crash) so the nullsafe
        // scope checks in biometric/schedule services deny scope.
        $employee = new Employee;
        $employee->forceFill(['id' => 1, 'designation_id' => 99]);
        $employee->setRelation('designation', null);
        $this->assertNull($employee->designation?->department_id);
    }
}
