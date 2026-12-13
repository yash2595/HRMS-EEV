<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Attendance\AdminAttendanceVisibilityService;
use App\Services\Attendance\AttendanceReconciliationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminAttendanceVisibilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
    }

    private function createMinimalSchema(): void
    {
        Schema::create('attendance_reconciliation_rule_sets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedSmallInteger('version')->unique();
            $table->json('rules')->nullable();
            $table->unsignedSmallInteger('tcr_late_grace_minutes')->default(30);
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('account_status')->default('active');
            $table->boolean('must_change_password')->default(false);
            $table->rememberToken();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });
        Schema::create('departments', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('designations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('designation_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('employee_number')->unique();
            $table->date('employment_ended_at')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_onboarding_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedInteger('submission_version')->default(1);
            $table->string('status')->default('approved');
            $table->timestamps();
        });
        Schema::create('shifts', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->default('General');
            $table->string('timezone')->default('Asia/Kolkata');
            $table->string('start_time')->default('09:30:00');
            $table->string('end_time')->default('18:30:00');
            $table->unsignedInteger('grace_minutes')->default(15);
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('employee_shift_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('shift_id');
            $table->string('status')->default('active');
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_work_schedules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('shift_id');
            $table->string('status')->default('active');
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('attendance_days', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->date('work_date');
            $table->string('work_timezone')->default('Asia/Kolkata');
            $table->string('status')->default('open');
            $table->string('final_status', 32)->nullable();
            $table->unsignedBigInteger('finalized_by_user_id')->nullable();
            $table->timestamp('finalized_at_utc')->nullable();
            $table->string('override_reason', 500)->nullable();
            $table->timestamps();
        });
        Schema::create('attendance_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedInteger('session_number')->default(1);
            $table->timestamp('check_in_at_utc')->nullable();
            $table->timestamp('check_out_at_utc')->nullable();
            $table->string('check_in_source')->default('manual_entry');
            $table->string('check_out_source')->nullable();
            $table->unsignedBigInteger('check_in_punch_id')->nullable();
            $table->unsignedBigInteger('check_out_punch_id')->nullable();
            $table->string('work_mode')->default('office');
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('attendance_break_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('break_type')->default('unscheduled');
            $table->timestamp('started_at_utc');
            $table->timestamp('ended_at_utc')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('attendance_work_mode_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->string('mode');
            $table->timestamp('started_at_utc');
            $table->timestamp('ended_at_utc')->nullable();
            $table->string('ended_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('system_access_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->string('web_session_id')->nullable();
            $table->timestamp('logged_in_at_utc')->nullable();
            $table->timestamp('logged_out_at_utc')->nullable();
            $table->string('status')->default('active');
            $table->string('closure_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('biometric_attendance_punches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->timestamp('occurred_at_utc');
            $table->timestamps();
        });
        Schema::create('daily_tcr_reports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->date('work_date');
            $table->unsignedInteger('version')->default(1);
            $table->string('status')->default('submitted');
            $table->timestamps();
        });
        Schema::create('tcr_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('daily_tcr_report_id');
            $table->unsignedInteger('duration_minutes')->default(480);
            $table->timestamps();
        });
        Schema::create('attendance_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id')->unique();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('daily_tcr_report_id')->nullable();
            $table->string('biometric_status');
            $table->string('system_session_status');
            $table->string('tcr_status');
            $table->string('result_status');
            $table->string('system_status')->nullable();
            $table->json('context_flags')->nullable();
            $table->string('final_status')->nullable();
            $table->text('final_reason')->nullable();
            $table->unsignedSmallInteger('decision_version')->default(0);
            $table->unsignedInteger('rules_version')->default(1);
            $table->timestamp('reconciled_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('attendance_exceptions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_reconciliation_id');
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('exception_code');
            $table->string('source');
            $table->string('severity')->default('warning');
            $table->string('status')->default('open');
            $table->text('description')->nullable();
            $table->timestamp('raised_at_utc')->nullable();
            $table->unsignedBigInteger('resolved_by_user_id')->nullable();
            $table->unsignedBigInteger('assigned_to_user_id')->nullable();
            $table->timestamp('resolved_at_utc')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->timestamps();
            $table->unique(['attendance_day_id', 'exception_code']);
        });
        Schema::create('leave_applications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('approved');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->timestamps();
        });
        Schema::create('employee_wfh_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('approved');
            $table->timestamp('starts_at_utc')->nullable();
            $table->timestamp('ends_at_utc')->nullable();
            $table->timestamp('revoked_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('official_duty_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->date('duty_date')->nullable();
            $table->string('status')->default('approved');
            $table->timestamps();
        });
        Schema::create('official_duty_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('official_duty_request_id');
            $table->unsignedBigInteger('employee_id');
            $table->timestamp('starts_at_utc')->nullable();
            $table->timestamp('ends_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('holidays', function (Blueprint $table): void {
            $table->id();
            $table->date('holiday_date');
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('desktop_devices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('active');
            $table->timestamp('enrolled_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->string('notifiable_type');
            $table->unsignedBigInteger('notifiable_id');
            $table->text('data');
            $table->string('idempotency_key')->unique();
            $table->string('category')->nullable();
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('channel')->default('in_app');
            $table->string('delivery_status')->default('delivered');
            $table->timestamp('delivered_at_utc')->nullable();
            $table->timestamp('next_attempt_at_utc')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
        Schema::create('notification_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key');
            $table->string('status')->default('active');
            $table->unsignedInteger('version')->default(1);
            $table->boolean('enabled')->default(true);
            $table->json('channels')->nullable();
            $table->timestamps();
        });
        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('event_key');
            $table->string('channel')->default('in_app');
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_role')->nullable();
            $table->string('action');
            $table->string('entity_type');
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('occurred_at_utc')->nullable();
            $table->timestamps();
        });
    }

    public function test_admin_attendance_visibility_authorization_filters_drilldown_overrides_and_audit(): void
    {
        foreach ([
            'attendance.history.view-own', 'attendance.history.view.team',
            'attendance.history.view.department', 'attendance.history.view.all',
            'attendance.reports.view.all', 'attendance.discrepancies.view.all',
            'attendance.exceptions.resolve', 'attendance.override', 'attendance.reconciliation.run',
        ] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }

        $empRole = Role::findOrCreate('Employee', 'web');
        $empRole->syncPermissions(['attendance.history.view-own']);
        $tlRole = Role::findOrCreate('Team Leader', 'web');
        $tlRole->syncPermissions(['attendance.history.view-own', 'attendance.history.view.team']);
        $mgrRole = Role::findOrCreate('Manager', 'web');
        $mgrRole->syncPermissions(['attendance.history.view-own', 'attendance.history.view.department']);
        $hrRole = Role::findOrCreate('HR', 'web');
        $hrRole->syncPermissions([
            'attendance.history.view.all', 'attendance.reports.view.all',
            'attendance.discrepancies.view.all', 'attendance.exceptions.resolve',
            'attendance.override', 'attendance.reconciliation.run',
        ]);
        $adminRole = Role::findOrCreate('Admin', 'web');
        $adminRole->syncPermissions([
            'attendance.history.view.all', 'attendance.reports.view.all',
            'attendance.discrepancies.view.all', 'attendance.reconciliation.run',
        ]);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $deptId = DB::table('departments')->insertGetId(['name' => 'Engineering']);
        $desId = DB::table('designations')->insertGetId(['department_id' => $deptId, 'name' => 'Developer']);

        $makeUser = function (string $email, string $name, Role $role, string $empNo) use ($desId): array {
            $u = User::factory()->create(['name' => $name, 'email' => $email, 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
            $u->assignRole($role);
            $eId = DB::table('employees')->insertGetId(['user_id' => $u->id, 'designation_id' => $desId, 'employee_number' => $empNo, 'status' => 'active']);
            DB::table('employee_onboarding_records')->insert(['employee_id' => $eId, 'status' => 'approved']);

            return [$u, $eId];
        };

        [$empUser, $empId] = $makeUser('emp@example.com', 'Emp Alpha', $empRole, 'EMP-1');
        [$tlUser] = $makeUser('tl@example.com', 'TL Beta', $tlRole, 'EMP-2');
        [$mgrUser] = $makeUser('mgr@example.com', 'Mgr Gamma', $mgrRole, 'EMP-3');
        [$hrUser] = $makeUser('hr@example.com', 'HR Delta', $hrRole, 'EMP-4');
        [$adminUser] = $makeUser('admin@example.com', 'Admin Omega', $adminRole, 'EMP-5');

        $workDate = '2026-12-08';
        $inUtc = CarbonImmutable::parse('2026-12-08 04:00:00', 'UTC');
        $outUtc = CarbonImmutable::parse('2026-12-08 13:00:00', 'UTC');
        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $empId, 'work_date' => $workDate, 'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
        $sessId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $empId,
            'check_in_at_utc' => $inUtc, 'check_out_at_utc' => $outUtc, 'work_mode' => 'office', 'status' => 'completed',
        ]);
        DB::table('attendance_work_mode_intervals')->insert([
            'employee_id' => $empId, 'attendance_day_id' => $dayId, 'attendance_session_id' => $sessId,
            'mode' => 'SYSTEM_WORK', 'started_at_utc' => $inUtc, 'ended_at_utc' => $outUtc, 'ended_reason' => 'heartbeat_lost',
        ]);

        // 1. Authorization across Employee, Team Leader, Manager -> 403 on org-wide endpoints
        foreach ([['Employee', $empUser], ['Team Leader', $tlUser], ['Manager', $mgrUser]] as [$rName, $u]) {
            app('auth')->forgetGuards();
            $this->selectWorkspaceForTest($u, $rName);
            Sanctum::actingAs($u->fresh(), [], 'web');
            $this->getJson("/api/v1/attendance/admin/records?from={$workDate}&to={$workDate}")->assertStatus(403);
            $this->getJson('/api/v1/attendance/system-work/heartbeat-loss-closures')->assertStatus(403);
        }

        // 2. Admin -> 200 on all 9 visibility views + CSV export + audit logging + drill-down count equality
        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($adminUser, 'Admin');
        Sanctum::actingAs($adminUser->fresh(), [], 'web');

        $recordsRes = $this->getJson("/api/v1/attendance/admin/records?from={$workDate}&to={$workDate}&status=Present")->assertOk();
        $summary = app(AdminAttendanceVisibilityService::class)->todaySummaryForDashboard($workDate);
        $this->assertSame($summary['present_count'], $recordsRes->json('meta.total'));
        $this->assertArrayNotHasKey('salary', $recordsRes->json('data.0'));

        $this->getJson("/api/v1/attendance/admin/reconciliation?from={$workDate}&to={$workDate}")->assertOk();
        $this->getJson("/api/v1/attendance/admin/login-logout?from={$workDate}&to={$workDate}")->assertOk();
        $this->getJson("/api/v1/attendance/admin/exceptions?from={$workDate}&to={$workDate}")->assertOk();
        $this->getJson("/api/v1/attendance/admin/overrides?from={$workDate}&to={$workDate}")->assertOk();
        $this->getJson("/api/v1/attendance/admin/employees/{$empId}/profile?year=2026&month=12")
            ->assertOk()
            ->assertJsonPath('data.totals.present_days', 1);
        $this->getJson('/api/v1/attendance/system-work/heartbeat-loss-closures')->assertOk()->assertJsonCount(1, 'data');

        $csvRes = $this->get("/api/v1/attendance/admin/records?from={$workDate}&to={$workDate}&status=Present&format=csv")->assertOk();
        $this->assertStringContainsString('EMP-1', $csvRes->streamedContent());

        // Audit logs recorded for Admin view & export
        $this->assertGreaterThan(0, DB::table('audit_logs')->where('action', 'attendance.admin.records.viewed')->count());
        $this->assertGreaterThan(0, DB::table('audit_logs')->where('action', 'attendance.admin.records.exported')->count());

        // 3. Final-status override stays with HR when allow_admin_override = false
        config()->set('attendance.allow_admin_override', false);
        $this->postJson("/api/v1/attendance/admin/days/{$dayId}/override", [
            'final_status' => 'Half-day', 'reason' => 'Testing admin restriction',
        ])->assertStatus(403);

        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($hrUser, 'HR');
        Sanctum::actingAs($hrUser->fresh(), [], 'web');
        $this->postJson("/api/v1/attendance/admin/days/{$dayId}/override", [
            'final_status' => 'Half-day', 'reason' => 'HR verified half day',
        ])->assertOk()->assertJsonPath('data.final_status', 'Half-day');

        $this->getJson('/api/v1/attendance/admin/overrides')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        // 4. Reconciliation respects approved Leave and approved Official Duty without false exceptions
        $leaveEmpId = DB::table('employees')->insertGetId(['user_id' => $empUser->id, 'designation_id' => $desId, 'employee_number' => 'EMP-LV', 'status' => 'active']);
        $leaveDayId = DB::table('attendance_days')->insertGetId(['employee_id' => $leaveEmpId, 'work_date' => '2026-12-07', 'work_timezone' => 'Asia/Kolkata', 'status' => 'open']);
        DB::table('leave_applications')->insert(['employee_id' => $leaveEmpId, 'status' => 'approved', 'starts_on' => '2026-12-07', 'ends_on' => '2026-12-07']);
        $rec = app(AttendanceReconciliationService::class)->reconcile($hrUser->fresh(), $leaveDayId);
        $this->assertSame('excused', $rec->result_status);
        $this->assertSame(0, DB::table('attendance_exceptions')->where('attendance_day_id', $leaveDayId)->count());

        $odReqId = DB::table('official_duty_requests')->insertGetId([
            'employee_id' => $empId, 'duty_date' => $workDate, 'status' => 'approved',
        ]);
        DB::table('official_duty_intervals')->insert([
            'official_duty_request_id' => $odReqId, 'employee_id' => $empId,
            'starts_at_utc' => $inUtc, 'ends_at_utc' => $outUtc,
        ]);
        $odSummary = app(AdminAttendanceVisibilityService::class)->todaySummaryForDashboard($workDate);
        $this->assertGreaterThanOrEqual(1, $odSummary['on_duty_count']);
        $odRec = app(AttendanceReconciliationService::class)->reconcile($hrUser->fresh(), $dayId);
        $this->assertNotNull($odRec);
        $this->assertSame(0, DB::table('attendance_exceptions')->where('attendance_day_id', $dayId)->where('exception_code', 'like', 'BIOMETRIC_%')->count());
    }
}
