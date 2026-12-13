<?php

namespace Tests\Feature\Concerns;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Shared fixtures for the idle-exception tests and the G2 live scratch
 * seeder: minimal SQLite schema (incl. the two idle tables), user/employee
 * makers, team seeding, and the 600s-idle day (session 09:00–10:00 UTC,
 * active 120s + idle 600s + active 2880s, no backfill).
 */
trait IdleExceptionFixtures
{
    private function makeEmployeeUser(string $roleName, array $permissions, string $email, string $employeeNumber): array
    {
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $role = Role::findOrCreate($roleName, 'web');
        $role->syncPermissions($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create([
            'email' => $email,
            'account_status' => 'active',
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        $employeeId = (int) DB::table('employees')->insertGetId([
            'user_id' => $user->id,
            'employee_number' => $employeeNumber,
            'status' => 'active',
            'designation_id' => null,
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $employeeId, 'status' => 'approved']);

        return ['user' => $user, 'employee_id' => $employeeId];
    }

    private function authenticate(User $user, string $roleName): void
    {
        // Forget guards so a second authenticate() in the same test really
        // switches identity (same pattern as AdminConfigurationTest).
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($user, $roleName);
        Sanctum::actingAs($user->fresh(), [], 'web');
    }

    private function seedTeam(int $employeeId, int $leaderEmployeeId, int $assignedByUserId): int
    {
        $deptId = (int) DB::table('departments')->insertGetId(['code' => 'TRK-TEAM-DEPT', 'name' => 'Tracking team dept']);
        $officeId = (int) DB::table('offices')->insertGetId(['code' => 'TRK-OFF', 'name' => 'Tracking test office', 'latitude' => 19.076, 'longitude' => 72.8777, 'geofence_radius_meters' => 500]);
        $teamId = (int) DB::table('teams')->insertGetId([
            'department_id' => $deptId, 'office_id' => $officeId, 'code' => 'TRK-TEAM', 'name' => 'Tracking test team', 'status' => 'active',
        ]);
        $now = CarbonImmutable::now('UTC')->subDay()->format('Y-m-d H:i:s');
        foreach ([$employeeId, $leaderEmployeeId] as $memberId) {
            DB::table('team_members')->insert([
                'employee_id' => $memberId, 'team_id' => $teamId, 'membership_type' => 'primary',
                'status' => 'active', 'effective_from' => $now, 'effective_to' => null,
            ]);
        }
        DB::table('team_lead_assignments')->insert([
            'team_id' => $teamId, 'employee_id' => $leaderEmployeeId, 'assigned_by_user_id' => $assignedByUserId,
            'status' => 'active', 'effective_from' => $now, 'effective_to' => null,
        ]);

        return $teamId;
    }

    private function seedIdleDay(int $employeeId, string $date): array
    {
        $dayId = (int) DB::table('attendance_days')->insertGetId([
            'employee_id' => $employeeId, 'shift_id' => null, 'office_id' => null,
            'work_date' => $date, 'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
        $sessionId = (int) DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $employeeId, 'session_number' => 1,
            'check_in_at_utc' => $date.' 09:00:00', 'check_out_at_utc' => $date.' 10:00:00',
            'check_in_source' => 'manual_entry', 'check_out_source' => 'manual_entry',
            'work_mode' => 'office', 'office_id' => null, 'status' => 'active',
        ]);
        $modeId = (int) DB::table('attendance_work_mode_intervals')->insertGetId([
            'attendance_day_id' => $dayId, 'attendance_session_id' => $sessionId, 'employee_id' => $employeeId,
            'started_by_user_id' => 1, 'mode' => 'SYSTEM_WORK', 'non_system_category' => null,
            'description' => null, 'started_at_utc' => $date.' 09:00:00', 'ended_at_utc' => $date.' 10:00:00',
            'ended_by_user_id' => null, 'ended_reason' => 'session_ended',
        ]);
        $activeId = $this->seedIdleInterval($employeeId, $sessionId, $dayId, $modeId, 'system_active', $date.' 09:00:00', $date.' 09:02:00');
        $idleId = $this->seedIdleInterval($employeeId, $sessionId, $dayId, $modeId, 'system_idle', $date.' 09:02:00', $date.' 09:12:00');
        $this->seedIdleInterval($employeeId, $sessionId, $dayId, $modeId, 'system_active', $date.' 09:12:00', $date.' 10:00:00');

        return ['day_id' => $dayId, 'session_id' => $sessionId, 'idle_interval_id' => $idleId, 'active_interval_id' => $activeId];
    }

    private function seedIdleInterval(int $employeeId, int $sessionId, int $dayId, int $modeId, string $state, string $start, string $end): int
    {
        $intervalId = (int) DB::table('desktop_activity_intervals')->insertGetId([
            'desktop_device_id' => 1, 'employee_id' => $employeeId, 'attendance_session_id' => $sessionId,
            'attendance_day_id' => $dayId, 'work_mode_interval_id' => $modeId,
            'offline_lease_id' => (string) Str::uuid(), 'client_event_uuid' => (string) Str::uuid(),
            'activity_state' => $state, 'connectivity_state' => 'connected',
            'client_end_reason' => null, 'started_at_utc' => $start, 'ended_at_utc' => $end,
            'payload_hash' => hash('sha256', $start.$end.$state), 'received_at_utc' => $end,
        ]);
        DB::table('attendance_policy_decisions')->insert([
            'employee_id' => $employeeId, 'attendance_session_id' => $sessionId,
            'desktop_activity_interval_id' => $intervalId, 'decision_source' => 'test',
            'allowed' => true, 'window_type' => 'in_hours', 'location_status' => 'verified',
            'countable' => true, 'count_reason' => null, 'approval_ref' => null,
            'required_action' => null, 'flags' => null, 'policy_version' => 'test',
            'overtime_status' => null, 'overtime_auto_approved_minutes' => 0,
            'overtime_pending_minutes' => 0, 'evaluated_at_utc' => $end,
        ]);

        return $intervalId;
    }

    private function seedActivityInterval(int $employeeId, int $sessionId, int $dayId, int $modeId, string $state, string $start, string $end, ?string $endReason = null): void
    {
        $intervalId = (int) DB::table('desktop_activity_intervals')->insertGetId([
            'desktop_device_id' => 1, 'employee_id' => $employeeId, 'attendance_session_id' => $sessionId,
            'attendance_day_id' => $dayId, 'work_mode_interval_id' => $modeId,
            'offline_lease_id' => (string) Str::uuid(), 'client_event_uuid' => (string) Str::uuid(),
            'activity_state' => $state, 'connectivity_state' => 'connected',
            'client_end_reason' => $endReason, 'started_at_utc' => $start, 'ended_at_utc' => $end,
            'payload_hash' => hash('sha256', $start.$end.$state), 'received_at_utc' => $end,
        ]);
        DB::table('attendance_policy_decisions')->insert([
            'employee_id' => $employeeId, 'attendance_session_id' => $sessionId,
            'desktop_activity_interval_id' => $intervalId, 'decision_source' => 'test',
            'allowed' => true, 'window_type' => 'in_hours', 'location_status' => 'verified',
            'countable' => true, 'count_reason' => null, 'approval_ref' => null,
            'required_action' => null, 'flags' => null, 'policy_version' => 'test',
            'overtime_status' => null, 'overtime_auto_approved_minutes' => 0,
            'overtime_pending_minutes' => 0, 'evaluated_at_utc' => $end,
        ]);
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
            $table->unsignedBigInteger('designation_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('employee_number')->unique();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('employment_ended_at')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_onboarding_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('pending');
            $table->timestamps();
        });
        Schema::create('system_access_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->string('session_fingerprint')->nullable();
            $table->string('web_session_id')->nullable();
            $table->timestamp('logged_in_at_utc')->nullable();
            $table->timestamp('logged_out_at_utc')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('departments', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('designations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('department_id');
            $table->string('code');
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('offices', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->integer('geofence_radius_meters')->nullable();
            $table->timestamps();
        });
        Schema::create('teams', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('department_id');
            $table->unsignedBigInteger('office_id');
            $table->string('code')->unique();
            $table->string('name');
            $table->string('status')->default('active');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('team_members', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('team_id');
            $table->string('membership_type')->default('primary');
            $table->string('status')->default('active');
            $table->dateTime('effective_from');
            $table->dateTime('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('team_lead_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('assigned_by_user_id');
            $table->string('status')->default('active');
            $table->dateTime('effective_from');
            $table->dateTime('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('shifts', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->integer('version')->default(1);
            $table->string('name')->nullable();
            $table->string('start_time')->nullable();
            $table->string('end_time')->nullable();
            $table->integer('break_duration_minutes')->default(0);
            $table->integer('arrival_grace_minutes')->default(0);
            $table->integer('departure_grace_minutes')->default(0);
            $table->timestamps();
        });
        Schema::create('employee_shift_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('schedule_id')->nullable();
            $table->string('status')->default('active');
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('system_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('setting_key')->unique();
            $table->string('category')->nullable();
            $table->text('setting_value')->nullable();
            $table->string('external_secret_reference')->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_role')->nullable();
            $table->string('action');
            $table->string('entity_type')->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->text('before_state')->nullable();
            $table->text('after_state')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('occurred_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('attendance_days', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->date('work_date');
            $table->string('work_timezone', 64);
            $table->string('status')->default('open');
            $table->timestamps();
        });
        Schema::create('attendance_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedSmallInteger('session_number');
            $table->dateTime('check_in_at_utc', 6)->nullable();
            $table->string('check_in_source')->nullable();
            $table->unsignedBigInteger('check_in_punch_id')->nullable();
            $table->dateTime('check_out_at_utc', 6)->nullable();
            $table->string('check_out_source')->nullable();
            $table->unsignedBigInteger('check_out_punch_id')->nullable();
            $table->string('work_mode')->default('office');
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('attendance_break_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('started_by_user_id');
            $table->unsignedBigInteger('ended_by_user_id')->nullable();
            $table->string('break_type')->default('scheduled');
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6)->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('attendance_work_mode_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('started_by_user_id');
            $table->string('mode');
            $table->string('non_system_category')->nullable();
            $table->text('description')->nullable();
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6)->nullable();
            $table->unsignedBigInteger('ended_by_user_id')->nullable();
            $table->string('ended_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('desktop_activity_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('desktop_device_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('work_mode_interval_id');
            $table->string('offline_lease_id');
            $table->string('client_event_uuid');
            $table->string('activity_state');
            $table->string('connectivity_state')->default('unknown');
            $table->string('client_end_reason', 64)->nullable();
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6);
            $table->string('payload_hash', 64);
            $table->dateTime('received_at_utc', 6);
        });
        Schema::create('attendance_policy_decisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_session_id')->nullable();
            $table->unsignedBigInteger('desktop_activity_interval_id')->nullable();
            $table->string('decision_source', 32);
            $table->boolean('allowed');
            $table->string('window_type', 32);
            $table->string('location_status', 48);
            $table->boolean('countable');
            $table->string('count_reason', 64)->nullable();
            $table->string('approval_ref', 128)->nullable();
            $table->string('required_action', 64)->nullable();
            $table->json('flags')->nullable();
            $table->string('policy_version', 64);
            $table->string('overtime_status', 24)->nullable();
            $table->unsignedInteger('overtime_auto_approved_minutes')->default(0);
            $table->unsignedInteger('overtime_pending_minutes')->default(0);
            $table->dateTime('evaluated_at_utc', 6);
            $table->timestamps();
        });
        Schema::create('overtime_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id')->nullable();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->string('status')->default('requested');
            $table->integer('approved_minutes')->nullable();
            $table->integer('requested_minutes')->nullable();
            $table->timestamps();
        });
        Schema::create('attendance_work_summaries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('pending');
            $table->timestamps();
        });
        Schema::create('desktop_devices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('registered_by_user_id');
            $table->string('client_device_uuid');
            $table->string('device_name', 120);
            $table->string('platform');
            $table->string('app_version', 32)->nullable();
            $table->string('status')->default('pending');
            $table->dateTime('last_heartbeat_at_utc', 6)->nullable();
            $table->string('last_activity_state')->nullable();
            $table->string('last_work_state')->nullable();
            $table->dateTime('enrolled_at_utc', 6)->nullable();
            $table->timestamps();
        });

        Schema::create('idle_exceptions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_day_id')->nullable();
            $table->unsignedBigInteger('attendance_session_id')->nullable();
            $table->unsignedBigInteger('desktop_activity_interval_id')->nullable();
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6);
            $table->text('reason');
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('requested_by_user_id');
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->text('decision_reason')->nullable();
            $table->dateTime('decided_at_utc', 6)->nullable();
            $table->timestamps();
        });
        Schema::create('idle_session_exclusions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('idle_exception_id')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_day_id')->nullable();
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6);
            $table->unsignedBigInteger('approved_by_user_id');
            $table->text('reason');
            $table->unsignedBigInteger('revoked_by_user_id')->nullable();
            $table->text('revoke_reason')->nullable();
            $table->dateTime('revoked_at_utc', 6)->nullable();
            $table->timestamps();
        });
    }
}
