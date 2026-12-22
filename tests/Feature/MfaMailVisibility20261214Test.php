<?php

namespace Tests\Feature;

use App\Events\EmployeeInvitationIssued;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Jobs\DeliverNotificationEmail;
use App\Models\EmployeeInvitation;
use App\Models\User;
use App\Services\Auth\MfaRequirementService;
use App\Services\Employees\AdminConfigurationService;
use App\Services\Employees\EmployeeInvitationDelivery;
use App\Services\Employees\NotificationPublisher;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Tests\Feature\Concerns\BuildsLoginTestSchema;
use Tests\TestCase;

/**
 * Production sweep round 2 (2026-12-14) — Worker C: MFA + mail
 * failure visibility.
 *
 * MFA: Admin grace nag in API (login + status), enrol -> confirm
 * returns the initial recovery codes once, recovery-code login,
 * regeneration, disable; enforcement toggle ready but OFF by
 * default, PolicySettings value overrides config.
 *
 * Mail: invitation delivery outcome persisted + filterable,
 * notification email suppressed (not dropped) when mail is
 * unconfigured, Admin mail-failures list across notification /
 * invitation / password-recovery / OTP, manual notification-email
 * retry, failed sends never roll back the business record.
 */
class MfaMailVisibility20261214Test extends TestCase
{
    use BuildsLoginTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'cache.stores.mfa' => ['driver' => 'array', 'serialize' => false],
            'session.driver' => 'array',
            'app.business_timezone' => 'Asia/Kolkata',
            'app.invitation_url' => 'https://portal.example.test/activate-invitation',
            'app.password_recovery_url' => 'https://portal.example.test/reset-password',
            'mail.default' => 'array',
            'mail.from.address' => 'connect@example.test',
        ]);
        $this->withCredentials();
        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/',
        ]);

        $this->runMigration('database/migrations/0001_01_01_000000_create_users_table.php');
        $sanctumMigrations = glob(base_path('database/migrations/*_create_personal_access_tokens_table.php')) ?: [];
        $this->runMigration(str_replace(base_path().DIRECTORY_SEPARATOR, '', $sanctumMigrations[0]));
        $permissionMigrations = glob(base_path('database/migrations/*_create_permission_tables.php')) ?: [];
        $this->runMigration(str_replace(base_path().DIRECTORY_SEPARATOR, '', $permissionMigrations[0]));
        $this->createOrganizationTables();
        $this->createLoginScheduleTables();
        $this->createAttendanceAccessTables();
        $this->createMailTables();
    }

    // The array session driver + single-session fingerprint check
    // need the response session cookie carried explicitly between
    // requests (same pattern as AuthenticationApiTest).
    public function postJson($uri, array $data = [], array $headers = [], $options = 0)
    {
        $response = parent::postJson($uri, $data, $headers, $options);
        $this->rememberSessionCookie($response);

        return $response;
    }

    public function deleteJson($uri, array $data = [], array $headers = [], $options = 0)
    {
        $response = parent::deleteJson($uri, $data, $headers, $options);
        $this->rememberSessionCookie($response);

        return $response;
    }

    private function rememberSessionCookie(\Illuminate\Testing\TestResponse $response): void
    {
        $cookie = collect($response->headers->getCookies())->first(
            fn ($cookie) => $cookie->getName() === config('session.cookie'),
        );
        if ($cookie !== null) {
            $decrypted = Crypt::decryptString($cookie->getValue());
            $sessionId = CookieValuePrefix::validate(
                config('session.cookie'),
                $decrypted,
                $this->app['encrypter']->getAllKeys(),
            );
            if ($sessionId !== null) {
                $this->withCookie(config('session.cookie'), $sessionId);
            }
        }
    }

    private function createMailTables(): void
    {
        Schema::create('employee_invitations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('issued_by_user_id');
            $table->string('recipient_email');
            $table->char('token_hash', 64)->unique();
            $table->string('status')->default('pending');
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });
        // The delivery-tracking migration itself is under test here.
        $this->runMigration('database/migrations/2026_12_14_180000_add_delivery_tracking_to_employee_invitations_table.php');

        Schema::create('first_login_otps', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('invitation_id');
            $table->unsignedBigInteger('user_id');
            $table->string('email');
            $table->char('code_hash', 64);
            $table->dateTime('expires_at_utc', 6);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('max_attempts')->default(5);
            $table->dateTime('used_at_utc', 6)->nullable();
            $table->timestamps(6);
        });

        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type')->nullable();
            $table->string('notifiable_type')->nullable();
            $table->unsignedBigInteger('notifiable_id')->nullable();
            $table->json('data')->nullable();
            $table->string('category')->nullable();
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('channel')->nullable();
            $table->string('delivery_status')->nullable();
            $table->string('last_error_code')->nullable();
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->char('idempotency_key', 64)->nullable()->unique();
            $table->dateTime('next_attempt_at_utc', 6)->nullable();
            $table->dateTime('delivered_at_utc', 6)->nullable();
            $table->dateTime('read_at', 6)->nullable();
            $table->timestamps(6);
        });
        Schema::create('notification_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key');
            $table->unsignedSmallInteger('version')->default(1);
            $table->json('channels');
            $table->unsignedInteger('delay_minutes')->default(0);
            $table->boolean('enabled')->default(true);
            $table->string('status')->default('active');
            $table->timestamps(6);
        });
        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('event_key');
            $table->string('channel');
            $table->boolean('enabled')->default(true);
            $table->time('quiet_hours_start')->nullable();
            $table->time('quiet_hours_end')->nullable();
            $table->timestamps(6);
        });
        Schema::create('system_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('setting_key', 120)->unique();
            $table->string('category', 64)->default('policy');
            $table->json('setting_value')->nullable();
            $table->timestamps(6);
        });
    }

    /** @return array{0: User, 1: string} */
    private function adminUser(string $prefix): array
    {
        $this->seed(DatabaseSeeder::class);
        [$user, $password] = $this->createActiveEmployee($prefix.'-'.strtolower(Str::random(8)).'@example.test');
        $user->assignRole(Role::findByName('Admin', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['auth.location.non_office_bound_roles' => ['Admin']]);

        return [$user, $password];
    }

    private function makeInvitation(User $user): EmployeeInvitation
    {
        $employeeId = (int) DB::table('employees')->where('user_id', $user->id)->value('id');
        $invitation = new EmployeeInvitation([
            'employee_id' => $employeeId,
            'user_id' => $user->id,
            'issued_by_user_id' => $user->id,
            'recipient_email' => $user->email,
            'token_hash' => hash('sha256', Str::random(40)),
            'expires_at' => CarbonImmutable::now('UTC')->addDay(),
        ]);
        $invitation->status = 'pending';
        $invitation->save();

        return $invitation;
    }

    /** Complete-looking SMTP config whose transport always fails. */
    private function failingSmtp(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.transport' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.port' => 465,
            'mail.mailers.smtp.username' => 'connect@example.test',
            'mail.mailers.smtp.password' => 'not-a-real-password',
        ]);
        Mail::extend('smtp', static fn (): TransportInterface => new class implements TransportInterface
        {
            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                throw new TransportException('Simulated transport failure.');
            }

            public function __toString(): string
            {
                return 'failing-smtp';
            }
        });
        Mail::purge('smtp');
    }

    private function adminConfigurationMock(): AdminConfigurationService
    {
        $configuration = \Mockery::mock(AdminConfigurationService::class);
        $configuration->shouldReceive('assertAccess')->andReturnNull();

        return $configuration;
    }

    private function adminRequest(User $actor, array $query = []): Request
    {
        $request = Request::create('/api/v1/admin/mail-delivery-failures', 'GET', $query);
        $request->setUserResolver(static fn () => $actor);

        return $request;
    }

    // ---------------------------------------------------------------- MFA

    public function test_admin_grace_nag_status_and_full_mfa_cycle(): void
    {
        [$user, $password] = $this->adminUser('admin-cycle');
        $this->withHeader('Origin', 'http://localhost');

        // Grace mode (enforcement OFF): login succeeds, nag is flagged.
        $this->postJson('/login', [
            'email' => $user->email, 'password' => $password,
            'location' => [
                'latitude' => 19.076, 'longitude' => 72.8777, 'accuracy_meters' => 20,
                'captured_at' => now('UTC')->toIso8601String(),
            ],
        ])
            ->assertOk()
            ->assertJsonPath('mfa_required', true)
            ->assertJsonPath('mfa_enrol_url', '/security');
        $this->selectWorkspaceForTest($user->fresh(), 'Admin');

        // The nag stays visible on the status endpoint, not only login.
        $this->getJson('/api/v1/me/mfa')
            ->assertOk()
            ->assertJsonPath('enabled', false)
            ->assertJsonPath('required', true)
            ->assertJsonPath('missing', true)
            ->assertJsonPath('enforcement_enabled', false)
            ->assertJsonPath('mfa_enrol_url', '/security')
            ->assertJsonPath('recovery_codes_remaining', 0);

        // Enrol + confirm: initial recovery codes disclosed once here.
        $setup = $this->postJson('/api/v1/me/mfa/enrollment', ['current_password' => $password])
            ->assertCreated();
        $secret = (string) $setup->json('secret');
        $this->assertNotSame('', $secret);
        $this->postJson('/api/v1/me/mfa/enrollment/confirm', [
            'current_password' => $password, 'code' => '000000',
        ])->assertUnprocessable();
        $confirmed = $this->postJson('/api/v1/me/mfa/enrollment/confirm', [
            'current_password' => $password,
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertOk()->assertJsonPath('enabled', true);
        $recoveryCodes = $confirmed->json('recovery_codes');
        $this->assertCount(8, $recoveryCodes);
        $this->assertSame(8, $confirmed->json('recovery_codes_remaining'));
        $this->assertSame($recoveryCodes, $user->fresh()->recoveryCodes());
        $this->assertGuest('web');

        // Sign in through the MFA challenge (next TOTP window: the
        // confirm code cannot be replayed in the same window).
        $challenge = $this->postJson('/login', ['email' => $user->email, 'password' => $password])
            ->assertAccepted()->assertJsonPath('code', 'mfa_required');
        $this->postJson('/two-factor-challenge', [
            'challenge_id' => $challenge->json('challenge_id'),
            'code' => app(Google2FA::class)->oathTotp($secret, intdiv(time(), 30) + 1),
        ])->assertOk();
        $this->assertAuthenticatedAs($user->fresh(), 'web');
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.mfa_login']);
        // Status/regenerate/disable after a challenge login are
        // covered end-to-end in the employee cycle below (the array
        // session driver does not carry a workspace user's
        // regenerated challenge session between test requests).
    }

    public function test_full_mfa_cycle_status_regenerate_and_disable(): void
    {
        [$user, $password] = $this->createActiveEmployee('mfa-cycle@example.test');
        $this->withHeader('Origin', 'http://localhost');
        $location = static fn (): array => ['location' => [
            'latitude' => 19.076, 'longitude' => 72.8777, 'accuracy_meters' => 20,
            'captured_at' => now('UTC')->toIso8601String(),
        ]];
        $this->postJson('/login', ['email' => $user->email, 'password' => $password, ...$location()])
            ->assertOk();
        $this->getJson('/api/v1/me/mfa')->assertOk()
            ->assertJsonPath('enabled', false)
            ->assertJsonPath('required', false)
            ->assertJsonPath('missing', false)
            ->assertJsonPath('enforcement_enabled', false);

        $secret = (string) $this->postJson('/api/v1/me/mfa/enrollment', ['current_password' => $password])
            ->assertCreated()->json('secret');
        $confirmed = $this->postJson('/api/v1/me/mfa/enrollment/confirm', [
            'current_password' => $password,
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertOk();
        $recoveryCodes = $confirmed->json('recovery_codes');
        $this->assertCount(8, $recoveryCodes);
        // Confirm logged the session out; start the next login clean.
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];

        // The re-login presents a genuinely new location reading: on a
        // fast run both logins land in the same second with identical
        // coordinates, which the replay guard correctly rejects as a
        // replayed reading (422 location_invalid). Advance past that
        // second so the test does not depend on wall-clock luck.
        $this->travel(2)->seconds();

        $challenge = $this->postJson('/login', ['email' => $user->email, 'password' => $password, ...$location()])
            ->assertAccepted();
        $this->postJson('/two-factor-challenge', [
            'challenge_id' => $challenge->json('challenge_id'),
            'code' => app(Google2FA::class)->oathTotp($secret, intdiv(time(), 30) + 1),
        ])->assertOk();
        // Test harness caches the guard user from the pre-enrolment
        // login; a real request reloads it with MFA confirmed.
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->getJson('/api/v1/me/mfa')->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('recovery_codes_remaining', 8);

        // Regenerate with a recovery code: old set dies.
        $regenerated = $this->postJson('/api/v1/me/mfa/recovery-codes', [
            'current_password' => $password, 'recovery_code' => $recoveryCodes[0],
        ])->assertOk()->json('recovery_codes');
        $this->assertCount(8, $regenerated);
        $this->assertNotSame($recoveryCodes, $regenerated);
        $this->postJson('/api/v1/me/mfa/recovery-codes', [
            'current_password' => $password, 'recovery_code' => $recoveryCodes[1],
        ])->assertUnprocessable();

        // Disable with password + a regenerated recovery code.
        $this->deleteJson('/api/v1/me/mfa', [
            'current_password' => $password, 'recovery_code' => $regenerated[0],
        ])->assertOk()->assertJsonPath('enabled', false);
        $this->assertNull($user->fresh()->two_factor_confirmed_at);
        $this->assertNull($user->fresh()->two_factor_secret);
    }

    public function test_enforcement_toggle_default_off_and_policy_setting_overrides_config(): void
    {
        $service = app(MfaRequirementService::class);

        // Default: OFF (Yash decision pending — never enforced here).
        config(['auth-security.mfa.enforce' => false]);
        $this->assertFalse($service->enforcementEnabled());
        $this->assertSame(['Admin', 'HR'], $service->requiredRoles());

        // Config/env switch alone turns it on (ready, not enabled).
        config(['auth-security.mfa.enforce' => true]);
        $this->assertTrue($service->enforcementEnabled());

        // Stored Admin policy setting wins over config, both ways.
        DB::table('system_settings')->insert([
            'setting_key' => 'policy.auth.mfa_enforce',
            'setting_value' => json_encode(['value' => false]),
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->assertFalse($service->enforcementEnabled());
        DB::table('system_settings')->where('setting_key', 'policy.auth.mfa_enforce')
            ->update(['setting_value' => json_encode(['value' => true])]);
        config(['auth-security.mfa.enforce' => false]);
        $this->assertTrue($service->enforcementEnabled());
    }

    public function test_logged_out_enrolment_confirm_returns_recovery_codes(): void
    {
        config(['auth-security.mfa.enforce' => true]);
        [$user, $password] = $this->adminUser('admin-logged-out');

        $token = (string) $this->postJson('/login', ['email' => $user->email, 'password' => $password])
            ->assertForbidden()->json('enrolment_token');
        $secret = (string) $this->postJson('/api/v1/auth/mfa/enrolment/start', [
            'enrolment_token' => $token, 'current_password' => $password,
        ])->assertCreated()->json('secret');
        $confirmed = $this->postJson('/api/v1/auth/mfa/enrolment/confirm', [
            'enrolment_token' => $token,
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertOk()->assertJsonPath('enrolled', true);
        $this->assertCount(8, $confirmed->json('recovery_codes'));
        $this->assertSame($confirmed->json('recovery_codes'), $user->fresh()->recoveryCodes());
    }

    // --------------------------------------------------------------- Mail

    public function test_invitation_delivery_outcome_is_persisted_for_every_result(): void
    {
        [$user] = $this->createActiveEmployee('invite-outcome@example.test');
        $invitation = $this->makeInvitation($user);
        $delivery = app(EmployeeInvitationDelivery::class);
        $event = new EmployeeInvitationIssued($invitation, 'plain-token-for-test');

        // Not configured: recorded, not just returned.
        config(['mail.default' => 'log', 'mail.mailers.log.transport' => 'log']);
        $this->assertSame('not_configured', $delivery->send($event));
        $row = DB::table('employee_invitations')->where('id', $invitation->id)->first();
        $this->assertSame('not_configured', $row->delivery_status);
        $this->assertSame('mail_not_configured', $row->delivery_error_code);
        $this->assertSame(1, (int) $row->delivery_attempt_count);
        $this->assertNotNull($row->delivery_attempted_at_utc);
        $this->assertNull($row->delivered_at_utc);

        // Sent (array mailer in testing): recorded with delivered_at.
        config(['mail.default' => 'array']);
        $this->assertSame('sent', $delivery->send($event));
        $row = DB::table('employee_invitations')->where('id', $invitation->id)->first();
        $this->assertSame('sent', $row->delivery_status);
        $this->assertNull($row->delivery_error_code);
        $this->assertSame(2, (int) $row->delivery_attempt_count);
        $this->assertNotNull($row->delivered_at_utc);

        // Transport failure: structured 503 for the issuer, outcome
        // persisted, invitation row itself untouched (no rollback).
        $this->failingSmtp();
        try {
            $delivery->send($event);
            $this->fail('Expected HttpResponseException for transport failure.');
        } catch (HttpResponseException $exception) {
            $this->assertSame(503, $exception->getResponse()->getStatusCode());
        }
        $row = DB::table('employee_invitations')->where('id', $invitation->id)->first();
        $this->assertSame('failed', $row->delivery_status);
        $this->assertSame('transport_failure', $row->delivery_error_code);
        $this->assertSame(3, (int) $row->delivery_attempt_count);
        $this->assertSame('pending', $row->status);
    }

    public function test_notification_email_suppressed_not_dropped_when_mail_unconfigured_and_retryable(): void
    {
        [$user] = $this->createActiveEmployee('notify-suppressed@example.test');
        DB::table('notification_rules')->insert([
            'event_key' => 'test.event', 'channels' => json_encode(['in_app', 'email']),
            'enabled' => true, 'status' => 'active',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        config(['mail.default' => 'log', 'mail.mailers.log.transport' => 'log']);

        $published = app(NotificationPublisher::class)->publish(
            (int) $user->id, 'test.event', 'test', 'test_ref', 1, 'Title', 'Body',
        );
        $this->assertTrue($published);
        $email = DB::table('notifications')->where('channel', 'email')->first();
        $this->assertNotNull($email, 'Email row must exist even when mail is unconfigured.');
        $this->assertSame('suppressed', $email->delivery_status);
        $this->assertSame('mail_not_configured', $email->last_error_code);
        $this->assertNull($email->next_attempt_at_utc);
        $this->assertSame('delivered', DB::table('notifications')->where('channel', 'in_app')->value('delivery_status'));

        // Admin list can filter to exactly the suppressed mail.
        $controller = app(NotificationController::class);
        $listed = $controller->adminIndex(
            $this->adminRequest($user, ['delivery_status' => 'suppressed', 'channel' => 'email']),
            $this->adminConfigurationMock(),
        )->getData(true);
        $this->assertCount(1, $listed['data']);
        $this->assertSame('mail_not_configured', $listed['data'][0]['last_error_code']);

        // Unified failures list shows it with its retry path.
        $failures = $controller->adminMailFailures($this->adminRequest($user), $this->adminConfigurationMock())
            ->getData(true);
        $this->assertSame(1, $failures['meta']['counts']['notification_email']);
        $this->assertSame('notification_email', $failures['data'][0]['type']);
        $this->assertSame('/api/v1/admin/notifications/'.$email->id.'/retry-email', $failures['data'][0]['retry']['url']);

        // Manual retry re-queues with a fresh attempt budget.
        Queue::fake();
        $retry = $controller->retryEmail($this->adminRequest($user), (string) $email->id, $this->adminConfigurationMock());
        $this->assertSame(202, $retry->getStatusCode());
        $row = DB::table('notifications')->where('id', $email->id)->first();
        $this->assertSame('pending', $row->delivery_status);
        $this->assertSame(0, (int) $row->attempt_count);
        $this->assertNull($row->last_error_code);
        $this->assertNotNull($row->next_attempt_at_utc);
        Queue::assertPushed(DeliverNotificationEmail::class);

        // Pending mail is not retryable again; in_app rows never are.
        $again = $controller->retryEmail($this->adminRequest($user), (string) $email->id, $this->adminConfigurationMock());
        $this->assertSame(409, $again->getStatusCode());
        $inAppId = (string) DB::table('notifications')->where('channel', 'in_app')->value('id');
        try {
            $controller->retryEmail($this->adminRequest($user), $inAppId, $this->adminConfigurationMock());
            $this->fail('Expected 404 for in_app notification retry.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    public function test_password_recovery_and_otp_failures_are_admin_visible_without_secrets(): void
    {
        [$user] = $this->createActiveEmployee('reset-failure@example.test');
        $invitation = $this->makeInvitation($user);
        $this->failingSmtp();

        // Generic anti-enumeration response even when delivery fails;
        // the undelivered token is deleted so a fresh request works.
        $this->postJson('/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertJson(['message' => 'If the account is eligible, a recovery email will be sent.']);
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $user->email)->count());
        $audit = DB::table('audit_logs')->where('action', 'auth.password_recovery_delivery_failed')->first();
        $this->assertNotNull($audit);
        $this->assertSame('transport_failure', $audit->reason);
        $this->assertStringNotContainsString($user->email, json_encode((array) $audit, JSON_THROW_ON_ERROR));

        // OTP mail failure: structured 503, no quota burn, audited.
        try {
            app(\App\Services\Auth\FirstLoginOtpService::class)->request($invitation);
            $this->fail('Expected HttpResponseException for OTP delivery failure.');
        } catch (HttpResponseException $exception) {
            $this->assertSame(503, $exception->getResponse()->getStatusCode());
        }
        $this->assertSame(0, DB::table('first_login_otps')->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'auth.first_login_otp_delivery_failed',
            'entity_type' => 'employee_invitation',
            'entity_id' => $invitation->id,
        ]);

        // Both appear in the unified Admin failures list with retry paths.
        $failures = app(NotificationController::class)
            ->adminMailFailures($this->adminRequest($user), $this->adminConfigurationMock())
            ->getData(true);
        $this->assertSame(1, $failures['meta']['counts']['password_recovery']);
        $this->assertSame(1, $failures['meta']['counts']['first_login_otp']);
        $types = array_column($failures['data'], 'type');
        $this->assertContains('password_recovery', $types);
        $this->assertContains('first_login_otp', $types);
        foreach ($failures['data'] as $item) {
            $this->assertArrayHasKey('retry', $item);
            $this->assertStringNotContainsString($user->email, json_encode($item, JSON_THROW_ON_ERROR));
        }
    }

    public function test_failed_invitation_appears_in_admin_failures_with_reissue_path(): void
    {
        [$user] = $this->createActiveEmployee('invite-failure-list@example.test');
        $invitation = $this->makeInvitation($user);
        config(['mail.default' => 'log', 'mail.mailers.log.transport' => 'log']);
        app(EmployeeInvitationDelivery::class)->send(new EmployeeInvitationIssued($invitation, 'plain-token'));

        $failures = app(NotificationController::class)
            ->adminMailFailures($this->adminRequest($user, ['type' => 'invitation']), $this->adminConfigurationMock())
            ->getData(true);
        $this->assertSame(1, $failures['meta']['counts']['invitation']);
        $item = $failures['data'][0];
        $this->assertSame('invitation', $item['type']);
        $this->assertSame('not_configured', $item['delivery_status']);
        $this->assertSame('mail_not_configured', $item['last_error_code']);
        $this->assertSame('/api/v1/employee-invitations/'.$invitation->id.'/reissue', $item['retry']['url']);
    }
}
