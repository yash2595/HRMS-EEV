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

class OrientationVideoComplianceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createMinimalSchema();
    }

    private function createMinimalSchema(): void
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
            $table->string('status')->default('in_progress');
            $table->timestamps();
        });

        Schema::create('policy_documents', function (Blueprint $table): void {
            $table->id();
            $table->string('policy_type');
            $table->string('title');
            $table->string('version');
            $table->string('storage_disk')->nullable();
            $table->string('storage_key')->nullable();
            $table->string('sha256')->nullable();
            $table->boolean('is_mandatory')->default(true);
            $table->string('status')->default('published');
            $table->timestamp('effective_from_utc')->nullable();
            $table->timestamp('retired_at_utc')->nullable();
            $table->timestamp('published_at_utc')->nullable();
            $table->timestamps();
        });

        Schema::create('employee_policy_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('policy_document_id');
            $table->string('policy_type');
            $table->string('version');
            $table->timestamp('scrolled_to_end_at_utc')->nullable();
            $table->timestamp('accepted_at_utc')->nullable();
            $table->text('evidence_json')->nullable();
            $table->timestamps();
        });

        Schema::create('onboarding_orientation_configs', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('version')->unique();
            $table->string('provider');
            $table->string('storage_disk')->nullable();
            $table->string('storage_key')->nullable();
            $table->string('sha256')->nullable();
            $table->string('youtube_video_id')->nullable();
            $table->unsignedInteger('duration_seconds');
            $table->decimal('max_playback_rate', 4, 2)->default(1.50);
            $table->text('captions_json')->nullable();
            $table->boolean('requires_rewatch')->default(false);
            $table->string('status')->default('published');
            $table->unsignedBigInteger('uploaded_by_user_id')->nullable();
            $table->timestamp('published_at_utc')->nullable();
            $table->timestamp('retired_at_utc')->nullable();
            $table->timestamps();
        });

        Schema::create('employee_orientation_video_progress', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('content_version');
            $table->unsignedInteger('duration_seconds');
            $table->unsignedInteger('last_position_seconds')->default(0);
            $table->unsignedInteger('watched_seconds')->default(0);
            $table->char('playback_session_id', 36)->nullable();
            $table->char('last_event_id', 36)->nullable();
            $table->unsignedInteger('last_event_sequence')->default(0);
            $table->string('tracking_state')->default('server_tracked');
            $table->timestamp('last_watched_at_utc')->nullable();
            $table->timestamp('completed_at_utc')->nullable();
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

        $migration = require base_path('database/migrations/2026_12_09_130000_create_orientation_v2_tracking_tables.php');
        $migration->up();
    }

    private function seedRolesAndEmployee(): array
    {
        foreach (['Admin', 'HR', 'Manager', 'Team Leader', 'Employee'] as $roleName) {
            Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        }
        foreach (['employees.profile.view-own', 'employees.profile.manage-own', 'employees.provision', 'employees.onboarding.review'] as $permName) {
            Permission::firstOrCreate(['name' => $permName, 'guard_name' => 'web']);
        }
        Role::findByName('Employee', 'web')->givePermissionTo(['employees.profile.view-own', 'employees.profile.manage-own']);
        Role::findByName('HR', 'web')->givePermissionTo(['employees.provision', 'employees.onboarding.review']);

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $hr = User::factory()->create(['name' => 'HR Tester', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $hr->assignRole('HR');

        $manager = User::factory()->create(['name' => 'Manager Tester', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $manager->assignRole('Manager');

        $empUser = User::factory()->create(['name' => 'Orientation Tester', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $empUser->assignRole('Employee');

        $empId = DB::table('employees')->insertGetId([
            'user_id' => $empUser->id,
            'employee_number' => 'EEV-9001',
            'mobile_number' => '9999900099',
            'joining_date' => now()->toDateString(),
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $employee = Employee::query()->findOrFail($empId);

        $hrEmpId = DB::table('employees')->insertGetId([
            'user_id' => $hr->id,
            'employee_number' => 'EEV-HR01',
            'mobile_number' => '9999900098',
            'joining_date' => now()->toDateString(),
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('employee_onboarding_records')->insert([
            'employee_id' => $hrEmpId,
            'submission_version' => 1,
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('employee_onboarding_records')->insert([
            'employee_id' => $employee->id,
            'submission_version' => 1,
            'status' => 'in_progress',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('onboarding_orientation_configs')->insert([
            'title' => 'EEV Mandatory Orientation',
            'version' => 'orient-test-v1',
            'provider' => 'youtube',
            'youtube_video_id' => 'dQw4w9WgXcQ',
            'duration_seconds' => 4500,
            'max_playback_rate' => 1.5,
            'status' => 'published',
            'uploaded_by_user_id' => $hr->id,
            'published_at_utc' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $policyId = DB::table('policy_documents')->insertGetId([
            'policy_type' => 'nda',
            'title' => 'NDA',
            'version' => 'v1',
            'is_mandatory' => true,
            'status' => 'published',
            'effective_from_utc' => now()->subDay(),
            'retired_at_utc' => null,
            'published_at_utc' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('employee_policy_acceptances')->insert([
            'employee_id' => $employee->id,
            'policy_document_id' => $policyId,
            'policy_type' => 'nda',
            'version' => 'v1',
            'scrolled_to_end_at_utc' => now(),
            'accepted_at_utc' => now(),
            'evidence_json' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$hr, $manager, $empUser, $employee];
    }

    public function test_session_supersession_idempotent_seq_and_no_client_completion_rows_15_38_39(): void
    {
        [, , $empUser] = $this->seedRolesAndEmployee();
        $this->selectWorkspaceForTest($empUser, 'Employee');
        Sanctum::actingAs($empUser->fresh(), [], 'web');

        $s1 = $this->postJson('/api/v1/onboarding/orientation/sessions', ['device' => 'Tab 1']);
        $s1->assertCreated();
        $session1Id = $s1->json('data.session_id');

        $s2 = $this->postJson('/api/v1/onboarding/orientation/sessions', ['device' => 'Tab 2']);
        $s2->assertCreated();
        $session2Id = $s2->json('data.session_id');

        $hbOld = $this->postJson('/api/v1/onboarding/orientation/heartbeat', [
            'session_id' => $session1Id,
            'seq' => 1,
            'media_position' => 10,
            'playback_rate' => 1.0,
            'state' => 'playing',
            'visible' => true,
        ]);
        $hbOld->assertOk()->assertJsonPath('data.ack', false)->assertJsonPath('data.action', 'SUPERSEDED');

        $hbForge = $this->postJson('/api/v1/onboarding/orientation/heartbeat', [
            'session_id' => $session2Id,
            'seq' => 1,
            'media_position' => 10,
            'playback_rate' => 1.0,
            'state' => 'playing',
            'visible' => true,
            'completed' => true,
        ]);
        $hbForge->assertStatus(422);

        $hb1 = $this->postJson('/api/v1/onboarding/orientation/heartbeat', [
            'session_id' => $session2Id,
            'seq' => 1,
            'media_position' => 10,
            'playback_rate' => 1.0,
            'state' => 'playing',
            'visible' => true,
        ]);
        $hb1->assertOk()->assertJsonPath('data.ack', true);

        $hbReplay = $this->postJson('/api/v1/onboarding/orientation/heartbeat', [
            'session_id' => $session2Id,
            'seq' => 1,
            'media_position' => 10,
            'playback_rate' => 1.0,
            'state' => 'playing',
            'visible' => true,
        ]);
        $hbReplay->assertOk()->assertJsonPath('data.idempotent', true);
    }

    public function test_captions_and_manager_forbidden_row_17_26(): void
    {
        [, $manager, $empUser, $employee] = $this->seedRolesAndEmployee();

        $this->selectWorkspaceForTest($empUser, 'Employee');
        Sanctum::actingAs($empUser->fresh(), [], 'web');
        $vtt = $this->get('/api/v1/onboarding/orientation/captions/en');
        $vtt->assertOk();
        $this->assertStringContainsString('WEBVTT', $vtt->getContent());

        $this->selectWorkspaceForTest($manager, 'Manager');
        Sanctum::actingAs($manager->fresh(), [], 'web');
        $this->postJson("/api/v1/onboarding/orientation/employees/{$employee->id}/override", [
            'reason' => 'Manager trying to override accessibility.',
        ])->assertStatus(403);
    }

    public function test_hr_override_and_compliance_report_row_26(): void
    {
        [$hr, , $empUser, $employee] = $this->seedRolesAndEmployee();

        $this->selectWorkspaceForTest($hr, 'HR');
        Sanctum::actingAs($hr->fresh(), [], 'web');
        $this->postJson("/api/v1/onboarding/orientation/employees/{$employee->id}/override", [
            'reason' => 'Screen-reader accessibility accommodation verified by HR.',
            'accessibility_accommodation' => true,
        ])->assertCreated()->assertJsonPath('data.is_override', true);

        $this->getJson('/api/v1/onboarding/orientation/compliance')
            ->assertOk()
            ->assertJsonPath('data.employees.0.full_name', 'Orientation Tester')
            ->assertJsonPath('data.employees.0.official_email', $empUser->email)
            ->assertJsonPath('data.employees.0.status', 'COMPLETED')
            ->assertJsonPath('data.employees.0.is_override', true);
    }

    public function test_compliance_report_rejects_unauthorized_employee(): void
    {
        [, , $empUser] = $this->seedRolesAndEmployee();

        $this->selectWorkspaceForTest($empUser, 'Employee');
        Sanctum::actingAs($empUser->fresh(), [], 'web');
        $this->getJson('/api/v1/onboarding/orientation/compliance')->assertStatus(403);
    }
}
