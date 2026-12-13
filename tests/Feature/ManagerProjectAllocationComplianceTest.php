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

class ManagerProjectAllocationComplianceTest extends TestCase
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
        Schema::create('teams', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('status')->default('active');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('team_members', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('active');
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_to')->nullable();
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
        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->string('project_code', 48)->unique();
            $table->string('name', 190);
            $table->string('client_or_partner', 190);
            $table->text('description');
            $table->unsignedBigInteger('project_manager_employee_id');
            $table->unsignedBigInteger('created_by_user_id');
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->string('status', 24)->default('planning');
            $table->string('priority', 24)->default('normal');
            $table->unsignedTinyInteger('completion_percent')->default(0);
            $table->decimal('contract_value', 16, 2)->nullable();
            $table->decimal('approved_budget', 16, 2)->nullable();
            $table->decimal('expected_revenue', 16, 2)->nullable();
            $table->string('currency', 8)->default('INR');
            $table->timestamps();
        });
        Schema::create('project_members', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('team_id');
            $table->string('project_role', 80);
            $table->text('responsibilities')->nullable();
            $table->unsignedTinyInteger('allocation_percent')->default(100);
            $table->string('status', 24)->default('active');
            $table->timestamp('effective_from_utc');
            $table->timestamp('effective_to_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('project_milestones', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedInteger('sequence_number');
            $table->string('title', 190);
            $table->text('description')->nullable();
            $table->date('due_on')->nullable();
            $table->string('status', 24)->default('pending');
            $table->timestamp('completed_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('project_deliverables', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('milestone_id')->nullable();
            $table->unsignedBigInteger('owner_employee_id')->nullable();
            $table->string('title', 190);
            $table->text('description')->nullable();
            $table->date('due_on');
            $table->string('status', 32)->default('pending');
            $table->string('attachment_url', 512)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
        Schema::create('project_kpis', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('owner_employee_id')->nullable();
            $table->string('name', 190);
            $table->text('description')->nullable();
            $table->string('metric_unit', 48)->default('%');
            $table->decimal('target_value', 14, 2);
            $table->decimal('actual_value', 14, 2)->default(0);
            $table->unsignedTinyInteger('weight_percent')->default(100);
            $table->string('measurement_period', 64)->default('monthly');
            $table->decimal('achievement_percent', 6, 2)->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
        Schema::create('project_tasks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('milestone_id')->nullable();
            $table->unsignedBigInteger('parent_task_id')->nullable();
            $table->unsignedBigInteger('assigned_employee_id')->nullable();
            $table->unsignedBigInteger('assigned_team_id')->nullable();
            $table->unsignedBigInteger('assigned_by_user_id');
            $table->string('task_code', 48)->nullable();
            $table->string('title', 190);
            $table->text('description')->nullable();
            $table->string('priority', 24)->default('normal');
            $table->string('status', 32)->default('not_started');
            $table->date('starts_on')->nullable();
            $table->date('due_on')->nullable();
            $table->unsignedTinyInteger('completion_percent')->default(0);
            $table->timestamps();
        });
        Schema::create('project_task_status_history', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_task_id');
            $table->unsignedBigInteger('changed_by_user_id');
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32);
            $table->text('reason')->nullable();
            $table->timestamp('changed_at_utc');
            $table->timestamps();
        });
        Schema::create('project_task_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_task_id');
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('assigned_by_user_id');
            $table->timestamp('effective_from_utc');
            $table->timestamp('effective_to_utc')->nullable();
            $table->string('status', 24)->default('active');
            $table->timestamps();
        });
        Schema::create('employee_task_time_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('project_task_id')->nullable();
            $table->timestamp('started_at_utc')->nullable();
            $table->timestamp('ended_at_utc')->nullable();
            $table->string('close_reason')->nullable();
            $table->unsignedBigInteger('closed_by_user_id')->nullable();
            $table->timestamps();
        });
        Schema::create('leave_applications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('approved');
            $table->date('starts_on');
            $table->date('ends_on');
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
    }

    /** @return array<string, mixed> */
    private function seedActors(): array
    {
        $mgrPerms = [
            'projects.view.own', 'projects.view.assigned', 'projects.view.team',
            'projects.create', 'projects.update', 'projects.manage.assigned',
            'projects.members.allocate', 'projects.tasks.manage', 'projects.tasks.review',
            'projects.dashboard.team',
        ];
        $empPerms = ['projects.view.own'];
        foreach (array_unique([...$mgrPerms, ...$empPerms]) as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $mgrRole = Role::findOrCreate('Manager', 'web');
        $mgrRole->syncPermissions($mgrPerms);
        $empRole = Role::findOrCreate('Employee', 'web');
        $empRole->syncPermissions($empPerms);
        Role::findOrCreate('Team Leader', 'web');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $deptId = DB::table('departments')->insertGetId(['code' => 'ENG', 'name' => 'Engineering']);
        $desigId = DB::table('designations')->insertGetId(['department_id' => $deptId, 'code' => 'SE', 'name' => 'Engineer']);

        $mgr1User = User::factory()->create(['email' => 'mgr1@example.com', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $mgr1User->assignRole($mgrRole);
        $mgr1EmpId = DB::table('employees')->insertGetId([
            'user_id' => $mgr1User->id, 'employee_number' => 'EMP-M1', 'full_name' => 'Manager One',
            'official_email' => 'mgr1@example.com', 'department_id' => $deptId, 'designation_id' => $desigId, 'status' => 'active',
        ]);

        $mgr2User = User::factory()->create(['email' => 'mgr2@example.com', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $mgr2User->assignRole($mgrRole);
        $mgr2EmpId = DB::table('employees')->insertGetId([
            'user_id' => $mgr2User->id, 'employee_number' => 'EMP-M2', 'full_name' => 'Manager Two',
            'official_email' => 'mgr2@example.com', 'department_id' => $deptId, 'designation_id' => $desigId, 'status' => 'active',
        ]);

        $emp1User = User::factory()->create(['email' => 'emp1@example.com', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $emp1User->assignRole($empRole);
        $emp1EmpId = DB::table('employees')->insertGetId([
            'user_id' => $emp1User->id, 'employee_number' => 'EMP-01', 'full_name' => 'Emp One',
            'official_email' => 'emp1@example.com', 'department_id' => $deptId, 'designation_id' => $desigId, 'status' => 'active',
        ]);

        $emp2User = User::factory()->create(['email' => 'emp2@example.com', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $emp2User->assignRole($empRole);
        $emp2EmpId = DB::table('employees')->insertGetId([
            'user_id' => $emp2User->id, 'employee_number' => 'EMP-02', 'full_name' => 'Emp Two',
            'official_email' => 'emp2@example.com', 'department_id' => $deptId, 'designation_id' => $desigId, 'status' => 'active',
        ]);

        foreach ([$mgr1EmpId, $mgr2EmpId, $emp1EmpId, $emp2EmpId] as $eid) {
            DB::table('employee_onboarding_records')->insert([
                'employee_id' => $eid, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $teamId = DB::table('teams')->insertGetId(['department_id' => $deptId, 'code' => 'T1', 'name' => 'Core Team']);
        DB::table('team_lead_assignments')->insert([
            'team_id' => $teamId, 'employee_id' => $mgr1EmpId, 'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDays(10),
        ]);
        foreach ([$emp1EmpId, $emp2EmpId] as $eid) {
            DB::table('team_members')->insert([
                'team_id' => $teamId, 'employee_id' => $eid, 'status' => 'active',
                'effective_from' => CarbonImmutable::now('UTC')->subDays(10),
            ]);
            DB::table('reporting_relationships')->insert([
                'employee_id' => $eid, 'reports_to_employee_id' => $mgr1EmpId,
                'relationship_type' => 'primary', 'status' => 'active',
                'effective_from' => CarbonImmutable::now('UTC')->subDays(10),
            ]);
        }

        return compact('mgr1User', 'mgr1EmpId', 'mgr2User', 'mgr2EmpId', 'emp1User', 'emp1EmpId', 'emp2User', 'emp2EmpId', 'teamId');
    }

    private function actAs(User $user, string $role): void
    {
        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($user, $role);
        Sanctum::actingAs($user->fresh(), [], 'web');
    }

    public function test_atomic_project_creation_auto_code_rollback_and_mass_assignment_protection(): void
    {
        $s = $this->seedActors();
        $starts = CarbonImmutable::now('UTC')->toDateString();
        $ends = CarbonImmutable::now('UTC')->addDays(30)->toDateString();

        // Mass-assignment of budget/revenue/status blocked (422)
        $this->actAs($s['mgr1User'], 'Manager');
        $this->postJson('/api/v1/projects', [
            'name' => 'Tamper', 'client_or_partner' => 'Acme', 'description' => 'Desc',
            'project_manager_employee_id' => $s['mgr1EmpId'], 'starts_on' => $starts, 'ends_on' => $ends,
            'approved_budget' => '99999.00',
        ])->assertStatus(422);

        // Atomic rollback if a member assignment fails midway
        $this->postJson('/api/v1/projects', [
            'name' => 'Rollback Project', 'client_or_partner' => 'Acme', 'description' => 'Desc',
            'project_manager_employee_id' => $s['mgr1EmpId'], 'starts_on' => $starts, 'ends_on' => $ends,
            'members' => [[
                'employee_id' => 999999, 'team_id' => $s['teamId'], 'project_role' => 'Lead',
                'effective_from_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:sP'),
            ]],
        ])->assertStatus(422);
        $this->assertSame(0, DB::table('projects')->where('name', 'Rollback Project')->count());

        // Auto-generated project_code & priority saved atomically with deliverables
        $res = $this->postJson('/api/v1/projects', [
            'name' => 'Auto Code Project', 'client_or_partner' => 'Acme', 'description' => 'Desc',
            'project_manager_employee_id' => $s['mgr1EmpId'], 'priority' => 'high',
            'starts_on' => $starts, 'ends_on' => $ends,
            'deliverables' => [[
                'title' => 'D1', 'due_on' => CarbonImmutable::now('UTC')->addDays(10)->toDateString(),
            ]],
        ])->assertStatus(201)->json('data');

        $this->assertStringStartsWith('PRJ-', (string) $res['project_code']);
        $this->assertSame('high', $res['priority']);
        $this->assertSame(1, DB::table('project_deliverables')->where('project_id', $res['id'])->count());

        // Cross-manager update blocked (403)
        $this->actAs($s['mgr2User'], 'Manager');
        $this->patchJson('/api/v1/projects/'.$res['id'], ['name' => 'Hijacked'])->assertStatus(403);

        // Employee cannot create projects (403)
        $this->actAs($s['emp1User'], 'Employee');
        $this->postJson('/api/v1/projects', [
            'name' => 'Unauthorized', 'client_or_partner' => 'Acme', 'description' => 'Desc',
            'project_manager_employee_id' => $s['mgr1EmpId'], 'starts_on' => $starts, 'ends_on' => $ends,
        ])->assertStatus(403);
    }

    public function test_allocation_capacity_leave_warning_deadline_hierarchy_reassign_and_kpis(): void
    {
        $s = $this->seedActors();
        $this->actAs($s['mgr1User'], 'Manager');
        $starts = CarbonImmutable::now('UTC')->toDateString();
        $ends = CarbonImmutable::now('UTC')->addDays(30)->toDateString();
        $eff = CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:sP');

        $p1 = $this->postJson('/api/v1/projects', [
            'name' => 'P1', 'client_or_partner' => 'C1', 'description' => 'D1',
            'project_manager_employee_id' => $s['mgr1EmpId'], 'starts_on' => $starts, 'ends_on' => $ends,
        ])->assertStatus(201)->json('data.id');

        $p2 = $this->postJson('/api/v1/projects', [
            'name' => 'P2', 'client_or_partner' => 'C2', 'description' => 'D2',
            'project_manager_employee_id' => $s['mgr1EmpId'], 'starts_on' => $starts, 'ends_on' => $ends,
        ])->assertStatus(201)->json('data.id');

        // Approved leave triggers leave_warning
        DB::table('leave_applications')->insert([
            'employee_id' => $s['emp1EmpId'], 'status' => 'approved',
            'starts_on' => CarbonImmutable::now('UTC')->addDays(5)->toDateString(),
            'ends_on' => CarbonImmutable::now('UTC')->addDays(6)->toDateString(),
        ]);

        $m1 = $this->postJson("/api/v1/projects/{$p1}/members", [
            'employee_id' => $s['emp1EmpId'], 'team_id' => $s['teamId'],
            'project_role' => 'Backend Dev', 'responsibilities' => 'API & DB',
            'allocation_percent' => 70, 'effective_from_utc' => $eff,
        ])->assertStatus(201)->json('data');
        $this->assertSame(70, (int) $m1['allocation_percent']);
        $this->assertSame('API & DB', $m1['responsibilities']);
        $this->assertNotEmpty($m1['leave_warning']);

        // Over-allocation (70 + 40 > 100) rejected with 422
        $this->postJson("/api/v1/projects/{$p2}/members", [
            'employee_id' => $s['emp1EmpId'], 'team_id' => $s['teamId'],
            'project_role' => 'Support', 'allocation_percent' => 40, 'effective_from_utc' => $eff,
        ])->assertStatus(422);

        // Assign emp2 to p1 as well
        $this->postJson("/api/v1/projects/{$p1}/members", [
            'employee_id' => $s['emp2EmpId'], 'team_id' => $s['teamId'],
            'project_role' => 'QA', 'allocation_percent' => 50, 'effective_from_utc' => $eff,
        ])->assertStatus(201);

        // Milestone & task deadline hierarchy: task due_on > milestone due_on rejected
        $ms = $this->postJson("/api/v1/projects/{$p1}/milestones", [
            'sequence_number' => 1, 'title' => 'M1',
            'due_on' => CarbonImmutable::now('UTC')->addDays(10)->toDateString(),
        ])->assertStatus(201)->json('data.id');

        $this->postJson("/api/v1/projects/{$p1}/tasks", [
            'title' => 'Late Task', 'milestone_id' => $ms, 'assigned_employee_id' => $s['emp1EmpId'],
            'assigned_team_id' => $s['teamId'],
            'due_on' => CarbonImmutable::now('UTC')->addDays(15)->toDateString(),
        ])->assertStatus(422);

        $taskId = $this->postJson("/api/v1/projects/{$p1}/tasks", [
            'title' => 'Valid Task', 'milestone_id' => $ms, 'assigned_employee_id' => $s['emp1EmpId'],
            'assigned_team_id' => $s['teamId'],
            'due_on' => CarbonImmutable::now('UTC')->addDays(8)->toDateString(),
        ])->assertStatus(201)->json('data.id');

        // Reassign requires reason; notifies both old and new assignees
        $this->postJson("/api/v1/projects/{$p1}/tasks/{$taskId}/reassign", [
            'employee_id' => $s['emp2EmpId'], 'team_id' => $s['teamId'],
        ])->assertStatus(422);

        $this->travel(2)->seconds();

        $this->postJson("/api/v1/projects/{$p1}/tasks/{$taskId}/reassign", [
            'employee_id' => $s['emp2EmpId'], 'team_id' => $s['teamId'], 'reason' => 'Rebalancing sprint load',
        ])->assertStatus(200);

        $this->assertTrue(DB::table('notifications')->where('notifiable_id', $s['emp1User']->id)->where('reference_id', $taskId)->where('data', 'like', '%project.task.reassigned%')->exists());
        $this->assertTrue(DB::table('notifications')->where('notifiable_id', $s['emp2User']->id)->where('reference_id', $taskId)->where('data', 'like', '%project.task.assigned%')->exists());

        // Project update records real before/after values in audit_logs
        $this->patchJson("/api/v1/projects/{$p1}", ['name' => 'P1 Renamed'])->assertStatus(200);
        $audit = DB::table('audit_logs')->where('action', 'projects.updated')->where('entity_id', $p1)->latest('id')->first();
        $this->assertSame('P1', json_decode((string) $audit->before_state, true)['name']);
        $this->assertSame('P1 Renamed', json_decode((string) $audit->after_state, true)['name']);

        // Project KPIs & Deliverables surface on Employee & Team dashboards
        $this->postJson("/api/v1/projects/{$p1}/kpis", [
            'name' => 'Defect Escape Rate', 'metric_unit' => 'count', 'target_value' => 10, 'actual_value' => 8,
        ])->assertStatus(201)->assertJsonPath('data.achievement_percent', 80);

        $delivId = $this->postJson("/api/v1/projects/{$p1}/deliverables", [
            'title' => 'Release Spec', 'owner_employee_id' => $s['emp1EmpId'],
            'due_on' => CarbonImmutable::now('UTC')->addDays(9)->toDateString(),
        ])->assertStatus(201)->json('data.id');

        // Employee cannot self-approve deliverable to completed (403)
        $this->actAs($s['emp1User'], 'Employee');
        $this->postJson("/api/v1/projects/{$p1}/deliverables/{$delivId}/status", ['status' => 'completed'])->assertStatus(403);
        $this->postJson("/api/v1/projects/{$p1}/deliverables/{$delivId}/status", ['status' => 'pending_review'])->assertStatus(200);

        $empDash = $this->getJson('/api/v1/project-dashboard/employee')->assertStatus(200)->json('data');
        $this->assertCount(1, $empDash['kpis']);
        $this->assertCount(1, $empDash['deliverables']);
        $this->assertSame('Release Spec', $empDash['deliverables'][0]['title']);

        $this->actAs($s['mgr1User'], 'Manager');
        $this->postJson("/api/v1/projects/{$p1}/deliverables/{$delivId}/status", ['status' => 'completed'])->assertStatus(200);
        $teamDash = $this->getJson('/api/v1/project-dashboard/team')->assertStatus(200)->json('data');
        $this->assertCount(1, $teamDash['project_kpis']);
        $this->assertCount(1, $teamDash['project_deliverables']);
    }
}
