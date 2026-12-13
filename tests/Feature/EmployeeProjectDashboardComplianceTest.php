<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeProjectDashboardComplianceTest extends TestCase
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
            $table->string('mobile_number')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('designation_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->date('joining_date')->nullable();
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
        Schema::create('reporting_relationships', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('reports_to_employee_id');
            $table->string('relationship_type')->default('primary');
            $table->string('status')->default('active');
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('teams', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('team_members', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('team_lead_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('active');
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->string('project_code')->unique();
            $table->string('name');
            $table->string('client_or_partner')->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('project_manager_employee_id')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->decimal('contract_value', 14, 2)->nullable();
            $table->decimal('approved_budget', 14, 2)->nullable();
            $table->decimal('expected_revenue', 14, 2)->nullable();
            $table->string('currency', 8)->default('INR');
            $table->string('status')->default('active');
            $table->unsignedInteger('completion_percent')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('project_members', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('project_role', 80)->nullable();
            $table->text('responsibilities')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('effective_from_utc');
            $table->timestamp('effective_to_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('project_milestones', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->string('title');
            $table->text('description')->nullable();
            $table->date('due_on')->nullable();
            $table->string('status')->default('pending');
            $table->timestamps();
        });
        Schema::create('project_tasks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('milestone_id')->nullable();
            $table->unsignedBigInteger('parent_task_id')->nullable();
            $table->unsignedBigInteger('assigned_employee_id')->nullable();
            $table->unsignedBigInteger('assigned_team_id')->nullable();
            $table->unsignedBigInteger('assigned_by_user_id')->nullable();
            $table->string('task_code')->nullable();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('priority')->default('normal');
            $table->string('status')->default('not_started');
            $table->date('starts_on')->nullable();
            $table->date('due_on')->nullable();
            $table->unsignedInteger('completion_percent')->default(0);
            $table->timestamps();
        });
        Schema::create('project_task_status_history', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_task_id');
            $table->unsignedBigInteger('changed_by_user_id')->nullable();
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->text('reason')->nullable();
            $table->timestamp('changed_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('project_task_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_task_id');
            $table->unsignedBigInteger('assigned_employee_id')->nullable();
            $table->unsignedBigInteger('assigned_team_id')->nullable();
            $table->unsignedBigInteger('assigned_by_user_id')->nullable();
            $table->timestamp('effective_from_utc');
            $table->timestamp('effective_to_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->string('notifiable_type');
            $table->unsignedBigInteger('notifiable_id');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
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

    public function test_employee_project_dashboard_scoping_fields_status_rollup_and_revocation(): void
    {
        Role::firstOrCreate(['name' => 'Employee', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Manager', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Team Leader', 'guard_name' => 'web']);
        foreach (['projects.view.own', 'projects.tasks.progress.own', 'projects.tasks.manage', 'projects.tasks.review', 'projects.view.all', 'projects.manage.all'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }
        Role::findByName('Employee', 'web')->givePermissionTo(['projects.view.own', 'projects.tasks.progress.own']);
        Role::findByName('Manager', 'web')->givePermissionTo(['projects.view.all', 'projects.manage.all', 'projects.tasks.manage', 'projects.tasks.review']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $deptId = DB::table('departments')->insertGetId(['code' => 'ENG', 'name' => 'Engineering', 'created_at' => now(), 'updated_at' => now()]);
        $desigPm = DB::table('designations')->insertGetId(['department_id' => $deptId, 'code' => 'PM', 'name' => 'Project Manager', 'created_at' => now(), 'updated_at' => now()]);
        $desigTl = DB::table('designations')->insertGetId(['department_id' => $deptId, 'code' => 'TL', 'name' => 'Team Lead', 'created_at' => now(), 'updated_at' => now()]);

        $pmUser = User::factory()->create(['name' => 'Priya PM', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $pmUser->assignRole('Manager');
        $pmEmpId = DB::table('employees')->insertGetId([
            'user_id' => $pmUser->id, 'employee_number' => 'EEV-PM1',
            'designation_id' => $desigPm, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $tlUser = User::factory()->create(['name' => 'Rahul Lead', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $tlUser->assignRole('Manager');
        $tlEmpId = DB::table('employees')->insertGetId([
            'user_id' => $tlUser->id, 'employee_number' => 'EEV-TL1',
            'designation_id' => $desigTl, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $empUser = User::factory()->create(['name' => 'Ananya Dev', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $empUser->assignRole('Employee');
        $empId = DB::table('employees')->insertGetId([
            'user_id' => $empUser->id, 'employee_number' => 'EEV-EMP1',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $empId, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);

        DB::table('reporting_relationships')->insert([
            'employee_id' => $empId, 'reports_to_employee_id' => $tlEmpId, 'relationship_type' => 'primary',
            'status' => 'active', 'effective_from' => now()->subDays(10), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $teamId = DB::table('teams')->insertGetId(['code' => 'CORE', 'name' => 'Core Team', 'created_at' => now(), 'updated_at' => now()]);

        $projId = DB::table('projects')->insertGetId([
            'project_code' => 'PRJ-01', 'name' => 'Alpha Portal', 'client_or_partner' => 'Acme Corp',
            'project_manager_employee_id' => $pmEmpId, 'approved_budget' => 999999, 'expected_revenue' => 1500000,
            'status' => 'active', 'completion_percent' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $otherProjId = DB::table('projects')->insertGetId([
            'project_code' => 'PRJ-02', 'name' => 'Secret Project', 'project_manager_employee_id' => $pmEmpId,
            'status' => 'active', 'completion_percent' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('project_members')->insert([
            'project_id' => $projId, 'employee_id' => $empId, 'team_id' => $teamId,
            'project_role' => 'Backend Engineer', 'responsibilities' => 'Build APIs and unit tests',
            'status' => 'active', 'effective_from_utc' => now()->subDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $milestoneId = DB::table('project_milestones')->insertGetId([
            'project_id' => $projId, 'title' => 'Phase 1 Deliverable', 'due_on' => now()->addDays(5)->toDateString(),
            'status' => 'in_progress', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $yesterdayIst = CarbonImmutable::now('Asia/Kolkata')->subDay()->toDateString();
        $task1Id = DB::table('project_tasks')->insertGetId([
            'project_id' => $projId, 'milestone_id' => $milestoneId, 'assigned_employee_id' => $empId,
            'title' => 'Overdue API task', 'priority' => 'high', 'status' => 'not_started',
            'due_on' => $yesterdayIst, 'completion_percent' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('project_tasks')->insert([
            'project_id' => $projId, 'assigned_team_id' => $teamId, 'assigned_employee_id' => null,
            'title' => 'Team shared task', 'priority' => 'normal', 'status' => 'in_progress',
            'due_on' => CarbonImmutable::now('Asia/Kolkata')->addDays(2)->toDateString(),
            'completion_percent' => 50, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->selectWorkspaceForTest($empUser, 'Employee');
        Sanctum::actingAs($empUser->fresh(), [], 'web');

        $res = $this->getJson('/api/v1/project-dashboard/employee');
        $res->assertOk()
            ->assertJsonPath('data.reporting_manager.name', 'Rahul Lead')
            ->assertJsonPath('data.projects.0.project_manager.name', 'Priya PM')
            ->assertJsonPath('data.projects.0.responsibilities', 'Build APIs and unit tests')
            ->assertJsonPath('data.deliverables.0.title', 'Phase 1 Deliverable')
            ->assertJsonPath('data.summary.total_projects', 1)
            ->assertJsonPath('data.summary.total_tasks', 2)
            ->assertJsonPath('data.summary.pending_count', 2)
            ->assertJsonPath('data.summary.overdue_count', 1)
            ->assertJsonPath('data.pending_tasks.0.effective_status', 'delayed')
            ->assertJsonPath('data.pending_tasks.0.deadline_flag', 'overdue')
            ->assertJsonMissingPath('data.projects.0.approved_budget')
            ->assertJsonMissingPath('data.projects.0.expected_revenue');

        // IDOR & read-only tampering blocked
        $this->getJson("/api/v1/projects/{$otherProjId}")->assertStatus(404);
        $this->patchJson("/api/v1/projects/{$projId}/tasks/{$task1Id}", ['priority' => 'low'])->assertStatus(403);

        // Mandatory reason on on_hold
        $this->postJson("/api/v1/projects/{$projId}/tasks/{$task1Id}/status", ['status' => 'on_hold'])->assertStatus(422);

        // Illegal transition not_started -> completed blocked (403/409)
        $this->postJson("/api/v1/projects/{$projId}/tasks/{$task1Id}/status", ['status' => 'completed'])->assertStatus(403);

        // Valid employee progress + rollup: 50% + 50% => project completion = 50%
        $this->patchJson("/api/v1/projects/{$projId}/tasks/{$task1Id}/progress", ['completion_percent' => 50])->assertOk();
        $this->assertSame(50, (int) DB::table('projects')->where('id', $projId)->value('completion_percent'));

        // Removed employee loses access immediately
        DB::table('project_members')->where('project_id', $projId)->where('employee_id', $empId)->update([
            'status' => 'ended', 'effective_to_utc' => now()->subMinute(),
        ]);
        $this->getJson('/api/v1/project-dashboard/employee')
            ->assertOk()
            ->assertJsonPath('data.summary.total_projects', 0)
            ->assertJsonPath('data.summary.pending_count', 0);
    }
}
