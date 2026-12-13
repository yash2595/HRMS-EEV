<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeDashboardComplianceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
    }

    private function createSchema(): void
    {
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
        Schema::create('departments', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('designations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('department_id');
            $table->string('code');
            $table->string('name');
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('employee_number')->unique();
            $table->string('full_name');
            $table->string('official_email')->unique();
            $table->string('mobile_number')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('designation_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->unsignedBigInteger('reporting_manager_employee_id')->nullable();
            $table->date('joining_date')->nullable();
            $table->date('probation_ends_on')->nullable();
            $table->string('employment_type')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('employment_ended_at')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_onboarding_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedInteger('submission_version')->default(1);
            $table->string('status')->default('approved');
            $table->timestamps();
        });
        Schema::create('system_access_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('session_fingerprint')->nullable();
            $table->timestamp('logged_in_at_utc')->nullable();
            $table->timestamp('logged_out_at_utc')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('employee_action_plans', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('plan_type');
            $table->date('issued_on');
            $table->text('description');
            $table->unsignedBigInteger('supporting_document_id')->nullable();
            $table->timestamp('acknowledged_at_utc')->nullable();
            $table->date('review_on')->nullable();
            $table->string('status')->default('active');
            $table->boolean('released_to_employee')->default(false);
            $table->text('closure_remarks')->nullable();
            $table->timestamp('closed_at_utc')->nullable();
            $table->unsignedBigInteger('issued_by_user_id')->nullable();
            $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_role', 64)->nullable();
            $table->string('action');
            $table->string('entity_type')->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->text('before_state')->nullable();
            $table->text('after_state')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('occurred_at_utc')->nullable();
        });
    }

    public function test_unreleased_pip_is_hidden_released_pip_is_audited_and_idor_blocked_rows_19_20_25(): void
    {
        Role::firstOrCreate(['name' => 'Employee', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'performance.records.view.own', 'guard_name' => 'web']);
        Role::findByName('Employee', 'web')->givePermissionTo(['performance.records.view.own']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $u1 = User::factory()->create(['account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $u1->assignRole('Employee');
        $emp1Id = DB::table('employees')->insertGetId([
            'user_id' => $u1->id,
            'employee_number' => 'EEV-101',
            'full_name' => 'रोहन शर्मा',
            'official_email' => $u1->email,
            'joining_date' => now()->subDays(30)->toDateString(),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $emp1Id, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);

        $u2 = User::factory()->create(['account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $u2->assignRole('Employee');
        $emp2Id = DB::table('employees')->insertGetId([
            'user_id' => $u2->id,
            'employee_number' => 'EEV-102',
            'full_name' => 'Other Employee',
            'official_email' => $u2->email,
            'joining_date' => now()->subDays(30)->toDateString(),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $emp2Id, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);

        // Unreleased (draft) plan for emp1
        DB::table('employee_action_plans')->insert([
            'employee_id' => $emp1Id,
            'plan_type' => 'pip',
            'issued_on' => now()->toDateString(),
            'description' => 'Internal HR draft not yet released.',
            'status' => 'draft',
            'released_to_employee' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Released plan for emp1
        DB::table('employee_action_plans')->insert([
            'employee_id' => $emp1Id,
            'plan_type' => 'cap',
            'issued_on' => now()->toDateString(),
            'description' => 'Released corrective plan.',
            'status' => 'active',
            'released_to_employee' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->selectWorkspaceForTest($u1, 'Employee');
        Sanctum::actingAs($u1->fresh(), [], 'web');

        // Row 19 & 20: Employee sees ONLY released CAP (not draft PIP), and read is logged
        $res = $this->getJson('/api/v1/performance/records');
        $res->assertOk();
        $this->assertCount(1, $res->json('data'));
        $this->assertSame('cap', $res->json('data.0.plan_type'));
        $this->assertDatabaseHas('audit_logs', [
            'actor_user_id' => $u1->id,
            'action' => 'performance.records_viewed',
        ]);

        // Row 25: Spoofing another employee's ID is rejected with 403
        $this->getJson("/api/v1/performance/records?employee_id={$emp2Id}")->assertStatus(403);
    }
}
