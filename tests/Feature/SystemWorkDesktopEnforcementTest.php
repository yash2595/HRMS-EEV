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
            $table->timestamp('starts_at_utc')->nullable();
            $table->timestamp('ends_at_utc')->nullable();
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
            $table->unsignedBigInteger('attendance_session_id')->nullable();
            $table->timestamp('started_at_utc')->nullable();
            $table->timestamp('ended_at_utc')->nullable();
            $table->string('close_reason')->nullable();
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
        Schema::create('daily_tcr_reports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->date('work_date');
            $table->unsignedInteger('version')->default(1);
            $table->string('status')->default('submitted');
            $table->dateTime('submitted_at_utc')->nullable();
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
            $table->string('mode');
            $table->string('non_system_category')->nullable();
            $table->string('description', 500)->nullable();
            $table->timestamp('started_at_utc');
            $table->timestamp('ended_at_utc')->nullable();
            $table->unsignedBigInteger('ended_by_user_id')->nullable();
            $table->string('ended_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('attendance_work_summaries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('draft');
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

        // 3. Fresh heartbeat but no active bound browser session -> BLOCKED (409 DESKTOP_NOT_CONNECTED)
        DB::table('desktop_devices')->where('id', $deviceId)->update([
            'last_heartbeat_at_utc' => $now->subSeconds(10)->format('Y-m-d H:i:s.u'),
        ]);
        $this->getJson('/api/v1/desktop/status')
            ->assertOk()
            ->assertJsonPath('data.connected', false)
            ->assertJsonPath('data.state', 'not_connected')
            ->assertJsonPath('data.code', 'DESKTOP_NOT_CONNECTED');
        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'SYSTEM_WORK', 'location' => $location,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');
        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'NON_SYSTEM_WORK', 'location' => $location,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');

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
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');

        // 6. Clock-out always works even with desktop disconnected
        app(\Illuminate\Cache\RateLimiter::class)->clear(sha1((string) $empUser->getKey()));
        $this->postJson("/api/v1/attendance/work-sessions/{$sessionId}/end", [
            'location' => [...$location, 'captured_at' => now('UTC')->addSeconds(2)->toIso8601String()],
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
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');
        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'NON_SYSTEM_WORK', 'location' => $location,
            'mode' => 'NON_SYSTEM_WORK',
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');
        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'SYSTEM_WORK', 'location' => $location,
            'status' => 'active',
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');
        $this->postJson('/api/v1/attendance/work-sessions', [
            'work_mode' => 'remote', 'activity_mode' => 'SYSTEM_WORK', 'location' => $location,
            'desktop_device_id' => $otherDeviceId,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_USER_MISMATCH');
        $this->postJson('/api/v1/projects/1/tasks/1/task-time/start', [
            'event_id' => (string) Str::uuid(), 'desktop_connected' => true,
            'mode' => 'SYSTEM_WORK', 'status' => 'active',
        ])
            ->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');
        $this->postJson('/api/v1/projects/1/tasks/1/task-time/start', [
            'event_id' => (string) Str::uuid(), 'desktop_device_id' => $otherDeviceId,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_USER_MISMATCH');
        $this->postJson("/api/v1/attendance/work-sessions/{$sessionId}/breaks", [])
            ->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');
        $this->postJson("/api/v1/attendance/work-sessions/{$sessionId}/work-mode", ['mode' => 'SYSTEM_WORK'])
            ->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');
        $this->postJson("/api/v1/attendance/work-sessions/{$sessionId}/work-mode", [
            'mode' => 'NON_SYSTEM_WORK', 'non_system_category' => 'meeting', 'description' => 'Team meeting',
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');
        $this->postJson('/api/v1/projects/1/tasks/1/task-time/resume', ['event_id' => (string) Str::uuid()])
            ->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');
        $this->postJson('/api/v1/projects/1/tasks/1/task-time/switch', [
            'event_id' => (string) Str::uuid(), 'next_project_id' => 2, 'next_task_id' => 2,
        ])->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');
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
        $this->postJson("/api/v1/attendance/work-sessions/{$sessionId}/work-mode", ['mode' => 'NON_SYSTEM_WORK',
            'non_system_category' => 'meeting', 'description' => 'Team meeting'])
            ->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');
        $this->postJson('/api/v1/projects/1/tasks/1/task-time/start', ['event_id' => (string) Str::uuid()])
            ->assertStatus(409)->assertJsonPath('error_code', 'DESKTOP_NOT_CONNECTED');
        foreach ($workRowCountsBeforeSpoof as $table => $count) {
            $this->assertSame($count, DB::table($table)->count(), "A revoked device must not write to {$table}.");
        }
        $this->assertSame($sessionCountBeforeSpoof, DB::table('attendance_sessions')->count());
        $this->assertSame($dayCountBeforeSpoof, DB::table('attendance_days')->count());
        DB::table('desktop_devices')->where('id', $deviceId)->update(['status' => 'active']);

        // 8. Mid-session heartbeat loss beyond grace NEVER closes the session
        // (Yash's rule, 2026-12-13: only the employee clocks out). The
        // SYSTEM_WORK interval and the session stay open; the loss is flagged
        // once (audit + notification) so the employee knows tracking paused.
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
            ->assertJsonPath('data.mode', 'SYSTEM_WORK');
        $openInterval = DB::table('attendance_work_mode_intervals')->where('attendance_session_id', $session2Id)->first();
        $this->assertNull($openInterval->ended_reason);
        $this->assertNull($openInterval->ended_at_utc);
        $openSession = DB::table('attendance_sessions')->where('id', $session2Id)->first();
        $this->assertNull($openSession->check_out_at_utc);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'attendance.work_mode.paused_heartbeat_lost')->count());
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
            $this->assertSame('DESKTOP_NOT_CONNECTED', $unboundStatus['code']);
            \Illuminate\Support\Facades\Cache::store('database')->put($bindingKey, [...$binding, 'confirmed' => true], $freshNow->addHour());

            // (window + 1s) -> stale
            DB::table('desktop_devices')->where('id', $deviceId)->update([
                'last_heartbeat_at_utc' => $freshNow->subSeconds($window + 1)->format('Y-m-d H:i:s.u'),
            ]);
            $staleStatus = $handoffSvc->desktopReadinessStatus($empUser->fresh(), $boundRequest);
            $this->assertFalse($staleStatus['connected']);
            $this->assertSame('DESKTOP_HEARTBEAT_STALE', $staleStatus['code']);

            // Heartbeat bound to a different browser session -> DESKTOP_NOT_CONNECTED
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
            $this->assertSame('DESKTOP_NOT_CONNECTED', $diffSessionStatus['code']);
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

        // Yash's rule (2026-12-13): heartbeat loss flags the session but
        // never closes it — only the employee clocks out.
        config()->set('desktop.count_grace_period_as_tracked', false);
        $this->artisan('attendance:close-stale-system-work')
            ->expectsOutputToContain('Flagged 1 stale attendance session(s)')
            ->assertExitCode(0);

        $interval = DB::table('attendance_work_mode_intervals')->where('id', $intId)->first();
        $this->assertNull($interval->ended_reason);
        $this->assertNull($interval->ended_at_utc);
        $session = DB::table('attendance_sessions')->where('id', $sessId)->first();
        $this->assertNull($session->check_out_at_utc);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'attendance.session.heartbeat_lost_flagged')->count());

        // Idempotent second run flags 0 (already flagged once)
        $this->artisan('attendance:close-stale-system-work')
            ->expectsOutputToContain('Flagged 0 stale attendance session(s)')
            ->assertExitCode(0);

        // With count_grace_period_as_tracked = true, the session still stays open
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
        $this->assertNull($interval2->ended_reason);
        $this->assertNull($interval2->ended_at_utc);
        $secondSession = DB::table('attendance_sessions')->where('id', $secondSessionId)->first();
        $this->assertNull($secondSession->check_out_at_utc);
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
            'daily_tcr_report_id' => $tcrId, 'duration_minutes' => 480,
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
}
