<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\PasswordRecoveryController;
use App\Http\Middleware\EnsureAccountIsEligible;
use App\Models\DesktopDevice;
use App\Models\EmployeeInvitation;
use App\Models\User;
use App\Services\Auth\FirstLoginOtpService;
use App\Services\Desktop\DesktopActivitySyncService;
use App\Services\Desktop\DesktopDeviceService;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Desktop\LiveUpdatesService;
use App\Services\Employees\NotificationPublisher;
use App\Support\SmtpConfiguration;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\TransientToken;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\Feature\Concerns\BuildsLoginTestSchema;
use Tests\TestCase;

/**
 * 2026-12-14 backend production sweep: force-replace re-pair, presence
 * truth, mid-session re-pair gap flap, session_replaced code, mail
 * configuration truth, manual activation OTP, sync-rejection
 * visibility, and file-driver-proof session revocation.
 */
class BackendSweep20261214Test extends TestCase
{
    use BuildsLoginTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'session.driver' => 'array',
            'app.business_timezone' => 'Asia/Kolkata',
        ]);

        $this->runMigration('database/migrations/0001_01_01_000000_create_users_table.php');
        $sanctumMigrations = glob(base_path('database/migrations/*_create_personal_access_tokens_table.php')) ?: [];
        $this->runMigration(str_replace(base_path().DIRECTORY_SEPARATOR, '', $sanctumMigrations[0]));
        $permissionMigrations = glob(base_path('database/migrations/*_create_permission_tables.php')) ?: [];
        $this->runMigration(str_replace(base_path().DIRECTORY_SEPARATOR, '', $permissionMigrations[0]));
        $this->createOrganizationTables();
        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->string('actor_role')->nullable();
            $table->string('ip_address', 45)->nullable();
        });
        $this->createLoginScheduleTables();
        $this->createAttendanceAccessTables();
        $this->createFullDesktopDevicesTable();

        Schema::create('attendance_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('desktop_device_id')->nullable();
            $table->boolean('desktop_pairing_enforced')->default(true);
            $table->string('status')->default('active');
            $table->string('work_mode')->default('remote');
            $table->dateTime('check_in_at_utc', 6)->nullable();
            $table->dateTime('check_out_at_utc', 6)->nullable();
            $table->timestamps(6);
        });
        Schema::create('attendance_work_mode_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id')->nullable();
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('started_by_user_id')->nullable();
            $table->unsignedBigInteger('ended_by_user_id')->nullable();
            $table->string('mode');
            $table->string('non_system_category')->nullable();
            $table->string('description')->nullable();
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6)->nullable();
            $table->string('ended_reason')->nullable();
            $table->timestamps(6);
        });
        Schema::create('employee_invitations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('issued_by_user_id');
            $table->string('recipient_email');
            $table->char('token_hash', 64);
            $table->string('status')->default('pending');
            $table->dateTime('expires_at', 6);
            $table->timestamps(6);
        });
        Schema::table('desktop_activity_intervals', function (Blueprint $table): void {
            $table->unsignedBigInteger('attendance_day_id')->nullable();
            $table->string('activity_state')->default('system_active');
            $table->string('connectivity_state')->default('online');
        });
        $this->runMigration('database/migrations/2026_12_12_200000_create_first_login_otps_table.php');
        $this->runMigration('database/migrations/2026_12_14_160100_create_desktop_sync_rejections_table.php');
        // Cross-machine locality columns (migration 2026_12_14_170000).
        Schema::table('desktop_devices', function (Blueprint $table): void {
            $table->char('last_confirmed_browser_fingerprint_hash', 64)->nullable();
        });
        Schema::table('system_access_sessions', function (Blueprint $table): void {
            $table->char('browser_fingerprint_hash', 64)->nullable();
        });
    }

    public function test_fresh_ghost_is_force_replaced_only_with_explicit_flag(): void
    {
        [$user, $deviceId] = $this->activeDesktop();
        $now = CarbonImmutable::now('UTC');
        DesktopDevice::query()->whereKey($deviceId)->update([
            'last_heartbeat_at_utc' => $now->subSeconds(20)->format('Y-m-d H:i:s.u'),
            'offline_lease_id' => (string) Str::uuid(),
            'offline_lease_from_utc' => $now->format('Y-m-d H:i:s.u'),
            'offline_lease_until_utc' => $now->addMinutes(5)->format('Y-m-d H:i:s.u'),
            'offline_attendance_session_id' => 42,
        ]);
        $oldTokenId = (int) DesktopDevice::query()->whereKey($deviceId)->value('access_token_id');
        Cache::store('database')->put(
            'desktop:session-handoff:active-session:'.$deviceId,
            ['system_access_session_id' => 7, 'employee_id' => 1, 'user_id' => $user->id, 'confirmed' => true],
            600,
        );

        // Without the flag the fresh ghost still blocks (backward compat).
        try {
            app(DesktopDeviceService::class)->autoPairEnrollment($user, []);
            $this->fail('Fresh device without replace_existing must 409.');
        } catch (ConflictHttpException) {
            $this->addToAssertionCount(1);
        }

        $enrollment = app(DesktopDeviceService::class)->autoPairEnrollment($user, ['replace_existing' => true]);
        $this->assertNotSame($deviceId, (int) $enrollment['device_id']);

        $old = DesktopDevice::query()->findOrFail($deviceId);
        $this->assertSame('revoked', $old->status);
        $this->assertSame('replaced_by_new_pairing', $old->revocation_reason);
        $this->assertNull($old->offline_lease_id);
        $this->assertNull($old->offline_attendance_session_id);
        $this->assertNotNull($old->credential_expires_at_utc);
        $this->assertLessThanOrEqual($now->addSeconds(5)->getTimestamp(), $old->credential_expires_at_utc->getTimestamp());
        $tokenExpiry = DB::table('personal_access_tokens')->where('id', $oldTokenId)->value('expires_at');
        $this->assertNotNull($tokenExpiry);
        $this->assertLessThanOrEqual($now->addSeconds(5)->getTimestamp(), CarbonImmutable::parse($tokenExpiry)->getTimestamp());
        $this->assertNull(Cache::store('database')->get('desktop:session-handoff:active-session:'.$deviceId));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'desktop.device.replaced',
            'entity_id' => $deviceId,
        ]);
    }

    public function test_stale_replace_also_gets_full_revoke_cleanup(): void
    {
        [$user, $deviceId] = $this->activeDesktop();
        $now = CarbonImmutable::now('UTC');
        DesktopDevice::query()->whereKey($deviceId)->update([
            'last_heartbeat_at_utc' => $now->subMinutes(30)->format('Y-m-d H:i:s.u'),
            'offline_lease_id' => (string) Str::uuid(),
            'offline_attendance_day_id' => 9,
        ]);
        $oldTokenId = (int) DesktopDevice::query()->whereKey($deviceId)->value('access_token_id');

        app(DesktopDeviceService::class)->createEnrollment($user, [
            'client_device_uuid' => (string) Str::uuid(),
            'device_name' => 'Replacement',
            'platform' => 'windows',
        ]);

        $old = DesktopDevice::query()->findOrFail($deviceId);
        $this->assertSame('stale_device_replaced', $old->revocation_reason);
        $this->assertNull($old->offline_lease_id);
        $this->assertNull($old->offline_attendance_day_id);
        $tokenExpiry = DB::table('personal_access_tokens')->where('id', $oldTokenId)->value('expires_at');
        $this->assertLessThanOrEqual($now->addSeconds(5)->getTimestamp(), CarbonImmutable::parse($tokenExpiry)->getTimestamp());
    }

    public function test_pending_unexpired_pairing_is_replaced_by_new_attempt(): void
    {
        // Yash, 2026-12-21: a half-finished pending attempt must never
        // block a new Connect — the new attempt replaces it, with or
        // without the replace flag.
        $user = $this->eligibleUser();
        $first = app(DesktopDeviceService::class)->autoPairEnrollment($user, []);
        $second = app(DesktopDeviceService::class)->autoPairEnrollment($user, ['replace_existing' => true]);
        $this->assertNotSame((int) $first['device_id'], (int) $second['device_id']);
        $old = DesktopDevice::query()->findOrFail($first['device_id']);
        $this->assertSame('revoked', $old->status);
        $this->assertSame('pending_replaced_by_new_pairing', $old->revocation_reason);
        $this->assertNull($old->enrollment_token_hash);
        $this->assertSame('pending', DesktopDevice::query()->findOrFail($second['device_id'])->status);
    }

    public function test_same_computer_pending_attempt_is_reused_with_fresh_code(): void
    {
        $user = $this->eligibleUser();
        $uuid = (string) Str::uuid();
        $first = app(DesktopDeviceService::class)->createEnrollment($user, [
            'client_device_uuid' => $uuid,
            'device_name' => 'Yash Laptop',
            'platform' => 'windows',
        ]);
        $second = app(DesktopDeviceService::class)->createEnrollment($user, [
            'client_device_uuid' => $uuid,
            'device_name' => 'Yash Laptop',
            'platform' => 'windows',
        ]);
        $this->assertSame((int) $first['device_id'], (int) $second['device_id']);
        $this->assertNotSame($first['pairing_code'], $second['pairing_code']);
        $device = DesktopDevice::query()->findOrFail($second['device_id']);
        $this->assertSame('pending', $device->status);
        $this->assertSame(hash('sha256', $second['pairing_code']), $device->enrollment_token_hash);
    }

    public function test_readiness_future_heartbeat_is_stale_and_reports_selected_device_truth(): void
    {
        [$user, $deviceId] = $this->activeDesktop();
        DesktopDevice::query()->whereKey($deviceId)->update([
            'app_version' => '0.1.18',
            'last_heartbeat_at_utc' => CarbonImmutable::now('UTC')->addMinutes(10)->format('Y-m-d H:i:s.u'),
        ]);

        $request = Request::create('/api/v1/desktop/status');
        $request->setLaravelSession(new Store('test', new ArraySessionHandler(120)));
        $status = app(DesktopSessionHandoffService::class)->desktopReadinessStatus($user, $request);

        $this->assertFalse($status['connected']);
        $this->assertSame('stale', $status['state']);
        $this->assertSame($deviceId, $status['device_id']);
        $this->assertSame('0.1.18', $status['app_version']);
        $this->assertLessThan(0, $status['heartbeat_age_seconds']);
        $this->assertFalse($status['bound_to_current_session']);
    }

    public function test_own_portal_presence_does_not_claim_active_for_unbound_device(): void
    {
        [$user, $deviceId] = $this->activeDesktop();
        $employeeId = (int) DB::table('employees')->where('user_id', $user->id)->value('id');
        DesktopDevice::query()->whereKey($deviceId)->update([
            'last_heartbeat_at_utc' => CarbonImmutable::now('UTC')->subSeconds(10)->format('Y-m-d H:i:s.u'),
            'last_activity_state' => 'system_active',
            'last_work_state' => 'system_work',
        ]);
        DB::table('attendance_sessions')->insert([
            'employee_id' => $employeeId,
            'desktop_device_id' => $deviceId,
            'status' => 'active',
            'check_in_at_utc' => CarbonImmutable::now('UTC')->subHour()->format('Y-m-d H:i:s.u'),
            'created_at' => CarbonImmutable::now('UTC'),
            'updated_at' => CarbonImmutable::now('UTC'),
        ]);

        $presence = app(LiveUpdatesService::class)->presenceFor($user);
        $this->assertSame('offline', $presence['presence']);
        $this->assertFalse($presence['bound_to_current_session']);
        $this->assertSame($deviceId, $presence['device_id']);
        $this->assertNotNull($presence['heartbeat_age_seconds']);
    }

    public function test_revoked_credential_device_is_not_counted_online_in_org_snapshot(): void
    {
        [$user, $deviceId] = $this->activeDesktop();
        DesktopDevice::query()->whereKey($deviceId)->update([
            'last_heartbeat_at_utc' => CarbonImmutable::now('UTC')->subSeconds(10)->format('Y-m-d H:i:s.u'),
            'last_activity_state' => 'system_active',
            'credential_expires_at_utc' => CarbonImmutable::now('UTC')->subMinute()->format('Y-m-d H:i:s.u'),
        ]);

        $snapshot = app(LiveUpdatesService::class)->orgSnapshot($user);
        $this->assertSame(0, $snapshot['counts']['active']);
        $this->assertGreaterThanOrEqual(1, $snapshot['counts']['offline']);
    }

    public function test_repair_mid_session_adopts_new_device_without_gap_flap(): void
    {
        [$user, $oldDeviceId] = $this->activeDesktop();
        $employeeId = (int) DB::table('employees')->where('user_id', $user->id)->value('id');
        $now = CarbonImmutable::now('UTC');
        $sessionId = (int) DB::table('attendance_sessions')->insertGetId([
            'employee_id' => $employeeId,
            'desktop_device_id' => $oldDeviceId,
            'desktop_pairing_enforced' => true,
            'status' => 'active',
            'check_in_at_utc' => $now->subHour()->format('Y-m-d H:i:s.u'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('attendance_work_mode_intervals')->insert([
            'attendance_session_id' => $sessionId,
            'employee_id' => $employeeId,
            'mode' => 'SYSTEM_WORK',
            'started_at_utc' => $now->subHour()->format('Y-m-d H:i:s.u'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Revoke + re-pair while clocked in; new device heartbeats fresh.
        $enrollment = app(DesktopDeviceService::class)->autoPairEnrollment($user, ['replace_existing' => true]);
        $credential = app(DesktopDeviceService::class)->consumeEnrollment(
            $enrollment['pairing_code'],
            $enrollment['client_device_uuid'],
        );
        $newDeviceId = (int) $credential['device_id'];
        DesktopDevice::query()->whereKey($newDeviceId)->update([
            'last_heartbeat_at_utc' => $now->subSeconds(15)->format('Y-m-d H:i:s.u'),
        ]);

        $flapped = app(\App\Services\Attendance\WorkModeService::class)
            ->closeStaleSystemWorkOnHeartbeatLoss($sessionId, $employeeId);

        $this->assertFalse($flapped);
        $this->assertSame($newDeviceId, (int) DB::table('attendance_sessions')->where('id', $sessionId)->value('desktop_device_id'));
        $this->assertSame('SYSTEM_WORK', DB::table('attendance_work_mode_intervals')
            ->where('attendance_session_id', $sessionId)->whereNull('ended_at_utc')->value('mode'));
    }

    public function test_session_replaced_code_on_another_device_401(): void
    {
        [$user] = $this->createActiveEmployee('replaced@example.test');
        $employeeId = (int) DB::table('employees')->where('user_id', $user->id)->value('id');
        DB::table('system_access_sessions')->insert([
            'employee_id' => $employeeId,
            'session_fingerprint' => hash('sha256', 'other-browser-session'),
            'logged_in_at_utc' => CarbonImmutable::now('UTC'),
            'status' => 'active',
            'created_at' => CarbonImmutable::now('UTC'),
            'updated_at' => CarbonImmutable::now('UTC'),
        ]);
        $user = $user->fresh();
        $user->load('employee');
        $user->withAccessToken(new TransientToken);
        $request = Request::create('/api/v1/me');
        $session = new Store('test', new ArraySessionHandler(120));
        $session->setId(Str::random(40));
        $session->start();
        $request->setLaravelSession($session);
        $request->setUserResolver(static fn () => $user);

        $this->assertTrue($user->canCompleteAuthentication(), 'user must be eligible');
        $this->assertInstanceOf(TransientToken::class, $user->currentAccessToken());
        $this->assertSame($user, $request->user());
        $response = app(EnsureAccountIsEligible::class)->handle(
            $request,
            static fn () => response()->json(['ok' => true]),
        );

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('session_replaced', $response->getData(true)['code'] ?? null, (string) $response->getContent());
    }

    public function test_mail_configured_truth_hostinger_smtp_failover(): void
    {
        config([
            'mail.from.address' => 'connect@example.test',
            'mail.mailers.hostinger.transport' => 'hostinger',
            'mail.mailers.hostinger.api_token' => '',
            'mail.mailers.smtp.transport' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.port' => 465,
            'mail.mailers.smtp.username' => 'connect@example.test',
            'mail.mailers.smtp.password' => '',
            'mail.mailers.failover.transport' => 'failover',
            'mail.mailers.failover.mailers' => ['smtp', 'log'],
            'mail.mailers.log.transport' => 'log',
        ]);

        config(['mail.default' => 'hostinger']);
        $this->assertFalse(SmtpConfiguration::mailConfiguredFromConfig());
        $this->assertFalse(app(NotificationPublisher::class)->mailConfigured());
        config(['mail.mailers.hostinger.api_token' => 'token-present']);
        $this->assertTrue(SmtpConfiguration::mailConfiguredFromConfig());
        $this->assertTrue(app(NotificationPublisher::class)->mailConfigured());

        config(['mail.default' => 'smtp']);
        $this->assertFalse(SmtpConfiguration::mailConfiguredFromConfig(), 'SMTP without password must not count as configured');
        config(['mail.mailers.smtp.password' => 'secret']);
        $this->assertTrue(SmtpConfiguration::mailConfiguredFromConfig());

        config(['mail.default' => 'failover', 'mail.mailers.smtp.password' => '']);
        $this->assertFalse(SmtpConfiguration::mailConfiguredFromConfig(), 'Failover to log alone does not deliver');
        config(['mail.mailers.failover.mailers' => ['hostinger', 'log']]);
        $this->assertTrue(SmtpConfiguration::mailConfiguredFromConfig());
    }

    public function test_forgot_password_503_when_hostinger_token_missing_and_loopback_ipv6_ok(): void
    {
        config([
            'app.password_recovery_url' => 'https://portal.example.test/reset-password',
            'mail.default' => 'hostinger',
            'mail.mailers.hostinger.transport' => 'hostinger',
            'mail.mailers.hostinger.api_token' => '',
            'mail.from.address' => 'connect@example.test',
        ]);
        $controller = app(PasswordRecoveryController::class);
        try {
            $controller->forgot(Request::create('/forgot-password', 'POST', ['email' => 'x@example.test']));
            $this->fail('Misconfigured mailer must 503, not silent 200.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
        }

        // ::1 loopback http + configured hostinger passes the gate.
        config([
            'app.password_recovery_url' => 'http://[::1]:8000/reset-password',
            'mail.mailers.hostinger.api_token' => 'token-present',
        ]);
        $response = $controller->forgot(Request::create('/forgot-password', 'POST', ['email' => 'nobody@example.test']));
        $this->assertSame(200, $response->getStatusCode());

        // Explicit URL with query/fragment/credentials is rejected.
        foreach ([
            'https://portal.example.test/reset-password?next=/x',
            'https://portal.example.test/reset-password#frag',
            'https://user:pass@portal.example.test/reset-password',
        ] as $badUrl) {
            config(['app.password_recovery_url' => $badUrl]);
            try {
                $controller->forgot(Request::create('/forgot-password', 'POST', ['email' => 'x@example.test']));
                $this->fail("Recovery URL {$badUrl} must be rejected.");
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                $this->assertSame(503, $exception->getStatusCode());
            }
        }
    }

    public function test_manual_otp_issue_and_failed_mail_does_not_burn_quota(): void
    {
        // OTP defaults OFF (Yash 2026-12-14); this test covers enabled mode.
        config(['auth-security.otp.required' => true]);
        [$user] = $this->createActiveEmployee('otp-manual@example.test');
        $employeeId = (int) DB::table('employees')->where('user_id', $user->id)->value('id');
        $invitation = new EmployeeInvitation([
            'employee_id' => $employeeId,
            'user_id' => $user->id,
            'issued_by_user_id' => $user->id,
            'recipient_email' => $user->email,
            'token_hash' => hash('sha256', 'manual-token'),
            'expires_at' => CarbonImmutable::now('UTC')->addDay(),
        ]);
        $invitation->status = 'pending';
        $invitation->save();

        $otp = app(FirstLoginOtpService::class);
        $manual = $otp->issueForManualSharing($invitation, (int) $user->id);
        $this->assertNotNull($manual);
        $this->assertMatchesRegularExpression('/\A\d{6}\z/', $manual['code']);
        $otp->verify($invitation, $manual['code']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'invitation.otp_issued_manual']);

        // Failed email send: structured 503, no quota row left behind,
        // previous manual code still usable.
        $pendingMail = \Mockery::mock(\Illuminate\Mail\PendingMail::class);
        Mail::shouldReceive('to')->once()->andReturn($pendingMail);
        $pendingMail->shouldReceive('send')->once()
            ->andThrow(new \Symfony\Component\Mailer\Exception\TransportException('boom'));
        try {
            $otp->request($invitation);
            $this->fail('Transport failure must surface as structured 503.');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $exception) {
            $this->assertSame(503, $exception->getResponse()->getStatusCode());
            $this->assertSame('otp_delivery_failed', $exception->getResponse()->getData(true)['code']);
        }
        $this->assertSame(1, DB::table('first_login_otps')->where('invitation_id', $invitation->id)->count());
        $otp->verify($invitation, $manual['code']);
    }

    public function test_sync_rejection_is_recorded_and_response_unchanged(): void
    {
        [$user, $deviceId] = $this->activeDesktop();
        $device = DesktopDevice::query()->findOrFail($deviceId);
        $eventUuid = (string) Str::uuid();
        try {
            app(DesktopActivitySyncService::class)->sync($user, $device, [
                'attendance_session_id' => 1,
                'offline_lease' => ['invalid' => true],
                'intervals' => [[
                    'client_event_uuid' => $eventUuid,
                    'activity_state' => 'system_active',
                    'started_at_utc' => CarbonImmutable::now('UTC')->subMinutes(10)->toIso8601String(),
                    'ended_at_utc' => CarbonImmutable::now('UTC')->subMinutes(5)->toIso8601String(),
                ]],
            ], (int) $device->access_token_id);
            $this->fail('Invalid lease must reject.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertSame('OFFLINE_LEASE_INVALID', $exception->response->getData(true)['error_code']);
        }
        $this->assertDatabaseHas('desktop_sync_rejections', [
            'desktop_device_id' => $deviceId,
            'client_event_uuid' => $eventUuid,
            'error_code' => 'OFFLINE_LEASE_INVALID',
        ]);
    }

    public function test_close_all_for_user_revokes_system_access_sessions(): void
    {
        [$user] = $this->createActiveEmployee('revoke@example.test');
        $employeeId = (int) DB::table('employees')->where('user_id', $user->id)->value('id');
        DB::table('system_access_sessions')->insert([
            'employee_id' => $employeeId,
            'session_fingerprint' => hash('sha256', 'browser-a'),
            'logged_in_at_utc' => CarbonImmutable::now('UTC'),
            'status' => 'active',
            'created_at' => CarbonImmutable::now('UTC'),
            'updated_at' => CarbonImmutable::now('UTC'),
        ]);

        $closed = app(\App\Services\Employees\SystemAccessSessionService::class)
            ->closeAllForUser($user, 'Closed after password reset.');

        $this->assertCount(1, $closed);
        $row = DB::table('system_access_sessions')->first();
        $this->assertSame('closed', $row->status);
        $this->assertNotNull($row->logged_out_at_utc);
    }

    public function test_publisher_failure_does_not_throw_into_business_transaction(): void
    {
        [$user] = $this->createActiveEmployee('publisher@example.test');
        // notification_rules / notifications tables deliberately absent:
        // publish must swallow + return false, never roll back caller.
        $result = DB::transaction(function () use ($user): bool {
            DB::table('employees')->where('user_id', $user->id)->update(['status' => 'active']);

            return app(NotificationPublisher::class)->publish(
                (int) $user->id, 'test.event', 'test', 'test_ref', 1, 'Title', 'Body',
            );
        });
        $this->assertFalse($result);
    }

    public function test_invitation_delivery_not_configured_returns_status_and_manual_otp(): void
    {
        // OTP defaults OFF (Yash 2026-12-14); this test covers enabled mode.
        config(['auth-security.otp.required' => true]);
        [$user] = $this->createActiveEmployee('manual-delivery@example.test');
        $employeeId = (int) DB::table('employees')->where('user_id', $user->id)->value('id');
        $invitation = new EmployeeInvitation([
            'employee_id' => $employeeId,
            'user_id' => $user->id,
            'issued_by_user_id' => $user->id,
            'recipient_email' => $user->email,
            'token_hash' => hash('sha256', 'manual-delivery-token'),
            'expires_at' => CarbonImmutable::now('UTC')->addDay(),
        ]);
        $invitation->status = 'pending';
        $invitation->save();
        config([
            'app.invitation_url' => 'https://portal.example.test/activate-invitation',
            'mail.default' => 'log',
            'mail.mailers.log.transport' => 'log',
        ]);

        $delivery = app(\App\Services\Employees\EmployeeInvitationDelivery::class);
        $this->assertFalse($delivery->isConfigured());
        $this->assertSame('not_configured', $delivery->send(
            new \App\Events\EmployeeInvitationIssued($invitation, 'manual-delivery-token'),
        ));

        $controller = app(\App\Http\Controllers\Api\V1\EmployeeInvitationController::class);
        $method = new \ReflectionMethod($controller, 'deliverAndIssueOtp');
        $manual = $method->invoke($controller, ['invitation' => $invitation, 'token' => 'manual-delivery-token'], $user, $delivery);
        $this->assertSame('not_configured', $manual['delivery_status']);
        $this->assertMatchesRegularExpression('/\A\d{6}\z/', (string) $manual['otp_code']);
    }

    public function test_admin_notification_ist_filter_and_failed_mail_fields(): void
    {
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type')->nullable();
            $table->string('notifiable_type')->nullable();
            $table->unsignedBigInteger('notifiable_id')->nullable();
            $table->json('data')->nullable();
            $table->string('category')->nullable();
            $table->string('channel')->nullable();
            $table->string('delivery_status')->nullable();
            $table->string('last_error_code')->nullable();
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->dateTime('next_attempt_at_utc', 6)->nullable();
            $table->dateTime('delivered_at_utc', 6)->nullable();
            $table->dateTime('read_at', 6)->nullable();
            $table->timestamps(6);
        });
        // 2026-12-13 19:00 UTC = 2026-12-14 00:30 IST.
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'notifiable_id' => 1,
            'category' => 'test',
            'data' => json_encode(['event_key' => 'test.event']),
            'channel' => 'email',
            'delivery_status' => 'failed',
            'last_error_code' => 'transport_failure',
            'attempt_count' => 2,
            'created_at' => '2026-12-13 19:00:00.000000',
            'updated_at' => '2026-12-13 19:00:00.000000',
        ]);
        $configuration = \Mockery::mock(\App\Services\Employees\AdminConfigurationService::class);
        $configuration->shouldReceive('assertAccess')->once()->andReturnNull();
        $controller = app(\App\Http\Controllers\Api\V1\NotificationController::class);
        $actor = new User(['name' => 'Admin', 'email' => 'admin@example.test']);

        $request = Request::create('/api/v1/admin/notifications', 'GET', ['from' => '2026-12-14', 'to' => '2026-12-14']);
        $request->setUserResolver(static fn () => $actor);
        $data = $controller->adminIndex($request, $configuration)->getData(true);
        $this->assertCount(1, $data['data']);
        $this->assertSame('transport_failure', $data['data'][0]['last_error_code']);
        $this->assertSame(2, (int) $data['data'][0]['attempt_count']);
        $this->assertSame('failed', $data['data'][0]['delivery_status']);

        $configuration2 = \Mockery::mock(\App\Services\Employees\AdminConfigurationService::class);
        $configuration2->shouldReceive('assertAccess')->once()->andReturnNull();
        $request2 = Request::create('/api/v1/admin/notifications', 'GET', ['from' => '2026-12-13', 'to' => '2026-12-13']);
        $request2->setUserResolver(static fn () => $actor);
        $data2 = $controller->adminIndex($request2, $configuration2)->getData(true);
        $this->assertCount(0, $data2['data'], 'IST 00:30 on 14th must not leak into the 13th');
    }

    public function test_workspace_dashboard_business_range_is_ist_to_utc(): void
    {
        $service = app(\App\Services\Employees\WorkspaceDashboardService::class);
        $method = new \ReflectionMethod($service, 'businessRangeUtc');
        [$fromUtc, $toExclusiveUtc] = $method->invoke($service, '2026-12-14', '2026-12-14');
        $this->assertSame('2026-12-13 18:30:00.000000', $fromUtc);
        $this->assertSame('2026-12-14 18:30:00.000000', $toExclusiveUtc);
    }

    public function test_clock_in_gate_pass_reports_device_and_heartbeat_age(): void
    {
        [$user, $deviceId] = $this->activeDesktop();
        DesktopDevice::query()->whereKey($deviceId)->update([
            'last_heartbeat_at_utc' => CarbonImmutable::now('UTC')->subSeconds(42)->format('Y-m-d H:i:s.u'),
        ]);
        $device = DesktopDevice::query()->findOrFail($deviceId);
        $ready = app(DesktopSessionHandoffService::class)
            ->assertDesktopDeviceReadyForAttendance($user, $device, Request::create('/'), 'attendance_check_in:SYSTEM_WORK');
        $this->assertSame($deviceId, $ready['device_id']);
        $this->assertGreaterThanOrEqual(40, $ready['heartbeat_age_seconds']);
        $this->assertLessThanOrEqual(50, $ready['heartbeat_age_seconds']);
        $this->assertNotNull($ready['last_heartbeat_at_utc']);
    }

    public function test_presence_index_migration_is_idempotent(): void
    {
        $this->runMigration('database/migrations/2026_12_14_160000_add_desktop_presence_and_sync_rejection_indexes.php');
        $this->assertTrue(Schema::hasIndex('desktop_activity_intervals', 'desktop_activity_day_state_index'));
        $this->assertTrue(Schema::hasIndex('attendance_policy_decisions', 'attendance_policy_interval_latest_index'));
        // Second run must not error (hasIndex guards).
        $this->runMigration('database/migrations/2026_12_14_160000_add_desktop_presence_and_sync_rejection_indexes.php');
        $this->addToAssertionCount(1);
    }

    public function test_admin_sync_rejections_list_is_paginated(): void
    {
        [$user, $deviceId] = $this->activeDesktop();
        $employeeId = (int) DB::table('employees')->where('user_id', $user->id)->value('id');
        DB::table('desktop_sync_rejections')->insert([
            'employee_id' => $employeeId,
            'desktop_device_id' => $deviceId,
            'client_event_uuid' => (string) Str::uuid(),
            'error_code' => 'INTERVAL_OUTSIDE_SYSTEM_WORK',
            'message' => 'outside',
            'interval_started_at_utc' => CarbonImmutable::now('UTC')->subHour(),
            'interval_ended_at_utc' => CarbonImmutable::now('UTC')->subMinutes(55),
            'created_at' => CarbonImmutable::now('UTC'),
        ]);
        $request = Request::create('/api/v1/admin/desktop-sync-rejections', 'GET', ['per_page' => 10]);
        $request->setUserResolver(static fn () => $user);
        $data = app(\App\Http\Controllers\Api\V1\DesktopSyncRejectionController::class)
            ->index($request)->getData(true);
        $this->assertSame(1, $data['meta']['total']);
        $this->assertSame('INTERVAL_OUTSIDE_SYSTEM_WORK', $data['data'][0]['error_code']);
        $this->assertSame($employeeId, (int) $data['data'][0]['employee_id']);
    }

    /** @return array{0: User, 1: int} */

    // ------------------------------------------------ cross-machine locality

    private function browserRequest(string $identity, string $sessionId): Request
    {
        $request = Request::create('/api/v1/desktop/status');
        $session = new Store('test', new ArraySessionHandler(120));
        $session->setId($sessionId);
        $session->start();
        $request->setLaravelSession($session);
        $request->headers->set('X-EEV-Browser-Identity', $identity);

        return $request;
    }

    private function insertAccessSession(int $employeeId, string $sessionId, string $browserIdentity): int
    {
        $now = CarbonImmutable::now('UTC');

        return (int) DB::table('system_access_sessions')->insertGetId([
            'employee_id' => $employeeId,
            'session_fingerprint' => hash('sha256', $sessionId),
            'browser_fingerprint_hash' => hash('sha256', $browserIdentity),
            'logged_in_at_utc' => $now->subMinutes(5)->format('Y-m-d H:i:s.u'),
            'status' => 'active',
            'created_at' => $now->format('Y-m-d H:i:s.u'),
            'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ]);
    }

    public function test_cross_machine_fresh_device_is_another_device_and_clock_in_409s(): void
    {
        [$user, $deviceId] = $this->activeDesktop();
        $employeeId = (int) DB::table('employees')->where('user_id', $user->id)->value('id');
        $browserA = str_repeat('a', 64);
        $browserB = str_repeat('b', 64);
        // Device A paired/confirmed on browser A, heartbeating fresh.
        DesktopDevice::query()->whereKey($deviceId)->update([
            'last_heartbeat_at_utc' => CarbonImmutable::now('UTC')->subSeconds(10)->format('Y-m-d H:i:s.u'),
            'last_confirmed_browser_fingerprint_hash' => hash('sha256', $browserA),
        ]);
        // Friend's machine: new login, browser B, companion unpaired.
        $this->insertAccessSession($employeeId, 'browserbsessionid00000000000000000000001', $browserB);
        $request = $this->browserRequest($browserB, 'browserbsessionid00000000000000000000001');

        $handoffs = app(DesktopSessionHandoffService::class);
        $status = $handoffs->desktopReadinessStatus($user, $request);
        $this->assertFalse($status['connected']);
        $this->assertSame('another_device_connected', $status['state']);
        $this->assertSame('DESKTOP_OTHER_DEVICE_CONNECTED', $status['code']);
        $this->assertTrue($status['another_device_connected']);
        $this->assertFalse($status['bound_to_current_session']);

        try {
            $handoffs->assertDesktopReadyForAttendance($user, $request);
            $this->fail('Clock-in on machine B must 409 while only device A is fresh.');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            $this->assertSame(409, $e->getResponse()->getStatusCode());
            $payload = json_decode($e->getResponse()->getContent(), true);
            $this->assertSame('DESKTOP_OTHER_DEVICE_CONNECTED', $payload['error_code']);
        }

        // Heartbeat self-heal must not bind device A to browser B.
        $device = DesktopDevice::query()->findOrFail($deviceId);
        $this->assertNull($handoffs->ensurePendingHandoffForDevice($device, $user->fresh(), CarbonImmutable::now('UTC')));
    }

    public function test_same_browser_relogin_self_heals_and_consume_confirms(): void
    {
        [$user, $deviceId] = $this->activeDesktop();
        $employeeId = (int) DB::table('employees')->where('user_id', $user->id)->value('id');
        $browserA = str_repeat('a', 64);
        DesktopDevice::query()->whereKey($deviceId)->update([
            'last_heartbeat_at_utc' => CarbonImmutable::now('UTC')->subSeconds(10)->format('Y-m-d H:i:s.u'),
            'last_confirmed_browser_fingerprint_hash' => hash('sha256', $browserA),
        ]);
        // Re-login in the SAME browser: new session id, same identity.
        $accessSessionId = $this->insertAccessSession($employeeId, 'browserasessionid00000000000000000000002', $browserA);

        $handoffs = app(DesktopSessionHandoffService::class);
        $device = DesktopDevice::query()->findOrFail($deviceId);
        $code = $handoffs->ensurePendingHandoffForDevice($device, $user->fresh(), CarbonImmutable::now('UTC'));
        $this->assertIsString($code);
        $tokenId = (int) DesktopDevice::query()->whereKey($deviceId)->value('access_token_id');
        $consumed = $handoffs->consume($user->fresh(), $device->fresh(), ['handoff_code' => $code], $tokenId);
        $this->assertSame($accessSessionId, $consumed['system_access_session_id']);

        $request = $this->browserRequest($browserA, 'browserasessionid00000000000000000000002');
        $status = $handoffs->desktopReadinessStatus($user, $request);
        $this->assertTrue($status['connected']);
        $this->assertTrue($status['bound_to_current_session']);
        $this->assertFalse($status['another_device_connected']);
    }

    public function test_pairing_machine_b_replaces_a_and_clock_in_gate_binds_b_only(): void
    {
        [$user, $deviceAId] = $this->activeDesktop();
        $employeeId = (int) DB::table('employees')->where('user_id', $user->id)->value('id');
        $browserA = str_repeat('a', 64);
        $browserB = str_repeat('b', 64);
        DesktopDevice::query()->whereKey($deviceAId)->update([
            'last_heartbeat_at_utc' => CarbonImmutable::now('UTC')->subSeconds(10)->format('Y-m-d H:i:s.u'),
            'last_confirmed_browser_fingerprint_hash' => hash('sha256', $browserA),
        ]);
        $this->insertAccessSession($employeeId, 'browserbsessionid00000000000000000000003', $browserB);

        // One Pair click on machine B: auto-pair replace_existing.
        $enrollment = app(DesktopDeviceService::class)->autoPairEnrollment($user, [
            'replace_existing' => true,
            'browser_fingerprint_hash' => hash('sha256', $browserB),
        ]);
        $credential = app(DesktopDeviceService::class)->consumeEnrollment(
            $enrollment['pairing_code'], $enrollment['client_device_uuid'],
        );
        $deviceBId = (int) $credential['device_id'];
        $this->assertNotSame($deviceAId, $deviceBId);
        $this->assertSame('revoked', DesktopDevice::query()->findOrFail($deviceAId)->status);
        $this->assertSame(hash('sha256', $browserB),
            DesktopDevice::query()->findOrFail($deviceBId)->last_confirmed_browser_fingerprint_hash);
        DesktopDevice::query()->whereKey($deviceBId)->update([
            'last_heartbeat_at_utc' => CarbonImmutable::now('UTC')->subSeconds(5)->format('Y-m-d H:i:s.u'),
        ]);

        // Self-heal now binds B (same browser), consume, gate passes for B.
        $handoffs = app(DesktopSessionHandoffService::class);
        $deviceB = DesktopDevice::query()->findOrFail($deviceBId);
        $code = $handoffs->ensurePendingHandoffForDevice($deviceB, $user->fresh(), CarbonImmutable::now('UTC'));
        $this->assertIsString($code);
        $handoffs->consume($user->fresh(), $deviceB->fresh(), ['handoff_code' => $code],
            (int) $deviceB->access_token_id);

        $request = $this->browserRequest($browserB, 'browserbsessionid00000000000000000000003');
        $ready = $handoffs->assertDesktopReadyForAttendance($user, $request);
        $this->assertSame($deviceBId, $ready['device_id']);
        $this->assertTrue($ready['bound_to_current_session']);
    }

    private function activeDesktop(): array
    {
        $user = $this->eligibleUser();
        $deviceUuid = (string) Str::uuid();
        $devices = app(DesktopDeviceService::class);
        $enrollment = $devices->createEnrollment($user, [
            'client_device_uuid' => $deviceUuid,
            'device_name' => 'E2V Workforce Windows Desktop',
            'platform' => 'windows',
            'app_version' => 'test-1',
        ]);
        $credential = $devices->consumeEnrollment($enrollment['pairing_code'], $deviceUuid);

        return [$user, (int) $credential['device_id']];
    }

    private function eligibleUser(): User
    {
        [$user] = $this->createActiveEmployee('sweep-'.Str::lower(Str::random(8)).'@example.test');
        $role = Role::firstOrCreate(['name' => 'Employee', 'guard_name' => 'web']);
        $permission = Permission::firstOrCreate(['name' => 'desktop.devices.manage-own', 'guard_name' => 'web']);
        $role->givePermissionTo($permission);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->selectWorkspaceForTest($user->fresh(), 'Employee');

        return $user->fresh();
    }

    private function createFullDesktopDevicesTable(): void
    {
        Schema::drop('desktop_devices');
        Schema::create('desktop_devices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('registered_by_user_id')->constrained('users')->restrictOnDelete();
            $table->uuid('client_device_uuid');
            $table->string('device_name', 120);
            $table->enum('platform', ['windows', 'macos', 'linux']);
            $table->string('app_version', 32)->nullable();
            $table->enum('status', ['pending', 'active', 'revoked'])->default('pending');
            $table->char('enrollment_token_hash', 64)->nullable()->unique('desktop_device_enrollment_hash_unique');
            $table->dateTime('enrollment_expires_at_utc', 6)->nullable();
            $table->dateTime('enrolled_at_utc', 6)->nullable();
            $table->foreignId('access_token_id')->nullable()->unique('desktop_device_access_token_unique')
                ->constrained('personal_access_tokens')->restrictOnDelete();
            $table->dateTime('credential_expires_at_utc', 6)->nullable();
            $table->dateTime('credential_rotated_at_utc', 6)->nullable();
            $table->dateTime('revoked_at_utc', 6)->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('revocation_reason', 64)->nullable();
            $table->dateTime('last_heartbeat_at_utc', 6)->nullable();
            $table->enum('last_activity_state', ['system_active', 'system_idle', 'unknown'])->default('unknown');
            $table->enum('last_work_state', ['system_work', 'non_system_work', 'break', 'unknown'])->default('unknown');
            $table->uuid('offline_lease_id')->nullable()->unique('desktop_device_offline_lease_unique');
            $table->dateTime('offline_lease_from_utc', 6)->nullable();
            $table->dateTime('offline_lease_until_utc', 6)->nullable();
            $table->unsignedBigInteger('offline_attendance_session_id')->nullable();
            $table->unsignedBigInteger('offline_attendance_day_id')->nullable();
            $table->unsignedBigInteger('offline_work_mode_interval_id')->nullable();
            $table->char('active_client_device_uuid', 36)->nullable()->storedAs(
                "CASE WHEN status IN ('pending', 'active') THEN client_device_uuid ELSE NULL END",
            );
            $table->unsignedBigInteger('active_employee_id')->nullable()->storedAs(
                "CASE WHEN status IN ('pending', 'active') THEN employee_id ELSE NULL END",
            );
            $table->timestamps(6);

            $table->unique(['id', 'employee_id'], 'desktop_device_employee_identity_unique');
            $table->unique('active_employee_id', 'desktop_device_one_active_per_employee_unique');
            $table->unique('active_client_device_uuid', 'desktop_device_one_account_per_physical_unique');
            $table->index(['employee_id', 'status', 'last_heartbeat_at_utc'], 'desktop_device_employee_presence_index');
            $table->index(['status', 'enrollment_expires_at_utc'], 'desktop_device_enrollment_expiry_index');
        });
    }
}
