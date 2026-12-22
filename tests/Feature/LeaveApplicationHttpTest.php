<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Leave application HTTP path (POST /api/v1/leave/applications):
 * exact balance movement on apply, insufficient-balance 422, Sunday-only
 * (no countable work day) 422, and cancelling APPROVED leave creating a
 * cancellation approval (regression: undefined $context errored that path).
 * Minimal SQLite schema; future Mon-Wed dates resolve via the common shift.
 */
class LeaveApplicationHttpTest extends TestCase
{
    private int $leaveTypeId;
    private int $policyId;
    private CarbonImmutable $monday;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
        $this->seedLeavePolicy();
        // A Monday at least two weeks out (advance-notice 0, common shift).
        $this->monday = CarbonImmutable::now('Asia/Kolkata')->addDays(14)->startOfWeek(CarbonImmutable::MONDAY);
    }

    public function test_apply_reserves_exact_pending_days(): void
    {
        [$user, $employeeId] = $this->makeEmployee('leave-emp@example.test', 'EEV-LV-01');
        $this->makeHrReviewer();
        $this->seedBalance($employeeId, '5.000');
        $this->authenticate($user);

        $response = $this->postJson('/api/v1/leave/applications', [
            'leave_type_id' => $this->leaveTypeId,
            'starts_on' => $this->monday->toDateString(),
            'ends_on' => $this->monday->addDays(2)->toDateString(), // Mon-Wed
            'reason' => 'Family function at home town',
        ]);

        $response->assertCreated()->assertJsonPath('data.status', 'pending');
        // SQLite returns decimals numerically; compare exact 3-decimal values.
        self::assertSame('3.000', number_format((float) $response->json('data.requested_days'), 3, '.', ''));
        self::assertSame('3.000', number_format((float) $response->json('data.paid_days'), 3, '.', ''));
        self::assertSame('0.000', number_format((float) $response->json('data.unpaid_days'), 3, '.', ''));

        $balance = DB::table('leave_balances')->where('employee_id', $employeeId)->first();
        self::assertSame('5.000', number_format((float) $balance->opening_days, 3, '.', ''));
        self::assertSame('3.000', number_format((float) $balance->pending_days, 3, '.', ''));
        self::assertSame('0.000', number_format((float) $balance->used_days, 3, '.', ''));
        // Available = 5.000 - 3.000 pending = 2.000 exactly.
        self::assertSame(1, DB::table('approval_records')
            ->where('request_type', 'leave_application')->where('decision', 'pending')->count());
        self::assertSame(1, DB::table('audit_logs')->where('action', 'leave.application.submitted')->count());
    }

    public function test_apply_with_insufficient_balance_is_422_and_reserves_nothing(): void
    {
        [$user, $employeeId] = $this->makeEmployee('leave-emp2@example.test', 'EEV-LV-02');
        $this->makeHrReviewer();
        $this->seedBalance($employeeId, '2.000');
        $this->authenticate($user);

        $this->postJson('/api/v1/leave/applications', [
            'leave_type_id' => $this->leaveTypeId,
            'starts_on' => $this->monday->toDateString(),
            'ends_on' => $this->monday->addDays(2)->toDateString(), // 3 days > 2.000 balance
            'reason' => 'Family function at home town',
        ])->assertUnprocessable()->assertJsonValidationErrors('leave_type_id');

        self::assertSame(0, DB::table('leave_applications')->count());
        self::assertSame('0.000', number_format((float) DB::table('leave_balances')
            ->where('employee_id', $employeeId)->value('pending_days'), 3, '.', ''));
    }

    public function test_sunday_only_leave_has_no_countable_work_day(): void
    {
        [$user, $employeeId] = $this->makeEmployee('leave-emp3@example.test', 'EEV-LV-03');
        $this->makeHrReviewer();
        $this->seedBalance($employeeId, '5.000');
        $this->authenticate($user);

        $sunday = $this->monday->addDays(6);
        self::assertSame(0, $sunday->dayOfWeek);
        $this->postJson('/api/v1/leave/applications', [
            'leave_type_id' => $this->leaveTypeId,
            'starts_on' => $sunday->toDateString(),
            'ends_on' => $sunday->toDateString(),
            'reason' => 'Family function at home town',
        ])->assertUnprocessable()->assertJsonValidationErrors('starts_on');
        self::assertSame(0, DB::table('leave_applications')->count());
    }

    public function test_cancelling_approved_future_leave_creates_cancellation_approval(): void
    {
        [$user, $employeeId] = $this->makeEmployee('leave-emp4@example.test', 'EEV-LV-04');
        $this->makeHrReviewer();
        $this->seedBalance($employeeId, '5.000', used: '3.000');
        $applicationId = (int) DB::table('leave_applications')->insertGetId([
            'employee_id' => $employeeId, 'leave_type_id' => $this->leaveTypeId,
            'leave_policy_id' => $this->policyId, 'supporting_document_id' => null,
            'reviewed_by_user_id' => null,
            'starts_on' => $this->monday->toDateString(),
            'ends_on' => $this->monday->addDays(2)->toDateString(),
            'requested_days' => '3.000', 'half_day' => 0, 'half_day_period' => null,
            'request_version' => 1, 'paid_days' => '3.000', 'unpaid_days' => '0.000',
            'pay_classification' => 'paid', 'reason' => 'Family function at home town',
            'status' => 'approved', 'submitted_at_utc' => now('UTC'),
            'decided_at_utc' => now('UTC'), 'decision_reason' => null,
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->authenticate($user);

        $this->postJson("/api/v1/leave/applications/{$applicationId}/cancel", [
            'reason' => 'Plan changed, will attend office',
        ])->assertOk()->assertJsonPath('data.status', 'approved');

        self::assertSame(1, DB::table('approval_records')
            ->where('request_type', 'leave_cancellation')->where('request_id', $applicationId)
            ->where('decision', 'pending')->count());
        self::assertSame(1, DB::table('audit_logs')->where('action', 'leave.cancellation.requested')->count());
    }

    public function test_reviewer_cannot_approve_or_reject_their_own_leave(): void
    {
        // HR holds review.all AND applies for their own leave: deciding
        // it themself must be refused (self-approval guard), leaving the
        // application and its approval record pending.
        [$hr, $employeeId] = $this->makeUser('HR', [
            'leave.applications.apply', 'leave.applications.view.own',
            'leave.applications.cancel.own', 'leave.applications.review.all',
        ], 'leave-hr-self@example.test', 'EEV-LV-HRSELF');
        // A second reviewer exists so the application can be assigned;
        // the applicant still may not decide it themself.
        $this->makeHrReviewer();
        $this->seedBalance($employeeId, '5.000');
        $this->authenticate($hr, 'HR');

        $applicationId = (int) $this->postJson('/api/v1/leave/applications', [
            'leave_type_id' => $this->leaveTypeId,
            'starts_on' => $this->monday->toDateString(),
            'ends_on' => $this->monday->addDays(2)->toDateString(),
            'reason' => 'Family function at home town',
        ])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');

        $this->postJson("/api/v1/leave/applications/{$applicationId}/approve", [])
            ->assertForbidden();
        $this->postJson("/api/v1/leave/applications/{$applicationId}/reject", [
            'reason' => 'Self rejection attempt',
        ])->assertForbidden();

        self::assertSame('pending',
            DB::table('leave_applications')->where('id', $applicationId)->value('status'));
        self::assertSame('pending', DB::table('approval_records')
            ->where('request_type', 'leave_application')->where('request_id', $applicationId)->value('decision'));
    }

    public function test_sick_leave_approved_after_shift_start_but_casual_is_not(): void
    {
        // Monday 10:30 IST: today's 09:00 shift has already started.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 05:00:00', 'UTC'));
        // Approve marks attendance leave; the minimal schema omits it.
        Schema::create('attendance_days', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->date('work_date'); $table->string('work_timezone')->default('Asia/Kolkata');
            $table->string('status')->default('open');
            $table->unsignedBigInteger('leave_application_id')->nullable();
            $table->string('leave_status')->nullable(); $table->timestamps();
            $table->unique(['employee_id', 'work_date']);
        });
        try {
            [$user, $employeeId] = $this->makeEmployee('leave-sick@example.test', 'EEV-LV-SICK');
            $this->makeHrReviewer();
            $hr = User::query()->where('email', 'leave-hr@example.test')->firstOrFail();

            // Sick Leave type on the same policy, advance-exempt.
            $sickTypeId = (int) DB::table('leave_types')->insertGetId([
                'code' => 'SL', 'name' => 'Sick Leave', 'is_paid' => 1,
                'requires_supporting_document' => 0, 'status' => 'active',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('leave_policy_leave_types')->insert([
                'leave_policy_id' => $this->policyId, 'leave_type_id' => $sickTypeId,
                'minimum_service_months' => 0, 'annual_entitlement_days' => '12.000',
                'monthly_accrual_days' => '1.000', 'maximum_carry_forward_days' => '0.000',
                'allow_half_day' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $rules = json_decode((string) DB::table('system_settings')
                ->where('setting_key', 'leave.policy.'.$this->policyId.'.application_rules')
                ->value('setting_value'), true);
            $rules['advance_exempt_type_codes'] = ['SL'];
            DB::table('system_settings')
                ->where('setting_key', 'leave.policy.'.$this->policyId.'.application_rules')
                ->update(['setting_value' => json_encode($rules)]);
            foreach ([$this->leaveTypeId, $sickTypeId] as $typeId) {
                DB::table('leave_balances')->insert([
                    'employee_id' => $employeeId, 'leave_type_id' => $typeId,
                    'leave_policy_id' => $this->policyId, 'period_year' => 2026,
                    'opening_days' => '5.000', 'accrued_days' => '0.000', 'used_days' => '0.000',
                    'pending_days' => '0.000', 'adjusted_days' => '0.000',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            $this->authenticate($user);
            $sickId = (int) $this->postJson('/api/v1/leave/applications', [
                'leave_type_id' => $sickTypeId,
                'starts_on' => '2026-12-21', 'ends_on' => '2026-12-21',
                'reason' => 'Down with fever since morning',
            ])->assertCreated()->json('data.id');

            $this->authenticate($hr, 'HR');
            $this->postJson("/api/v1/leave/applications/{$sickId}/approve", [])
                ->assertOk();
            self::assertSame('approved',
                DB::table('leave_applications')->where('id', $sickId)->value('status'));

            // Casual leave for today still cannot be approved after
            // the shift has started (second employee: the first
            // already has approved leave today).
            [$user2, $employee2Id] = $this->makeEmployee('leave-casual@example.test', 'EEV-LV-CASUAL');
            DB::table('leave_balances')->insert([
                'employee_id' => $employee2Id, 'leave_type_id' => $this->leaveTypeId,
                'leave_policy_id' => $this->policyId, 'period_year' => 2026,
                'opening_days' => '5.000', 'accrued_days' => '0.000', 'used_days' => '0.000',
                'pending_days' => '0.000', 'adjusted_days' => '0.000',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->authenticate($user2);
            $casualId = (int) $this->postJson('/api/v1/leave/applications', [
                'leave_type_id' => $this->leaveTypeId,
                'starts_on' => '2026-12-21', 'ends_on' => '2026-12-21',
                'reason' => 'Personal work at home today',
            ])->assertCreated()->json('data.id');
            $this->authenticate($hr, 'HR');
            $this->postJson("/api/v1/leave/applications/{$casualId}/approve", [])
                ->assertConflict();
            self::assertSame('pending',
                DB::table('leave_applications')->where('id', $casualId)->value('status'));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    private function seedLeavePolicy(): void
    {
        $this->leaveTypeId = (int) DB::table('leave_types')->insertGetId([
            'code' => 'CL', 'name' => 'Casual Leave', 'is_paid' => 1,
            'requires_supporting_document' => 0, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->policyId = (int) DB::table('leave_policies')->insertGetId([
            'code' => 'STD', 'version' => 1, 'name' => 'Standard Leave Policy',
            'effective_from' => '2020-01-01', 'effective_to' => '2035-12-31', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('leave_policy_leave_types')->insert([
            'leave_policy_id' => $this->policyId, 'leave_type_id' => $this->leaveTypeId,
            'minimum_service_months' => 0, 'annual_entitlement_days' => '12.000',
            'monthly_accrual_days' => '1.000', 'maximum_carry_forward_days' => '0.000',
            'allow_half_day' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('system_settings')->insert([
            'setting_key' => 'leave.policy.'.$this->policyId.'.application_rules',
            'category' => 'leave',
            'setting_value' => json_encode([
                'advance_notice_days' => 0, 'advance_exempt_type_codes' => [],
                'exclude_weekly_offs' => true, 'exclude_holidays' => true,
                'allow_unpaid' => false, 'sandwich_review' => false,
                'balance_shortfall_behavior' => 'block', 'required_document_types' => [],
            ]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seedBalance(int $employeeId, string $opening, string $used = '0.000'): void
    {
        DB::table('leave_balances')->insert([
            'employee_id' => $employeeId, 'leave_type_id' => $this->leaveTypeId,
            'leave_policy_id' => $this->policyId,
            'period_year' => (int) $this->monday->format('Y'),
            'opening_days' => $opening, 'accrued_days' => '0.000', 'used_days' => $used,
            'pending_days' => '0.000', 'adjusted_days' => '0.000',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array{0: User, 1: int} */
    private function makeEmployee(string $email, string $number): array
    {
        return $this->makeUser('Employee', [
            'leave.applications.apply', 'leave.applications.view.own', 'leave.applications.cancel.own',
        ], $email, $number);
    }

    private function makeHrReviewer(): void
    {
        $this->makeUser('HR', ['leave.applications.review.all'], 'leave-hr@example.test', 'EEV-LV-HR');
    }

    /** @return array{0: User, 1: int} */
    private function makeUser(string $roleName, array $permissions, string $email, string $number): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        foreach ($permissions as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create([
            'email' => $email, 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        $employeeId = (int) DB::table('employees')->insertGetId([
            'user_id' => $user->id, 'employee_number' => $number, 'status' => 'active',
            'employment_started_at' => '2020-01-01 00:00:00',
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $employeeId, 'status' => 'approved']);

        return [$user, $employeeId];
    }

    private function authenticate(User $user, string $roleName = 'Employee'): void
    {
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($user, $roleName);
        Sanctum::actingAs($user->fresh(), [], 'web');
    }

    private function createMinimalSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable(); $table->string('password');
            $table->string('account_status')->default('active');
            $table->boolean('must_change_password')->default(false);
            $table->timestamp('temporary_password_expires_at')->nullable();
            $table->rememberToken(); $table->boolean('initial_setup_required')->default(false);
            $table->softDeletes(); $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->string('guard_name'); $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->string('guard_name'); $table->timestamps();
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id'); $table->string('model_type'); $table->unsignedBigInteger('model_id');
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id'); $table->string('model_type'); $table->unsignedBigInteger('model_id');
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id'); $table->unsignedBigInteger('role_id');
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('designation_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('employee_number')->unique(); $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('employment_started_at')->nullable();
            $table->timestamp('employment_ended_at')->nullable(); $table->timestamps();
        });
        Schema::create('employee_onboarding_records', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->unsignedInteger('submission_version')->default(1);
            $table->string('status')->default('approved'); $table->timestamps();
        });
        Schema::create('system_access_sessions', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->string('session_fingerprint')->nullable(); $table->string('web_session_id')->nullable();
            $table->timestamp('logged_in_at_utc')->nullable(); $table->timestamp('logged_out_at_utc')->nullable();
            $table->string('status')->default('active'); $table->timestamps();
        });
        Schema::create('offices', function (Blueprint $table): void {
            $table->id(); $table->string('code', 32)->unique(); $table->string('name', 120);
            $table->string('status')->default('active'); $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_office_assignments', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id'); $table->unsignedBigInteger('office_id');
            $table->timestamp('effective_from')->nullable(); $table->timestamp('effective_to')->nullable();
            $table->string('status')->default('active'); $table->timestamps();
        });
        Schema::create('system_settings', function (Blueprint $table): void {
            $table->id(); $table->string('setting_key', 120)->unique(); $table->string('category', 64);
            $table->text('setting_value')->nullable(); $table->string('external_secret_reference')->nullable();
            $table->text('description')->nullable(); $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();
        });
        Schema::create('leave_types', function (Blueprint $table): void {
            $table->id(); $table->string('code', 32)->unique(); $table->string('name', 120)->unique();
            $table->text('description')->nullable(); $table->boolean('is_paid')->default(true);
            $table->boolean('requires_supporting_document')->default(false);
            $table->string('status')->default('active'); $table->timestamps();
        });
        Schema::create('leave_policies', function (Blueprint $table): void {
            $table->id(); $table->string('code', 48); $table->unsignedSmallInteger('version')->default(1);
            $table->string('name', 160); $table->date('effective_from'); $table->date('effective_to')->nullable();
            $table->string('status')->default('draft');
            $table->unsignedBigInteger('approved_by_user_id')->nullable();
            $table->timestamp('approved_at_utc')->nullable(); $table->timestamps();
        });
        Schema::create('leave_policy_leave_types', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('leave_policy_id'); $table->unsignedBigInteger('leave_type_id');
            $table->unsignedSmallInteger('minimum_service_months')->default(0);
            $table->decimal('annual_entitlement_days', 8, 3)->default(0);
            $table->decimal('monthly_accrual_days', 8, 3)->default(0);
            $table->decimal('maximum_carry_forward_days', 8, 3)->default(0);
            $table->boolean('allow_half_day')->default(true); $table->timestamps();
        });
        Schema::create('leave_balances', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id'); $table->unsignedBigInteger('leave_type_id');
            $table->unsignedBigInteger('leave_policy_id'); $table->unsignedSmallInteger('period_year');
            $table->decimal('opening_days', 8, 3)->default(0); $table->decimal('accrued_days', 8, 3)->default(0);
            $table->decimal('used_days', 8, 3)->default(0); $table->decimal('pending_days', 8, 3)->default(0);
            $table->decimal('adjusted_days', 8, 3)->default(0); $table->timestamps();
            $table->unique(['employee_id', 'leave_type_id', 'period_year']);
        });
        Schema::create('leave_applications', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id'); $table->unsignedBigInteger('leave_type_id');
            $table->unsignedBigInteger('leave_policy_id'); $table->unsignedBigInteger('supporting_document_id')->nullable();
            $table->unsignedBigInteger('reviewed_by_user_id')->nullable();
            $table->date('starts_on'); $table->date('ends_on'); $table->decimal('requested_days', 7, 3);
            $table->boolean('half_day')->default(false); $table->string('half_day_period')->nullable();
            $table->unsignedInteger('request_version')->default(1);
            $table->decimal('paid_days', 7, 3)->nullable(); $table->decimal('unpaid_days', 7, 3)->nullable();
            $table->string('pay_classification')->default('paid'); $table->text('reason');
            $table->string('status')->default('pending'); $table->timestamp('submitted_at_utc');
            $table->timestamp('decided_at_utc')->nullable(); $table->text('decision_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('leave_balance_transactions', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('leave_balance_id'); $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('leave_application_id')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->string('transaction_type'); $table->decimal('days_delta', 8, 3);
            $table->decimal('balance_after_days', 8, 3); $table->string('idempotency_key', 64)->unique();
            $table->string('reason')->nullable(); $table->date('effective_date');
            $table->timestamp('created_at_utc');
        });
        Schema::create('holidays', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('office_id')->nullable(); $table->string('name', 160);
            $table->date('holiday_date'); $table->string('holiday_type')->default('company');
            $table->string('status')->default('active');
            $table->unsignedBigInteger('created_by_user_id')->nullable(); $table->timestamps();
        });
        Schema::create('approval_records', function (Blueprint $table): void {
            $table->id(); $table->string('request_type', 64); $table->unsignedBigInteger('request_id');
            $table->unsignedSmallInteger('step_number')->default(1);
            $table->unsignedBigInteger('requested_by_user_id'); $table->unsignedBigInteger('assigned_to_user_id')->nullable();
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->string('decision')->default('pending'); $table->text('reason')->nullable();
            $table->text('decision_metadata')->nullable(); $table->timestamp('requested_at_utc');
            $table->timestamp('decided_at_utc')->nullable(); $table->timestamps();
        });
        Schema::create('approval_record_history', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('approval_record_id'); $table->unsignedInteger('event_number');
            $table->unsignedBigInteger('acted_by_user_id')->nullable();
            $table->unsignedBigInteger('assigned_to_user_id')->nullable();
            $table->string('event_type'); $table->string('from_decision')->nullable();
            $table->string('to_decision'); $table->text('reason')->nullable(); $table->text('metadata')->nullable();
            $table->timestamp('occurred_at_utc'); $table->timestamp('created_at')->nullable();
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_role')->nullable(); $table->string('action');
            $table->string('entity_type')->nullable(); $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('reason')->nullable(); $table->text('before_state')->nullable();
            $table->text('after_state')->nullable(); $table->string('ip_address')->nullable();
            $table->timestamp('occurred_at_utc')->nullable(); $table->timestamps();
        });
    }
}
