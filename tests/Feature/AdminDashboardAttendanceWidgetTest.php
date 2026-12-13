<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Employees\AdminDashboardService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AdminDashboardAttendanceWidgetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('account_status')->default('active');
            $table->boolean('must_change_password')->default(false);
            $table->rememberToken();
            $table->boolean('initial_setup_required')->default(false);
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
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('employee_number')->unique();
            $table->unsignedBigInteger('designation_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_onboarding_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('approved');
            $table->timestamps();
        });
        Schema::create('attendance_days', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->date('work_date');
            $table->string('work_timezone')->default('Asia/Kolkata');
            $table->string('status')->default('open');
            $table->timestamps();
        });
        Schema::create('attendance_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id')->unique();
            $table->unsignedBigInteger('employee_id');
            $table->string('system_status')->nullable();
            $table->string('result_status')->nullable();
            $table->string('final_status')->nullable();
            $table->timestamps();
        });
    }

    public function test_attendance_summary_groups_by_reconciliation_expression_without_collapsing_by_day_status(): void
    {
        Permission::findOrCreate('organization.dashboard.view', 'web');
        $adminRole = Role::findOrCreate('Admin', 'web');
        $adminRole->syncPermissions(['organization.dashboard.view']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $admin = User::factory()->create([
            'email' => 'admin-att@example.test',
            'account_status' => 'active',
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);
        $admin->assignRole($adminRole);

        $empId = DB::table('employees')->insertGetId([
            'user_id' => $admin->id,
            'employee_number' => 'EEV-ADM-1',
            'status' => 'active',
        ]);
        DB::table('employee_onboarding_records')->insert([
            'employee_id' => $empId,
            'status' => 'approved',
        ]);

        // All three days share days.status = 'open', but represent 3 distinct reconciliation outcomes
        $day1 = DB::table('attendance_days')->insertGetId([
            'employee_id' => $empId,
            'work_date' => '2026-12-01',
            'status' => 'open',
        ]);
        $day2 = DB::table('attendance_days')->insertGetId([
            'employee_id' => $empId,
            'work_date' => '2026-12-02',
            'status' => 'open',
        ]);
        DB::table('attendance_days')->insert([
            'employee_id' => $empId,
            'work_date' => '2026-12-03',
            'status' => 'open',
        ]);

        DB::table('attendance_reconciliations')->insert([
            [
                'attendance_day_id' => $day1,
                'employee_id' => $empId,
                'system_status' => 'verified',
                'result_status' => 'verified',
                'final_status' => 'present',
            ],
            [
                'attendance_day_id' => $day2,
                'employee_id' => $empId,
                'system_status' => null,
                'result_status' => 'discrepancy',
                'final_status' => null,
            ],
        ]);

        $this->selectWorkspaceForTest($admin, 'Admin');
        Sanctum::actingAs($admin->fresh(), [], 'web');

        $payload = app(AdminDashboardService::class)->dashboard($admin, [
            'from' => '2026-12-01',
            'to' => '2026-12-31',
        ]);

        $attendance = $payload['overview']['attendance'];
        $this->assertSame('available', $attendance['availability']);
        $counts = $attendance['data']['system_status_counts'];
        ksort($counts);
        $this->assertSame([
            'discrepancy' => 1,
            'unreconciled' => 1,
            'verified' => 1,
        ], $counts);
        $this->assertSame(['present' => 1], $attendance['data']['hr_final_status_counts']);
        $this->assertSame(3, $attendance['data']['recorded_day_count']);
    }
}
