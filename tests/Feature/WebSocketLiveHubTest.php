<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Desktop\LiveUpdatesService;
use App\Services\Employees\WorkspaceContext;
use App\Services\Realtime\WebSocketAuthenticator;
use App\Services\Realtime\WebSocketLiveConnection;
use App\Services\Realtime\WebSocketLiveHub;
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
use Tests\TestCase;

/**
 * WebSocket push channel (Group 6): the hub pushes the SAME presence /
 * org_snapshot payloads the SSE feed emits, only on change; the `org`
 * channel is permission-gated; the token endpoint is 503 while the channel
 * is disabled. Minimal SQLite schema (copied from TrackingProductivityTest)
 * + personal_access_tokens.
 */
final class WebSocketLiveHubTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_hub_pushes_welcome_and_active_presence_on_connect(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'ws-hub1@example.test', 'EEV-WS-01');
        $this->seedOpenDay($emp, 'system_active');
        $hub = $this->hub();
        $connection = new FakeLiveConnection('c1', $emp['user']);

        $hub->add($connection);

        self::assertCount(2, $connection->sent);
        self::assertSame('welcome', $connection->sent[0]['type']);
        self::assertSame('websocket', $connection->sent[0]['transport']);
        $presence = $connection->sent[1];
        self::assertSame('presence', $presence['type']);
        self::assertSame('active', $presence['presence']);
        self::assertSame((int) $emp['employee_id'], $presence['employee_id']);
        self::assertSame(1800, $presence['today']['active_seconds']);
        self::assertSame(361, $presence['today']['idle_seconds']);
        self::assertTrue($presence['clocked_in']);
    }

    public function test_idle_flip_is_pushed_on_tick_and_steady_state_sends_nothing(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'ws-hub2@example.test', 'EEV-WS-02');
        $this->seedOpenDay($emp, 'system_active');
        $hub = $this->hub();
        $connection = new FakeLiveConnection('c1', $emp['user']);
        $hub->add($connection);
        $connection->sent = [];

        // Steady state: no change, no push.
        self::assertSame(0, $hub->tick());
        self::assertSame([], $connection->sent);

        // Employee goes idle: the next tick pushes exactly one presence event.
        DB::table('desktop_devices')->where('employee_id', $emp['employee_id'])->update([
            'last_activity_state' => 'system_idle',
            'last_heartbeat_at_utc' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
        self::assertSame(1, $hub->tick());
        self::assertCount(1, $connection->sent);
        self::assertSame('presence', $connection->sent[0]['type']);
        self::assertSame('idle', $connection->sent[0]['presence']);
        self::assertSame(361, $connection->sent[0]['today']['idle_seconds']);

        // Still idle: nothing more is sent.
        self::assertSame(0, $hub->tick());
        self::assertCount(1, $connection->sent);
    }

    public function test_steady_state_heartbeat_resends_after_sixty_seconds(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'ws-hub2b@example.test', 'EEV-WS-02B');
        $this->seedOpenDay($emp, 'system_active');
        $hub = $this->hub();
        $connection = new FakeLiveConnection('c1', $emp['user']);
        $hub->add($connection);
        $connection->sent = [];

        self::assertSame(0, $hub->tick());

        // 61s later the desktop is still heartbeating (fresh heartbeat at
        // the new "now"), so the state is unchanged — but the 60s heartbeat
        // re-sends the snapshot so clock-derived fields refresh.
        CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->addSeconds(61));
        DB::table('desktop_devices')->where('employee_id', $emp['employee_id'])->update([
            'last_heartbeat_at_utc' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
        self::assertSame(1, $hub->tick());
        self::assertCount(1, $connection->sent);
        self::assertSame('active', $connection->sent[0]['presence']);
    }

    public function test_org_channel_is_forbidden_for_employee_and_open_for_admin(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'ws-hub3@example.test', 'EEV-WS-03');
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all', 'desktop.presence.view.all', 'system.configuration.manage'], 'ws-hub-admin@example.test', 'EEV-WS-04');
        $this->seedOpenDay($emp, 'system_idle');

        // Employee: subscribe to org is refused, no snapshot leaks.
        $this->authenticate($emp['user'], 'Employee');
        $hub = $this->hub();
        $empConn = new FakeLiveConnection('c-emp', $emp['user']);
        $hub->add($empConn);
        $empConn->sent = [];
        $hub->handleMessage('c-emp', json_encode(['action' => 'subscribe', 'channel' => 'org'], JSON_THROW_ON_ERROR));
        self::assertSame('error', $empConn->sent[0]['type']);
        self::assertSame('forbidden_channel', $empConn->sent[0]['error']);
        self::assertFalse($hub->isSubscribed('c-emp', 'org'));

        // Admin: subscribe succeeds and the snapshot shows the idle employee.
        $this->authenticate($admin['user'], 'Admin');
        $adminConn = new FakeLiveConnection('c-admin', $admin['user']);
        $hub->add($adminConn);
        $adminConn->sent = [];
        $hub->handleMessage('c-admin', json_encode(['action' => 'subscribe', 'channel' => 'org'], JSON_THROW_ON_ERROR));
        $subscribed = $adminConn->sent[0];
        self::assertSame('subscribed', $subscribed['type']);
        self::assertSame('org', $subscribed['channel']);
        $snapshot = $adminConn->sent[1];
        self::assertSame('org_snapshot', $snapshot['type']);
        self::assertSame(1, $snapshot['counts']['idle']);
        self::assertSame((int) $emp['employee_id'], $snapshot['latest_idle_employees'][0]['employee_id']);
    }

    public function test_websocket_payload_matches_sse_payload_at_the_same_moment(): void
    {
        $frozen = CarbonImmutable::parse('2026-12-12 12:00:00', 'UTC');
        CarbonImmutable::setTestNow($frozen);
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'ws-hub4@example.test', 'EEV-WS-05');
        $this->seedOpenDay($emp, 'system_idle');
        $this->authenticate($emp['user'], 'Employee');

        // SSE payload (same endpoint the frontend uses).
        $response = $this->get('/api/v1/live/updates?max_events=1&interval_seconds=1');
        $response->assertOk();
        $content = $response->streamedContent();
        preg_match('/event: presence\ndata: (\{.*\})/', $content, $matches);
        self::assertNotSame([], $matches, 'SSE stream did not contain a presence event');
        $ssePresence = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);

        // WebSocket payload for the same frozen moment.
        $hub = $this->hub();
        $connection = new FakeLiveConnection('c1', $emp['user']);
        $hub->add($connection);
        $wsPresence = $connection->sent[1];

        self::assertSame($ssePresence, $wsPresence);
    }

    public function test_websocket_token_endpoint_is_disabled_by_default_and_mints_live_token_when_enabled(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'ws-hub5@example.test', 'EEV-WS-06');
        $this->authenticate($emp['user'], 'Employee');

        config(['realtime.enabled' => false]);
        $this->postJson('/api/v1/live/websocket-token')
            ->assertStatus(503)
            ->assertJsonPath('code', 'realtime_websocket_disabled');

        config(['realtime.enabled' => true]);
        $response = $this->postJson('/api/v1/live/websocket-token')->assertOk();
        $token = $response->json('data.token');
        self::assertIsString($token);
        self::assertNotSame('', $token);
        self::assertSame(60, $response->json('data.token_ttl_minutes'));
        self::assertNotNull($response->json('data.expires_at_utc'));

        // The minted token authenticates a WebSocket handshake.
        $resolved = app(WebSocketAuthenticator::class)->resolveUser($token);
        self::assertNotNull($resolved);
        self::assertSame((int) $emp['user']->getKey(), (int) $resolved->getKey());
    }

    public function test_malformed_client_messages_get_an_error_reply_and_stay_connected(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'ws-hub6@example.test', 'EEV-WS-07');
        $this->seedOpenDay($emp, 'system_active');
        $hub = $this->hub();
        $connection = new FakeLiveConnection('c1', $emp['user']);
        $hub->add($connection);
        $connection->sent = [];

        $hub->handleMessage('c1', 'not-json{');
        self::assertSame('invalid_json', $connection->sent[0]['error']);
        $hub->handleMessage('c1', json_encode(['action' => 'explode'], JSON_THROW_ON_ERROR));
        self::assertSame('unknown_action', $connection->sent[1]['error']);
        $hub->handleMessage('c1', json_encode(['action' => 'subscribe', 'channel' => 'nope'], JSON_THROW_ON_ERROR));
        self::assertSame('unknown_channel', $connection->sent[2]['error']);

        // Still connected: a tick after an idle flip still pushes.
        DB::table('desktop_devices')->where('employee_id', $emp['employee_id'])->update(['last_activity_state' => 'system_idle']);
        self::assertSame(1, $hub->tick());
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function hub(): WebSocketLiveHub
    {
        return new WebSocketLiveHub(app(LiveUpdatesService::class), app(WorkspaceContext::class));
    }

    /** @return array{user: User, employee_id: int} */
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
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($user, $roleName);
        Sanctum::actingAs($user->fresh(), [], 'web');

        // The seeded portal session is THIS browser session: point its
        // fingerprint at the test session id, as a real login would,
        // so single-session enforcement recognises the request.
        $session = app('session')->driver();
        if (! $session->isStarted()) {
            $session->start();
        }
        $employeeId = DB::table('employees')->where('user_id', $user->getKey())->value('id');
        if ($employeeId !== null) {
            DB::table('system_access_sessions')
                ->where('employee_id', $employeeId)->where('status', 'active')
                ->update([
                    'session_fingerprint' => hash('sha256', $session->getId()),
                    'web_session_id' => $session->getId(),
                ]);
        }
        $this->withSession($session->all());
        $this->withCookie((string) config('session.cookie'), $session->getId());
        // Stateful API: the session middleware only runs for a stateful
        // referer, exactly like the real portal browser sends.
        $this->withHeaders(['Origin' => 'http://localhost', 'Referer' => 'http://localhost/']);
    }

    /**
     * Open session for TODAY (business date): check-in 2167s ago, still
     * clocked in; stored active 1800s + idle 361s, device heartbeat now.
     *
     * Presence-truth rule (LiveUpdatesService): the device must be
     * credential-valid (access_token_id + unexpired credential) AND
     * bound to a live portal session of the same user (confirmed
     * binding in the database cache + active system_access_sessions
     * row with a fresh pulse). Seed all of it, exactly as a real
     * paired companion + open portal would leave it.
     *
     * @param  array{user: User, employee_id: int}  $emp
     */
    private function seedOpenDay(array $emp, string $deviceState): void
    {
        $employeeId = (int) $emp['employee_id'];
        $today = CarbonImmutable::now((string) config('app.business_timezone', 'Asia/Kolkata'))->toDateString();
        $now = CarbonImmutable::now('UTC');
        $checkIn = $now->subSeconds(2167);
        $dayId = (int) DB::table('attendance_days')->insertGetId([
            'employee_id' => $employeeId, 'shift_id' => null, 'office_id' => null,
            'work_date' => $today, 'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
        $sessionId = (int) DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $employeeId, 'session_number' => 1,
            'check_in_at_utc' => $checkIn->format('Y-m-d H:i:s.u'), 'check_out_at_utc' => null,
            'check_in_source' => 'manual_entry', 'check_out_source' => null,
            'work_mode' => 'office', 'office_id' => null, 'status' => 'active',
        ]);
        $modeId = (int) DB::table('attendance_work_mode_intervals')->insertGetId([
            'attendance_day_id' => $dayId, 'attendance_session_id' => $sessionId, 'employee_id' => $employeeId,
            'started_by_user_id' => 1, 'mode' => 'SYSTEM_WORK', 'non_system_category' => null,
            'description' => null, 'started_at_utc' => $checkIn->format('Y-m-d H:i:s.u'), 'ended_at_utc' => null,
            'ended_by_user_id' => null, 'ended_reason' => null,
        ]);
        $this->seedActivityInterval($employeeId, $sessionId, $dayId, $modeId, 'system_active',
            $checkIn->format('Y-m-d H:i:s.u'), $checkIn->addSeconds(1800)->format('Y-m-d H:i:s.u'));
        $this->seedActivityInterval($employeeId, $sessionId, $dayId, $modeId, 'system_idle',
            $checkIn->addSeconds(1800)->format('Y-m-d H:i:s.u'), $checkIn->addSeconds(2161)->format('Y-m-d H:i:s.u'));
        $deviceId = (int) DB::table('desktop_devices')->insertGetId([
            'employee_id' => $employeeId, 'registered_by_user_id' => (int) $emp['user']->getKey(),
            'client_device_uuid' => (string) Str::uuid(), 'device_name' => 'WS hub test device',
            'platform' => 'linux', 'status' => 'active',
            'access_token_id' => 9000 + $employeeId,
            'credential_expires_at_utc' => $now->addDay()->format('Y-m-d H:i:s.u'),
            'last_heartbeat_at_utc' => $now->format('Y-m-d H:i:s.u'),
            'last_activity_state' => $deviceState,
        ]);

        // Live portal session + confirmed device binding to it.
        $accessSessionId = (int) DB::table('system_access_sessions')->insertGetId([
            'user_id' => (int) $emp['user']->getKey(),
            'employee_id' => $employeeId,
            'session_fingerprint' => hash('sha256', 'ws-hub-portal-session-'.$employeeId),
            'web_session_id' => 'ws-hub-portal-session-'.$employeeId,
            'logged_in_at_utc' => $now->subMinutes(30)->format('Y-m-d H:i:s.u'),
            'logged_out_at_utc' => null,
            'status' => 'active',
            'created_at' => $now->subMinutes(30)->format('Y-m-d H:i:s.u'),
            'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ]);
        $roleId = (int) DB::table('model_has_roles')
            ->where('model_id', (int) $emp['user']->getKey())->value('role_id');
        \Illuminate\Support\Facades\Cache::store('database')->put(
            'desktop:session-handoff:active-session:'.$deviceId,
            [
                'system_access_session_id' => $accessSessionId,
                'employee_id' => $employeeId,
                'user_id' => (int) $emp['user']->getKey(),
                'workspace_role_id' => $roleId,
                'mfa_confirmed_at_utc' => null,
                'mfa_secret_digest' => null,
                'confirmed' => true,
            ],
            $now->addHours(12),
        );
    }

    private function seedActivityInterval(int $employeeId, int $sessionId, int $dayId, int $modeId, string $state, string $start, string $end): void
    {
        $intervalId = (int) DB::table('desktop_activity_intervals')->insertGetId([
            'desktop_device_id' => 1, 'employee_id' => $employeeId, 'attendance_session_id' => $sessionId,
            'attendance_day_id' => $dayId, 'work_mode_interval_id' => $modeId,
            'offline_lease_id' => (string) Str::uuid(), 'client_event_uuid' => (string) Str::uuid(),
            'activity_state' => $state, 'connectivity_state' => 'connected',
            'client_end_reason' => null, 'started_at_utc' => $start, 'ended_at_utc' => $end,
            'payload_hash' => hash('sha256', $start . $end . $state), 'received_at_utc' => $end,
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
        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->morphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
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
        Schema::create('desktop_devices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('registered_by_user_id');
            $table->string('client_device_uuid');
            $table->string('device_name', 120);
            $table->string('platform');
            $table->string('app_version', 32)->nullable();
            $table->string('status')->default('pending');
            $table->unsignedBigInteger('access_token_id')->nullable();
            $table->dateTime('credential_expires_at_utc', 6)->nullable();
            $table->dateTime('last_heartbeat_at_utc', 6)->nullable();
            $table->string('last_activity_state')->nullable();
            $table->string('last_work_state')->nullable();
            $table->dateTime('enrolled_at_utc', 6)->nullable();
            $table->timestamps();
        });
        // Device->portal-session binding lives in the database cache
        // (DesktopSessionHandoffService::activeSystemAccessSessionId).
        Schema::create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        Schema::create('cache_locks', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->bigInteger('expiration')->index();
        });
    }
}

/** In-memory hub sink for tests: records every JSON message sent. */
final class FakeLiveConnection implements WebSocketLiveConnection
{
    /** @var list<array<string, mixed>> */
    public array $sent = [];

    public function __construct(private readonly string $connectionId, private readonly User $user) {}

    public function id(): string
    {
        return $this->connectionId;
    }

    public function user(): User
    {
        return $this->user;
    }

    public function send(string $json): void
    {
        $this->sent[] = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }
}
