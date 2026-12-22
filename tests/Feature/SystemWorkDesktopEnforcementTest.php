<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SystemWorkDesktopEnforcementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
        // Pairing is fail-closed even when a legacy rollout flag is disabled.
        config()->set('desktop.require_pairing_for_clock_in', true);
        config()->set('desktop.pairing_enforced_after_utc', '2020-01-01T00:00:00Z');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        \Carbon\Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_review_required_day_keeps_an_active_system_work_session_eligible(): void
    {
        $user = User::factory()->create(['email' => 'review-worker@example.com']);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $user->id, 'employee_number' => 'EMP-REVIEW',
            'full_name' => 'Review Worker', 'official_email' => 'review-worker@example.com',
            'status' => 'active',
        ]);
        $now = CarbonImmutable::now('UTC');
        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $employeeId, 'work_date' => $now->setTimezone('Asia/Kolkata')->toDateString(),
            'work_timezone' => 'Asia/Kolkata', 'status' => 'review_required',
        ]);
        $sessionId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $employeeId,
            'check_in_at_utc' => $now->subMinute()->format('Y-m-d H:i:s.u'),
            'work_mode' => 'office', 'status' => 'active',
        ]);
        DB::table('attendance_work_mode_intervals')->insert([
            'employee_id' => $employeeId, 'attendance_day_id' => $dayId,
            'attendance_session_id' => $sessionId, 'mode' => 'SYSTEM_WORK',
            'started_at_utc' => $now->subMinute()->format('Y-m-d H:i:s.u'),
        ]);

        $method = new \ReflectionMethod(\App\Services\Desktop\DesktopDeviceService::class, 'currentWorkContext');
        $employee = \App\Models\Employee::findOrFail($employeeId);
        $service = app(\App\Services\Desktop\DesktopDeviceService::class);
        $this->assertSame('system_work', $method->invoke($service, $employee, $now)['work_state']);

        DB::table('attendance_days')->where('id', $dayId)->update(['status' => 'finalized']);
        $this->assertSame('unknown', $method->invoke($service, $employee, $now)['work_state']);
    }

    public function test_unpaired_legacy_and_pre_cutoff_sessions_are_unchanged_by_heartbeat_loss_job(): void
    {
        $user = User::factory()->create([
            'email' => 'legacy-worker@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $user->id, 'employee_number' => 'EMP-LEGACY', 'full_name' => 'Legacy Worker',
            'official_email' => 'legacy-worker@example.com', 'status' => 'active',
        ]);
        $now = CarbonImmutable::now('UTC');
        $cutoff = $now->subMinutes(20);
        config()->set('desktop.pairing_enforced_after_utc', $cutoff->format('Y-m-d\\TH:i:s\\Z'));

        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $employeeId, 'work_date' => $now->toDateString(),
            'work_timezone' => 'Asia/Kolkata', 'status' => 'present',
        ]);
        $legacyId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $employeeId,
            'check_in_at_utc' => $now->subMinutes(5)->format('Y-m-d H:i:s.u'),
            'check_in_source' => 'manual_entry', 'work_mode' => 'office', 'status' => 'active',
        ]);
        $oldDeviceId = DB::table('desktop_devices')->insertGetId([
            'employee_id' => $employeeId, 'device_name' => 'Old paired device', 'status' => 'active',
            'credential_expires_at_utc' => $now->addDays(2)->format('Y-m-d H:i:s.u'),
            'last_heartbeat_at_utc' => $now->subHours(2)->format('Y-m-d H:i:s.u'),
        ]);
        $preCutoffId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $employeeId, 'desktop_device_id' => $oldDeviceId,
            'session_number' => 2, 'check_in_at_utc' => $cutoff->subMinute()->format('Y-m-d H:i:s.u'),
            'check_in_source' => 'manual_entry', 'work_mode' => 'office', 'status' => 'active',
        ]);
        foreach ([$legacyId, $preCutoffId] as $sessionId) {
            DB::table('attendance_work_mode_intervals')->insert([
                'employee_id' => $employeeId, 'attendance_day_id' => $dayId,
                'attendance_session_id' => $sessionId, 'mode' => 'SYSTEM_WORK',
                'started_at_utc' => $now->subMinutes(4)->format('Y-m-d H:i:s.u'),
            ]);
        }

        $beforeSessions = DB::table('attendance_sessions')->orderBy('id')->get()->toArray();
        $beforeIntervals = DB::table('attendance_work_mode_intervals')->orderBy('id')->get()->toArray();
        $beforeReconciliationCount = DB::table('attendance_reconciliations')->count();
        $this->assertSame(0, app(\App\Services\Attendance\WorkModeService::class)->closeAllStaleSystemWorkOnHeartbeatLoss());
        $this->assertEquals($beforeSessions, DB::table('attendance_sessions')->orderBy('id')->get()->toArray());
        $this->assertEquals($beforeIntervals, DB::table('attendance_work_mode_intervals')->orderBy('id')->get()->toArray());
        $this->assertSame($beforeReconciliationCount, DB::table('attendance_reconciliations')->count());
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
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('employee_number')->unique();
            $table->string('full_name');
            $table->string('official_email')->unique();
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
        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->morphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('system_access_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->string('session_fingerprint')->nullable();
            $table->char('browser_fingerprint_hash', 64)->nullable();
            $table->string('web_session_id')->nullable();
            $table->timestamp('logged_in_at_utc')->nullable();
            $table->timestamp('logged_out_at_utc')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('approved_work_locations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('location_type')->default('remote');
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->unsignedInteger('geofence_radius_meters')->default(500);
            $table->string('status')->default('approved');
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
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
            $table->string('status')->default('approved');
            $table->date('duty_date')->nullable();
            $table->string('work_timezone', 64)->nullable();
            $table->timestamp('starts_at_utc')->nullable();
            $table->timestamp('ends_at_utc')->nullable();
            $table->timestamp('decided_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('official_duty_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('official_duty_request_id');
            $table->unsignedBigInteger('employee_id');
            $table->timestamp('starts_at_utc');
            $table->timestamp('ends_at_utc');
            $table->timestamps();
        });
        Schema::create('employee_shift_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->string('status')->default('active');
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_task_time_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('project_task_id')->nullable();
            $table->unsignedBigInteger('project_task_assignment_id')->nullable();
            $table->unsignedBigInteger('attendance_day_id')->nullable();
            $table->unsignedBigInteger('attendance_session_id')->nullable();
            $table->unsignedBigInteger('official_duty_request_id')->nullable();
            $table->unsignedBigInteger('system_access_session_id')->nullable();
            $table->unsignedBigInteger('desktop_device_id')->nullable();
            $table->unsignedBigInteger('started_by_user_id')->nullable();
            $table->unsignedBigInteger('ended_by_user_id')->nullable();
            $table->string('source')->default('browser');
            $table->timestamp('started_at_utc')->nullable();
            $table->timestamp('ended_at_utc')->nullable();
            $table->string('end_reason')->nullable();
            $table->string('close_reason')->nullable();
            $table->string('started_event_id')->nullable();
            $table->string('started_event_hash')->nullable();
            $table->string('ended_event_id')->nullable();
            $table->string('ended_event_hash')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_work_schedules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('work_schedule_id')->nullable();
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->string('status')->default('active');
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_office_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('holidays', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('scope_office_id')->nullable();
            $table->date('holiday_date');
            $table->string('status')->default('active');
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
        Schema::create('attendance_days', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->date('work_date');
            $table->string('work_timezone')->default('Asia/Kolkata');
            $table->string('status')->default('open');
            $table->timestamps();
        });
        Schema::create('attendance_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('desktop_device_id')->nullable();
            $table->unsignedInteger('session_number')->default(1);
            $table->timestamp('check_in_at_utc')->nullable();
            $table->timestamp('check_out_at_utc')->nullable();
            $table->string('check_in_source')->default('manual_entry');
            $table->string('check_out_source')->nullable();
            $table->string('check_out_reason')->nullable();
            $table->unsignedBigInteger('check_in_punch_id')->nullable();
            $table->unsignedBigInteger('check_out_punch_id')->nullable();
            $table->string('work_mode')->default('remote');
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('legacy_attendance_session_flags', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_session_id')->unique();
            $table->unsignedBigInteger('employee_id');
            $table->dateTime('check_in_at_utc');
            $table->string('work_mode', 32);
            $table->string('reason', 64)->default('no paired device');
            $table->dateTime('flagged_at_utc');
        });
        Schema::create('reporting_relationships', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('reports_to_employee_id');
            $table->string('relationship_type');
            $table->string('status')->default('active');
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('biometric_attendance_punches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->timestamp('occurred_at_utc');
            $table->timestamps();
        });
        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_manager_employee_id')->nullable();
            $table->string('project_code')->nullable();
            $table->string('name')->default('Test Project');
            $table->timestamps();
        });
        Schema::create('project_tasks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->string('task_code')->nullable();
            $table->string('title')->default('Test Task');
            $table->unsignedBigInteger('assigned_employee_id')->nullable();
            $table->unsignedBigInteger('assigned_by_user_id')->nullable();
            $table->timestamps();
        });
        Schema::create('project_task_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_task_id');
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('assigned_by_user_id')->nullable();
            $table->dateTime('effective_from_utc')->nullable();
            $table->dateTime('effective_to_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('project_members', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('status')->default('active');
            $table->dateTime('effective_from_utc')->nullable();
            $table->dateTime('effective_to_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('daily_tcr_reports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('submitted_by_user_id')->nullable();
            $table->date('work_date');
            $table->string('work_timezone', 64)->default('Asia/Kolkata');
            $table->unsignedInteger('version')->default(1);
            $table->string('status')->default('submitted');
            $table->dateTime('submitted_at_utc')->nullable();
            $table->dateTime('approved_at_utc')->nullable();
            $table->unsignedBigInteger('supersedes_report_id')->nullable();
            $table->text('revision_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('tcr_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('daily_tcr_report_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('project_task_id')->nullable();
            $table->unsignedBigInteger('allocated_by_user_id')->nullable();
            $table->unsignedSmallInteger('entry_number')->default(1);
            $table->string('work_description', 1000)->default('');
            $table->text('work_completed')->nullable();
            $table->dateTime('started_at_utc')->nullable();
            $table->unsignedInteger('duration_minutes')->default(480);
            $table->string('additional_allocation', 190)->nullable();
            $table->text('remarks')->nullable();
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
            $table->string('system_status', 32)->nullable();
            $table->json('context_flags')->nullable();
            $table->string('final_status', 32)->nullable();
            $table->text('final_reason')->nullable();
            $table->unsignedBigInteger('finalized_by_user_id')->nullable();
            $table->dateTime('finalized_at_utc')->nullable();
            $table->unsignedBigInteger('locked_by_user_id')->nullable();
            $table->dateTime('locked_at_utc')->nullable();
            $table->unsignedSmallInteger('decision_version')->default(0);
            $table->unsignedInteger('rules_version')->default(1);
            $table->timestamp('reconciled_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('attendance_reconciliation_rule_sets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedSmallInteger('version')->unique();
            $table->json('rules');
            $table->unsignedSmallInteger('tcr_late_grace_minutes')->default(30);
            $table->string('status')->default('draft');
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
        Schema::create('attendance_location_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('system_access_session_id')->nullable();
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('approved_work_location_id')->nullable();
            $table->string('event_type')->default('attendance_checkin');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('accuracy_meters', 8, 2)->nullable();
            $table->string('verification_status')->default('verified');
            $table->json('metadata')->nullable();
            $table->timestamp('captured_at_utc')->nullable();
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
            $table->unsignedBigInteger('started_by_user_id')->nullable();
            $table->string('mode');
            $table->string('non_system_category')->nullable();
            $table->string('description', 500)->nullable();
            $table->timestamp('started_at_utc');
            $table->timestamp('ended_at_utc')->nullable();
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
            $table->string('client_end_reason')->nullable();
            $table->boolean('reclassified_from_active')->default(false);
            $table->dateTime('reclassified_at_utc', 6)->nullable();
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6);
            $table->string('payload_hash');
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
            $table->timestamp('created_at', 6)->nullable();
        });
        Schema::create('attendance_work_summaries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('draft');
            $table->timestamps();
        });
        // Needed by the submitted-TCR clock-out fallback (2026-12-14):
        // mirrors the real migration's columns incl. submission stamps.
        Schema::create('attendance_session_work_summaries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_session_id')->unique();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('draft');
            $table->unsignedInteger('version')->default(1);
            $table->text('completed_work')->nullable();
            $table->text('pending_work')->nullable();
            $table->text('progress_outcome')->nullable();
            $table->text('challenges')->nullable();
            $table->text('remarks')->nullable();
            $table->unsignedSmallInteger('regular_minutes')->default(0);
            $table->unsignedSmallInteger('after_hours_minutes')->default(0);
            $table->unsignedBigInteger('submitted_by_user_id')->nullable();
            $table->dateTime('submitted_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('desktop_devices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('registered_by_user_id')->nullable();
            $table->string('client_device_uuid')->nullable();
            $table->string('device_name')->default('Win Desktop');
            $table->string('platform')->default('windows');
            $table->string('app_version')->nullable();
            $table->string('enrollment_token_hash')->nullable();
            $table->timestamp('enrollment_expires_at_utc')->nullable();
            $table->timestamp('enrolled_at_utc')->nullable();
            $table->unsignedBigInteger('access_token_id')->nullable();
            $table->timestamp('credential_expires_at_utc')->nullable();
            $table->timestamp('credential_rotated_at_utc')->nullable();
            $table->timestamp('revoked_at_utc')->nullable();
            $table->unsignedBigInteger('revoked_by_user_id')->nullable();
            $table->string('revocation_reason')->nullable();
            $table->timestamp('last_heartbeat_at_utc')->nullable();
            $table->string('last_activity_state')->default('unknown');
            $table->string('last_work_state')->default('unknown');
            $table->string('offline_lease_id')->nullable();
            $table->timestamp('offline_lease_from_utc')->nullable();
            $table->timestamp('offline_lease_until_utc')->nullable();
            $table->unsignedBigInteger('offline_attendance_session_id')->nullable();
            $table->unsignedBigInteger('offline_attendance_day_id')->nullable();
            $table->unsignedBigInteger('offline_work_mode_interval_id')->nullable();
            $table->unsignedBigInteger('active_employee_id')->nullable();
            $table->string('active_client_device_uuid')->nullable();
            $table->char('last_confirmed_browser_fingerprint_hash', 64)->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('desktop_clock_in_exemptions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('requested_by_user_id');
            $table->text('reason');
            $table->dateTime('valid_from_utc');
            $table->dateTime('valid_to_utc');
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('approved_by_user_id')->nullable();
            $table->text('decision_reason')->nullable();
            $table->dateTime('decided_at_utc')->nullable();
            $table->dateTime('revoked_at_utc')->nullable();
            $table->unsignedBigInteger('revoked_by_user_id')->nullable();
            $table->timestamps();
        });
        Schema::create('desktop_clock_in_exemption_audit', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('exemption_id');
            $table->unsignedBigInteger('actor_user_id');
            $table->string('actor_role', 64);
            $table->string('action', 32);
            $table->json('old_value')->nullable();
            $table->json('new_value')->nullable();
            $table->text('reason');
            $table->string('ip_address', 45)->nullable();
            $table->dateTime('occurred_at_utc');
        });
        Schema::create('desktop_session_handoffs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('desktop_device_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('system_access_session_id')->nullable();
            $table->string('status')->default('consumed');
            $table->timestamp('expires_at_utc')->nullable();
            $table->timestamp('consumed_at_utc')->nullable();
            $table->timestamp('revoked_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity');
        });
        Schema::create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        // DesktopSessionHandoffService uses Cache::store('database') locks;
        // without this table heartbeat/handoff requests 500 (BUG-07 test).
        // Column types mirror the real migration
        // (0001_01_01_000001_create_cache_table.php): bigInteger + index.
        Schema::create('cache_locks', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->bigInteger('expiration')->index();
        });
        Schema::create('system_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('setting_key')->unique();
            $table->text('setting_value')->nullable();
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

    public function test_pairing_guard_cannot_be_disabled_by_rollout_flag_or_missing_cutoff(): void
    {
        config()->set('desktop.require_pairing_for_clock_in', false);
        config()->set('desktop.pairing_enforced_after_utc', null);

        $this->assertTrue(app(\App\Services\Desktop\DesktopSessionHandoffService::class)
            ->pairingRequiredForClockIn(new User));
    }

    public function test_only_a_current_hr_approved_desktop_exemption_bypasses_pairing(): void
    {
        $user = User::factory()->create([
            'email' => 'exempt-worker@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $user->id, 'employee_number' => 'EMP-EXEMPT', 'full_name' => 'Exempt Worker',
            'official_email' => 'exempt-worker@example.com', 'status' => 'active',
        ]);
        $reviewer = User::factory()->create([
            'email' => 'hr-exemption@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $now = CarbonImmutable::now('UTC');
        $exemptionId = DB::table('desktop_clock_in_exemptions')->insertGetId([
            'employee_id' => $employeeId, 'requested_by_user_id' => $user->id,
            'reason' => 'Approved work location exception.', 'valid_from_utc' => $now->subMinute(),
            'valid_to_utc' => $now->addHour(), 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $handoffs = app(\App\Services\Desktop\DesktopSessionHandoffService::class);
        $request = \Illuminate\Http\Request::create('/api/v1/attendance/work-sessions', 'POST');

        try {
            $handoffs->assertWorkStartAllowed($user, $request, 'test_pending_exemption');
            $this->fail('A pending exemption must not bypass desktop pairing.');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $exception) {
            $this->assertSame(409, $exception->getResponse()->getStatusCode());
            $payload = json_decode($exception->getResponse()->getContent(), true);
            $this->assertSame('DESKTOP_NOT_PAIRED', $payload['error_code']);
        }

        DB::table('desktop_clock_in_exemptions')->where('id', $exemptionId)->update([
            'status' => 'approved', 'approved_by_user_id' => $reviewer->id,
            'decided_at_utc' => $now, 'updated_at' => $now,
        ]);
        $result = $handoffs->assertWorkStartAllowed($user, $request, 'test_approved_exemption');
        $this->assertNull($result['device_id']);
        $this->assertSame($exemptionId, $result['exemption_id']);
        $this->assertSame(1, DB::table('desktop_clock_in_exemption_audit')->where('action', 'used')->count());
        $this->assertSame(0, DB::table('attendance_sessions')->count());

        DB::table('desktop_clock_in_exemptions')->where('id', $exemptionId)->update([
            'status' => 'revoked', 'revoked_at_utc' => $now, 'revoked_by_user_id' => $reviewer->id,
        ]);
        try {
            $handoffs->assertWorkStartAllowed($user, $request, 'test_revoked_exemption');
            $this->fail('A revoked exemption must not bypass desktop pairing.');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $exception) {
            $this->assertSame(409, $exception->getResponse()->getStatusCode());
            $payload = json_decode($exception->getResponse()->getContent(), true);
            $this->assertSame('DESKTOP_NOT_PAIRED', $payload['error_code']);
        }
    }

    public function test_employee_can_request_and_hr_can_approve_desktop_pairing_exemption(): void
    {
        $employeeRole = Role::findOrCreate('Employee', 'web');
        $hrRole = Role::findOrCreate('HR', 'web');
        $employee = User::factory()->create([
            'email' => 'exemption-requester@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $employee->assignRole($employeeRole);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $employee->id, 'employee_number' => 'EMP-EXEMPT-API', 'full_name' => 'Exemption Requester',
            'official_email' => 'exemption-requester@example.com', 'status' => 'active',
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $employeeId, 'status' => 'approved']);
        $hr = User::factory()->create([
            'email' => 'hr-reviewer@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $hr->assignRole($hrRole);
        DB::table('employees')->insert([
            'user_id' => $hr->id, 'employee_number' => 'EMP-HR-EXEMPT', 'full_name' => 'HR Reviewer',
            'official_email' => 'hr-reviewer@example.com', 'status' => 'active',
        ]);

        $from = CarbonImmutable::now('UTC')->subMinute();
        $to = $from->addHours(2);
        $this->selectWorkspaceForTest($employee, 'Employee');
        Sanctum::actingAs($employee->fresh(), [], 'web');
        $created = $this->postJson('/api/v1/desktop-clock-in-exemptions', [
            'reason' => 'Approved temporary remote work exception.',
            'valid_from_utc' => $from->toIso8601String(), 'valid_to_utc' => $to->toIso8601String(),
        ])->assertCreated()->assertJsonPath('data.status', 'pending');
        $exemptionId = (int) $created->json('data.id');

        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($hr, 'HR');
        Sanctum::actingAs($hr->fresh(), [], 'web');
        $this->postJson("/api/v1/admin/desktop-clock-in-exemptions/{$exemptionId}/approve", [])
            ->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.approved_by_user_id', $hr->id);
        $this->assertSame(1, DB::table('desktop_clock_in_exemption_audit')->where('action', 'requested')->count());
        $this->assertSame(1, DB::table('desktop_clock_in_exemption_audit')->where('action', 'approved')->count());
    }

    public function test_beneficiary_reviewer_cannot_approve_their_own_desktop_exemption(): void
    {
        // Regression: decide() only blocked requested_by == actor. An
        // Admin could file a request FOR an HR beneficiary, and that
        // beneficiary (also a reviewer) could approve their own
        // exemption. The beneficiary must be blocked too.
        $adminRole = Role::findOrCreate('Admin', 'web');
        $hrRole = Role::findOrCreate('HR', 'web');
        $makeReviewer = function (string $email, string $number, Role $role): array {
            $user = User::factory()->create([
                'email' => $email, 'account_status' => 'active',
                'must_change_password' => false, 'email_verified_at' => now(),
            ]);
            $user->assignRole($role);
            $employeeId = DB::table('employees')->insertGetId([
                'user_id' => $user->id, 'employee_number' => $number, 'full_name' => 'Reviewer '.$number,
                'official_email' => $email, 'status' => 'active',
            ]);
            DB::table('employee_onboarding_records')->insert(['employee_id' => $employeeId, 'status' => 'approved']);

            return [$user, $employeeId];
        };
        [$admin] = $makeReviewer('exemption-filing-admin@example.com', 'EMP-EXEMPT-ADMIN', $adminRole);
        [$beneficiary, $beneficiaryEmployeeId] = $makeReviewer('exemption-beneficiary-hr@example.com', 'EMP-EXEMPT-BEN', $hrRole);
        [$otherReviewer] = $makeReviewer('exemption-other-hr@example.com', 'EMP-EXEMPT-OTHER', $hrRole);

        $from = CarbonImmutable::now('UTC')->subMinute();
        $to = $from->addHours(2);
        $this->selectWorkspaceForTest($admin, 'Admin');
        Sanctum::actingAs($admin->fresh(), [], 'web');
        $created = $this->postJson('/api/v1/desktop-clock-in-exemptions', [
            'employee_id' => $beneficiaryEmployeeId,
            'reason' => 'Filed by Admin for the HR beneficiary.',
            'valid_from_utc' => $from->toIso8601String(), 'valid_to_utc' => $to->toIso8601String(),
        ])->assertCreated()->assertJsonPath('data.status', 'pending');
        $exemptionId = (int) $created->json('data.id');

        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($beneficiary, 'HR');
        Sanctum::actingAs($beneficiary->fresh(), [], 'web');
        $this->postJson("/api/v1/admin/desktop-clock-in-exemptions/{$exemptionId}/approve", [])
            ->assertForbidden();
        $this->assertSame('pending', DB::table('desktop_clock_in_exemptions')->where('id', $exemptionId)->value('status'));
        $this->assertSame(
            'beneficiary_self_approval',
            DB::table('desktop_clock_in_exemption_audit')->where('exemption_id', $exemptionId)->where('action', 'denied')->value('reason'),
        );

        // A different reviewer can still approve it.
        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($otherReviewer, 'HR');
        Sanctum::actingAs($otherReviewer->fresh(), [], 'web');
        $this->postJson("/api/v1/admin/desktop-clock-in-exemptions/{$exemptionId}/approve", [])
            ->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.approved_by_user_id', $otherReviewer->id);
    }

    public function test_all_attendance_checkins_require_a_live_desktop_and_work_mode_bypass_is_blocked(): void
    {
        Permission::findOrCreate('attendance.sessions.manage-own', 'web');
        Permission::findOrCreate('attendance.reports.view.all', 'web');
        $empRole = Role::findOrCreate('Employee', 'web');
        $empRole->syncPermissions(['attendance.sessions.manage-own']);
        $adminRole = Role::findOrCreate('Admin', 'web');
        $adminRole->syncPermissions(['attendance.reports.view.all']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $empUser = User::factory()->create([
            'email' => 'worker@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $empUser->assignRole($empRole);
        $empId = DB::table('employees')->insertGetId([
            'user_id' => $empUser->id, 'employee_number' => 'EMP-W1', 'full_name' => 'Worker One',
            'official_email' => 'worker@example.com', 'status' => 'active',
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $empId, 'status' => 'approved']);
        $shiftId = DB::table('shifts')->insertGetId(['name' => 'General', 'timezone' => 'Asia/Kolkata']);
        DB::table('employee_work_schedules')->insert(['employee_id' => $empId, 'shift_id' => $shiftId, 'status' => 'active']);
        DB::table('employee_wfh_requests')->insert([
            'employee_id' => $empId, 'status' => 'approved',
            'starts_at_utc' => now('UTC')->subHour(), 'ends_at_utc' => now('UTC')->addHours(8),
        ]);
        DB::table('approved_work_locations')->insert([
            'employee_id' => $empId, 'office_id' => null, 'location_type' => 'remote',
            'latitude' => 28.5355, 'longitude' => 77.3910, 'geofence_radius_meters' => 500,
            'status' => 'approved', 'effective_from' => now('UTC')->subDay()->toDateString(),
        ]);

        $this->selectWorkspaceForTest($empUser, 'Employee');
        Sanctum::actingAs($empUser->fresh(), [], 'web');

        $location = ['latitude' => 28.5355, 'longitude' => 77.3910, 'accuracy_meters' => 15.0, 'captured_at' => now('UTC')->toIso8601String()];

        // 1. Not registered -> both work modes are blocked before any attendance row is created.
        $this->getJson('/api/v1/desktop/status')
            ->assertOk()
            ->assertJsonPath('data.connected', false)
            ->assertJsonPath('data.state', 'not_registered');

        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'SYSTEM_WORK', 'location' => $location,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_PAIRED');
        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'NON_SYSTEM_WORK', 'location' => $location,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_PAIRED');

        // Zero attendance rows created on blocked attempt
        $this->assertSame(0, DB::table('attendance_sessions')->count());
        $this->assertSame(0, DB::table('attendance_days')->count());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'attendance.system_work.blocked')->count());
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'attendance.desktop_required.blocked')->count());

        // 2. Registered device but stale heartbeat -> BLOCKED (409 DESKTOP_HEARTBEAT_STALE)
        $now = CarbonImmutable::now('UTC');
        $deviceId = DB::table('desktop_devices')->insertGetId([
            'employee_id' => $empId, 'device_name' => 'Win-01', 'access_token_id' => 101,
            'credential_expires_at_utc' => $now->addDays(30)->format('Y-m-d H:i:s.u'),
            'last_heartbeat_at_utc' => $now->subMinutes(5)->format('Y-m-d H:i:s.u'),
            'status' => 'active',
        ]);
        $this->getJson('/api/v1/desktop/status')
            ->assertOk()
            ->assertJsonPath('data.connected', false)
            ->assertJsonPath('data.state', 'stale')
            ->assertJsonPath('data.code', 'DESKTOP_HEARTBEAT_STALE');
        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'SYSTEM_WORK', 'location' => $location,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_HEARTBEAT_STALE');
        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'NON_SYSTEM_WORK', 'location' => $location,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_HEARTBEAT_STALE');

        // 3. Fresh heartbeat but no bound browser session and no
        // confirmed browser identity (unproven locality, 2026-12-14
        // cross-machine rule) -> BLOCKED (409
        // DESKTOP_OTHER_DEVICE_CONNECTED; Pair this device action).
        DB::table('desktop_devices')->where('id', $deviceId)->update([
            'last_heartbeat_at_utc' => $now->subSeconds(10)->format('Y-m-d H:i:s.u'),
        ]);
        $this->getJson('/api/v1/desktop/status')
            ->assertOk()
            ->assertJsonPath('data.connected', false)
            ->assertJsonPath('data.state', 'another_device_connected')
            ->assertJsonPath('data.code', 'DESKTOP_OTHER_DEVICE_CONNECTED')
            ->assertJsonPath('data.another_device_connected', true)
            ->assertJsonPath('data.bound_to_current_session', false);
        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'SYSTEM_WORK', 'location' => $location,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_OTHER_DEVICE_CONNECTED');
        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'NON_SYSTEM_WORK', 'location' => $location,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_OTHER_DEVICE_CONNECTED');

        // Blocked API attempts must not create either an attendance day or a session.
        $this->assertSame(0, DB::table('attendance_sessions')->count());
        $this->assertSame(0, DB::table('attendance_days')->count());

        // 4. Existing sessions can still be closed, and switching to System Work remains protected.
        $attendanceDayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $empId,
            'shift_id' => $shiftId,
            'work_date' => now('Asia/Kolkata')->toDateString(),
            'work_timezone' => 'Asia/Kolkata',
            'status' => 'open',
        ]);
        $sessionId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $attendanceDayId,
            'employee_id' => $empId,
            'session_number' => 1,
            'check_in_at_utc' => $now->subMinutes(40)->format('Y-m-d H:i:s.u'),
            'work_mode' => 'remote',
            'status' => 'active',
        ]);

        // 5. Bypass attempt: switching from Non-System Work to SYSTEM_WORK without bound desktop -> BLOCKED (409)
        $this->postJson("/api/v1/attendance/work-sessions/{$sessionId}/work-mode", [
            'mode' => 'SYSTEM_WORK',
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_OTHER_DEVICE_CONNECTED');

        // 6. Clock-out always works even with desktop disconnected
        app(\Illuminate\Cache\RateLimiter::class)->clear(sha1((string) $empUser->getKey()));
        $this->postJson("/api/v1/attendance/work-sessions/{$sessionId}/end", [
            'location' => [...$location, 'captured_at' => now('UTC')->addSeconds(2)->toIso8601String()],
            'work_summary' => [
                ['minutes' => 1, 'work_done' => 'Reviewed the project status with the team.'],
            ],
        ])->assertStatus(200);

        // 7. Admin can view blocked attempt audit records
        $adminUser = User::factory()->create([
            'email' => 'admin@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $adminUser->assignRole($adminRole);
        $adminEmp = DB::table('employees')->insertGetId([
            'user_id' => $adminUser->id, 'employee_number' => 'EMP-A1', 'full_name' => 'Admin One',
            'official_email' => 'admin@example.com', 'status' => 'active',
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $adminEmp, 'status' => 'approved']);
        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($adminUser, 'Admin');
        Sanctum::actingAs($adminUser->fresh(), [], 'web');

        $this->getJson('/api/v1/attendance/system-work/blocked-attempts')
            ->assertOk()
            ->assertJsonPath('meta.total', 7);

        // A client cannot claim connectivity or borrow another employee's device identity.
        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($empUser, 'Employee');
        Sanctum::actingAs($empUser->fresh(), [], 'web');
        $otherUser = User::factory()->create([
            'email' => 'other-worker@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $otherEmployeeId = DB::table('employees')->insertGetId([
            'user_id' => $otherUser->id, 'employee_number' => 'EMP-W2', 'full_name' => 'Worker Two',
            'official_email' => 'other-worker@example.com', 'status' => 'active',
        ]);
        $otherDeviceId = DB::table('desktop_devices')->insertGetId([
            'employee_id' => $otherEmployeeId, 'device_name' => 'Other employee desktop', 'access_token_id' => 202,
            'credential_expires_at_utc' => $now->addDays(30)->format('Y-m-d H:i:s.u'),
            'last_heartbeat_at_utc' => $now->format('Y-m-d H:i:s.u'), 'status' => 'active',
        ]);
        $sessionCountBeforeSpoof = DB::table('attendance_sessions')->count();
        $dayCountBeforeSpoof = DB::table('attendance_days')->count();
        $workRowCountsBeforeSpoof = collect([
            'attendance_sessions',
            'attendance_days',
            'attendance_break_sessions',
            'attendance_work_mode_intervals',
            'employee_task_time_intervals',
        ])->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'SYSTEM_WORK', 'location' => $location,
            'desktop_connected' => true,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_OTHER_DEVICE_CONNECTED');
        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'NON_SYSTEM_WORK', 'location' => $location,
            'mode' => 'NON_SYSTEM_WORK',
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_OTHER_DEVICE_CONNECTED');
        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'SYSTEM_WORK', 'location' => $location,
            'status' => 'active',
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_OTHER_DEVICE_CONNECTED');
        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'SYSTEM_WORK', 'location' => $location,
            'desktop_device_id' => $otherDeviceId,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_USER_MISMATCH');
        $this->postJson('/api/v1/projects/1/tasks/1/task-time/start', [
            'event_id' => (string) Str::uuid(), 'desktop_connected' => true,
            'mode' => 'SYSTEM_WORK', 'status' => 'active',
        ])
            ->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_OTHER_DEVICE_CONNECTED');
        $this->postJson('/api/v1/projects/1/tasks/1/task-time/start', [
            'event_id' => (string) Str::uuid(), 'desktop_device_id' => $otherDeviceId,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_USER_MISMATCH');
        $this->postJson("/api/v1/attendance/work-sessions/{$sessionId}/breaks", [])
            ->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_OTHER_DEVICE_CONNECTED');
        $this->postJson("/api/v1/attendance/work-sessions/{$sessionId}/work-mode", ['mode' => 'SYSTEM_WORK'])
            ->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_OTHER_DEVICE_CONNECTED');
        // NSW switch needs no desktop (break-end disconnect trap), but
        // this session is already clocked out, so it still conflicts
        // on session state and writes nothing.
        $this->postJson("/api/v1/attendance/work-sessions/{$sessionId}/work-mode", [
            'mode' => 'NON_SYSTEM_WORK', 'non_system_category' => 'meeting', 'description' => 'Team meeting',
        ])->assertStatus(409);
        $this->postJson('/api/v1/projects/1/tasks/1/task-time/resume', ['event_id' => (string) Str::uuid()])
            ->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_OTHER_DEVICE_CONNECTED');
        $this->postJson('/api/v1/projects/1/tasks/1/task-time/switch', [
            'event_id' => (string) Str::uuid(), 'next_project_id' => 2, 'next_task_id' => 2,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_OTHER_DEVICE_CONNECTED');
        foreach ($workRowCountsBeforeSpoof as $table => $count) {
            $this->assertSame($count, DB::table($table)->count(), "A denied start request must not write to {$table}.");
        }
        $this->assertSame($sessionCountBeforeSpoof, DB::table('attendance_sessions')->count());
        $this->assertSame($dayCountBeforeSpoof, DB::table('attendance_days')->count());

        // A revoked device is not a pairing and cannot start a new session.
        DB::table('desktop_devices')->where('id', $deviceId)->update(['status' => 'revoked']);
        app('cache')->flush();
        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'NON_SYSTEM_WORK',
            'non_system_category' => 'meeting', 'description' => 'Team meeting', 'location' => $location,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');
        $this->postJson("/api/v1/attendance/work-sessions/{$sessionId}/breaks", [])
            ->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');
        // NSW switch needs no desktop; the closed session conflicts on
        // state instead (see above) and writes nothing.
        $this->postJson("/api/v1/attendance/work-sessions/{$sessionId}/work-mode", ['mode' => 'NON_SYSTEM_WORK',
            'non_system_category' => 'meeting', 'description' => 'Team meeting'])
            ->assertStatus(409);
        $this->postJson('/api/v1/projects/1/tasks/1/task-time/start', ['event_id' => (string) Str::uuid()])
            ->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');
        foreach ($workRowCountsBeforeSpoof as $table => $count) {
            $this->assertSame($count, DB::table($table)->count(), "A revoked device must not write to {$table}.");
        }
        $this->assertSame($sessionCountBeforeSpoof, DB::table('attendance_sessions')->count());
        $this->assertSame($dayCountBeforeSpoof, DB::table('attendance_days')->count());
        DB::table('desktop_devices')->where('id', $deviceId)->update(['status' => 'active']);

        // 8. Mid-session heartbeat loss beyond grace NEVER closes the session
        // (Yash's rule, 2026-12-13: only the employee clocks out). SYSTEM_WORK
        // ends at the last heartbeat and a NON_SYSTEM_WORK
        // desktop-disconnected gap opens (23:08 rule: not idle, not
        // unproductive); the session stays open and the loss is flagged once
        // (audit + notification).
        DB::table('attendance_sessions')->where('id', $sessionId)->update([
            'check_out_at_utc' => $now->subMinutes(16)->format('Y-m-d H:i:s.u'),
        ]);
        $session2Id = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $attendanceDayId, 'employee_id' => $empId, 'desktop_device_id' => $deviceId, 'session_number' => 2,
            'check_in_at_utc' => $now->subMinutes(15)->format('Y-m-d H:i:s.u'),
            'work_mode' => 'remote', 'status' => 'active',
        ]);
        $staleHb = $now->subMinutes(10);
        DB::table('desktop_devices')->where('id', $deviceId)->update([
            'last_heartbeat_at_utc' => $staleHb->format('Y-m-d H:i:s.u'),
        ]);
        DB::table('attendance_work_mode_intervals')->insert([
            'employee_id' => $empId, 'attendance_day_id' => $attendanceDayId, 'attendance_session_id' => $session2Id,
            'mode' => 'SYSTEM_WORK', 'started_at_utc' => $now->subMinutes(12)->format('Y-m-d H:i:s.u'),
        ]);
        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($empUser, 'Employee');
        Sanctum::actingAs($empUser->fresh(), [], 'web');
        $this->getJson("/api/v1/attendance/work-sessions/{$session2Id}/work-mode")
            ->assertOk()
            ->assertJsonPath('data.mode', 'NON_SYSTEM_WORK')
            ->assertJsonPath('data.non_system_category', 'desktop_disconnected');
        $modeIntervals = DB::table('attendance_work_mode_intervals')
            ->where('attendance_session_id', $session2Id)->orderBy('started_at_utc')->get();
        $this->assertCount(2, $modeIntervals);
        $this->assertSame('SYSTEM_WORK', $modeIntervals[0]->mode);
        $this->assertSame('heartbeat_lost', $modeIntervals[0]->ended_reason);
        $this->assertSame($staleHb->format('Y-m-d H:i:s'), CarbonImmutable::parse($modeIntervals[0]->ended_at_utc)->format('Y-m-d H:i:s'));
        $this->assertSame('NON_SYSTEM_WORK', $modeIntervals[1]->mode);
        $this->assertSame('desktop_disconnected', $modeIntervals[1]->non_system_category);
        $this->assertSame($staleHb->format('Y-m-d H:i:s'), CarbonImmutable::parse($modeIntervals[1]->started_at_utc)->format('Y-m-d H:i:s'));
        $this->assertNull($modeIntervals[1]->ended_at_utc);
        $openSession = DB::table('attendance_sessions')->where('id', $session2Id)->first();
        $this->assertNull($openSession->check_out_at_utc);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'attendance.work_mode.paused_heartbeat_lost')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'attendance.work_mode.desktop_disconnected_gap_started')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'attendance.session.heartbeat_lost_flagged')->count());

        // 9. Boundary tests: (window - 1s) passes, (window + 1s) fails; different user & different session fail
        $window = (int) config('desktop.system_work_required_heartbeat_max_age_seconds', 90);
        $freshNow = CarbonImmutable::now('UTC');
        $boundRequest = \Illuminate\Http\Request::create('/api/v1/desktop/status', 'GET');
        $sessionDriver = app('session')->driver();
        $sessionDriver->start();
        $boundRequest->setLaravelSession($sessionDriver);
        $boundRequest->attributes->set('workspace.role_id', $empRole->id);
        $webSessionId = $sessionDriver->getId();

        $accessSessionId = DB::table('system_access_sessions')->insertGetId([
            'user_id' => $empUser->id,
            'employee_id' => $empId,
            'session_fingerprint' => hash('sha256', $webSessionId),
            'status' => 'active',
            'logged_in_at_utc' => $freshNow->subMinutes(5)->format('Y-m-d H:i:s.u'),
            // Browser-session liveness is read from updated_at (refreshed by
            // session-pulse while the portal is open), so seed it fresh.
            'created_at' => $freshNow->format('Y-m-d H:i:s.u'),
            'updated_at' => $freshNow->format('Y-m-d H:i:s.u'),
        ]);
        DB::table('sessions')->insertOrIgnore([
            'id' => $webSessionId,
            'user_id' => $empUser->id,
            'payload' => base64_encode('a:0:{}'),
            'last_activity' => $freshNow->getTimestamp(),
        ]);
        \Illuminate\Support\Facades\Cache::store('database')->put('desktop:session-handoff:active-session:'.$deviceId, [
            'employee_id' => $empId,
            'user_id' => $empUser->id,
            'workspace_role_id' => $empRole->id,
            'system_access_session_id' => $accessSessionId,
            'mfa_secret_digest' => null,
            'mfa_confirmed_at_utc' => null,
            'confirmed' => false,
        ], $freshNow->addHour());

        $handoffSvc = app(\App\Services\Desktop\DesktopSessionHandoffService::class);
        CarbonImmutable::setTestNow($freshNow);
        try {
            DB::table('desktop_devices')->where('id', $deviceId)->update([
                'last_heartbeat_at_utc' => $freshNow->format('Y-m-d H:i:s.u'),
            ]);
            $this->assertFalse($handoffSvc->desktopReadinessStatus($empUser->fresh(), $boundRequest)['connected']);
            $bindingKey = 'desktop:session-handoff:active-session:'.$deviceId;
            $binding = \Illuminate\Support\Facades\Cache::store('database')->get($bindingKey);
            \Illuminate\Support\Facades\Cache::store('database')->put($bindingKey, [...$binding, 'confirmed' => true], $freshNow->addHour());
            // (window - 1s) with matching active session -> connected: true
            DB::table('desktop_devices')->where('id', $deviceId)->update([
                'last_heartbeat_at_utc' => $freshNow->subSeconds($window - 1)->format('Y-m-d H:i:s.u'),
            ]);
            $okStatus = $handoffSvc->desktopReadinessStatus($empUser->fresh(), $boundRequest);
            $this->assertTrue($okStatus['connected']);
            $this->assertSame('connected', $okStatus['state']);

            // Dual-role user: the binding was paired under the Employee
            // view; switching the dashboard to the Team Leader view must
            // NOT disconnect the desktop (permanent connect fix, 2026-12-13).
            $tlRole = Role::findOrCreate('Team Leader', 'web');
            $empUser->assignRole($tlRole);
            $boundRequest->attributes->set('workspace.role_id', $tlRole->id);
            $switchedStatus = $handoffSvc->desktopReadinessStatus($empUser->fresh(), $boundRequest);
            $this->assertTrue($switchedStatus['connected']);
            $this->assertSame('connected', $switchedStatus['state']);
            $boundRequest->attributes->set('workspace.role_id', $empRole->id);

            $newerUnboundDeviceId = DB::table('desktop_devices')->insertGetId([
                'employee_id' => $empId,
                'device_name' => 'Newer unbound desktop',
                'access_token_id' => 987654,
                'credential_expires_at_utc' => $freshNow->addDays(2)->format('Y-m-d H:i:s.u'),
                'last_heartbeat_at_utc' => $freshNow->format('Y-m-d H:i:s.u'),
                'status' => 'active',
            ]);
            $this->assertSame($deviceId, $handoffSvc->desktopReadinessStatus($empUser->fresh(), $boundRequest)['device_id']);
            DB::table('desktop_devices')->where('id', $newerUnboundDeviceId)->delete();

            $handoffSvc->clearDeviceBindingForDevice($deviceId);
            $unboundStatus = $handoffSvc->desktopReadinessStatus($empUser->fresh(), $boundRequest);
            $this->assertFalse($unboundStatus['connected']);
            $this->assertSame('DESKTOP_OTHER_DEVICE_CONNECTED', $unboundStatus['code']); // unproven locality (no confirmed browser hash)
            \Illuminate\Support\Facades\Cache::store('database')->put($bindingKey, [...$binding, 'confirmed' => true], $freshNow->addHour());

            // (window + 1s) -> stale
            DB::table('desktop_devices')->where('id', $deviceId)->update([
                'last_heartbeat_at_utc' => $freshNow->subSeconds($window + 1)->format('Y-m-d H:i:s.u'),
            ]);
            $staleStatus = $handoffSvc->desktopReadinessStatus($empUser->fresh(), $boundRequest);
            $this->assertFalse($staleStatus['connected']);
            $this->assertSame('DESKTOP_HEARTBEAT_STALE', $staleStatus['code']);

            // Heartbeat bound to a different browser session -> DESKTOP_OTHER_DEVICE_CONNECTED
            DB::table('desktop_devices')->where('id', $deviceId)->update([
                'last_heartbeat_at_utc' => $freshNow->subSeconds($window - 1)->format('Y-m-d H:i:s.u'),
            ]);
            \Illuminate\Support\Facades\Cache::store('database')->put('desktop:session-handoff:active-session:'.$deviceId, [
                'employee_id' => $empId,
                'user_id' => $empUser->id,
                'workspace_role_id' => $empRole->id,
                'system_access_session_id' => $accessSessionId + 999,
                'mfa_secret_digest' => null,
                'mfa_confirmed_at_utc' => null,
            ], $freshNow->addHour());
            $diffSessionStatus = $handoffSvc->desktopReadinessStatus($empUser->fresh(), $boundRequest);
            $this->assertFalse($diffSessionStatus['connected']);
            $this->assertSame('DESKTOP_OTHER_DEVICE_CONNECTED', $diffSessionStatus['code']);
        } finally {
            CarbonImmutable::setTestNow();
            DB::table('system_access_sessions')->where('id', $accessSessionId)->delete();
        }

        // Task timer start without fresh heartbeat returns 409 + error_code
        DB::table('desktop_devices')->where('id', $deviceId)->update([
            'last_heartbeat_at_utc' => $freshNow->subSeconds($window + 1)->format('Y-m-d H:i:s.u'),
        ]);
        $this->postJson('/api/v1/projects/1/tasks/1/task-time/start', [
            'event_id' => (string) Str::uuid(),
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_HEARTBEAT_STALE');

        // Heartbeat from a different user's device does not satisfy $empId -> DESKTOP_NOT_PAIRED
        DB::table('desktop_devices')->where('id', $deviceId)->update(['employee_id' => $adminEmp]);
        $this->getJson('/api/v1/desktop/status')
            ->assertOk()
            ->assertJsonPath('data.connected', false)
            ->assertJsonPath('data.code', 'DESKTOP_NOT_PAIRED');

        // 10. Direct heartbeat spoofing with browser token is rejected (401)
        $this->postJson('https://localhost/api/v1/desktop/heartbeat', ['device_id' => $deviceId])->assertStatus(401);

        // 11. Read-only invalid check-ins report: Employee 403, Admin 200 with count & items
        $this->getJson('/api/v1/attendance/system-work/invalid-checkins')->assertStatus(403);
        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($adminUser, 'Admin');
        Sanctum::actingAs($adminUser->fresh(), [], 'web');
        $this->getJson('/api/v1/attendance/system-work/invalid-checkins')
            ->assertOk()
            ->assertJsonPath('data.count', 1);
    }

    public function test_break_end_with_stale_desktop_opens_disconnected_gap_and_nsw_switch_needs_no_desktop(): void
    {
        Permission::findOrCreate('attendance.sessions.manage-own', 'web');
        $empRole = Role::findOrCreate('Employee', 'web');
        $empRole->syncPermissions(['attendance.sessions.manage-own']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $empUser = User::factory()->create([
            'email' => 'break-trap@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $empUser->assignRole($empRole);
        $empId = DB::table('employees')->insertGetId([
            'user_id' => $empUser->id, 'employee_number' => 'EMP-BREAK', 'full_name' => 'Break Trap',
            'official_email' => 'break-trap@example.com', 'status' => 'active',
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $empId, 'status' => 'approved']);

        $now = CarbonImmutable::now('UTC');
        // Desktop went stale during the break.
        DB::table('desktop_devices')->insert([
            'employee_id' => $empId, 'device_name' => 'Win-Break', 'access_token_id' => 777,
            'credential_expires_at_utc' => $now->addDays(30)->format('Y-m-d H:i:s.u'),
            'last_heartbeat_at_utc' => $now->subMinutes(30)->format('Y-m-d H:i:s.u'),
            'status' => 'active',
        ]);
        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $empId, 'work_date' => $now->setTimezone('Asia/Kolkata')->toDateString(),
            'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
        $sessionId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $empId, 'session_number' => 1,
            'check_in_at_utc' => $now->subHour()->format('Y-m-d H:i:s.u'),
            'work_mode' => 'office', 'status' => 'active',
        ]);
        DB::table('attendance_work_mode_intervals')->insert([
            'employee_id' => $empId, 'attendance_day_id' => $dayId,
            'attendance_session_id' => $sessionId, 'mode' => 'SYSTEM_WORK',
            'started_at_utc' => $now->subHour()->format('Y-m-d H:i:s.u'),
            'ended_at_utc' => $now->subMinutes(20)->format('Y-m-d H:i:s.u'),
            'ended_reason' => 'break_started',
        ]);
        // Minimal schema omits columns endBreak() filters/writes.
        Schema::table('attendance_break_sessions', function (Blueprint $table): void {
            $table->unsignedBigInteger('attendance_day_id')->nullable();
            $table->unsignedBigInteger('started_by_user_id')->nullable();
            $table->unsignedBigInteger('ended_by_user_id')->nullable();
        });
        $breakId = DB::table('attendance_break_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'attendance_session_id' => $sessionId,
            'employee_id' => $empId, 'started_by_user_id' => $empUser->id,
            'break_type' => 'scheduled', 'status' => 'active',
            'started_at_utc' => $now->subMinutes(20)->format('Y-m-d H:i:s.u'),
        ]);

        $this->selectWorkspaceForTest($empUser, 'Employee');
        Sanctum::actingAs($empUser->fresh(), [], 'web');

        // Ending the break succeeds and auto-opens the
        // desktop_disconnected NSW gap (no interval-less trap).
        $this->postJson("/api/v1/attendance/work-sessions/{$sessionId}/breaks/{$breakId}/end", [])
            ->assertOk();
        $open = DB::table('attendance_work_mode_intervals')
            ->where('attendance_session_id', $sessionId)->whereNull('ended_at_utc')->first();
        $this->assertNotNull($open);
        $this->assertSame('NON_SYSTEM_WORK', $open->mode);
        $this->assertSame('desktop_disconnected', $open->non_system_category);

        // Switching to a real NSW category needs no desktop either.
        $this->postJson("/api/v1/attendance/work-sessions/{$sessionId}/work-mode", [
            'mode' => 'NON_SYSTEM_WORK', 'non_system_category' => 'meeting',
            'description' => 'Team meeting',
        ])->assertCreated();
        $open = DB::table('attendance_work_mode_intervals')
            ->where('attendance_session_id', $sessionId)->whereNull('ended_at_utc')->first();
        $this->assertSame('meeting', $open->non_system_category);

        // SYSTEM_WORK still requires the fresh desktop.
        $this->postJson("/api/v1/attendance/work-sessions/{$sessionId}/work-mode", [
            'mode' => 'SYSTEM_WORK',
        ])->assertStatus(409);
    }

    public function test_scheduled_heartbeat_loss_command_flags_without_closing(): void
    {
        $empUser = User::factory()->create([
            'email' => 'sched@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $empId = DB::table('employees')->insertGetId([
            'user_id' => $empUser->id, 'employee_number' => 'EMP-SCH', 'full_name' => 'Sched Worker',
            'official_email' => 'sched@example.com', 'status' => 'active',
        ]);
        $now = CarbonImmutable::now('UTC');
        $lastHb = $now->subSeconds(400);
        $deviceId = DB::table('desktop_devices')->insertGetId([
            'employee_id' => $empId, 'device_name' => 'Win', 'status' => 'active',
            'credential_expires_at_utc' => $now->addDays(30)->format('Y-m-d H:i:s.u'),
            'last_heartbeat_at_utc' => $lastHb->format('Y-m-d H:i:s.u'),
        ]);
        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $empId, 'work_date' => $now->toDateString(), 'work_timezone' => 'Asia/Kolkata', 'status' => 'present',
        ]);
        $sessId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $empId,
            'desktop_device_id' => $deviceId,
            'check_in_at_utc' => $lastHb->subMinutes(10)->format('Y-m-d H:i:s.u'),
            'work_mode' => 'remote', 'status' => 'active',
        ]);
        $intId = DB::table('attendance_work_mode_intervals')->insertGetId([
            'employee_id' => $empId, 'attendance_day_id' => $dayId, 'attendance_session_id' => $sessId,
            'mode' => 'SYSTEM_WORK', 'started_at_utc' => $lastHb->subMinutes(10)->format('Y-m-d H:i:s.u'),
        ]);

        // Yash's rules (2026-12-13): heartbeat loss flags the session and
        // opens the desktop-disconnected NON_SYSTEM_WORK gap, but never
        // closes the session — only the employee clocks out.
        config()->set('desktop.count_grace_period_as_tracked', false);
        $this->artisan('attendance:close-stale-system-work')
            ->expectsOutputToContain('Flagged 1 stale attendance session(s)')
            ->assertExitCode(0);

        $interval = DB::table('attendance_work_mode_intervals')->where('id', $intId)->first();
        $this->assertSame('heartbeat_lost', $interval->ended_reason);
        $this->assertSame($lastHb->format('Y-m-d H:i:s'), CarbonImmutable::parse($interval->ended_at_utc)->format('Y-m-d H:i:s'));
        $gap = DB::table('attendance_work_mode_intervals')
            ->where('attendance_session_id', $sessId)->where('mode', 'NON_SYSTEM_WORK')->first();
        $this->assertNotNull($gap);
        $this->assertSame('desktop_disconnected', $gap->non_system_category);
        $this->assertSame($lastHb->format('Y-m-d H:i:s'), CarbonImmutable::parse($gap->started_at_utc)->format('Y-m-d H:i:s'));
        $this->assertNull($gap->ended_at_utc);
        $session = DB::table('attendance_sessions')->where('id', $sessId)->first();
        $this->assertNull($session->check_out_at_utc);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'attendance.session.heartbeat_lost_flagged')->count());

        // Idempotent second run flags 0 and opens no second gap.
        $this->artisan('attendance:close-stale-system-work')
            ->expectsOutputToContain('Flagged 0 stale attendance session(s)')
            ->assertExitCode(0);
        $this->assertSame(1, DB::table('attendance_work_mode_intervals')
            ->where('attendance_session_id', $sessId)->where('mode', 'NON_SYSTEM_WORK')->count());

        // With count_grace_period_as_tracked = true, SYSTEM_WORK runs to
        // last heartbeat + freshness (180s) + grace (180s) before the gap,
        // and the session still stays open.
        config()->set('desktop.count_grace_period_as_tracked', true);
        $secondSessionId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $empId, 'desktop_device_id' => $deviceId,
            'session_number' => 2,
            'check_in_at_utc' => $lastHb->addSeconds(150)->format('Y-m-d H:i:s.u'),
            'work_mode' => 'remote', 'status' => 'active',
        ]);
        $intId2 = DB::table('attendance_work_mode_intervals')->insertGetId([
            'employee_id' => $empId, 'attendance_day_id' => $dayId, 'attendance_session_id' => $secondSessionId,
            'mode' => 'SYSTEM_WORK', 'started_at_utc' => $lastHb->addSeconds(160)->format('Y-m-d H:i:s.u'),
        ]);
        $this->artisan('attendance:close-stale-system-work')
            ->expectsOutputToContain('Flagged 1 stale attendance session(s)')
            ->assertExitCode(0);
        $interval2 = DB::table('attendance_work_mode_intervals')->where('id', $intId2)->first();
        $this->assertSame('heartbeat_lost', $interval2->ended_reason);
        $this->assertSame(
            $lastHb->addSeconds(360)->format('Y-m-d H:i:s'),
            CarbonImmutable::parse($interval2->ended_at_utc)->format('Y-m-d H:i:s'),
        );
        $gap2 = DB::table('attendance_work_mode_intervals')
            ->where('attendance_session_id', $secondSessionId)->where('mode', 'NON_SYSTEM_WORK')->first();
        $this->assertNotNull($gap2);
        $this->assertSame('desktop_disconnected', $gap2->non_system_category);
        $this->assertNull($gap2->ended_at_utc);
        $secondSession = DB::table('attendance_sessions')->where('id', $secondSessionId)->first();
        $this->assertNull($secondSession->check_out_at_utc);
    }

    public function test_clock_out_requires_task_wise_work_summary_and_feeds_tcr_draft(): void
    {
        // Yash's rule (2026-12-13): no clock-out without a task-wise work
        // summary (task, minutes, what was done); the summary flows into
        // the day's TCR draft (appended, never auto-submitted).
        Permission::findOrCreate('attendance.sessions.manage-own', 'web');
        $empRole = Role::findOrCreate('Employee', 'web');
        $empRole->syncPermissions(['attendance.sessions.manage-own']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $empUser = User::factory()->create([
            'email' => 'logout-summary@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $empUser->assignRole($empRole);
        $empId = DB::table('employees')->insertGetId([
            'user_id' => $empUser->id, 'employee_number' => 'EMP-LO', 'full_name' => 'Logout Worker',
            'official_email' => 'logout-summary@example.com', 'status' => 'active',
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $empId, 'status' => 'approved']);
        $shiftId = DB::table('shifts')->insertGetId(['name' => 'General', 'timezone' => 'Asia/Kolkata']);
        DB::table('employee_work_schedules')->insert(['employee_id' => $empId, 'shift_id' => $shiftId, 'status' => 'active']);
        DB::table('employee_wfh_requests')->insert([
            'employee_id' => $empId, 'status' => 'approved',
            'starts_at_utc' => now('UTC')->subHour(), 'ends_at_utc' => now('UTC')->addHours(8),
        ]);
        $now = CarbonImmutable::now('UTC');
        $workDate = $now->setTimezone('Asia/Kolkata')->toDateString();
        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $empId, 'work_date' => $workDate, 'work_timezone' => 'Asia/Kolkata', 'status' => 'present',
        ]);
        // Checked in 59 minutes ago: the summary may claim at most ~60
        // minutes (elapsed rounds up, so 60 would already allow 61).
        $sessId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $empId, 'session_number' => 1,
            'check_in_at_utc' => $now->subMinutes(59)->format('Y-m-d H:i:s.u'),
            'work_mode' => 'remote', 'status' => 'active',
        ]);

        $projectId = DB::table('projects')->insertGetId(['name' => 'Logout Project', 'project_code' => 'LO-1']);
        // Directly assigned to the employee but NO project_task_assignments
        // row: the clock-out summary must still accept the employee's own
        // task (2026-12-14 role-flow check).
        $taskId = DB::table('project_tasks')->insertGetId([
            'project_id' => $projectId, 'title' => 'Logout task', 'task_code' => 'LO-T1',
            'assigned_employee_id' => $empId,
        ]);
        DB::table('project_members')->insert([
            'project_id' => $projectId, 'employee_id' => $empId, 'status' => 'active',
            'effective_from_utc' => $now->subDay()->format('Y-m-d H:i:s.u'),
        ]);

        $otherUser = User::factory()->create([
            'email' => 'logout-other@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $otherId = DB::table('employees')->insertGetId([
            'user_id' => $otherUser->id, 'employee_number' => 'EMP-LO2', 'full_name' => 'Other Worker',
            'official_email' => 'logout-other@example.com', 'status' => 'active',
        ]);
        $otherProjectId = DB::table('projects')->insertGetId(['name' => 'Other Project', 'project_code' => 'LO-2']);
        $otherTaskId = DB::table('project_tasks')->insertGetId(['project_id' => $otherProjectId, 'title' => 'Other task', 'task_code' => 'LO-T2']);
        DB::table('project_members')->insert([
            'project_id' => $otherProjectId, 'employee_id' => $otherId, 'status' => 'active',
            'effective_from_utc' => $now->subDay()->format('Y-m-d H:i:s.u'),
        ]);
        DB::table('project_task_assignments')->insert([
            'project_task_id' => $otherTaskId, 'employee_id' => $otherId, 'assigned_by_user_id' => $otherUser->id,
            'effective_from_utc' => $now->subDay()->format('Y-m-d H:i:s.u'),
        ]);

        $this->selectWorkspaceForTest($empUser, 'Employee');
        Sanctum::actingAs($empUser->fresh(), [], 'web');
        $clearThrottle = function () use ($empUser): void {
            app(\Illuminate\Cache\RateLimiter::class)->clear(sha1((string) $empUser->getKey()));
        };

        // 1. No summary at all -> 422 WORK_SUMMARY_REQUIRED, session stays open.
        $clearThrottle();
        $this->postJson("/api/v1/attendance/work-sessions/{$sessId}/end", [])
            ->assertStatus(422)->assertJsonPath('code', 'WORK_SUMMARY_REQUIRED');
        $this->assertNull(DB::table('attendance_sessions')->where('id', $sessId)->value('check_out_at_utc'));

        // 2. Total minutes exceed the session (61 > 60) -> 422, session stays open.
        $clearThrottle();
        $this->postJson("/api/v1/attendance/work-sessions/{$sessId}/end", [
            'work_summary' => [['project_task_id' => $taskId, 'minutes' => 61, 'work_done' => 'Worked on the logout task all session.']],
        ])->assertStatus(422)->assertJsonPath('errors.work_summary.0', fn (string $message): bool => str_contains($message, '61 minutes'));
        $this->assertNull(DB::table('attendance_sessions')->where('id', $sessId)->value('check_out_at_utc'));

        // 3. Another employee's task -> 422, session stays open.
        $clearThrottle();
        $this->postJson("/api/v1/attendance/work-sessions/{$sessId}/end", [
            'work_summary' => [['project_task_id' => $otherTaskId, 'minutes' => 10, 'work_done' => 'Tried to claim someone else task.']],
        ])->assertStatus(422);
        $this->assertNull(DB::table('attendance_sessions')->where('id', $sessId)->value('check_out_at_utc'));

        // 4. Valid summary -> 200, session closed, TCR draft has the exact entries.
        $clearThrottle();
        $resp = $this->postJson("/api/v1/attendance/work-sessions/{$sessId}/end", [
            'work_summary' => [
                ['project_task_id' => $taskId, 'minutes' => 30, 'work_done' => 'Implemented the logout summary validation.'],
                ['minutes' => 15, 'work_done' => 'Team standup and coordination calls.'],
            ],
        ]);
        $resp->assertStatus(200)
            ->assertJsonPath('data.work_summary_outcome.tcr_status', 'draft')
            ->assertJsonPath('data.work_summary_outcome.entries_added', 2)
            ->assertJsonPath('data.work_summary_outcome.total_minutes', 45);
        $this->assertNotNull(DB::table('attendance_sessions')->where('id', $sessId)->value('check_out_at_utc'));

        $report = DB::table('daily_tcr_reports')->where('employee_id', $empId)->whereDate('work_date', $workDate)->first();
        $this->assertNotNull($report);
        $this->assertSame('draft', $report->status);
        $entries = DB::table('tcr_entries')->where('daily_tcr_report_id', $report->id)->orderBy('entry_number')->get();
        $this->assertCount(2, $entries);
        $this->assertSame($taskId, (int) $entries[0]->project_task_id);
        $this->assertSame($projectId, (int) $entries[0]->project_id);
        $this->assertSame(30, (int) $entries[0]->duration_minutes);
        $this->assertSame('Implemented the logout summary validation.', $entries[0]->work_description);
        $this->assertNull($entries[1]->project_task_id);
        $this->assertSame(15, (int) $entries[1]->duration_minutes);
        $this->assertSame('Team standup and coordination calls.', $entries[1]->work_description);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'tcr.draft.logout_summary_appended')->count());
    }

    /**
     * Freeze a midday-IST instant and build an employee who can clock out.
     *
     * @return array{user: User, employee_id: int, day_id: int, work_date: string, now: CarbonImmutable}
     */
    private function logoutWorker(string $suffix, string $freezeUtc = '2026-12-14 08:00:00'): array
    {
        $now = CarbonImmutable::parse($freezeUtc, 'UTC');
        CarbonImmutable::setTestNow($now);
        \Carbon\Carbon::setTestNow($now);

        foreach (['attendance.sessions.manage-own', 'tcr.manage.own', 'tcr.view.own'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $role = Role::findOrCreate('Employee', 'web');
        $role->syncPermissions(['attendance.sessions.manage-own', 'tcr.manage.own', 'tcr.view.own']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $email = "logout-{$suffix}@example.com";
        $user = User::factory()->create([
            'email' => $email, 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => $now,
        ]);
        $user->assignRole($role);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $user->id, 'employee_number' => 'EMP-'.strtoupper($suffix),
            'full_name' => 'Logout '.ucfirst($suffix), 'official_email' => $email, 'status' => 'active',
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $employeeId, 'status' => 'approved']);
        $shiftId = DB::table('shifts')->insertGetId(['name' => 'General', 'timezone' => 'Asia/Kolkata']);
        DB::table('employee_work_schedules')->insert(['employee_id' => $employeeId, 'shift_id' => $shiftId, 'status' => 'active']);
        DB::table('employee_wfh_requests')->insert([
            'employee_id' => $employeeId, 'status' => 'approved',
            'starts_at_utc' => $now->subDay()->format('Y-m-d H:i:s.u'),
            'ends_at_utc' => $now->addDay()->format('Y-m-d H:i:s.u'),
        ]);
        $workDate = $now->setTimezone('Asia/Kolkata')->toDateString();
        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $employeeId, 'shift_id' => $shiftId, 'work_date' => $workDate,
            'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);

        $this->actAsLogoutWorker($user);

        return ['user' => $user, 'employee_id' => $employeeId, 'day_id' => $dayId,
            'work_date' => $workDate, 'now' => $now];
    }

    private function actAsLogoutWorker(User $user): void
    {
        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($user, 'Employee');
        Sanctum::actingAs($user->fresh(), [], 'web');
        app(\Illuminate\Cache\RateLimiter::class)->clear(sha1((string) $user->getKey()));
    }

    private function logoutSession(array $worker, int $number, CarbonImmutable $checkIn, ?CarbonImmutable $checkOut = null): int
    {
        return DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $worker['day_id'], 'employee_id' => $worker['employee_id'],
            'session_number' => $number,
            'check_in_at_utc' => $checkIn->format('Y-m-d H:i:s.u'),
            'check_out_at_utc' => $checkOut?->format('Y-m-d H:i:s.u'),
            'check_out_source' => $checkOut === null ? null : 'manual_entry',
            'work_mode' => 'remote', 'status' => 'active',
        ]);
    }

    public function test_task_time_day_can_be_scoped_to_one_attendance_session(): void
    {
        // Yash 2026-12-14: second same-day clock-out pre-filled the morning
        // session's tracked time, blowing the per-session cap.
        $worker = $this->logoutWorker('scope');
        $now = $worker['now'];
        $projectId = DB::table('projects')->insertGetId(['name' => 'Scope Project', 'project_code' => 'SC-1']);
        $taskId = DB::table('project_tasks')->insertGetId([
            'project_id' => $projectId, 'title' => 'Scope task', 'task_code' => 'SC-T1',
            'assigned_employee_id' => $worker['employee_id'],
        ]);
        $morning = $this->logoutSession($worker, 1, $now->subMinutes(240), $now->subMinutes(120));
        $afternoon = $this->logoutSession($worker, 2, $now->subMinutes(50));
        $morningInterval = DB::table('employee_task_time_intervals')->insertGetId([
            'employee_id' => $worker['employee_id'], 'project_id' => $projectId, 'project_task_id' => $taskId,
            'attendance_day_id' => $worker['day_id'], 'attendance_session_id' => $morning,
            'started_at_utc' => $now->subMinutes(230)->format('Y-m-d H:i:s.u'),
            'ended_at_utc' => $now->subMinutes(140)->format('Y-m-d H:i:s.u'), 'end_reason' => 'stopped',
        ]);
        $afternoonInterval = DB::table('employee_task_time_intervals')->insertGetId([
            'employee_id' => $worker['employee_id'], 'project_id' => $projectId, 'project_task_id' => $taskId,
            'attendance_day_id' => $worker['day_id'], 'attendance_session_id' => $afternoon,
            'started_at_utc' => $now->subMinutes(45)->format('Y-m-d H:i:s.u'),
            'ended_at_utc' => $now->subMinutes(15)->format('Y-m-d H:i:s.u'), 'end_reason' => 'stopped',
        ]);

        // Another employee's session must never leak through the scope.
        $other = $this->logoutWorker('scope-other');
        $otherSession = $this->logoutSession($other, 1, $now->subMinutes(50));
        DB::table('employee_task_time_intervals')->insert([
            'employee_id' => $other['employee_id'], 'project_id' => $projectId, 'project_task_id' => $taskId,
            'attendance_day_id' => $other['day_id'], 'attendance_session_id' => $otherSession,
            'started_at_utc' => $now->subMinutes(40)->format('Y-m-d H:i:s.u'),
            'ended_at_utc' => $now->subMinutes(10)->format('Y-m-d H:i:s.u'), 'end_reason' => 'stopped',
        ]);
        $this->actAsLogoutWorker($worker['user']);

        $url = "/api/v1/attendance/me/task-time/days/{$worker['work_date']}";

        // Without the param: whole-day behaviour is unchanged.
        $whole = $this->getJson($url)->assertOk();
        $this->assertSame([$morningInterval, $afternoonInterval],
            array_column($whole->json('data.intervals'), 'id'));
        $this->assertSame(7200, $whole->json('data.recorded_task_seconds'));
        $this->assertNull($whole->json('data.attendance_session_id'));

        // With the param: only the afternoon session's interval and totals.
        $scoped = $this->getJson("{$url}?attendance_session_id={$afternoon}")->assertOk();
        $this->assertSame([$afternoonInterval], array_column($scoped->json('data.intervals'), 'id'));
        $this->assertSame($afternoon, $scoped->json('data.attendance_session_id'));
        $this->assertSame($afternoon, $scoped->json('data.intervals.0.attendance_session_id'));
        $this->assertSame(1800, $scoped->json('data.recorded_task_seconds'));
        $this->assertSame(3000, $scoped->json('data.eligible_work_seconds'));
        $this->assertSame(1200, $scoped->json('data.unallocated_work_seconds'));

        // Another employee's session id: 404, no intervals leaked.
        $this->getJson("{$url}?attendance_session_id={$otherSession}")->assertNotFound();
        // A malformed scope is a validation error, not a silent whole day.
        $this->getJson("{$url}?attendance_session_id=abc")
            ->assertUnprocessable()->assertJsonValidationErrors('attendance_session_id');
    }

    public function test_second_same_day_clock_out_appends_only_its_own_summary_without_duplicates(): void
    {
        $worker = $this->logoutWorker('second', '2026-12-14 06:00:00');
        $now = $worker['now'];
        $projectId = DB::table('projects')->insertGetId(['name' => 'Second Project', 'project_code' => 'SE-1']);
        $taskId = DB::table('project_tasks')->insertGetId([
            'project_id' => $projectId, 'title' => 'Second task', 'task_code' => 'SE-T1',
            'assigned_employee_id' => $worker['employee_id'], 'assigned_by_user_id' => $worker['user']->id,
        ]);
        DB::table('project_members')->insert([
            'project_id' => $projectId, 'employee_id' => $worker['employee_id'], 'status' => 'active',
            'effective_from_utc' => $now->subDay()->format('Y-m-d H:i:s.u'),
        ]);

        // Morning session: clock out with its own 90-minute summary.
        $morning = $this->logoutSession($worker, 1, $now->subMinutes(120));
        DB::table('employee_task_time_intervals')->insert([
            'employee_id' => $worker['employee_id'], 'project_id' => $projectId, 'project_task_id' => $taskId,
            'attendance_day_id' => $worker['day_id'], 'attendance_session_id' => $morning,
            'started_at_utc' => $now->subMinutes(110)->format('Y-m-d H:i:s.u'),
            'ended_at_utc' => $now->subMinutes(20)->format('Y-m-d H:i:s.u'), 'end_reason' => 'stopped',
        ]);
        $this->postJson("/api/v1/attendance/work-sessions/{$morning}/end", [
            'work_summary' => [['project_task_id' => $taskId, 'minutes' => 90, 'work_done' => 'Morning session work on the task.']],
        ])->assertOk()->assertJsonPath('data.work_summary_outcome.tcr_total_minutes', 90);

        // Afternoon session (the Yash case): pre-fill is session-scoped, so
        // its 30 minutes fit the ~50-minute cap and append exactly once.
        $later = $now->addMinutes(120);
        CarbonImmutable::setTestNow($later);
        \Carbon\Carbon::setTestNow($later);
        $afternoon = $this->logoutSession($worker, 2, $later->subMinutes(50));
        $afternoonInterval = DB::table('employee_task_time_intervals')->insertGetId([
            'employee_id' => $worker['employee_id'], 'project_id' => $projectId, 'project_task_id' => $taskId,
            'attendance_day_id' => $worker['day_id'], 'attendance_session_id' => $afternoon,
            'started_at_utc' => $later->subMinutes(45)->format('Y-m-d H:i:s.u'),
            'ended_at_utc' => $later->subMinutes(15)->format('Y-m-d H:i:s.u'), 'end_reason' => 'stopped',
        ]);
        $scoped = $this->getJson("/api/v1/attendance/me/task-time/days/{$worker['work_date']}?attendance_session_id={$afternoon}")
            ->assertOk();
        $this->assertSame([$afternoonInterval], array_column($scoped->json('data.intervals'), 'id'));

        app(\Illuminate\Cache\RateLimiter::class)->clear(sha1((string) $worker['user']->getKey()));
        $this->postJson("/api/v1/attendance/work-sessions/{$afternoon}/end", [
            'work_summary' => [['project_task_id' => $taskId, 'minutes' => 30, 'work_done' => 'Afternoon session work on the task.']],
        ])->assertOk()
            ->assertJsonPath('data.work_summary_outcome.tcr_status', 'draft')
            ->assertJsonPath('data.work_summary_outcome.entries_added', 1)
            ->assertJsonPath('data.work_summary_outcome.tcr_total_minutes', 120);

        $report = DB::table('daily_tcr_reports')->where('employee_id', $worker['employee_id'])->first();
        $this->assertSame('draft', $report->status);
        $entries = DB::table('tcr_entries')->where('daily_tcr_report_id', $report->id)
            ->orderBy('entry_number')->get();
        $this->assertCount(2, $entries);
        $this->assertSame([90, 30], $entries->map(fn ($entry): int => (int) $entry->duration_minutes)->all());
        $this->assertSame(120, (int) $entries->sum('duration_minutes'));
    }

    public function test_logout_append_accepts_own_task_without_project_membership_but_not_another_employees(): void
    {
        $worker = $this->logoutWorker('member');
        $now = $worker['now'];
        $session = $this->logoutSession($worker, 1, $now->subMinutes(59));

        // Own task, directly assigned, but NO project_members row and NO
        // project_task_assignments row.
        $ownProjectId = DB::table('projects')->insertGetId(['name' => 'Own Project', 'project_code' => 'OW-1']);
        $ownTaskId = DB::table('project_tasks')->insertGetId([
            'project_id' => $ownProjectId, 'title' => 'Own task', 'task_code' => 'OW-T1',
            'assigned_employee_id' => $worker['employee_id'], 'assigned_by_user_id' => $worker['user']->id,
        ]);
        // Own task via an assignment row only, still no membership row.
        $assignedProjectId = DB::table('projects')->insertGetId(['name' => 'Assigned Project', 'project_code' => 'OW-2']);
        $assignedTaskId = DB::table('project_tasks')->insertGetId([
            'project_id' => $assignedProjectId, 'title' => 'Assigned task', 'task_code' => 'OW-T2',
        ]);
        DB::table('project_task_assignments')->insert([
            'project_task_id' => $assignedTaskId, 'employee_id' => $worker['employee_id'],
            'assigned_by_user_id' => $worker['user']->id,
            'effective_from_utc' => $now->subDay()->format('Y-m-d H:i:s.u'),
        ]);
        // Another employee's task: still rejected, session stays open, and
        // the error is keyed for the clock-out form (work_summary.*).
        $otherEmployeeId = DB::table('employees')->insertGetId([
            'employee_number' => 'EMP-MEMBER-OTHER', 'full_name' => 'Member Other',
            'official_email' => 'member-other@example.com', 'status' => 'active',
        ]);
        $otherProjectId = DB::table('projects')->insertGetId(['name' => 'Other Project', 'project_code' => 'OW-3']);
        $otherTaskId = DB::table('project_tasks')->insertGetId([
            'project_id' => $otherProjectId, 'title' => 'Other task', 'task_code' => 'OW-T3',
            'assigned_employee_id' => $otherEmployeeId,
        ]);
        $this->postJson("/api/v1/attendance/work-sessions/{$session}/end", [
            'work_summary' => [['project_task_id' => $otherTaskId, 'minutes' => 10, 'work_done' => 'Claiming another employee task.']],
        ])->assertUnprocessable()->assertJsonValidationErrors('work_summary.0.project_id');
        $this->assertNull(DB::table('attendance_sessions')->where('id', $session)->value('check_out_at_utc'));

        // The relaxation is logout-append only: the general TCR editor still
        // requires project membership for the same own task.
        try {
            app(\App\Services\Attendance\TcrDraftService::class)->save($worker['user']->fresh(), $worker['work_date'], [[
                'project_id' => $ownProjectId, 'project_task_id' => $ownTaskId,
                'work_description' => 'Editor entry without membership', 'hours' => 0, 'minutes' => 10,
            ]]);
            $this->fail('The TCR editor must still require project membership.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('entries.0.project_id', $exception->errors());
        }

        app(\Illuminate\Cache\RateLimiter::class)->clear(sha1((string) $worker['user']->getKey()));
        $this->postJson("/api/v1/attendance/work-sessions/{$session}/end", [
            'work_summary' => [
                ['project_task_id' => $ownTaskId, 'minutes' => 20, 'work_done' => 'Worked on my directly assigned task.'],
                ['project_task_id' => $assignedTaskId, 'minutes' => 10, 'work_done' => 'Worked on my assignment-row task.'],
            ],
        ])->assertOk()->assertJsonPath('data.work_summary_outcome.tcr_total_minutes', 30);
        $this->assertNotNull(DB::table('attendance_sessions')->where('id', $session)->value('check_out_at_utc'));
        $this->assertSame(30, (int) DB::table('tcr_entries')->where('employee_id', $worker['employee_id'])->sum('duration_minutes'));
    }

    public function test_submitted_tcr_clock_out_falls_back_even_when_entry_would_fail_validation(): void
    {
        $worker = $this->logoutWorker('submitted');
        $now = $worker['now'];
        $session = $this->logoutSession($worker, 1, $now->subMinutes(59));

        $reportId = DB::table('daily_tcr_reports')->insertGetId([
            'employee_id' => $worker['employee_id'], 'work_date' => $worker['work_date'],
            'work_timezone' => 'Asia/Kolkata', 'version' => 1, 'status' => 'submitted',
            'submitted_by_user_id' => $worker['user']->id,
            'submitted_at_utc' => $now->subMinutes(30)->format('Y-m-d H:i:s.u'),
            'created_at' => $now->subHour(), 'updated_at' => $now->subMinutes(30),
        ]);
        DB::table('tcr_entries')->insert([
            'daily_tcr_report_id' => $reportId, 'employee_id' => $worker['employee_id'],
            'entry_number' => 1, 'work_description' => 'Already submitted work',
            'duration_minutes' => 60, 'created_at' => $now->subHour(), 'updated_at' => $now->subHour(),
        ]);
        // A previously submitted session summary: the fallback reset to
        // draft must clear its submission stamps.
        DB::table('attendance_session_work_summaries')->insert([
            'attendance_session_id' => $session, 'attendance_day_id' => $worker['day_id'],
            'employee_id' => $worker['employee_id'], 'status' => 'submitted', 'version' => 1,
            'completed_work' => 'Earlier submitted summary', 'regular_minutes' => 5,
            'submitted_by_user_id' => $worker['user']->id,
            'submitted_at_utc' => $now->subMinutes(20)->format('Y-m-d H:i:s.u'),
            'created_at' => $now->subMinutes(20), 'updated_at' => $now->subMinutes(20),
        ]);

        // Membership-failing entry (another employee's task, no membership):
        // before the fix this 422'd in normalizeEntries and blocked
        // clock-out; now the submitted check runs first and falls back.
        $otherEmployeeId = DB::table('employees')->insertGetId([
            'employee_number' => 'EMP-SUBMITTED-OTHER', 'full_name' => 'Submitted Other',
            'official_email' => 'submitted-other@example.com', 'status' => 'active',
        ]);
        $otherProjectId = DB::table('projects')->insertGetId(['name' => 'Submitted Other Project', 'project_code' => 'SU-1']);
        $otherTaskId = DB::table('project_tasks')->insertGetId([
            'project_id' => $otherProjectId, 'title' => 'Submitted other task', 'task_code' => 'SU-T1',
            'assigned_employee_id' => $otherEmployeeId,
        ]);

        $this->postJson("/api/v1/attendance/work-sessions/{$session}/end", [
            'work_summary' => [['project_task_id' => $otherTaskId, 'minutes' => 20, 'work_done' => 'Late work after TCR submission.']],
        ])->assertOk()
            ->assertJsonPath('data.work_summary_outcome.tcr_status', 'submitted')
            ->assertJsonPath('data.work_summary_outcome.entries_added', 0)
            ->assertJsonPath('data.work_summary_outcome.total_minutes', 20);
        $this->assertNotNull(DB::table('attendance_sessions')->where('id', $session)->value('check_out_at_utc'));

        $fallback = DB::table('attendance_session_work_summaries')
            ->where('attendance_session_id', $session)->first();
        $this->assertSame('draft', $fallback->status);
        $this->assertNull($fallback->submitted_at_utc);
        $this->assertNull($fallback->submitted_by_user_id);
        $this->assertSame(20, (int) $fallback->regular_minutes);
        $this->assertStringContainsString('Late work after TCR submission.', $fallback->completed_work);

        // The submitted TCR itself is untouched.
        $this->assertSame(1, DB::table('tcr_entries')->where('daily_tcr_report_id', $reportId)->count());
        $this->assertSame(60, (int) DB::table('tcr_entries')->where('daily_tcr_report_id', $reportId)->sum('duration_minutes'));
    }

    public function test_long_logout_note_is_truncated_in_work_description_but_kept_full_in_work_completed(): void
    {
        $worker = $this->logoutWorker('longnote');
        $session = $this->logoutSession($worker, 1, $worker['now']->subMinutes(59));
        $note = str_repeat('Detailed logout note. ', 75); // 1650 chars, trimmed below
        $note = mb_substr(trim($note), 0, 1500);
        $this->assertSame(1500, mb_strlen($note));

        $this->postJson("/api/v1/attendance/work-sessions/{$session}/end", [
            'work_summary' => [['minutes' => 10, 'work_done' => $note]],
        ])->assertOk()->assertJsonPath('data.work_summary_outcome.tcr_status', 'draft');

        $entry = DB::table('tcr_entries')->where('employee_id', $worker['employee_id'])->first();
        $this->assertSame(1000, mb_strlen($entry->work_description));
        $this->assertSame($note, $entry->work_completed);
    }

    public function test_activity_sync_rejects_a_non_system_work_lease(): void
    {
        // Yash's check (2026-12-13): an employee who works ONLY in Non
        // System Work must produce zero Electron tracking. The desktop
        // engine never becomes eligible (see activity.test.cjs: an all-day
        // Non System Work session records zero intervals), the heartbeat
        // issues no lease outside System Work, and the server rejects any
        // activity batch whose lease points at a Non System Work interval.
        $empUser = User::factory()->create([
            'email' => 'nsw@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $empId = DB::table('employees')->insertGetId([
            'user_id' => $empUser->id, 'employee_number' => 'EMP-NSW', 'full_name' => 'Nsw Worker',
            'official_email' => 'nsw@example.com', 'status' => 'active',
        ]);
        $now = CarbonImmutable::now('UTC');
        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $empId, 'work_date' => $now->toDateString(), 'work_timezone' => 'Asia/Kolkata', 'status' => 'present',
        ]);
        $sessId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $empId,
            'check_in_at_utc' => $now->subHour()->format('Y-m-d H:i:s.u'),
            'work_mode' => 'remote', 'status' => 'active',
        ]);
        $modeId = DB::table('attendance_work_mode_intervals')->insertGetId([
            'employee_id' => $empId, 'attendance_day_id' => $dayId, 'attendance_session_id' => $sessId,
            'mode' => 'NON_SYSTEM_WORK', 'non_system_category' => 'meeting',
            'started_at_utc' => $now->subMinutes(30)->format('Y-m-d H:i:s.u'),
        ]);
        $accessSessionId = DB::table('system_access_sessions')->insertGetId([
            'user_id' => $empUser->id, 'employee_id' => $empId,
            'session_fingerprint' => hash('sha256', 'nsw-test-session'),
            'status' => 'active',
            'logged_in_at_utc' => $now->subHour()->format('Y-m-d H:i:s.u'),
            'created_at' => $now->format('Y-m-d H:i:s.u'),
            'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ]);
        $deviceId = DB::table('desktop_devices')->insertGetId([
            'employee_id' => $empId, 'device_name' => 'Win', 'status' => 'active',
            'access_token_id' => 101,
            'credential_expires_at_utc' => $now->addDays(30)->format('Y-m-d H:i:s.u'),
            'last_heartbeat_at_utc' => $now->format('Y-m-d H:i:s.u'),
        ]);

        $lease = app(\App\Services\Desktop\OfflineAuthorizationLease::class)->issue([
            'device_id' => $deviceId, 'employee_id' => $empId,
            'system_access_session_id' => $accessSessionId,
            'attendance_session_id' => $sessId, 'attendance_day_id' => $dayId,
            'work_mode_interval_id' => $modeId,
            'issued_at_utc' => $now->format('Y-m-d\TH:i:s.u\Z'),
            'expires_at_utc' => $now->addMinutes(5)->format('Y-m-d\TH:i:s.u\Z'),
        ]);
        $start = $now->addSecond();
        $rejected = false;
        try {
            app(\App\Services\Desktop\DesktopActivitySyncService::class)->sync(
                $empUser->fresh(),
                \App\Models\DesktopDevice::query()->findOrFail($deviceId),
                [
                    'attendance_session_id' => $sessId,
                    'offline_lease' => $lease,
                    'intervals' => [[
                        'client_event_uuid' => (string) Str::uuid(),
                        'activity_state' => 'system_active',
                        'connection_state' => 'connected',
                        'started_at_utc' => $start->format('Y-m-d\TH:i:s.u\Z'),
                        'ended_at_utc' => $start->addSeconds(5)->format('Y-m-d\TH:i:s.u\Z'),
                    ]],
                ],
                101,
            );
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            // Expected: the sync only accepts System Work intervals.
            $rejected = true;
        }
        $this->assertTrue($rejected, 'Activity sync against a Non System Work interval must be rejected.');
        if (Schema::hasTable('desktop_activity_intervals')) {
            $this->assertSame(0, DB::table('desktop_activity_intervals')->count());
        }
    }

    public function test_reconciliation_has_no_false_exceptions_for_non_system_work_or_heartbeat_lost_interval(): void
    {
        Permission::findOrCreate('attendance.reconciliation.run', 'web');
        Permission::findOrCreate('attendance.history.view.all', 'web');
        $hrRole = Role::findOrCreate('HR', 'web');
        $hrRole->syncPermissions(['attendance.reconciliation.run', 'attendance.history.view.all']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $hrUser = User::factory()->create([
            'email' => 'hr-rec@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $hrUser->assignRole($hrRole);
        $this->selectWorkspaceForTest($hrUser, 'HR');

        $empUser = User::factory()->create([
            'email' => 'emp-rec@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $empId = DB::table('employees')->insertGetId([
            'user_id' => $empUser->id, 'employee_number' => 'EMP-REC', 'full_name' => 'Rec Worker',
            'official_email' => 'emp-rec@example.com', 'status' => 'active',
        ]);

        $workDate = '2026-12-08';
        $inUtc = CarbonImmutable::parse('2026-12-08 04:00:00', 'UTC');
        $outUtc = CarbonImmutable::parse('2026-12-08 13:00:00', 'UTC');

        $pIn = DB::table('biometric_attendance_punches')->insertGetId(['employee_id' => $empId, 'occurred_at_utc' => $inUtc]);
        $pOut = DB::table('biometric_attendance_punches')->insertGetId(['employee_id' => $empId, 'occurred_at_utc' => $outUtc]);
        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $empId, 'work_date' => $workDate, 'work_timezone' => 'Asia/Kolkata', 'status' => 'present',
        ]);
        $sessId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $empId,
            'check_in_at_utc' => $inUtc, 'check_out_at_utc' => $outUtc,
            'check_in_punch_id' => $pIn, 'check_out_punch_id' => $pOut,
            'work_mode' => 'office', 'status' => 'completed',
        ]);
        DB::table('system_access_sessions')->insert([
            'user_id' => $empUser->id, 'employee_id' => $empId, 'web_session_id' => 'tok-rec',
            'logged_in_at_utc' => $inUtc, 'logged_out_at_utc' => $outUtc, 'status' => 'completed',
        ]);
        $tcrId = DB::table('daily_tcr_reports')->insertGetId([
            'employee_id' => $empId, 'work_date' => $workDate, 'version' => 1, 'status' => 'approved',
        ]);
        DB::table('tcr_entries')->insert([
            'daily_tcr_report_id' => $tcrId, 'employee_id' => $empId, 'duration_minutes' => 480,
        ]);
        // Both a NON_SYSTEM_WORK interval and a heartbeat_lost-closed interval
        DB::table('attendance_work_mode_intervals')->insert([
            [
                'employee_id' => $empId, 'attendance_day_id' => $dayId, 'attendance_session_id' => $sessId,
                'mode' => 'SYSTEM_WORK', 'started_at_utc' => $inUtc, 'ended_at_utc' => $inUtc->addHours(3),
                'ended_reason' => 'heartbeat_lost',
            ],
            [
                'employee_id' => $empId, 'attendance_day_id' => $dayId, 'attendance_session_id' => $sessId,
                'mode' => 'NON_SYSTEM_WORK', 'started_at_utc' => $inUtc->addHours(4), 'ended_at_utc' => $outUtc,
                'ended_reason' => 'check_out',
            ],
        ]);

        $result = app(\App\Services\Attendance\AttendanceReconciliationService::class)->reconcile($hrUser->fresh(), $dayId);
        $this->assertSame('present', $result->biometric_status);
        $this->assertSame('present', $result->system_session_status);
        $this->assertSame(0, DB::table('attendance_exceptions')->where('attendance_day_id', $dayId)->count());
    }

    public function test_invalid_checkins_report_respects_deploy_date_cutoff_and_exports_csv_without_modifying_rows(): void
    {
        Permission::findOrCreate('attendance.reports.view.all', 'web');
        $adminRole = Role::findOrCreate('Admin', 'web');
        $adminRole->syncPermissions(['attendance.reports.view.all']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $admin = User::factory()->create(['email' => 'admin-csv@example.com', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $admin->assignRole($adminRole);
        DB::table('employees')->insert([
            'user_id' => $admin->id, 'employee_number' => 'EMP-ADM-CSV', 'full_name' => 'Admin CSV',
            'official_email' => 'admin-csv@example.com', 'status' => 'active',
        ]);
        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($admin, 'Admin');
        Sanctum::actingAs($admin->fresh(), [], 'web');

        $empUser = User::factory()->create(['email' => 'bhardwaj@example.com', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $empId = DB::table('employees')->insertGetId([
            'user_id' => $empUser->id, 'employee_number' => 'EMP-BH', 'full_name' => 'Bhardwaj',
            'official_email' => 'bhardwaj@example.com', 'status' => 'active',
        ]);
        $dayId = DB::table('attendance_days')->insertGetId(['employee_id' => $empId, 'work_date' => '2026-12-09', 'work_timezone' => 'Asia/Kolkata', 'status' => 'present']);

        // Legacy session before deploy cutoff
        $legacySess = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $empId,
            'check_in_at_utc' => '2026-12-01 08:00:00', 'work_mode' => 'office', 'status' => 'completed',
        ]);
        DB::table('attendance_work_mode_intervals')->insert([
            'employee_id' => $empId, 'attendance_day_id' => $dayId, 'attendance_session_id' => $legacySess,
            'mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01 08:00:00', 'ended_at_utc' => '2026-12-01 17:00:00',
        ]);

        // Active session after deploy cutoff (e.g., Bhardwaj 02:04 pm IST = 08:34 UTC)
        $activeSess = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $empId,
            'check_in_at_utc' => '2026-12-09 08:34:00', 'work_mode' => 'office', 'status' => 'active',
        ]);
        DB::table('attendance_work_mode_intervals')->insert([
            'employee_id' => $empId, 'attendance_day_id' => $dayId, 'attendance_session_id' => $activeSess,
            'mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-09 08:34:00', 'ended_at_utc' => null,
        ]);

        config()->set('desktop.invalid_checkins_feature_deployed_at', '2026-12-09T00:00:00Z');
        $this->getJson('/api/v1/attendance/system-work/invalid-checkins')
            ->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.flagged_only', true)
            ->assertJsonPath('data.items.0.attendance_session_id', $activeSess);

        $this->getJson('/api/v1/attendance/system-work/invalid-checkins?include_legacy=1')
            ->assertOk()
            ->assertJsonPath('data.count', 2);

        $csvRes = $this->get('/api/v1/attendance/system-work/invalid-checkins?format=csv');
        $csvRes->assertOk();
        $this->assertStringContainsString('flagged_no_desktop_binding', $csvRes->streamedContent());
        // Active session remains untouched
        $this->assertSame('active', DB::table('attendance_sessions')->where('id', $activeSess)->value('status'));
    }

    public function test_legacy_unpaired_session_report_is_read_only_and_restricted_to_hr(): void
    {
        Permission::findOrCreate('attendance.history.view.all', 'web');
        $hrRole = Role::findOrCreate('HR', 'web');
        $hrRole->syncPermissions(['attendance.history.view.all']);
        $employeeRole = Role::findOrCreate('Employee', 'web');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $hrUser = User::factory()->create([
            'email' => 'legacy-reviewer@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $hrUser->assignRole($hrRole);
        DB::table('employees')->insert([
            'user_id' => $hrUser->id, 'employee_number' => 'EMP-LEGACY-HR',
            'full_name' => 'Legacy Report HR', 'official_email' => $hrUser->email, 'status' => 'active',
        ]);
        $employeeUser = User::factory()->create([
            'email' => 'legacy-employee@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $employeeUser->assignRole($employeeRole);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $employeeUser->id, 'employee_number' => 'EMP-LEGACY-REPORT',
            'full_name' => 'Legacy Report Employee', 'official_email' => $employeeUser->email, 'status' => 'active',
        ]);
        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $employeeId, 'work_date' => '2026-12-01',
            'work_timezone' => 'Asia/Kolkata', 'status' => 'present',
        ]);
        $sessionId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $employeeId,
            'check_in_at_utc' => '2026-12-01 03:30:00', 'check_in_source' => 'manual_entry',
            'work_mode' => 'office', 'status' => 'active',
        ]);
        DB::table('legacy_attendance_session_flags')->insert([
            'attendance_session_id' => $sessionId, 'employee_id' => $employeeId,
            'check_in_at_utc' => '2026-12-01 03:30:00', 'work_mode' => 'office',
            'reason' => 'no paired device', 'flagged_at_utc' => '2026-12-09 00:00:00',
        ]);

        $sessionBefore = DB::table('attendance_sessions')->where('id', $sessionId)->first();
        $flagsBefore = DB::table('legacy_attendance_session_flags')->get()->toArray();
        $this->selectWorkspaceForTest($hrUser, 'HR');
        app('auth')->forgetGuards();
        Sanctum::actingAs($hrUser, [], 'web');
        $report = $this->getJson('/api/v1/attendance/admin/legacy-unpaired-sessions')->assertOk();
        $cacheControl = strtolower((string) $report->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $report
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.employee_id', $employeeId)
            ->assertJsonPath('data.0.attendance_session_id', $sessionId)
            ->assertJsonPath('data.0.mode', 'office')
            ->assertJsonPath('data.0.reason', 'no paired device');

        $this->assertEquals($sessionBefore, DB::table('attendance_sessions')->where('id', $sessionId)->first());
        $this->assertEquals($flagsBefore, DB::table('legacy_attendance_session_flags')->get()->toArray());

        $this->selectWorkspaceForTest($employeeUser, 'Employee');
        app('auth')->forgetGuards();
        Sanctum::actingAs($employeeUser, [], 'web');
        $this->getJson('/api/v1/attendance/admin/legacy-unpaired-sessions')->assertForbidden();
        $this->assertEquals($sessionBefore, DB::table('attendance_sessions')->where('id', $sessionId)->first());
        $this->assertEquals($flagsBefore, DB::table('legacy_attendance_session_flags')->get()->toArray());
    }

    public function test_companion_token_requires_pairing_flow_and_91st_heartbeat_returns_429(): void
    {
        Permission::findOrCreate('desktop.devices.manage-own', 'web');
        $empRole = Role::findOrCreate('Employee', 'web');
        $empRole->syncPermissions(['desktop.devices.manage-own']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $empUser = User::factory()->create([
            'email' => 'rl@example.com', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $empUser->assignRole($empRole);
        $empId = DB::table('employees')->insertGetId([
            'user_id' => $empUser->id, 'employee_number' => 'EMP-RL', 'full_name' => 'Rate Limit',
            'official_email' => 'rl@example.com', 'status' => 'active',
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $empId, 'status' => 'approved']);
        config()->set('app.env', 'local');
        config()->set('desktop.allow_loopback_http', true);
        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($empUser, 'Employee');
        Sanctum::actingAs($empUser->fresh(), [], 'web');

        $uuid = (string) Str::uuid();
        // Real enrollment -> consume flow issues desktop:companion token
        $enrollRes = $this->postJson('/api/v1/desktop/enrollments', [
            'client_device_uuid' => $uuid, 'device_name' => 'Win', 'platform' => 'windows',
        ]);
        $this->assertSame(201, $enrollRes->status(), $enrollRes->getContent());
        $pairingCode = $enrollRes->json('data.pairing_code');

        // Cannot mint desktop:companion token without valid pairing code
        $this->postJson('https://localhost/api/v1/desktop/enrollments/consume', [
            'pairing_code' => 'forged-code', 'client_device_uuid' => $uuid,
        ])->assertStatus(422);

        $consumeRes = $this->postJson('https://localhost/api/v1/desktop/enrollments/consume', [
            'pairing_code' => $pairingCode, 'client_device_uuid' => $uuid,
        ])->assertStatus(201);
        $token = $consumeRes->json('data.access_token');
        $this->assertNotEmpty($token);

        // One-time pairing code cannot be reused
        $this->postJson('https://localhost/api/v1/desktop/enrollments/consume', [
            'pairing_code' => $pairingCode, 'client_device_uuid' => $uuid,
        ])->assertStatus(422);

        // 90 heartbeats succeed, 91st returns 429
        $this->travel(2)->minutes();
        $accessSessionId = DB::table('system_access_sessions')->insertGetId([
            'user_id' => $empUser->id, 'employee_id' => $empId, 'web_session_id' => 'rl-sess',
            'logged_in_at_utc' => now('UTC')->subMinutes(5), 'status' => 'active',
        ]);
        app('auth')->forgetGuards();
        $hbPayload = [
            'activity_state' => 'system_active',
            'work_state' => 'system_work',
            'client_time_utc' => now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'system_access_session_id' => $accessSessionId,
        ];
        for ($i = 1; $i <= 90; $i++) {
            $this->withToken($token)->postJson('https://localhost/api/v1/desktop/heartbeat', $hbPayload)->assertOk();
        }
        $this->withToken($token)->postJson('https://localhost/api/v1/desktop/heartbeat', $hbPayload)->assertStatus(429);
    }

    /** @return array{user: User, employee_id: int, device_id: int, access_session_id: int, role_id: int} */
    private function bindingResilienceFixture(string $suffix): array
    {
        $role = Role::findOrCreate('Employee', 'web');
        $user = User::factory()->create([
            'email' => "binding-{$suffix}@example.com", 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $user->id, 'employee_number' => 'EMP-BIND-'.strtoupper($suffix),
            'full_name' => 'Binding Worker', 'official_email' => "binding-{$suffix}@example.com",
            'status' => 'active',
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $employeeId, 'status' => 'approved']);
        $now = CarbonImmutable::now('UTC');
        // Same-browser fixture (2026-12-14 locality): session browser
        // identity matches the device's last confirmed hash, so
        // self-heal is the legitimate same-browser path.
        $browserHash = hash('sha256', str_repeat('a', 64));
        $accessSessionId = DB::table('system_access_sessions')->insertGetId([
            'user_id' => $user->id, 'employee_id' => $employeeId,
            'session_fingerprint' => hash('sha256', 'binding-session-'.$suffix),
            'browser_fingerprint_hash' => $browserHash,
            'status' => 'active',
            'logged_in_at_utc' => $now->subMinutes(10)->format('Y-m-d H:i:s.u'),
            'created_at' => $now->format('Y-m-d H:i:s.u'),
            'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ]);
        $deviceId = DB::table('desktop_devices')->insertGetId([
            'employee_id' => $employeeId, 'device_name' => 'Win', 'status' => 'active',
            'access_token_id' => 202,
            'last_confirmed_browser_fingerprint_hash' => $browserHash,
            'credential_expires_at_utc' => $now->addDays(30)->format('Y-m-d H:i:s.u'),
            'last_heartbeat_at_utc' => $now->format('Y-m-d H:i:s.u'),
        ]);

        return ['user' => $user, 'employee_id' => $employeeId, 'device_id' => $deviceId,
            'access_session_id' => $accessSessionId, 'role_id' => (int) $role->id];
    }

    private function putConfirmedBinding(array $fixture): void
    {
        \Illuminate\Support\Facades\Cache::store('database')->put(
            'desktop:session-handoff:active-session:'.$fixture['device_id'],
            [
                'system_access_session_id' => $fixture['access_session_id'],
                'employee_id' => $fixture['employee_id'],
                'user_id' => $fixture['user']->id,
                'workspace_role_id' => $fixture['role_id'],
                'mfa_confirmed_at_utc' => null,
                'mfa_secret_digest' => null,
                'confirmed' => true,
            ],
            3600,
        );
    }

    public function test_heartbeat_with_stale_session_id_keeps_confirmed_binding(): void
    {
        // 2026-12-13: connected at 23:26 IST, clock-in blocked 27s later
        // with DESKTOP_NOT_CONNECTED. A heartbeat carrying a stale/zero
        // session id deleted the confirmed binding. The server binding is
        // now the authority: the heartbeat honours it and reports the bound
        // session so the companion syncs its credentials.
        $fixture = $this->bindingResilienceFixture('stale');
        $this->putConfirmedBinding($fixture);
        $service = app(\App\Services\Desktop\DesktopDeviceService::class);
        $device = \App\Models\DesktopDevice::query()->findOrFail($fixture['device_id']);

        foreach ([0, 999999] as $sentSessionId) {
            $response = $service->heartbeat($fixture['user']->fresh(), $device->fresh(), [
                'activity_state' => 'unknown',
                'client_time_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
                'system_access_session_id' => $sentSessionId,
            ], 202);
            $this->assertTrue($response['browser_session_active']);
            $this->assertSame($fixture['access_session_id'], $response['system_access_session_id']);
        }

        $binding = \Illuminate\Support\Facades\Cache::store('database')
            ->get('desktop:session-handoff:active-session:'.$fixture['device_id']);
        $this->assertIsArray($binding);
        $this->assertTrue($binding['confirmed']);
    }

    public function test_heartbeat_without_binding_self_heals_via_pending_handoff(): void
    {
        // No binding at all (dropped, deploy, re-login) but the portal
        // session is alive: the heartbeat hands back a pending handoff,
        // the companion consumes it, and the next heartbeat is linked —
        // no Connect click, no re-login.
        $fixture = $this->bindingResilienceFixture('heal');
        $service = app(\App\Services\Desktop\DesktopDeviceService::class);
        $device = \App\Models\DesktopDevice::query()->findOrFail($fixture['device_id']);
        $payload = [
            'activity_state' => 'unknown',
            'client_time_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'system_access_session_id' => 0,
        ];

        $response = $service->heartbeat($fixture['user']->fresh(), $device->fresh(), $payload, 202);
        $this->assertFalse($response['browser_session_active']);
        $this->assertIsString($response['pending_handoff_code']);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $response['pending_handoff_code']);

        $consumed = app(\App\Services\Desktop\DesktopSessionHandoffService::class)->consume(
            $fixture['user']->fresh(), $device->fresh(),
            ['handoff_code' => $response['pending_handoff_code']], 202,
        );
        $this->assertSame($fixture['access_session_id'], $consumed['system_access_session_id']);

        $response = $service->heartbeat($fixture['user']->fresh(), $device->fresh(), $payload, 202);
        $this->assertTrue($response['browser_session_active']);
        $this->assertSame($fixture['access_session_id'], $response['system_access_session_id']);
    }

    public function test_bound_session_validation_never_deletes_the_binding(): void
    {
        // A read check must not destroy state: even when the bound browser
        // session has closed, validation returns false and leaves the
        // binding in place for the next issue to replace.
        $fixture = $this->bindingResilienceFixture('pure');
        $this->putConfirmedBinding($fixture);
        DB::table('system_access_sessions')->where('id', $fixture['access_session_id'])
            ->update(['status' => 'closed', 'logged_out_at_utc' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u')]);

        $handoffs = app(\App\Services\Desktop\DesktopSessionHandoffService::class);
        $this->assertFalse($handoffs->isBoundSessionActive(
            $fixture['device_id'], $fixture['employee_id'],
            $fixture['access_session_id'], CarbonImmutable::now('UTC'),
        ));
        $binding = \Illuminate\Support\Facades\Cache::store('database')
            ->get('desktop:session-handoff:active-session:'.$fixture['device_id']);
        $this->assertIsArray($binding);
        $this->assertTrue($binding['confirmed']);
    }


    public function test_transient_binding_validation_failure_preserves_confirmed_binding(): void
    {
        // Slow-DB flip (2026-12-14): the portal session row is still
        // active but its pulse timestamp is stale, so binding validation
        // fails for this heartbeat. Self-heal must NOT overwrite the
        // confirmed binding with an unconfirmed one — that turned a
        // transient flip into a real disconnect. Once the pulse is fresh
        // again the same binding validates with no re-link.
        $fixture = $this->bindingResilienceFixture('transient');
        $this->putConfirmedBinding($fixture);
        DB::table('system_access_sessions')->where('id', $fixture['access_session_id'])
            ->update(['updated_at' => CarbonImmutable::now('UTC')->subHours(5)->format('Y-m-d H:i:s.u')]);
        $service = app(\App\Services\Desktop\DesktopDeviceService::class);
        $device = \App\Models\DesktopDevice::query()->findOrFail($fixture['device_id']);
        $payload = [
            'activity_state' => 'unknown',
            'client_time_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'system_access_session_id' => 0,
        ];

        $response = $service->heartbeat($fixture['user']->fresh(), $device->fresh(), $payload, 202);
        $this->assertFalse($response['browser_session_active']);
        $this->assertNull($response['pending_handoff_code']);
        $binding = \Illuminate\Support\Facades\Cache::store('database')
            ->get('desktop:session-handoff:active-session:'.$fixture['device_id']);
        $this->assertIsArray($binding);
        $this->assertTrue($binding['confirmed']);
        $this->assertSame($fixture['access_session_id'], $binding['system_access_session_id']);

        DB::table('system_access_sessions')->where('id', $fixture['access_session_id'])
            ->update(['updated_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u')]);
        $response = $service->heartbeat($fixture['user']->fresh(), $device->fresh(), $payload, 202);
        $this->assertTrue($response['browser_session_active']);
    }

    public function test_pending_handoff_ttl_is_at_least_600_seconds(): void
    {
        // Even if config is lowered, a pending handoff must survive a slow
        // round trip (observed expiring at ~90s under load).
        config(['desktop.session_handoff_ttl_seconds' => 90]);
        $fixture = $this->bindingResilienceFixture('ttl');
        $service = app(\App\Services\Desktop\DesktopDeviceService::class);
        $device = \App\Models\DesktopDevice::query()->findOrFail($fixture['device_id']);
        $response = $service->heartbeat($fixture['user']->fresh(), $device->fresh(), [
            'activity_state' => 'unknown',
            'client_time_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'system_access_session_id' => 0,
        ], 202);
        $this->assertIsString($response['pending_handoff_code']);
        $handoff = \Illuminate\Support\Facades\Cache::store('database')
            ->get('desktop:session-handoff:code:'.hash('sha256', $response['pending_handoff_code']));
        $this->assertIsArray($handoff);
        $expiresIn = CarbonImmutable::parse($handoff['expires_at_utc'])->getTimestamp()
            - CarbonImmutable::now('UTC')->getTimestamp();
        $this->assertGreaterThanOrEqual(590, $expiresIn);
    }

    public function test_after_hours_office_session_heartbeat_authorizes_collection_without_location(): void
    {
        // 2026-12-13 23:45 IST: Yash clocked in after hours (office mode,
        // correctly no location asked), selected System Work, stayed idle —
        // and Electron tracked nothing. The heartbeat withheld the
        // collection lease pending office location verification, violating
        // the rule that outside the shift no location may be demanded.
        // Pin the clock after the common shift (office hours 09:00-18:00):
        // the lease must issue with no location at all.
        $afterHours = CarbonImmutable::parse('2026-12-14 20:00:00', 'Asia/Kolkata');
        CarbonImmutable::setTestNow($afterHours);
        \Carbon\Carbon::setTestNow($afterHours);
        $fixture = $this->bindingResilienceFixture('lease');
        $this->putConfirmedBinding($fixture);
        $now = CarbonImmutable::now('UTC');
        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $fixture['employee_id'],
            'work_date' => $now->setTimezone('Asia/Kolkata')->toDateString(),
            'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
        $sessionId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $fixture['employee_id'],
            'check_in_at_utc' => $now->subMinutes(10)->format('Y-m-d H:i:s.u'),
            'work_mode' => 'office', 'status' => 'active',
            'desktop_device_id' => $fixture['device_id'],
        ]);
        DB::table('attendance_work_mode_intervals')->insert([
            'employee_id' => $fixture['employee_id'], 'attendance_day_id' => $dayId,
            'attendance_session_id' => $sessionId, 'mode' => 'SYSTEM_WORK',
            'started_at_utc' => $now->subMinutes(9)->format('Y-m-d H:i:s.u'),
        ]);

        $response = app(\App\Services\Desktop\DesktopDeviceService::class)->heartbeat(
            $fixture['user']->fresh(),
            \App\Models\DesktopDevice::query()->findOrFail($fixture['device_id']),
            [
                'activity_state' => 'system_idle',
                'client_time_utc' => $now->format('Y-m-d\TH:i:s.u\Z'),
                'system_access_session_id' => 0,
                'location_sharing_enabled' => false,
            ],
            202,
        );

        $this->assertTrue($response['browser_session_active']);
        $this->assertSame('system_work', $response['work_state']);
        $this->assertFalse($response['location_sample_required']);
        $this->assertTrue($response['authorized_for_collection']);
        $this->assertNotNull($response['offline_authorization']);
    }

    public function test_heartbeat_reconnect_closes_disconnected_gap_and_resumes_system_work(): void
    {
        // Disconnect gap (2026-12-13 23:08 IST): heartbeat loss opened a
        // NON_SYSTEM_WORK desktop-disconnected gap; the next heartbeat with
        // a valid binding closes it and resumes SYSTEM_WORK in the same
        // cycle, so collection is authorized again immediately. Pinned
        // after the common shift so no office location sample is demanded.
        $afterHours = CarbonImmutable::parse('2026-12-14 20:00:00', 'Asia/Kolkata');
        CarbonImmutable::setTestNow($afterHours);
        \Carbon\Carbon::setTestNow($afterHours);
        $fixture = $this->bindingResilienceFixture('gap');
        $this->putConfirmedBinding($fixture);
        $now = CarbonImmutable::now('UTC');
        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $fixture['employee_id'],
            'work_date' => $now->setTimezone('Asia/Kolkata')->toDateString(),
            'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
        $sessionId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $fixture['employee_id'],
            'check_in_at_utc' => $now->subHour()->format('Y-m-d H:i:s.u'),
            'work_mode' => 'office', 'status' => 'active',
            'desktop_device_id' => $fixture['device_id'],
        ]);
        DB::table('attendance_work_mode_intervals')->insert([
            'employee_id' => $fixture['employee_id'], 'attendance_day_id' => $dayId,
            'attendance_session_id' => $sessionId, 'mode' => 'SYSTEM_WORK',
            'started_at_utc' => $now->subHour()->format('Y-m-d H:i:s.u'),
            'ended_at_utc' => $now->subMinutes(20)->format('Y-m-d H:i:s.u'),
            'ended_reason' => 'heartbeat_lost',
        ]);
        DB::table('attendance_work_mode_intervals')->insert([
            'employee_id' => $fixture['employee_id'], 'attendance_day_id' => $dayId,
            'attendance_session_id' => $sessionId, 'mode' => 'NON_SYSTEM_WORK',
            'non_system_category' => 'desktop_disconnected',
            'description' => 'Desktop disconnected',
            'started_at_utc' => $now->subMinutes(20)->format('Y-m-d H:i:s.u'),
        ]);

        $response = app(\App\Services\Desktop\DesktopDeviceService::class)->heartbeat(
            $fixture['user']->fresh(),
            \App\Models\DesktopDevice::query()->findOrFail($fixture['device_id']),
            [
                'activity_state' => 'system_active',
                'client_time_utc' => $now->format('Y-m-d\TH:i:s.u\Z'),
                'system_access_session_id' => $fixture['access_session_id'],
                'location_sharing_enabled' => false,
            ],
            202,
        );

        $this->assertTrue($response['browser_session_active']);
        $this->assertSame('system_work', $response['work_state']);
        $this->assertTrue($response['authorized_for_collection']);
        $modes = DB::table('attendance_work_mode_intervals')
            ->where('attendance_session_id', $sessionId)->orderBy('started_at_utc')->get();
        $this->assertCount(3, $modes);
        $this->assertSame('NON_SYSTEM_WORK', $modes[1]->mode);
        $this->assertSame('switched', $modes[1]->ended_reason);
        $this->assertNotNull($modes[1]->ended_at_utc);
        $this->assertSame('SYSTEM_WORK', $modes[2]->mode);
        $this->assertNull($modes[2]->ended_at_utc);
        $this->assertNull(DB::table('attendance_sessions')->where('id', $sessionId)->value('check_out_at_utc'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'attendance.work_mode.desktop_reconnected')->count());
    }

    // ---- Lease authorization reasons (2026-12-14 Yash video) ----
    // Companion showed "Browser session linked; collection paused" +
    // generic "server has not authorized" while he was simply not
    // clocked in (session 16 out 12:13 IST, no new clock-in). Every
    // heartbeat must now carry the exact machine code + next action.

    private function leaseHeartbeat(array $fixture, CarbonImmutable $now, array $extra = []): array
    {
        return app(\App\Services\Desktop\DesktopDeviceService::class)->heartbeat(
            $fixture['user']->fresh(),
            \App\Models\DesktopDevice::query()->findOrFail($fixture['device_id']),
            [
                'activity_state' => 'system_active',
                'client_time_utc' => $now->format('Y-m-d\TH:i:s.u\Z'),
                'system_access_session_id' => $fixture['access_session_id'],
                'location_sharing_enabled' => false,
                ...$extra,
            ],
            202,
        );
    }

    private function leaseSession(array $fixture, CarbonImmutable $now, string $workMode, string $activityMode, ?string $category = null): int
    {
        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $fixture['employee_id'],
            'work_date' => $now->setTimezone('Asia/Kolkata')->toDateString(),
            'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
        $sessionId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $fixture['employee_id'],
            'check_in_at_utc' => $now->subMinutes(10)->format('Y-m-d H:i:s.u'),
            'work_mode' => $workMode, 'status' => 'active',
            'desktop_device_id' => $fixture['device_id'],
        ]);
        DB::table('attendance_work_mode_intervals')->insert([
            'employee_id' => $fixture['employee_id'], 'attendance_day_id' => $dayId,
            'attendance_session_id' => $sessionId, 'mode' => $activityMode,
            'non_system_category' => $category,
            'started_at_utc' => $now->subMinutes(9)->format('Y-m-d H:i:s.u'),
        ]);

        return $sessionId;
    }

    public function test_heartbeat_without_clock_in_reports_no_active_session_and_records_app_version(): void
    {
        $now = CarbonImmutable::parse('2026-12-14T08:36:00Z'); // Mon 14:06 IST
        CarbonImmutable::setTestNow($now);
        \Carbon\Carbon::setTestNow($now);
        $fixture = $this->bindingResilienceFixture('noclockin');
        $this->putConfirmedBinding($fixture);

        $response = $this->leaseHeartbeat($fixture, $now, ['app_version' => '0.1.17']);

        $this->assertTrue($response['browser_session_active']);
        $this->assertFalse($response['authorized_for_collection']);
        $this->assertSame('NO_ACTIVE_SESSION', $response['authorization_reason_code']);
        $this->assertNull($response['work_state_since_utc']);
        $this->assertStringContainsString('not clocked in', $response['authorization_message']);
        $this->assertStringContainsString('Clock in', $response['authorization_next_action']);
        $this->assertNull($response['offline_authorization']);
        $this->assertSame('0.1.17', DB::table('desktop_devices')->where('id', $fixture['device_id'])->value('app_version'));
    }

    public function test_heartbeat_non_system_work_reports_reason_then_system_work_wfh_authorizes_in_office_hours(): void
    {
        $now = CarbonImmutable::parse('2026-12-14T04:30:00Z'); // Mon 10:00 IST, common shift 09-18
        CarbonImmutable::setTestNow($now);
        \Carbon\Carbon::setTestNow($now);
        $fixture = $this->bindingResilienceFixture('wfhlease');
        $this->putConfirmedBinding($fixture);
        DB::table('employee_wfh_requests')->insert([
            'employee_id' => $fixture['employee_id'], 'status' => 'approved',
            'starts_at_utc' => $now->subDay()->format('Y-m-d H:i:s.u'),
            'ends_at_utc' => $now->addDay()->format('Y-m-d H:i:s.u'),
        ]);
        $sessionId = $this->leaseSession($fixture, $now, 'remote', 'NON_SYSTEM_WORK', 'meeting');

        $response = $this->leaseHeartbeat($fixture, $now);
        $this->assertFalse($response['authorized_for_collection']);
        $this->assertSame('NON_SYSTEM_WORK', $response['authorization_reason_code']);
        $this->assertSame('non_system_work', $response['work_state']);
        $this->assertSame('meeting', $response['non_system_category']);
        $this->assertSame($sessionId, $response['attendance_session_id']);
        // Mode interval began 9 minutes ago: the companion backdates
        // its non-system paused segment to this exact start so its
        // total matches the dashboard declared-non-system bucket.
        $this->assertSame($now->subMinutes(9)->format('Y-m-d\TH:i:s.u\Z'), $response['work_state_since_utc']);

        DB::table('attendance_work_mode_intervals')->where('attendance_session_id', $sessionId)
            ->update(['ended_at_utc' => $now->format('Y-m-d H:i:s.u'), 'ended_reason' => 'switched']);
        $dayId = (int) DB::table('attendance_sessions')->where('id', $sessionId)->value('attendance_day_id');
        DB::table('attendance_work_mode_intervals')->insert([
            'employee_id' => $fixture['employee_id'], 'attendance_day_id' => $dayId,
            'attendance_session_id' => $sessionId, 'mode' => 'SYSTEM_WORK',
            'started_at_utc' => $now->format('Y-m-d H:i:s.u'),
        ]);

        $response = $this->leaseHeartbeat($fixture, $now);
        $this->assertTrue($response['authorized_for_collection']);
        $this->assertSame('AUTHORIZED', $response['authorization_reason_code']);
        $this->assertNotNull($response['offline_authorization']);
        $this->assertFalse($response['location_sample_required']);
    }

    public function test_heartbeat_break_pauses_lease_with_reason_and_resume_reauthorizes(): void
    {
        $now = CarbonImmutable::parse('2026-12-14T15:30:00Z'); // Mon 21:00 IST, after hours
        CarbonImmutable::setTestNow($now);
        \Carbon\Carbon::setTestNow($now);
        $fixture = $this->bindingResilienceFixture('breaklease');
        $this->putConfirmedBinding($fixture);
        $sessionId = $this->leaseSession($fixture, $now, 'office', 'SYSTEM_WORK');
        $breakId = DB::table('attendance_break_sessions')->insertGetId([
            'attendance_session_id' => $sessionId, 'employee_id' => $fixture['employee_id'],
            'break_type' => 'unscheduled', 'started_at_utc' => $now->subMinutes(5)->format('Y-m-d H:i:s.u'),
            'status' => 'active',
        ]);

        $response = $this->leaseHeartbeat($fixture, $now);
        $this->assertFalse($response['authorized_for_collection']);
        $this->assertSame('ON_BREAK', $response['authorization_reason_code']);
        $this->assertSame('break', $response['work_state']);
        $this->assertSame($now->subMinutes(5)->format('Y-m-d\TH:i:s.u\Z'), $response['work_state_since_utc']);

        DB::table('attendance_break_sessions')->where('id', $breakId)->update([
            'status' => 'ended', 'ended_at_utc' => $now->format('Y-m-d H:i:s.u'),
        ]);
        $response = $this->leaseHeartbeat($fixture, $now);
        $this->assertTrue($response['authorized_for_collection']);
        $this->assertSame('AUTHORIZED', $response['authorization_reason_code']);
    }

    public function test_remote_system_work_needs_wfh_in_office_hours_but_not_after_hours(): void
    {
        // In common-shift hours, Remote without approved WFH: no lease,
        // exact reason (never a generic refusal).
        $now = CarbonImmutable::parse('2026-12-14T04:30:00Z'); // Mon 10:00 IST
        CarbonImmutable::setTestNow($now);
        \Carbon\Carbon::setTestNow($now);
        $fixture = $this->bindingResilienceFixture('nowfh');
        $this->putConfirmedBinding($fixture);
        $this->leaseSession($fixture, $now, 'remote', 'SYSTEM_WORK');

        $response = $this->leaseHeartbeat($fixture, $now);
        $this->assertFalse($response['authorized_for_collection']);
        $this->assertSame('WFH_APPROVAL_MISSING', $response['authorization_reason_code']);
        $this->assertSame('remote', $response['session_work_mode']);
        $this->assertSame($now->subMinutes(9)->format('Y-m-d\TH:i:s.u\Z'), $response['work_state_since_utc']);

        // After hours the same Remote overtime clock-in from home must
        // authorize with no WFH approval and no location (overtime rule).
        $night = CarbonImmutable::parse('2026-12-14T15:30:00Z'); // Mon 21:00 IST
        CarbonImmutable::setTestNow($night);
        \Carbon\Carbon::setTestNow($night);
        $nightFixture = $this->bindingResilienceFixture('nightremote');
        $this->putConfirmedBinding($nightFixture);
        $this->leaseSession($nightFixture, $night, 'remote', 'SYSTEM_WORK');

        $response = $this->leaseHeartbeat($nightFixture, $night);
        $this->assertTrue($response['authorized_for_collection']);
        $this->assertSame('AUTHORIZED', $response['authorization_reason_code']);
        $this->assertNotNull($response['offline_authorization']);
        $this->assertFalse($response['location_sample_required']);
    }

    public function test_sync_rejection_carries_machine_readable_error_code(): void
    {
        // Interval recorded during user-chosen Non-System Work (the shape
        // of retained rejected rows): 422 + INTERVAL_OUTSIDE_SYSTEM_WORK.
        // Common-shift resolver (parallel work) reads shifts.code; the
        // fixture schema may not carry it yet.
        if (! Schema::hasColumn('shifts', 'code')) {
            Schema::table('shifts', function (Blueprint $table): void {
                $table->string('code')->nullable();
                $table->unsignedInteger('version')->default(1);
                $table->unsignedInteger('break_duration_minutes')->default(45);
            });
        }
        $fixture = $this->lateSyncFixture('rejectcode');
        $now = $fixture['now'];
        // Close the desktop-disconnected gap into a meeting segment so the
        // buffered interval is outside authorized System Work time.
        DB::table('attendance_work_mode_intervals')->where('id', $fixture['gap_id'])
            ->update(['non_system_category' => 'meeting']);
        try {
            $this->syncLateInterval($fixture, $now->subMinutes(90), $now->subMinutes(85));
            $this->fail('Interval outside System Work must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertSame(422, $exception->status);
            $payload = json_decode((string) $exception->response?->getContent(), true);
            $this->assertSame('INTERVAL_OUTSIDE_SYSTEM_WORK', $payload['error_code'] ?? null);
            $this->assertStringContainsString('Non-System Work', (string) ($payload['message'] ?? ''));
        }
    }

    /** @return array<string, mixed> */
    private function lateSyncFixture(string $suffix): array
    {
        $role = Role::findOrCreate('Employee', 'web');
        $user = User::factory()->create([
            'email' => "late-{$suffix}@example.com", 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $user->id, 'employee_number' => 'EMP-LATE-'.strtoupper($suffix),
            'full_name' => 'Late Worker', 'official_email' => "late-{$suffix}@example.com",
            'status' => 'active',
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $employeeId, 'status' => 'approved']);
        $now = CarbonImmutable::now('UTC');
        $checkIn = $now->subHours(2);
        $gapStart = $now->subMinutes(100);
        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $employeeId, 'work_date' => $now->toDateString(),
            'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
        $sessionId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $employeeId,
            'check_in_at_utc' => $checkIn->format('Y-m-d H:i:s.u'),
            'work_mode' => 'office', 'status' => 'active',
        ]);
        $modeId = DB::table('attendance_work_mode_intervals')->insertGetId([
            'employee_id' => $employeeId, 'attendance_day_id' => $dayId,
            'attendance_session_id' => $sessionId, 'mode' => 'SYSTEM_WORK',
            'started_at_utc' => $checkIn->format('Y-m-d H:i:s.u'),
            'ended_at_utc' => $gapStart->format('Y-m-d H:i:s.u'),
            'ended_reason' => 'heartbeat_lost',
        ]);
        $gapId = DB::table('attendance_work_mode_intervals')->insertGetId([
            'employee_id' => $employeeId, 'attendance_day_id' => $dayId,
            'attendance_session_id' => $sessionId, 'mode' => 'NON_SYSTEM_WORK',
            'non_system_category' => 'desktop_disconnected',
            'description' => 'Desktop disconnected',
            'started_at_utc' => $gapStart->format('Y-m-d H:i:s.u'),
        ]);
        $accessSessionId = DB::table('system_access_sessions')->insertGetId([
            'user_id' => $user->id, 'employee_id' => $employeeId,
            'session_fingerprint' => hash('sha256', 'late-session-'.$suffix),
            'status' => 'active',
            'logged_in_at_utc' => $now->subHours(3)->format('Y-m-d H:i:s.u'),
            'created_at' => $now->format('Y-m-d H:i:s.u'),
            'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ]);
        $deviceId = DB::table('desktop_devices')->insertGetId([
            'employee_id' => $employeeId, 'device_name' => 'Win', 'status' => 'active',
            'access_token_id' => 303,
            'credential_expires_at_utc' => $now->addDays(30)->format('Y-m-d H:i:s.u'),
            'last_heartbeat_at_utc' => $now->format('Y-m-d H:i:s.u'),
        ]);
        DB::table('attendance_sessions')->where('id', $sessionId)
            ->update(['desktop_device_id' => $deviceId]);
        // The lease lapsed long before the buffered interval was recorded:
        // issued 110m ago, expired 105m ago, interval at -90m..-85m.
        $lease = app(\App\Services\Desktop\OfflineAuthorizationLease::class)->issue([
            'device_id' => $deviceId, 'employee_id' => $employeeId,
            'system_access_session_id' => $accessSessionId,
            'attendance_session_id' => $sessionId, 'attendance_day_id' => $dayId,
            'work_mode_interval_id' => $modeId,
            'issued_at_utc' => $now->subMinutes(110)->format('Y-m-d\TH:i:s.u\Z'),
            'expires_at_utc' => $now->subMinutes(105)->format('Y-m-d\TH:i:s.u\Z'),
        ]);

        return [
            'user' => $user, 'employee_id' => $employeeId, 'device_id' => $deviceId,
            'day_id' => $dayId, 'session_id' => $sessionId, 'mode_id' => $modeId,
            'gap_id' => $gapId, 'lease' => $lease, 'now' => $now, 'check_in' => $checkIn,
        ];
    }

    private function syncLateInterval(array $fixture, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return app(\App\Services\Desktop\DesktopActivitySyncService::class)->sync(
            $fixture['user']->fresh(),
            \App\Models\DesktopDevice::query()->findOrFail($fixture['device_id']),
            [
                'attendance_session_id' => $fixture['session_id'],
                'offline_lease' => $fixture['lease'],
                'intervals' => [[
                    'client_event_uuid' => (string) Str::uuid(),
                    'activity_state' => 'system_active',
                    'connection_state' => 'offline',
                    'started_at_utc' => $start->format('Y-m-d\TH:i:s.u\Z'),
                    'ended_at_utc' => $end->format('Y-m-d\TH:i:s.u\Z'),
                ]],
            ],
            303,
        );
    }

    public function test_late_buffered_interval_syncs_after_lease_lapse_and_reconciles_gap(): void
    {
        // Tracking continuity (2026-12-13 23:03 IST): the companion kept
        // recording through a long outage; on reconnect the buffered
        // interval — recorded after its 5-minute lease lapsed, inside the
        // desktop-disconnected gap — syncs back, and the covered gap time
        // becomes SYSTEM_WORK again instead of double-counting.
        $fixture = $this->lateSyncFixture('accept');
        $now = $fixture['now'];
        $result = $this->syncLateInterval($fixture, $now->subMinutes(90), $now->subMinutes(85));

        $this->assertCount(1, $result['accepted_event_uuids']);
        $this->assertSame(1, DB::table('desktop_activity_intervals')->count());

        $modes = DB::table('attendance_work_mode_intervals')
            ->where('attendance_session_id', $fixture['session_id'])
            ->orderBy('started_at_utc')->get();
        $this->assertSame(
            ['SYSTEM_WORK', 'NON_SYSTEM_WORK', 'SYSTEM_WORK', 'NON_SYSTEM_WORK'],
            $modes->pluck('mode')->all(),
        );
        $this->assertSame(
            $now->subMinutes(90)->format('Y-m-d H:i:s'),
            CarbonImmutable::parse($modes[2]->started_at_utc)->format('Y-m-d H:i:s'),
        );
        $this->assertSame(
            $now->subMinutes(85)->format('Y-m-d H:i:s'),
            CarbonImmutable::parse($modes[2]->ended_at_utc)->format('Y-m-d H:i:s'),
        );
        $this->assertSame('desktop_disconnected', $modes[3]->non_system_category);
        $this->assertNull($modes[3]->ended_at_utc);
        $this->assertSame(1, DB::table('audit_logs')
            ->where('action', 'attendance.work_mode.desktop_disconnected_gap_reconciled')->count());

        // Day classification: covered 300s is tracked System Work (offline
        // bucket), the rest of the gap is declared Non System Work — never
        // idle/unproductive, never both.
        $summary = app(\App\Services\Attendance\WorkModeSummaryCalculator::class)->calculateActivity(
            [['started_at_utc' => $fixture['check_in']->format('Y-m-d H:i:s.u'), 'ended_at_utc' => $now->format('Y-m-d H:i:s.u')]],
            [],
            $modes->map(static fn (object $mode): array => [
                'mode' => $mode->mode,
                'started_at_utc' => $mode->started_at_utc,
                'ended_at_utc' => $mode->ended_at_utc ?? $now->format('Y-m-d H:i:s.u'),
            ])->all(),
            [[
                'activity_state' => 'system_active', 'connection_state' => 'offline',
                'policy_countable' => true, 'policy_count_reason' => null,
                'started_at_utc' => $now->subMinutes(90)->format('Y-m-d H:i:s.u'),
                'ended_at_utc' => $now->subMinutes(85)->format('Y-m-d H:i:s.u'),
            ]],
            null, null, 0,
        );
        $this->assertSame(300, $summary['offline_seconds']);
        $this->assertSame(0, $summary['system_idle_seconds']);
        // Gap was -100m..now = 6000s; 300s reconciled leaves 5700s.
        $this->assertSame(5700, $summary['declared_non_system_seconds']);
    }

    public function test_late_sync_rejection_boundaries(): void
    {
        $fixture = $this->lateSyncFixture('reject');
        $now = $fixture['now'];

        $attempts = [
            'outside session window' => [$fixture['check_in']->subMinutes(10), $fixture['check_in']->subMinutes(5)],
            'older than 24h' => [$now->subHours(25), $now->subHours(25)->addMinutes(5)],
        ];
        foreach ($attempts as $label => [$start, $end]) {
            try {
                $this->syncLateInterval($fixture, $start, $end);
                $this->fail("Late sync must reject: {$label}");
            } catch (\Illuminate\Validation\ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        // User-chosen Non System Work is never authorized collection time.
        DB::table('attendance_work_mode_intervals')->where('id', $fixture['gap_id'])
            ->update(['non_system_category' => 'meeting']);
        try {
            $this->syncLateInterval($fixture, $now->subMinutes(90), $now->subMinutes(85));
            $this->fail('Late sync must reject user-chosen Non System Work.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->addToAssertionCount(1);
        }
        DB::table('attendance_work_mode_intervals')->where('id', $fixture['gap_id'])
            ->update(['non_system_category' => 'desktop_disconnected']);

        // Nothing after check-out, even inside the gap.
        DB::table('attendance_sessions')->where('id', $fixture['session_id'])
            ->update(['check_out_at_utc' => $now->subMinutes(30)->format('Y-m-d H:i:s.u')]);
        try {
            $this->syncLateInterval($fixture, $now->subMinutes(20), $now->subMinutes(15));
            $this->fail('Late sync must reject intervals after check-out.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, DB::table('desktop_activity_intervals')->count());
    }

    public function test_boundary_crossing_slice_is_clipped_not_rejected_whole(): void
    {
        // D7 (2026-12-16): slice crossing check-out keeps its
        // pre-check-out portion; exact replay is a duplicate.
        $fixture = $this->lateSyncFixture('clipcheckout');
        $now = $fixture['now'];
        DB::table('attendance_sessions')->where('id', $fixture['session_id'])
            ->update(['check_out_at_utc' => $now->subMinutes(30)->format('Y-m-d H:i:s.u')]);
        $uuid = (string) Str::uuid();
        $payload = [
            'attendance_session_id' => $fixture['session_id'],
            'offline_lease' => $fixture['lease'],
            'intervals' => [[
                'client_event_uuid' => $uuid,
                'activity_state' => 'system_active',
                'connection_state' => 'offline',
                'started_at_utc' => $now->subMinutes(32)->format('Y-m-d\TH:i:s.u\Z'),
                'ended_at_utc' => $now->subMinutes(28)->format('Y-m-d\TH:i:s.u\Z'),
            ]],
        ];
        $sync = fn (): array => app(\App\Services\Desktop\DesktopActivitySyncService::class)->sync(
            $fixture['user']->fresh(),
            \App\Models\DesktopDevice::query()->findOrFail($fixture['device_id']),
            $payload,
            303,
        );
        $result = $sync();
        $this->assertSame([$uuid], $result['accepted_event_uuids']);
        $row = DB::table('desktop_activity_intervals')->where('client_event_uuid', $uuid)->first();
        $this->assertSame($now->subMinutes(32)->format('Y-m-d H:i:s'), CarbonImmutable::parse($row->started_at_utc)->format('Y-m-d H:i:s'));
        $this->assertSame($now->subMinutes(30)->format('Y-m-d H:i:s'), CarbonImmutable::parse($row->ended_at_utc)->format('Y-m-d H:i:s'),
            'clipped exactly at check-out: 120s kept, 120s after check-out dropped');
        $replay = $sync();
        $this->assertSame([$uuid], $replay['duplicate_event_uuids']);
        $this->assertSame(1, DB::table('desktop_activity_intervals')->count());
    }

    public function test_break_crossing_slice_is_clipped_to_pre_break_portion(): void
    {
        // D7: slice crossing break start keeps pre-break seconds.
        $fixture = $this->lateSyncFixture('clipbreak');
        $now = $fixture['now'];
        DB::table('attendance_break_sessions')->insert([
            'attendance_session_id' => $fixture['session_id'],
            'employee_id' => $fixture['employee_id'],
            'break_type' => 'unscheduled',
            'started_at_utc' => $now->subMinutes(80)->format('Y-m-d H:i:s.u'),
            'ended_at_utc' => $now->subMinutes(70)->format('Y-m-d H:i:s.u'),
            'status' => 'ended',
        ]);
        $result = $this->syncLateInterval($fixture, $now->subMinutes(82), $now->subMinutes(78));
        $this->assertCount(1, $result['accepted_event_uuids']);
        $row = DB::table('desktop_activity_intervals')->first();
        $this->assertSame($now->subMinutes(82)->format('Y-m-d H:i:s'), CarbonImmutable::parse($row->started_at_utc)->format('Y-m-d H:i:s'));
        $this->assertSame($now->subMinutes(80)->format('Y-m-d H:i:s'), CarbonImmutable::parse($row->ended_at_utc)->format('Y-m-d H:i:s'));
    }

    public function test_break_spanning_slice_stores_all_authorized_pieces_exact_seconds(): void
    {
        // Batch A2 exact-seconds regression: a 0-300s slice over a
        // 120-150s break must store BOTH pieces (120 + 150 = 270s),
        // never accept-and-drop down to the largest piece (150s).
        $fixture = $this->lateSyncFixture('clippieces');
        $now = $fixture['now'];
        $start = $now->subMinutes(115); // inside SYSTEM_WORK (-120m..-100m)
        DB::table('attendance_break_sessions')->insert([
            'attendance_session_id' => $fixture['session_id'],
            'employee_id' => $fixture['employee_id'],
            'break_type' => 'unscheduled',
            'started_at_utc' => $start->addSeconds(120)->format('Y-m-d H:i:s.u'),
            'ended_at_utc' => $start->addSeconds(150)->format('Y-m-d H:i:s.u'),
            'status' => 'ended',
        ]);
        $uuid = (string) Str::uuid();
        $payload = [
            'attendance_session_id' => $fixture['session_id'],
            'offline_lease' => $fixture['lease'],
            'intervals' => [[
                'client_event_uuid' => $uuid,
                'activity_state' => 'system_active',
                'connection_state' => 'offline',
                'started_at_utc' => $start->format('Y-m-d\TH:i:s.u\Z'),
                'ended_at_utc' => $start->addSeconds(300)->format('Y-m-d\TH:i:s.u\Z'),
            ]],
        ];
        $sync = fn (): array => app(\App\Services\Desktop\DesktopActivitySyncService::class)->sync(
            $fixture['user']->fresh(),
            \App\Models\DesktopDevice::query()->findOrFail($fixture['device_id']),
            $payload,
            303,
        );

        $result = $sync();
        $this->assertSame([$uuid], $result['accepted_event_uuids']);
        $rows = DB::table('desktop_activity_intervals')->orderBy('started_at_utc')->get();
        $this->assertCount(2, $rows, 'Both authorized pieces must be stored.');
        $this->assertSame($uuid, $rows[0]->client_event_uuid, 'First piece keeps the client UUID.');
        $this->assertNotSame($uuid, $rows[1]->client_event_uuid, 'Later piece gets a derived UUID.');
        $storedSeconds = $rows->sum(fn ($row): int => (int) CarbonImmutable::parse($row->started_at_utc)
            ->diffInSeconds(CarbonImmutable::parse($row->ended_at_utc)));
        $this->assertSame(270, $storedSeconds, '0-300 minus break 120-150 = exactly 270 stored seconds.');
        $this->assertSame($start->format('Y-m-d H:i:s'), CarbonImmutable::parse($rows[0]->started_at_utc)->format('Y-m-d H:i:s'));
        $this->assertSame($start->addSeconds(120)->format('Y-m-d H:i:s'), CarbonImmutable::parse($rows[0]->ended_at_utc)->format('Y-m-d H:i:s'));
        $this->assertSame($start->addSeconds(150)->format('Y-m-d H:i:s'), CarbonImmutable::parse($rows[1]->started_at_utc)->format('Y-m-d H:i:s'));
        $this->assertSame($start->addSeconds(300)->format('Y-m-d H:i:s'), CarbonImmutable::parse($rows[1]->ended_at_utc)->format('Y-m-d H:i:s'));

        // Exact replay: duplicate, derived piece is not re-minted.
        $replay = $sync();
        $this->assertSame([$uuid], $replay['duplicate_event_uuids']);
        $this->assertSame(2, DB::table('desktop_activity_intervals')->count());
    }

    public function test_heartbeat_reuses_stable_lease_until_near_expiry(): void
    {
        // D1/D2: consecutive heartbeats return the identical lease
        // (id + issued + expiry), so the desktop neither stops its
        // interval nor rewrites credentials every 15s.
        $now = CarbonImmutable::parse('2026-12-14T15:30:00Z'); // Mon 21:00 IST, after hours
        CarbonImmutable::setTestNow($now);
        \Carbon\Carbon::setTestNow($now);
        $fixture = $this->bindingResilienceFixture('stablelease');
        $this->putConfirmedBinding($fixture);
        $this->leaseSession($fixture, $now, 'remote', 'SYSTEM_WORK');
        $first = $this->leaseHeartbeat($fixture, $now);
        $this->assertTrue($first['authorized_for_collection']);
        $later = $now->addSeconds(15);
        CarbonImmutable::setTestNow($later);
        \Carbon\Carbon::setTestNow($later);
        $second = $this->leaseHeartbeat($fixture, $later);
        $this->assertSame($first['offline_authorization']['lease_id'], $second['offline_authorization']['lease_id']);
        $this->assertSame($first['offline_authorization']['issued_at_utc'], $second['offline_authorization']['issued_at_utc']);
        $this->assertSame($first['offline_authorization']['expires_at_utc'], $second['offline_authorization']['expires_at_utc']);
        // Near expiry (<=90s left) a fresh lease is minted.
        $nearExpiry = CarbonImmutable::parse($first['offline_authorization']['expires_at_utc'])->subSeconds(60);
        CarbonImmutable::setTestNow($nearExpiry);
        \Carbon\Carbon::setTestNow($nearExpiry);
        $third = $this->leaseHeartbeat($fixture, $nearExpiry);
        $this->assertNotSame($first['offline_authorization']['lease_id'], $third['offline_authorization']['lease_id']);
    }

    public function test_duplicate_sync_batch_over_http_never_double_counts(): void
    {
        // E2E 2026-12-16 (Worker C): the duplicate-sync replay previously
        // only existed in the MySQL-only AttendanceFoundation suite and
        // was skipped. Execute it HTTP-level with a real device token
        // (no cookies): out-of-order batch of 2x300s active, exact replay,
        // then a same-UUID content conflict.
        if (! Schema::hasColumn('shifts', 'code')) {
            Schema::table('shifts', function (Blueprint $table): void {
                $table->string('code')->nullable();
                $table->unsignedInteger('version')->default(1);
                $table->unsignedInteger('break_duration_minutes')->default(45);
            });
        }
        $fixture = $this->lateSyncFixture('duphttp');
        $now = $fixture['now'];
        $token = $fixture['user']->createToken(
            'desktop-device-'.$fixture['device_id'], ['desktop:companion'], $now->addDays(30),
        );
        DB::table('desktop_devices')->where('id', $fixture['device_id'])
            ->update(['access_token_id' => $token->accessToken->getKey()]);
        config()->set('app.env', 'local');
        config()->set('desktop.allow_loopback_http', true);
        app('auth')->forgetGuards();

        $uuidA = (string) Str::uuid();
        $uuidB = (string) Str::uuid();
        // Deliberately out of order: B (-110..-105m) before A (-115..-110m),
        // both inside the SYSTEM_WORK window (check-in -120m, gap -100m).
        $payload = [
            'attendance_session_id' => $fixture['session_id'],
            'offline_lease' => $fixture['lease'],
            'intervals' => [
                ['client_event_uuid' => $uuidB, 'activity_state' => 'system_active',
                    'connection_state' => 'connected',
                    'started_at_utc' => $now->subMinutes(110)->format('Y-m-d\TH:i:s.u\Z'),
                    'ended_at_utc' => $now->subMinutes(105)->format('Y-m-d\TH:i:s.u\Z')],
                ['client_event_uuid' => $uuidA, 'activity_state' => 'system_active',
                    'connection_state' => 'connected',
                    'started_at_utc' => $now->subMinutes(115)->format('Y-m-d\TH:i:s.u\Z'),
                    'ended_at_utc' => $now->subMinutes(110)->format('Y-m-d\TH:i:s.u\Z')],
            ],
        ];
        $url = 'https://localhost/api/v1/desktop/activity-batches';

        $first = $this->withToken($token->plainTextToken)->postJson($url, $payload);
        $first->assertOk();
        $this->assertCount(2, $first->json('data.accepted_event_uuids') ?? []);
        $this->assertSame(2, DB::table('desktop_activity_intervals')->count());
        $seconds = fn (): int => (int) DB::table('desktop_activity_intervals')->get()
            ->sum(fn ($row): int => (int) CarbonImmutable::parse($row->started_at_utc)
                ->diffInSeconds(CarbonImmutable::parse($row->ended_at_utc)));
        $this->assertSame(600, $seconds());

        // Exact replay (companion retry after a lost response): both
        // reported duplicate, zero new rows, seconds unchanged.
        $replay = $this->withToken($token->plainTextToken)->postJson($url, $payload);
        $replay->assertOk();
        $this->assertCount(0, $replay->json('data.accepted_event_uuids') ?? []);
        $this->assertCount(2, $replay->json('data.duplicate_event_uuids') ?? []);
        $this->assertSame(2, DB::table('desktop_activity_intervals')->count());
        $this->assertSame(600, $seconds());

        // Same UUID, flipped activity state without reclassification
        // flag: 409 EVENT_CONTENT_CONFLICT, still no double count.
        $conflict = $payload;
        $conflict['intervals'] = [$payload['intervals'][0]];
        $conflict['intervals'][0]['activity_state'] = 'system_idle';
        $conflictRes = $this->withToken($token->plainTextToken)->postJson($url, $conflict);
        $conflictRes->assertStatus(409);
        $this->assertSame('EVENT_CONTENT_CONFLICT', $conflictRes->json('error_code'));
        $this->assertSame(2, DB::table('desktop_activity_intervals')->count());
        $this->assertSame(600, $seconds());
    }
}
