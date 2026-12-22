<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use App\Services\Employees\SystemAccessSessionService;
use App\Services\Employees\WfhEligibilityResolver;
use App\Services\Employees\WorkspaceContext;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuthenticationApiTest extends TestCase
{
    public function test_employee_id_login_reuses_the_existing_session_flow(): void
    {
        [$user, $password] = $this->createActiveEmployee();
        $this->postJson('/login', [
            'email' => $user->employee->employee_number, 'password' => $password,
            'location' => ['latitude' => 19.076, 'longitude' => 72.8777, 'accuracy_meters' => 20, 'captured_at' => now('UTC')->toIso8601String()],
        ])->assertOk();
        $this->assertAuthenticatedAs($user, 'web');
        $this->postJson('/logout')->assertOk();
        $this->postJson('/login', ['email' => 'UNKNOWN-ID', 'password' => $password])->assertUnprocessable();
    }

    private int $employeeSequence = 0;

    private int $defaultLoginShiftId;

    private int $defaultLoginScheduleId;

    /** @var list<string> */
    private array $mysqlSessionIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'cache.stores.mfa' => ['driver' => 'array', 'serialize' => false],
            'hashing.argon.memory' => 8192,
            'hashing.argon.threads' => 1,
            'hashing.argon.time' => 1,
            'session.driver' => 'array',
            'app.password_recovery_url' => 'https://portal.example.test/reset-password',
            'mail.default' => 'smtp',
        ]);
        $this->withCredentials();
        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/',
        ]);

        $this->runMigration('database/migrations/0001_01_01_000000_create_users_table.php');
        $sanctumMigrations = glob(base_path('database/migrations/*_create_personal_access_tokens_table.php')) ?: [];
        $this->assertCount(1, $sanctumMigrations, 'Expected the existing Sanctum token migration.');
        $this->runMigration(str_replace(base_path().DIRECTORY_SEPARATOR, '', $sanctumMigrations[0]));
        $permissionMigrations = glob(base_path('database/migrations/*_create_permission_tables.php')) ?: [];
        $this->assertCount(1, $permissionMigrations, 'Expected the existing Spatie permissions migration.');
        $this->runMigration(str_replace(base_path().DIRECTORY_SEPARATOR, '', $permissionMigrations[0]));
        $this->createOrganizationTables();
        $this->createLoginScheduleTables();
        $this->createAttendanceAccessTables();
    }

    public function postJson($uri, array $data = [], array $headers = [], $options = 0)
    {
        if ($uri === '/login' && ! array_key_exists('location', $data)) {
            $data['location'] = [
                'latitude' => 19.076,
                'longitude' => 72.8777,
                'accuracy_meters' => 20,
                'captured_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            ];
        }

        $response = parent::postJson($uri, $data, $headers, $options);
        $this->rememberSessionCookie($response);

        return $response;
    }

    private function postJsonWithoutAutoLocation(string $uri, array $data = [], array $headers = [], int $options = 0): \Illuminate\Testing\TestResponse
    {
        $response = parent::postJson($uri, $data, $headers, $options);
        $this->rememberSessionCookie($response);

        return $response;
    }

    private function rememberSessionCookie(\Illuminate\Testing\TestResponse $response): void
    {
        $cookie = collect($response->headers->getCookies())->first(
            fn ($cookie) => $cookie->getName() === config('session.cookie'),
        );
        if ($cookie !== null) {
            $this->withCookie(config('session.cookie'), $this->sessionIdFromCookie($cookie));
        }
    }

    public function test_password_recovery_is_generic_and_only_eligible_users_receive_hashed_tokens(): void
    {
        Notification::fake();
        [$active] = $this->createActiveEmployee();
        [$disabled] = $this->createActiveEmployee('disabled@example.test', ['account_status' => 'disabled']);
        [$pending] = $this->createActiveEmployee('pending@example.test', ['account_status' => 'pending']);

        $response = $this->postJson('/forgot-password', ['email' => $active->email])->assertOk()->json();
        $this->assertSame($response, $this->postJson('/forgot-password', ['email' => 'unknown@example.test'])->assertOk()->json());
        $this->assertSame($response, $this->postJson('/forgot-password', ['email' => $disabled->email])->assertOk()->json());
        $this->assertSame($response, $this->postJson('/forgot-password', ['email' => $pending->email])->assertOk()->json());
        $this->assertSame(1, DB::table('password_reset_tokens')->count());
        Notification::assertSentTo($active, ResetPassword::class);
        Notification::assertNotSentTo($disabled, ResetPassword::class);
        Notification::assertNotSentTo($pending, ResetPassword::class);
    }

    public function test_password_reset_consumes_token_and_revokes_sessions_without_authenticating(): void
    {
        Notification::fake();
        [$user, $oldPassword] = $this->createActiveEmployee();
        $this->postJson('/forgot-password', ['email' => $user->email])->assertOk();
        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });
        $this->assertNotSame($token, DB::table('password_reset_tokens')->where('email', $user->email)->value('token'));
        DB::table('sessions')->insert([
            'id' => 'existing-session', 'user_id' => $user->id, 'payload' => 'test', 'last_activity' => time(),
        ]);

        $payload = ['email' => $user->email, 'token' => $token, 'password' => 'AnotherSecurePassword!123', 'password_confirmation' => 'AnotherSecurePassword!123'];
        $this->postJson('/reset-password', $payload)->assertOk();
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $user->email)->count());
        $this->assertFalse(Hash::check($oldPassword, $user->fresh()->password));
        $this->assertTrue(Hash::check($payload['password'], $user->fresh()->password));
        $this->assertGuest('web');
        $this->postJson('/reset-password', $payload)->assertStatus(422);
        $this->postJson('/login', ['email' => $user->email, 'password' => $oldPassword])->assertUnprocessable();
        $this->postJson('/login', ['email' => $user->email, 'password' => $payload['password']])->assertOk();
    }

    public function test_password_reset_rejects_invalid_confirmation_and_ineligible_account(): void
    {
        Notification::fake();
        [$user] = $this->createActiveEmployee();
        $this->postJson('/forgot-password', ['email' => $user->email])->assertOk();
        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });
        $payload = ['email' => $user->email, 'token' => $token, 'password' => 'AnotherSecurePassword!123', 'password_confirmation' => 'different'];
        $this->postJson('/reset-password', $payload)->assertUnprocessable()->assertJsonValidationErrors('password');
        $user->forceFill(['account_status' => 'suspended'])->save();
        $payload['password_confirmation'] = $payload['password'];
        $this->postJson('/reset-password', $payload)->assertUnprocessable();
    }

    public function test_password_recovery_rejects_archived_user_and_preserves_mfa_configuration(): void
    {
        Notification::fake();
        [$archived] = $this->createActiveEmployee();
        $archived->employee->forceFill(['archived_at' => now('UTC')])->save();
        $this->postJson('/forgot-password', ['email' => $archived->email])->assertOk();
        Notification::assertNotSentTo($archived, ResetPassword::class);

        [$mfa] = $this->createActiveEmployee('mfa-recovery@example.test', ['two_factor_confirmed_at' => now('UTC')]);
        $this->postJson('/forgot-password', ['email' => $mfa->email])->assertOk();
        $token = null;
        Notification::assertSentTo($mfa, ResetPassword::class, function (ResetPassword $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });
        $this->postJson('/reset-password', [
            'email' => $mfa->email,
            'token' => $token,
            'password' => 'AnotherSecurePassword!123',
            'password_confirmation' => 'AnotherSecurePassword!123',
        ])->assertOk();
        $this->assertNotNull($mfa->fresh()->two_factor_confirmed_at);
        $this->assertFalse($mfa->fresh()->canAuthenticate());
    }

    public function test_password_reset_link_expires_and_request_rate_limit_applies(): void
    {
        Notification::fake();
        [$user] = $this->createActiveEmployee();
        $this->postJson('/forgot-password', ['email' => $user->email])->assertOk();
        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });
        DB::table('password_reset_tokens')->where('email', $user->email)->update(['created_at' => now('UTC')->subMinutes(61)]);
        $this->postJson('/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'AnotherSecurePassword!123',
            'password_confirmation' => 'AnotherSecurePassword!123',
        ])->assertUnprocessable();

        // Forgot-password has its own per-route rate-limit bucket (5/min):
        // 1 request above + 4 here + 1 below = 6th request hits the limit.
        // (Reset-password no longer shares this bucket.)
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->postJson('/forgot-password', ['email' => 'unknown@example.test'])->assertOk();
        }
        $this->postJson('/forgot-password', ['email' => 'unknown@example.test'])->assertStatus(429);
    }

    public function test_password_recovery_revokes_isolated_mysql_session_rows(): void
    {
        $sessions = $this->useIsolatedMySqlSessionStore();
        Notification::fake();
        [$user] = $this->createActiveEmployee();
        $this->postJson('/forgot-password', ['email' => $user->email])->assertOk();
        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });
        $sessionId = 'recovery-test-'.Str::random(30);
        $this->mysqlSessionIds[] = $sessionId;
        $sessions->table('sessions')->insert([
            'id' => $sessionId, 'user_id' => $user->id, 'payload' => 'test', 'last_activity' => time(),
        ]);

        $this->postJson('/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'AnotherSecurePassword!123',
            'password_confirmation' => 'AnotherSecurePassword!123',
        ])->assertOk();

        $this->assertSame(0, $sessions->table('sessions')->where('id', $sessionId)->count());
    }

    public function test_recovery_delivery_misconfiguration_fails_closed_without_account_disclosure(): void
    {
        Notification::fake();
        [$user] = $this->createActiveEmployee();
        config(['app.password_recovery_url' => null, 'app.debug' => false, 'mail.default' => 'log']);

        $known = $this->postJson('/forgot-password', ['email' => $user->email])->assertStatus(503)->json();
        $unknown = $this->postJson('/forgot-password', ['email' => 'unknown@example.test'])->assertStatus(503)->json();

        $this->assertSame($known, $unknown);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        Notification::assertNothingSent();
    }

    public function test_recovery_accepts_app_url_derived_fallback_but_still_rejects_non_delivering_mailers(): void
    {
        Notification::fake();

        // PASSWORD_RECOVERY_URL unset: config derives APP_URL/reset-password.
        config([
            'app.password_recovery_url' => \App\Support\TrustedPortalUrl::derive(null, 'https://hrms-eev.onrender.com', '/reset-password'),
            'mail.default' => 'smtp',
        ]);
        $this->postJson('/forgot-password', ['email' => 'unknown@example.test'])
            ->assertOk()
            ->assertJson(['message' => 'If the account is eligible, a recovery email will be sent.']);

        // A derived URL does not rescue a non-delivering mailer.
        foreach (['log', 'array'] as $mailer) {
            config(['mail.default' => $mailer]);
            $this->postJson('/forgot-password', ['email' => 'unknown@example.test'])->assertStatus(503);
        }

        // An invalid APP_URL derives nothing and fails closed.
        config([
            'app.password_recovery_url' => \App\Support\TrustedPortalUrl::derive(null, 'http://portal.example.test', '/reset-password'),
            'mail.default' => 'smtp',
        ]);
        $this->postJson('/forgot-password', ['email' => 'unknown@example.test'])->assertStatus(503);
        Notification::assertNothingSent();
    }

    public function test_reset_email_uses_trusted_url_and_states_expiry(): void
    {
        Notification::fake();
        [$user] = $this->createActiveEmployee();
        $this->postJson('/forgot-password', ['email' => $user->email], ['Host' => 'untrusted.example.test'])->assertOk();

        $notification = Notification::sent($user, ResetPassword::class)->sole();
        $mail = $notification->toMail($user);
        $this->assertSame('Reset your password', $mail->subject);
        $this->assertStringStartsWith('https://portal.example.test/reset-password?', $mail->actionUrl);
        $this->assertStringNotContainsString('untrusted.example.test', $mail->actionUrl);
        parse_str((string) parse_url($mail->actionUrl, PHP_URL_QUERY), $query);
        $this->assertSame($notification->token, $query['token'] ?? null);
        $this->assertSame($user->email, $query['email'] ?? null);
        $this->assertTrue(collect([...$mail->introLines, ...$mail->outroLines])
            ->contains(fn (string $line): bool => str_contains($line, '60 minutes')));
    }

    /**
     * Location/WFH login rules only bite inside office hours; after
     * 18:00 IST (or on Sunday) login is location-free by design, so
     * tests asserting location enforcement must freeze a weekday
     * inside 09:00-18:00 IST instead of depending on wall-clock time.
     * Wed 2026-12-09 14:00 IST. TOTP uses real time() on both sides,
     * so MFA assertions are unaffected.
     */
    private function freezeInsideOfficeHours(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09T08:30:00Z'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        if ($this->mysqlSessionIds !== []) {
            DB::connection('auth_session_test')
                ->table('sessions')
                ->whereIn('id', $this->mysqlSessionIds)
                ->delete();

            DB::purge('auth_session_test');
        }

        parent::tearDown();
    }

    public function test_active_user_can_login_get_profile_and_use_multiple_web_roles(): void
    {
        [$user, $password] = $this->createActiveEmployee();
        $user->assignRole(
            Role::query()->create(['name' => 'Employee', 'guard_name' => 'web']),
            Role::query()->create(['name' => 'Team Leader', 'guard_name' => 'web']),
        );
        $sessionIdBeforeLogin = $this->app['session']->driver()->getId();

        $this->postJson('/login', ['email' => $user->email, 'password' => $password])
            ->assertOk()
            ->assertExactJson(['message' => 'Authenticated.']);

        $this->assertNotSame($sessionIdBeforeLogin, $this->app['session']->driver()->getId());
        $this->assertNotNull($user->fresh()->last_login_at);

        $profile = $this->getJson('/api/v1/me', [
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/',
        ]);
        $profile->assertOk()->assertJsonPath('data.email', $user->email);

        $this->assertSame(['Employee', 'Team Leader'], $profile->json('data.roles'));
        $this->assertSame('EEV-0001', $profile->json('data.employee.employee_number'));
        $this->assertSame('Engineer', $profile->json('data.employee.designation'));
        $this->assertStringStartsWith('Technology ', $profile->json('data.employee.department'));
        $this->assertSame('Mumbai Office', $profile->json('data.employee.office'));
        $this->assertArrayNotHasKey('password', $profile->json('data'));
        $this->assertArrayNotHasKey('remember_token', $profile->json('data'));
        $this->assertArrayNotHasKey('two_factor_secret', $profile->json('data'));
        $this->assertHeader($profile, 'Access-Control-Allow-Credentials', 'true');
        $this->assertHeader($profile, 'Access-Control-Allow-Origin', 'http://localhost:5173');
    }

    public function test_each_supported_role_can_authenticate_when_the_account_is_eligible(): void
    {
        $this->seed(DatabaseSeeder::class);
        $roleMatrix = [
            'Admin' => ['Admin'],
            'HR' => ['HR'],
            'Manager' => ['Manager', 'Team Leader', 'Employee'],
            'Team Leader' => ['Team Leader', 'Employee'],
            'Employee' => ['Employee'],
        ];

        foreach ($roleMatrix as $initialWorkspace => $assignedWorkspaces) {
            [$user, $password] = $this->createActiveEmployee(strtolower(str_replace(' ', '-', $initialWorkspace)).'-eligible@example.test');
            $user->assignRole(...array_map(static fn (string $name): Role => Role::findByName($name, 'web'), $assignedWorkspaces));
            $office = $user->employee->office;

            $this->postJson('/login', [
                'email' => $user->email,
                'password' => $password,
                'location' => [
                    'latitude' => (float) $office->latitude,
                    'longitude' => (float) $office->longitude,
                    'accuracy_meters' => 10,
                    'captured_at' => now('UTC')->toIso8601String(),
                ],
            ])->assertOk();

            $profile = $this->getJson('/api/v1/me', [
                'Origin' => 'http://localhost:5173',
                'Referer' => 'http://localhost:5173/',
            ])->assertOk();
            // Dec 2026: config/auth.php initial_role_priority now puts Team Leader
            // before Employee, so a TL+Employee user lands in Team Leader on login.
            $this->assertSame($initialWorkspace, $profile->json('data.active_workspace.name'));
            $expectedWorkspaces = $assignedWorkspaces;
            sort($expectedWorkspaces);
            $this->assertSame($expectedWorkspaces, $profile->json('data.roles'));
            $this->postJson('/logout')->assertOk();
            Auth::forgetGuards();
        }
    }

    public function test_admin_can_sign_in_without_browser_location(): void
    {
        $this->seed(DatabaseSeeder::class);
        [$user, $password] = $this->createActiveEmployee('admin-anywhere@example.test');
        $user->assignRole(Role::findByName('Admin', 'web'));
        // Regression 2026-12-19: Admin exemption must not depend on the
        // LOGIN_GEOFENCE_NON_OFFICE_ROLES env setting being filled.
        config(['auth.location.non_office_bound_roles' => []]);

        $this->postJsonWithoutAutoLocation('/login', ['email' => $user->email, 'password' => $password])->assertOk();

        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNull(session('auth.wfh_exempt'));
        $this->assertSame('LOCATION_NOT_REQUIRED_EXEMPT', json_decode(
            (string) DB::table('audit_logs')->where('action', 'auth.login_location_decision')->value('after_state'), true,
        )['reason_code']);
        $this->assertSame('not_provided', DB::table('attendance_location_records')->where('event_type', 'login')->value('verification_status'));
        $this->assertNull(DB::table('attendance_location_records')->where('event_type', 'login')->value('latitude'));
    }

    public function test_initial_admin_setup_can_begin_without_login_location(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'local');
        config(['app.review_initial_admin_setup' => true]);
        $this->seed(DatabaseSeeder::class);
        [$user, $password] = $this->createActiveEmployee('initial-admin-anywhere@example.test');
        $user->assignRole(Role::findByName('Admin', 'web'));
        $adminRoleId = Role::findByName('Admin', 'web')->getKey();
        DB::table('model_has_roles')->where('role_id', $adminRoleId)
            ->where('model_type', User::class)->where('model_id', '<>', $user->getKey())->delete();
        $csrfToken = Str::random(40);
        $this->withSession(['_token' => $csrfToken])
            ->withHeader('X-CSRF-TOKEN', $csrfToken)
            ->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);

        $freshUser = User::query()->with('employee')->findOrFail($user->getKey());

        $response = parent::postJson('/login', ['email' => $user->email, 'password' => $password]);
        $this->app->detectEnvironment(static fn (): string => 'testing');
        $response->assertOk();

        $this->assertSame($user->id, session('auth.initial_organization_setup_user_id'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'auth.initial_organization_setup')->count());
        $this->assertSame('initial_setup', json_decode(
            (string) DB::table('audit_logs')->where('action', 'auth.login_location_decision')->value('after_state'), true,
        )['window_state']);
    }

    public function test_admin_mfa_login_does_not_require_browser_location(): void
    {
        $this->seed(DatabaseSeeder::class);
        [$user, $password] = $this->createActiveEmployee('admin-mfa-anywhere@example.test');
        $user->assignRole(Role::findByName('Admin', 'web'));
        config(['auth.location.non_office_bound_roles' => ['Admin']]);
        $secret = $this->configureConfirmedMfa($user);

        $challenge = $this->postJsonWithoutAutoLocation('/login', ['email' => $user->email, 'password' => $password])->assertAccepted();
        $this->postJsonWithoutAutoLocation('/two-factor-challenge', [
            'challenge_id' => $challenge->json('challenge_id'),
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertOk();


        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNull(session('auth.wfh_exempt'));
        $this->assertGreaterThanOrEqual(1, DB::table('audit_logs')->where('action', 'auth.login_location_decision')
            ->where('reason', 'LOCATION_NOT_REQUIRED_EXEMPT')->count());
    }

    public function test_admin_role_revocation_invalidates_location_exempt_mfa_challenge(): void
    {
        $this->freezeInsideOfficeHours();
        $this->seed(DatabaseSeeder::class);
        [$user, $password] = $this->createActiveEmployee('admin-revoked-during-mfa@example.test');
        $adminRole = Role::findByName('Admin', 'web');
        $user->assignRole($adminRole);
        config(['auth.location.non_office_bound_roles' => ['Admin']]);
        $secret = $this->configureConfirmedMfa($user);

        $challenge = parent::postJson('/login', ['email' => $user->email, 'password' => $password])->assertAccepted();
        $user->removeRole($adminRole);

        parent::postJson('/two-factor-challenge', [
            'challenge_id' => $challenge->json('challenge_id'),
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertStatus(428)->assertJsonPath('code', 'location_revalidation_required');

        $this->assertGuest('web');
    }

    public function test_workspace_switching_uses_only_assigned_roles_and_active_role_permissions(): void
    {
        $this->useIsolatedMySqlSessionStore();
        $this->seed(DatabaseSeeder::class);
        [$user, $password] = $this->createActiveEmployee();
        $employeeRole = Role::findByName('Employee', 'web');
        $teamLeaderRole = Role::findByName('Team Leader', 'web');
        $managerRole = Role::findByName('Manager', 'web');
        $user->assignRole($employeeRole, $teamLeaderRole, $managerRole);
        $assignmentsBefore = DB::table('model_has_roles')
            ->where('model_id', $user->id)
            ->where('model_type', $user->getMorphClass())
            ->orderBy('role_id')
            ->pluck('role_id')
            ->all();

        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
        $this->withCredentials();
        $loginResponse = $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertOk();
        $this->withCookie(config('session.cookie'), $this->sessionIdFromCookie($this->sessionCookie($loginResponse)));
        $this->assertAuthenticatedAs($user, 'web');

        $this->getJson('/api/v1/me/workspaces')
            ->assertOk()
            ->assertJsonPath('data.active_workspace.name', 'Manager')
            ->assertJsonCount(3, 'data.workspaces');
        $this->getJson('/api/v1/reporting/wfh-requests')->assertOk();

        $managerWorkspace = $this->putJson('/api/v1/me/workspace', ['workspace_id' => $managerRole->id])
            ->assertOk()
            ->assertJsonPath('data.active_workspace.name', 'Manager');
        $this->assertContains('employees.invite', $managerWorkspace->json('data.active_workspace.permissions'));
        $this->getJson('/api/v1/reporting/wfh-requests')->assertOk();

        $this->putJson('/api/v1/me/workspace', ['workspace_id' => $teamLeaderRole->id])
            ->assertOk()
            ->assertJsonPath('data.active_workspace.name', 'Team Leader');
        $this->getJson('/api/v1/reporting/wfh-requests')->assertOk();

        $this->putJson('/api/v1/me/workspace', ['workspace_id' => $employeeRole->id])
            ->assertOk()
            ->assertJsonPath('data.active_workspace.name', 'Team Leader');
        $this->getJson('/api/v1/reporting/wfh-requests')->assertForbidden();

        $this->putJson('/api/v1/me/workspace', ['workspace_id' => $managerRole->id])
            ->assertOk()->assertJsonPath('data.active_workspace.name', 'Manager');

        $this->putJson('/api/v1/me/workspace', ['workspace_id' => 999999])->assertNotFound();
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => 'invalid'])->assertUnprocessable();
        $assignmentsAfter = DB::table('model_has_roles')
            ->where('model_id', $user->id)
            ->where('model_type', $user->getMorphClass())
            ->orderBy('role_id')
            ->pluck('role_id')
            ->all();
        $this->assertSame($assignmentsBefore, $assignmentsAfter);
        $this->getJson('/api/v1/me')->assertJsonPath('data.active_workspace.name', 'Manager');
    }

    public function test_admin_workspace_is_exclusive_even_when_employee_role_is_also_assigned(): void
    {
        $this->seed(DatabaseSeeder::class);
        $employeeRole = Role::findByName('Employee', 'web');
        $adminRole = Role::findByName('Admin', 'web');
        [$user, $password] = $this->createActiveEmployee('workspace-admin@example.test');
        $user->assignRole($adminRole, $employeeRole);

        $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertOk();
        $this->getJson('/api/v1/me/workspaces')->assertOk()->assertJsonCount(1, 'data.workspaces')
            ->assertJsonPath('data.active_workspace.name', 'Admin');
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => $employeeRole->id])->assertNotFound();
    }

    public function test_hr_workspace_is_exclusive_even_when_employee_role_is_also_assigned(): void
    {
        $this->seed(DatabaseSeeder::class);
        $employeeRole = Role::findByName('Employee', 'web');
        $hrRole = Role::findByName('HR', 'web');
        [$user, $password] = $this->createActiveEmployee('workspace-hr@example.test');
        $user->assignRole($hrRole, $employeeRole);

        $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertOk();
        $this->getJson('/api/v1/me/workspaces')->assertOk()->assertJsonCount(1, 'data.workspaces')
            ->assertJsonPath('data.active_workspace.name', 'HR');
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => $employeeRole->id])->assertNotFound();
    }

    public function test_employee_workspace_cannot_be_escalated_by_submitting_a_manager_role_id(): void
    {
        $this->seed(DatabaseSeeder::class);
        [$user, $password] = $this->createActiveEmployee('workspace-employee@example.test');
        $managerRole = Role::findByName('Manager', 'web');
        $employeeRole = Role::findByName('Employee', 'web');
        $user->assignRole($employeeRole);

        $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertOk();
        $this->getJson('/api/v1/me/workspaces')->assertOk()->assertJsonCount(1, 'data.workspaces')
            ->assertJsonPath('data.active_workspace.name', 'Employee');
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => $managerRole->id])->assertNotFound();
    }

    public function test_team_leader_can_switch_only_between_explicit_team_leader_and_employee_roles(): void
    {
        $this->seed(DatabaseSeeder::class);
        [$user, $password] = $this->createActiveEmployee('workspace-team-leader@example.test');
        $teamLeaderRole = Role::findByName('Team Leader', 'web');
        $employeeRole = Role::findByName('Employee', 'web');
        $managerRole = Role::findByName('Manager', 'web');
        $user->assignRole($teamLeaderRole, $employeeRole);

        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
        $loginResponse = $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertOk();
        $this->withCookie(config('session.cookie'), $this->sessionIdFromCookie($this->sessionCookie($loginResponse)));
        $this->getJson('/api/v1/me/workspaces')->assertOk()->assertJsonCount(2, 'data.workspaces')
            // Dec 2026: config/auth.php initial_role_priority now puts Team Leader
            // before Employee, so a TL+Employee user lands in Team Leader on login.
            ->assertJsonPath('data.active_workspace.name', 'Team Leader');
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => $employeeRole->id])
            ->assertOk()->assertJsonPath('data.active_workspace.name', 'Employee');
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => $managerRole->id])->assertNotFound();
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => $teamLeaderRole->id])
            ->assertOk()->assertJsonPath('data.active_workspace.name', 'Team Leader');
    }

    public function test_onboarding_candidate_cannot_switch_workspace_before_review_approval(): void
    {
        $this->seed(DatabaseSeeder::class);
        [$user, $password] = $this->createActiveEmployee('workspace-candidate@example.test');
        $managerRole = Role::findByName('Manager', 'web');
        $user->assignRole($managerRole);
        DB::table('employee_onboarding_records')->insert([
            'employee_id' => $user->employee->id, 'status' => 'draft', 'submission_version' => 1,
        ]);

        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
        $loginResponse = $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertOk();
        $this->withCookie(config('session.cookie'), $this->sessionIdFromCookie($this->sessionCookie($loginResponse)));
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => $managerRole->id])->assertForbidden();
        $this->getJson('/api/v1/notifications/counts')->assertForbidden()->assertJsonPath('code', 'onboarding_required');
        $this->getJson('/api/v1/onboarding')->assertOk();
    }

    public function test_onboarding_snapshot_returns_all_sections_in_one_response(): void
    {
        $this->getJson('/api/v1/onboarding/snapshot')->assertUnauthorized();
        $this->seed(DatabaseSeeder::class);
        [$user, $password] = $this->createActiveEmployee('workspace-snapshot@example.test');
        $user->assignRole(Role::findByName('Employee', 'web'));
        DB::table('employee_onboarding_records')->insert([
            'employee_id' => $user->employee->id, 'status' => 'draft', 'submission_version' => 1,
        ]);
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
        $loginResponse = $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertOk();
        $this->withCookie(config('session.cookie'), $this->sessionIdFromCookie($this->sessionCookie($loginResponse)));

        // This harness builds a partial SQLite schema, so stub the section
        // controllers (their own endpoints keep their existing tests) and
        // verify the combined shape + onboarding gate here.
        app()->instance(\App\Http\Controllers\Employees\OnboardingPersonalInformationController::class,
            new class extends \App\Http\Controllers\Employees\OnboardingPersonalInformationController {
                public function show(\Illuminate\Http\Request $request, \App\Services\Employees\OnboardingPersonalInformation $service) { return response()->json(['data' => ['full_name' => 'Snapshot User']]); }
            });
        app()->instance(\App\Http\Controllers\Employees\OnboardingAddressController::class,
            new class extends \App\Http\Controllers\Employees\OnboardingAddressController {
                public function show(\Illuminate\Http\Request $request, \App\Services\Employees\OnboardingAddressService $service) { return response()->json(['data' => []]); }
            });
        app()->instance(\App\Http\Controllers\Employees\OnboardingEmploymentClassificationController::class,
            new class extends \App\Http\Controllers\Employees\OnboardingEmploymentClassificationController {
                public function show(\Illuminate\Http\Request $request, \App\Services\Employees\OnboardingEmploymentClassificationService $service) { return response()->json(['data' => []]); }
            });
        app()->instance(\App\Http\Controllers\Employees\OnboardingEmploymentHistoryController::class,
            new class extends \App\Http\Controllers\Employees\OnboardingEmploymentHistoryController {
                public function index(\Illuminate\Http\Request $request, \App\Services\Employees\OnboardingEmploymentHistoryService $service) { return response()->json(['data' => []]); }
            });
        app()->instance(\App\Http\Controllers\Employees\OnboardingEducationController::class,
            new class extends \App\Http\Controllers\Employees\OnboardingEducationController {
                public function index(\Illuminate\Http\Request $request) { return response()->json(['data' => []]); }
            });
        app()->instance(\App\Http\Controllers\Employees\EmployeeDocumentController::class,
            new class extends \App\Http\Controllers\Employees\EmployeeDocumentController {
                public function onboardingInventory(\Illuminate\Http\Request $request, \App\Services\Employees\EmployeeDocumentService $service) { return response()->json(['data' => []]); }
            });
        app()->instance(\App\Http\Controllers\Employees\OnboardingPolicyController::class,
            new class extends \App\Http\Controllers\Employees\OnboardingPolicyController {
                public function index(\Illuminate\Http\Request $request, \App\Services\Employees\OnboardingPolicyService $service): \Illuminate\Http\JsonResponse { return response()->json(['data' => []]); }
            });
        app()->instance(\App\Http\Controllers\Employees\OnboardingOrientationController::class,
            new class extends \App\Http\Controllers\Employees\OnboardingOrientationController {
                public function show(\Illuminate\Http\Request $request, \App\Services\Employees\OnboardingOrientationService $service): \Illuminate\Http\JsonResponse { return response()->json(['data' => ['configured' => false]]); }
            });
        app()->instance(\App\Http\Controllers\Employees\EmployeeEmergencyContactController::class,
            new class extends \App\Http\Controllers\Employees\EmployeeEmergencyContactController {
                public function index(\App\Models\Employee $employee): \Illuminate\Http\Resources\Json\AnonymousResourceCollection {
                    return \App\Http\Resources\Employees\EmployeeEmergencyContactResource::collection(collect());
                }
            });

        $response = $this->getJson('/api/v1/onboarding/snapshot')->assertOk();
        foreach (['status', 'personal', 'addresses', 'classification', 'employment',
            'education', 'documents', 'policies', 'orientation', 'emergency_contacts'] as $key) {
            $response->assertJsonStructure(['data' => [$key]]);
        }
        $response->assertJsonPath('data.status.stage', 'profile_pending');
        $response->assertJsonPath('data.personal.full_name', 'Snapshot User');
    }

    public function test_revoked_active_workspace_is_not_silently_replaced(): void
    {
        $this->useIsolatedMySqlSessionStore();
        $this->seed(DatabaseSeeder::class);
        [$user, $password] = $this->createActiveEmployee();
        $employeeRole = Role::findByName('Employee', 'web');
        $managerRole = Role::findByName('Manager', 'web');
        $user->assignRole($employeeRole, $managerRole);
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
        $this->withCredentials();
        $loginResponse = $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertOk();
        $this->withCookie(config('session.cookie'), $this->sessionIdFromCookie($this->sessionCookie($loginResponse)));
        $this->getJson('/api/v1/me/workspaces')->assertOk();
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => $managerRole->id])->assertOk();

        $user->removeRole($managerRole);
        $this->getJson('/api/v1/reporting/wfh-requests')
            ->assertStatus(409)
            ->assertJsonPath('code', 'workspace_invalidated');
        $this->getJson('/api/v1/me/workspace')
            ->assertOk()
            ->assertJsonPath('data.active_workspace', null);

        $this->putJson('/api/v1/me/workspace', ['workspace_id' => $employeeRole->id])
            ->assertOk()
            ->assertJsonPath('data.active_workspace.name', 'Employee');
        $this->getJson('/api/v1/reporting/wfh-requests')->assertForbidden();
    }

    public function test_independent_sessions_keep_independent_active_workspaces(): void
    {
        $this->seed(DatabaseSeeder::class);
        [$user] = $this->createActiveEmployee();
        $employeeRole = Role::findByName('Employee', 'web');
        $managerRole = Role::findByName('Manager', 'web');
        $user->assignRole($employeeRole, $managerRole);
        $context = app(WorkspaceContext::class);

        $firstRequest = $this->requestWithSession('workspace-session-one');
        $context->initialize($firstRequest, $user);
        $context->switch($firstRequest, $user, (int) $managerRole->id);

        $secondRequest = $this->requestWithSession('workspace-session-two');
        $context->initialize($secondRequest, $user);

        $this->assertSame('Manager', $context->activeWorkspace($firstRequest, $user)['name']);
        $this->assertSame('Manager', $context->activeWorkspace($secondRequest, $user)['name']);
        $context->switch($firstRequest, $user, (int) $employeeRole->id);
        $this->assertSame('Employee', $context->activeWorkspace($firstRequest, $user)['name']);
        $this->assertSame('Manager', $context->activeWorkspace($secondRequest, $user)['name']);
    }

    public function test_workspace_switching_requires_authenticated_mfa_complete_session_and_csrf(): void
    {
        $this->getJson('/api/v1/me/workspaces')->assertUnauthorized();
        $this->app->bind(PreventRequestForgery::class, EnforcedCsrfTokenMiddleware::class);
        config(['sanctum.middleware.validate_csrf_token' => EnforcedCsrfTokenMiddleware::class]);
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
        $this->seed(DatabaseSeeder::class);
        [$user, $password] = $this->createActiveEmployee();
        $employeeRole = Role::findByName('Employee', 'web');
        $managerRole = Role::findByName('Manager', 'web');
        $user->assignRole($employeeRole, $managerRole);
        $secret = $this->configureConfirmedMfa($user);
        $token = Str::random(40);

        $challenge = $this->withSession(['_token' => $token])->postJson('/login', [
            'email' => $user->email,
            'password' => $password,
        ], ['X-CSRF-TOKEN' => $token])->assertAccepted();
        $this->getJson('/api/v1/me/workspaces')->assertUnauthorized();
        $challengeCsrfToken = session()->token();
        $this->withSession(['_token' => $challengeCsrfToken])->postJson('/two-factor-challenge', [
            'challenge_id' => $challenge->json('challenge_id'),
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ], ['X-CSRF-TOKEN' => $challengeCsrfToken])->assertOk();

        $this->putJson('/api/v1/me/workspace', ['workspace_id' => $managerRole->id])->assertStatus(419);
        $rotatedToken = session()->token();
        $this->withSession(['_token' => $rotatedToken])
            ->putJson('/api/v1/me/workspace', ['workspace_id' => $managerRole->id], ['X-CSRF-TOKEN' => $rotatedToken])
            ->assertOk()
            ->assertJsonPath('data.active_workspace.name', 'Manager');
    }

    public function test_workspace_permission_resolution_does_not_reuse_stale_spatie_cache(): void
    {
        $this->useIsolatedMySqlSessionStore();
        $this->seed(DatabaseSeeder::class);
        [$user, $password] = $this->createActiveEmployee();
        $employeeRole = Role::findByName('Employee', 'web');
        $managerRole = Role::findByName('Manager', 'web');
        $user->assignRole($employeeRole, $managerRole);
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
        $this->withCredentials();
        $loginResponse = $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertOk();
        $this->withCookie(config('session.cookie'), $this->sessionIdFromCookie($this->sessionCookie($loginResponse)));
        $this->getJson('/api/v1/me/workspaces')->assertOk();
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => $managerRole->id])->assertOk();
        $this->getJson('/api/v1/reporting/wfh-requests')->assertOk();

        $managerRole->revokePermissionTo('wfh.requests.decide');

        $this->getJson('/api/v1/reporting/wfh-requests')->assertForbidden();
    }

    public function test_mysql_backed_session_rotates_on_login_and_is_invalidated_on_logout(): void
    {
        $sessions = $this->useIsolatedMySqlSessionStore();
        [$user, $password] = $this->createActiveEmployee();
        $this->withCredentials();
        $preLoginResponse = $this->get('/sanctum/csrf-cookie')->assertNoContent();
        $preLoginCookie = $this->sessionCookie($preLoginResponse);
        $sessionIdBeforeLogin = $this->sessionIdFromCookie($preLoginCookie);
        $this->mysqlSessionIds[] = $sessionIdBeforeLogin;
        $this->withCookie(config('session.cookie'), $sessionIdBeforeLogin);

        $loginResponse = $this->postJson('/login', ['email' => $user->email, 'password' => $password])
            ->assertOk();
        $sessionCookie = $this->sessionCookie($loginResponse);
        $sessionIdAfterLogin = $this->sessionIdFromCookie($sessionCookie);
        $this->withCookie(config('session.cookie'), $sessionIdAfterLogin);

        $this->assertFalse(hash_equals($sessionIdBeforeLogin, $sessionIdAfterLogin), 'Login must regenerate the session identifier.');
        $this->assertSame(1, $sessions->table('sessions')->where('id', $sessionIdAfterLogin)->count());
        $this->mysqlSessionIds[] = $sessionIdAfterLogin;

        $this->getJson('/api/v1/me', [
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/',
        ])->assertOk();
        $sessions->enableQueryLog();
        $logoutResponse = $this->postJson('/logout')->assertOk();

        $this->assertGuest('web');
        $sessionIdAfterLogout = $this->sessionIdFromCookie($this->sessionCookie($logoutResponse));
        $this->mysqlSessionIds[] = $sessionIdAfterLogout;
        $this->assertFalse(hash_equals($sessionIdAfterLogin, $sessionIdAfterLogout), 'Logout must regenerate the session identifier.');
        $deleteQueries = array_filter(
            array_column($sessions->getQueryLog(), 'query'),
            static fn (string $query): bool => str_contains(strtolower($query), 'delete from `sessions`'),
        );
        $this->assertNotEmpty($deleteQueries, 'Logout must delete the previous database-backed session row.');
        $this->assertTrue(
            $this->deleteTargetsSessionId($sessions->getQueryLog(), $sessionIdAfterLogin),
            $this->sessionDeleteDiagnostic($sessions->getQueryLog(), $sessionIdAfterLogin),
        );
        $this->assertSame(0, $sessions->table('sessions')->where('id', $sessionIdAfterLogin)->count());
    }

    public function test_mysql_backed_session_is_invalidated_after_account_deactivation(): void
    {
        $sessions = $this->useIsolatedMySqlSessionStore();
        [$user, $password] = $this->createActiveEmployee();
        $this->withCredentials();
        $preLoginResponse = $this->get('/sanctum/csrf-cookie')->assertNoContent();
        $preLoginCookie = $this->sessionCookie($preLoginResponse);
        $sessionIdBeforeLogin = $this->sessionIdFromCookie($preLoginCookie);
        $this->mysqlSessionIds[] = $sessionIdBeforeLogin;
        $this->withCookie(config('session.cookie'), $sessionIdBeforeLogin);

        $loginResponse = $this->postJson('/login', ['email' => $user->email, 'password' => $password])
            ->assertOk();
        $sessionCookie = $this->sessionCookie($loginResponse);
        $sessionId = $this->sessionIdFromCookie($sessionCookie);
        $this->withCookie(config('session.cookie'), $sessionId);

        $this->mysqlSessionIds[] = $sessionId;
        $this->assertSame(1, $sessions->table('sessions')->where('id', $sessionId)->count());

        User::query()->whereKey($user->id)->update(['account_status' => 'disabled']);
        $this->app['auth']->forgetGuards();

        $sessionIdBeforeDeactivationCheck = $this->app['session']->driver()->getId();
        $this->assertSame($sessionId, $sessionIdBeforeDeactivationCheck);
        $sessions->enableQueryLog();
        $deactivationResponse = $this->getJson('/api/v1/me', [
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/',
        ])->assertUnauthorized();

        $this->assertGuest('web');
        $sessionIdAfterDeactivation = $this->sessionIdFromCookie($this->sessionCookie($deactivationResponse));
        $this->mysqlSessionIds[] = $sessionIdAfterDeactivation;
        $this->assertFalse(hash_equals($sessionId, $sessionIdAfterDeactivation), 'Account deactivation must regenerate the session identifier.');
        $deleteQueries = array_filter(
            array_column($sessions->getQueryLog(), 'query'),
            static fn (string $query): bool => str_contains(strtolower($query), 'delete from `sessions`'),
        );
        $this->assertNotEmpty($deleteQueries, 'Account deactivation must delete the previous database-backed session row.');
        $this->assertTrue(
            $this->deleteTargetsSessionId($sessions->getQueryLog(), $sessionId),
            $this->sessionDeleteDiagnostic($sessions->getQueryLog(), $sessionId),
        );
        $this->assertSame(0, $sessions->table('sessions')->where('id', $sessionId)->count());
    }

    public function test_csrf_is_enforced_with_mysql_backed_sessions(): void
    {
        $this->useIsolatedMySqlSessionStore();
        $this->withCredentials();
        $csrfResponse = $this->get('/sanctum/csrf-cookie')->assertNoContent();
        $preLoginSessionId = $this->sessionIdFromCookie($this->sessionCookie($csrfResponse));
        $this->mysqlSessionIds[] = $preLoginSessionId;
        $this->withCookie(config('session.cookie'), $preLoginSessionId);
        $xsrfCookie = collect($csrfResponse->headers->getCookies())->first(
            fn ($cookie): bool => $cookie->getName() === 'XSRF-TOKEN',
        );
        $this->assertNotNull($xsrfCookie);

        $this->app->bind(PreventRequestForgery::class, EnforcedCsrfTokenMiddleware::class);
        [$user, $password] = $this->createActiveEmployee();

        $this->postJson('/login', ['email' => $user->email, 'password' => $password])
            ->assertStatus(419);

        $loginResponse = $this->postJson(
            '/login',
            ['email' => $user->email, 'password' => $password],
            ['X-XSRF-TOKEN' => $xsrfCookie->getValue()],
        )
            ->assertOk();

        $sessionId = $this->sessionIdFromCookie($this->sessionCookie($loginResponse));
        $this->mysqlSessionIds[] = $sessionId;
        $this->assertSame(1, DB::connection('auth_session_test')->table('sessions')->where('id', $sessionId)->count());
    }

    public function test_unknown_account_and_wrong_password_return_the_same_generic_error(): void
    {
        [$user, $password] = $this->createActiveEmployee();

        $knownAccount = $this->postJson('/login', ['email' => $user->email, 'password' => $password.'wrong'])
            ->assertUnprocessable();
        $unknownAccount = $this->postJson('/login', ['email' => 'unknown@example.test', 'password' => $password])
            ->assertUnprocessable();

        $this->assertSame($knownAccount->json('errors.email'), $unknownAccount->json('errors.email'));
        $this->assertSame(['These credentials do not match our records.'], $unknownAccount->json('errors.email'));
    }

    public function test_pending_disabled_suspended_and_password_change_accounts_are_denied(): void
    {
        foreach ([
            ['account_status' => 'pending'],
            ['account_status' => 'suspended'],
            ['account_status' => 'disabled'],
            ['must_change_password' => true],
            ['email_verified_at' => null],
        ] as $index => $attributes) {
            [$user, $password] = $this->createActiveEmployee('blocked-'.$index.'@example.test', $attributes);

            $this->postJson('/login', ['email' => $user->email, 'password' => $password])
                ->assertUnprocessable()
                ->assertJsonPath('errors.email.0', 'These credentials do not match our records.');
        }
    }

    public function test_inactive_archived_or_ended_employees_cannot_login(): void
    {
        foreach ([
            ['status' => 'inactive'],
            ['status' => 'suspended'],
            ['status' => 'archived', 'archived_at' => now('UTC')],
            ['employment_ended_at' => now('UTC')->toDateString()],
        ] as $index => $employeeAttributes) {
            [$user, $password] = $this->createActiveEmployee('employee-blocked-'.$index.'@example.test');
            Employee::query()->whereKey($user->employee->id)->update($employeeAttributes);

            $this->postJson('/login', ['email' => $user->email, 'password' => $password])
                ->assertUnprocessable()
                ->assertJsonPath('errors.email.0', 'These credentials do not match our records.');
        }
    }

    public function test_email_validation_and_public_registration_are_restricted(): void
    {
        $this->postJson('/login', ['email' => 'not-an-email', 'password' => 'anything'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->postJson('/login', ['email' => 'valid@example.test'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->postJson('/login', [
            'email' => 'valid@example.test',
            'password' => Str::repeat('x', 1025),
        ])->assertUnprocessable()->assertJsonValidationErrors(['password']);

        $this->assertFalse(Route::has('register.store'));
        $this->assertFalse(Route::has('register'));
    }

    public function test_login_rate_limit_blocks_repeated_attempts(): void
    {
        [$user, $password] = $this->createActiveEmployee();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/login', ['email' => $user->email, 'password' => $password.'wrong'])
                ->assertUnprocessable();
        }

        $this->postJson('/login', ['email' => $user->email, 'password' => $password.'wrong'])
            ->assertTooManyRequests();
    }

    public function test_profile_is_unauthorized_by_default_and_disabled_accounts_are_logged_out(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized();

        [$user] = $this->createActiveEmployee();
        $this->actingAs($user, 'web');
        User::query()->whereKey($user->id)->update(['account_status' => 'disabled']);

        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertGuest('web');
    }

    public function test_logout_invalidates_the_authenticated_session(): void
    {
        [$user] = $this->createActiveEmployee();
        $this->actingAs($user, 'web');
        $session = $this->app['session']->driver();
        $sessionIdBeforeLogout = $session->getId();
        $csrfTokenBeforeLogout = $session->token();

        $this->postJson('/logout')
            ->assertOk()
            ->assertExactJson(['message' => 'Logged out.']);

        $this->assertGuest('web');
        $this->assertNotSame($sessionIdBeforeLogout, $session->getId());
        $this->assertNotSame($csrfTokenBeforeLogout, $session->token());
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_personal_access_tokens_are_not_accepted_for_the_spa_profile_api(): void
    {
        [$user] = $this->createActiveEmployee();
        $token = $user->createToken('test-only')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_csrf_cookie_is_issued_and_login_rejects_missing_csrf_token(): void
    {
        $csrfResponse = $this->get('/sanctum/csrf-cookie')->assertNoContent();
        $cookies = collect($csrfResponse->headers->getCookies());
        $sessionCookie = $cookies->first(fn ($cookie): bool => $cookie->getName() === config('session.cookie'));
        $xsrfCookie = $cookies->first(fn ($cookie): bool => $cookie->getName() === 'XSRF-TOKEN');

        $this->assertNotNull($sessionCookie);
        $this->assertTrue($sessionCookie->isHttpOnly());
        $this->assertNotNull($xsrfCookie);
        $this->withCookie(config('session.cookie'), $this->sessionIdFromCookie($sessionCookie));

        $this->app->bind(PreventRequestForgery::class, EnforcedCsrfTokenMiddleware::class);
        [$user, $password] = $this->createActiveEmployee();

        $this->postJson('/login', ['email' => $user->email, 'password' => $password])
            ->assertStatus(419);

        $this->postJson('/login', ['email' => $user->email, 'password' => $password], [
            'X-XSRF-TOKEN' => $xsrfCookie->getValue(),
        ])
            ->assertOk();
    }

    public function test_cookie_session_and_explicit_cors_configuration_are_enabled(): void
    {
        $this->assertSame('array', config('session.driver'));
        $this->assertTrue(config('session.encrypt'));
        $this->assertTrue(config('session.http_only'));
        $this->assertSame('lax', config('session.same_site'));
        $this->assertTrue(config('cors.supports_credentials'));
        $this->assertNotContains('*', config('cors.allowed_origins'));
        $this->assertContains('localhost:5173', config('sanctum.stateful'));
        $this->assertContains('web', config('sanctum.guard'));
        $this->assertContains(
            EnsureFrontendRequestsAreStateful::class,
            $this->app['router']->getMiddlewareGroups()['api'],
        );
    }

    private function runMigration(string $migration): void
    {
        $path = str_starts_with($migration, DIRECTORY_SEPARATOR)
            ? $migration
            : base_path($migration);
        $exitCode = Artisan::call('migrate', [
            '--database' => 'sqlite',
            '--path' => $path,
            '--realpath' => true,
            '--force' => true,
        ]);

        $this->assertSame(0, $exitCode, Artisan::output());
    }

    private function useIsolatedMySqlSessionStore(): object
    {
        $settings = [
            'host' => getenv('ORG_TEST_DB_HOST') ?: null,
            'port' => getenv('ORG_TEST_DB_PORT') ?: null,
            'database' => getenv('ORG_TEST_DB_DATABASE') ?: null,
            'username' => getenv('ORG_TEST_DB_USERNAME') ?: null,
            'password' => getenv('ORG_TEST_DB_PASSWORD') ?: null,
            'ssl_ca' => getenv('ORG_TEST_DB_SSL_CA') ?: null,
        ];

        if (count(array_filter($settings, static fn ($value): bool => $value !== null)) === 0) {
            $this->markTestSkipped('Set ORG_TEST_DB_* values to run isolated MySQL session coverage.');
        }

        $this->assertNotContains(null, $settings, 'The isolated MySQL session test configuration is incomplete.');
        $this->assertSame('127.0.0.1', $settings['host']);
        $this->assertSame('13318', $settings['port']);
        $this->assertSame('eev_workforce_test', $settings['database']);
        $this->assertSame('eev_test_runner', $settings['username']);

        $connection = config('database.connections.mysql');
        $connection['host'] = $settings['host'];
        $connection['port'] = $settings['port'];
        $connection['database'] = $settings['database'];
        $connection['username'] = $settings['username'];
        $connection['password'] = $settings['password'];
        $connection['options'] = [
            PDO::MYSQL_ATTR_SSL_CA => $settings['ssl_ca'],
            PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
        ];

        config([
            'database.connections.auth_session_test' => $connection,
            'session.driver' => 'database',
            'session.connection' => 'auth_session_test',
            'session.table' => 'sessions',
        ]);

        DB::purge('auth_session_test');
        $this->app['session']->forgetDrivers();

        $database = DB::connection('auth_session_test');
        $identity = $database->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');
        $this->assertSame('eev_workforce_test', $identity->schema_name);
        $this->assertSame('eev_test_runner@127.0.0.1', $identity->account_name);
        $cipher = $database->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        $this->assertNotEmpty($cipher->Value ?? null);
        $this->assertTrue(Schema::connection('auth_session_test')->hasTable('sessions'));

        return $database;
    }

    private function sessionCookie(object $response): object
    {
        $cookie = collect($response->headers->getCookies())->first(
            fn ($cookie): bool => $cookie->getName() === config('session.cookie'),
        );

        $this->assertNotNull($cookie, 'The response must issue a session cookie.');

        return $cookie;
    }

    private function sessionIdFromCookie(object $cookie): string
    {
        $decrypted = Crypt::decryptString($cookie->getValue());
        $sessionId = CookieValuePrefix::validate(
            config('session.cookie'),
            $decrypted,
            $this->app['encrypter']->getAllKeys(),
        );

        $this->assertNotNull($sessionId, 'The response session cookie must pass integrity validation.');

        return $sessionId;
    }

    /** @param list<array{query: string, bindings: array<int, mixed>}> $queries */
    private function deleteTargetsSessionId(array $queries, string $sessionId): bool
    {
        foreach ($queries as $query) {
            if (
                str_contains(strtolower($query['query']), 'delete from `sessions`')
                && in_array($sessionId, $query['bindings'], true)
            ) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{query: string, bindings: array<int, mixed>}> $queries */
    private function sessionDeleteDiagnostic(array $queries, string $sessionId): string
    {
        $bindingLengths = [];

        foreach ($queries as $query) {
            if (str_contains(strtolower($query['query']), 'delete from `sessions`')) {
                foreach ($query['bindings'] as $binding) {
                    $bindingLengths[] = strlen((string) $binding);
                }
            }
        }

        return 'Previous session ID length: '.strlen($sessionId).'; delete binding lengths: '.implode(',', $bindingLengths);
    }

    public function test_valid_location_login_records_audit_without_coordinates(): void
    {
        $this->freezeInsideOfficeHours();
        [$user, $password] = $this->createActiveEmployee();

        $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertOk();

        $this->assertNull(session('auth.wfh_exempt'));
        $audit = DB::table('audit_logs')->where('action', 'auth.location_login')->first();
        $this->assertNotNull($audit);
        $this->assertSame($user->id, $audit->actor_user_id);
        $this->assertNull($audit->reason);
    }

    public function test_login_enforces_assigned_office_boundary_and_rejects_replayed_location(): void
    {
        $this->freezeInsideOfficeHours();
        [$user, $password] = $this->createActiveEmployee();
        $credentials = ['email' => $user->email, 'password' => $password];
        $reading = ['latitude' => 19.076, 'longitude' => 72.8777, 'accuracy_meters' => 20,
            'captured_at' => CarbonImmutable::now('UTC')->toIso8601String()];
        Office::query()->whereKey($user->employee->office_id)->update(['geofence_radius_meters' => 20]);
        parent::postJson('/login', $credentials + ['location' => $reading])->assertOk();
        $this->assertSame('verified', DB::table('attendance_location_records')->where('event_type', 'login')->value('verification_status'));
        $this->assertSame(hash('sha256', session()->getId()), DB::table('system_access_sessions')->value('session_fingerprint'));
        $logoutEvent = HttpRequest::create('/logout', 'POST');
        $logoutEvent->setLaravelSession($this->app['session']->driver());
        app(SystemAccessSessionService::class)->recordLogout($user, $logoutEvent);
        $this->postJson('/logout')->assertOk();
        $this->assertSame('closed', DB::table('system_access_sessions')->value('status'));
        $this->assertSame('not_provided', DB::table('attendance_location_records')->where('event_type', 'logout')->value('verification_status'));
        parent::postJson('/login', $credentials + ['location' => $reading])
            ->assertUnprocessable()->assertJsonPath('code', 'location_invalid');
        $this->assertGuest('web');
        parent::postJson('/login', $credentials + ['location' => array_replace($reading, [
            'latitude' => 19.08, 'captured_at' => CarbonImmutable::now('UTC')->toIso8601String(),
        ])])->assertUnprocessable()->assertJsonPath('code', 'location_outside_boundary');
        $reasons = DB::table('audit_logs')->where('action', 'auth.login_location_decision')->get(['after_state'])
            ->map(fn (object $audit): ?string => json_decode((string) $audit->after_state, true)['reason_code'] ?? null)->all();
        $this->assertContains('LOCATION_DENIED_OR_MISSING', $reasons);
        $this->assertContains('LOCATION_OUTSIDE_BOUNDARY', $reasons);
    }

    public function test_login_location_decision_respects_sunday_holiday_optional_holiday_and_leave(): void
    {
        [$user] = $this->createActiveEmployee('calendar-geofence@example.test');
        $user = User::query()->with('employee')->findOrFail($user->getKey());
        DB::table('employees')->where('id', $user->employee->id)->update(['employment_started_at' => '2026-12-01']);
        DB::table('employee_shift_assignments')->where('employee_id', $user->employee->id)
            ->update(['effective_from' => '2026-12-01']);
        $request = HttpRequest::create('/login', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $decisions = app(\App\Services\Employees\LoginLocationDecisionService::class);

        try {
            // C1: Saturday 09:00 IST is a working day — geofence applies.
            $saturday = CarbonImmutable::parse('2026-12-12T03:30:00Z');
            CarbonImmutable::setTestNow($saturday);
            $saturdayDecision = $decisions->decide($user, $request, $saturday);
            $this->assertSame('LOCATION_REQUIRED', $saturdayDecision['reason_code']);
            $this->assertFalse($saturdayDecision['is_overtime']);

            // Sunday 09:00 IST is the weekly off — no location, overtime.
            $sunday = CarbonImmutable::parse('2026-12-13T03:30:00Z');
            CarbonImmutable::setTestNow($sunday);
            $sundayDecision = $decisions->decide($user, $request, $sunday, [
                'latitude' => 0.0, 'longitude' => 0.0, 'accuracy_meters' => 5000.0, 'captured_at' => 'not-a-client-clock',
            ]);
            $this->assertSame('LOCATION_NOT_REQUIRED_OFF_HOURS', $sundayDecision['reason_code']);
            $this->assertTrue($sundayDecision['is_overtime']);

            $workday = CarbonImmutable::parse('2026-12-09T03:30:00Z');
            CarbonImmutable::setTestNow($workday);
            $this->assertSame('LOCATION_REQUIRED', $decisions->decide($user, $request, $workday)['reason_code']);

            DB::table('holidays')->insert([
                'office_id' => $user->employee->office_id, 'name' => 'Company Holiday',
                'holiday_date' => '2026-12-09', 'holiday_type' => 'company', 'status' => 'active',
            ]);
            $this->assertSame('LOCATION_NOT_REQUIRED_OFF_HOURS', $decisions->decide($user, $request, $workday)['reason_code']);

            DB::table('holidays')->update(['holiday_type' => 'optional']);
            $this->assertSame('LOCATION_REQUIRED', $decisions->decide($user, $request, $workday)['reason_code']);
            DB::table('holidays')->delete();

            DB::table('leave_applications')->insert([
                'employee_id' => $user->employee->id, 'status' => 'approved',
                'starts_on' => '2026-12-09', 'ends_on' => '2026-12-09',
            ]);
            $this->assertSame('LOCATION_NOT_REQUIRED_OFF_HOURS', $decisions->decide($user, $request, $workday)['reason_code']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }


    public function test_login_location_decision_covers_common_shift_and_approved_duty_and_hr_exemption(): void
    {
        // Common-shift rule: there is no per-employee night shift. Inside
        // office hours (the common shift) the geofence applies unless an
        // approved duty/HR exemption covers the moment; night work is
        // after-hours overtime and needs no location.
        config()->set('auth.location.login_geofence_exemptions_enabled', true);
        config()->set('auth.location.login_exemption_sources', ['wfh', 'official_duty', 'hr']);
        [$user] = $this->createActiveEmployee('exceptions-geofence@example.test');
        $user = User::query()->with('employee')->findOrFail($user->getKey());
        DB::table('employees')->where('id', $user->employee->id)->update(['employment_started_at' => '2026-12-01']);
        $request = HttpRequest::create('/login', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $decisions = app(\App\Services\Employees\LoginLocationDecisionService::class);

        try {
            $insideHours = CarbonImmutable::parse('2026-12-09T03:30:00Z'); // Wed 09:00 IST
            CarbonImmutable::setTestNow($insideHours);
            $this->assertSame('LOCATION_REQUIRED', $decisions->decide($user, $request, $insideHours)['reason_code']);

            $night = CarbonImmutable::parse('2026-12-09T20:30:00Z'); // Thu 02:00 IST
            CarbonImmutable::setTestNow($night);
            $nightDecision = $decisions->decide($user, $request, $night);
            $this->assertSame('LOCATION_NOT_REQUIRED_OFF_HOURS', $nightDecision['reason_code']);
            $this->assertTrue($nightDecision['is_overtime']);

            CarbonImmutable::setTestNow($insideHours);
            DB::table('official_duty_requests')->insertGetId([
                'employee_id' => $user->employee->id, 'status' => 'approved', 'field_access_approved' => true,
            ]);
            $dutyId = (int) DB::table('official_duty_requests')->value('id');
            DB::table('official_duty_intervals')->insert([
                'official_duty_request_id' => $dutyId,
                'starts_at_utc' => $insideHours->subMinute(), 'ends_at_utc' => $insideHours->addHour(),
            ]);
            $this->assertSame('LOCATION_NOT_REQUIRED_EXEMPT', $decisions->decide($user, $request, $insideHours)['reason_code']);

            DB::table('official_duty_intervals')->delete();
            DB::table('official_duty_requests')->delete();
            DB::table('login_geofence_exemptions')->insert([
                'employee_id' => $user->employee->id, 'reason' => 'Approved temporary exception',
                'valid_from_utc' => $insideHours->subMinute(), 'valid_to_utc' => $insideHours->addHour(),
                'status' => 'approved', 'revoked_at_utc' => null,
            ]);
            $this->assertSame('LOCATION_NOT_REQUIRED_EXEMPT', $decisions->decide($user, $request, $insideHours)['reason_code']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }


    public function test_login_location_decision_uses_single_common_shift_interval(): void
    {
        // Common-shift rule: even a legacy split-shift schedule resolves to
        // the one office-hours interval for login.
        [$user] = $this->createActiveEmployee('split-shift-geofence@example.test');
        $user = User::query()->with('employee')->findOrFail($user->getKey());
        DB::table('employees')->where('id', $user->employee->id)->update(['employment_started_at' => '2026-12-01']);
        $decisions = app(\App\Services\Employees\LoginLocationDecisionService::class);
        $request = HttpRequest::create('/login', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        try {
            $insideHours = CarbonImmutable::parse('2026-12-09T08:30:00Z'); // Wed 14:00 IST
            CarbonImmutable::setTestNow($insideHours);
            $resolvedDay = app(\App\Services\Shifts\WorkScheduleResolver::class)
                ->resolve($user->employee, '2026-12-09');

            $this->assertTrue($resolvedDay['is_common_shift']);
            $this->assertCount(1, $resolvedDay['shift_intervals']);
            $this->assertSame('09:00', $resolvedDay['shift']['start_time']);
            $this->assertSame('18:00', $resolvedDay['shift']['end_time']);
            $this->assertSame('LOCATION_REQUIRED', $decisions->decide($user, $request, $insideHours)['reason_code']);

            $afterHours = CarbonImmutable::parse('2026-12-09T12:31:00Z'); // Wed 18:01 IST
            CarbonImmutable::setTestNow($afterHours);
            $this->assertSame('LOCATION_NOT_REQUIRED_OFF_HOURS', $decisions->decide($user, $request, $afterHours)['reason_code']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_accuracy_limit_is_server_configured_and_location_errors_do_not_leak_office_details(): void
    {
        [$user, $password] = $this->createActiveEmployee('accuracy-limit@example.test');
        $user = User::query()->with('employee')->findOrFail($user->getKey());
        DB::table('employees')->where('id', $user->employee->id)->update(['employment_started_at' => '2026-12-01']);
        DB::table('employee_shift_assignments')->where('employee_id', $user->employee->id)
            ->update(['effective_from' => '2026-12-01']);
        config(['auth.location.max_accuracy_meters' => 100]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09T03:30:00Z'));

        try {
            $credentials = ['email' => $user->email, 'password' => $password];
            $challenge = $this->postJsonWithoutAutoLocation('/login', $credentials)
                ->assertStatus(428)->assertJsonPath('code', 'location_required');
            $this->postJsonWithoutAutoLocation('/auth/login-requirements', [
                'requirements_token' => $challenge->json('data.requirements_token'),
            ])->assertOk()->assertJsonPath('data.max_accuracy_meters', 100);

            $rejected = parent::postJson('/login', $credentials + ['location' => [
                'latitude' => 19.076, 'longitude' => 72.8777, 'accuracy_meters' => 112,
                'captured_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            ]])->assertUnprocessable()->assertJsonPath('code', 'location_low_accuracy');
            $rejected->assertDontSee('19.076')->assertDontSee('72.8777')->assertDontSee('250');
            $this->assertGuest('web');
        } finally {
            CarbonImmutable::setTestNow();
        }
    }


    public function test_login_requirements_use_ist_office_hours_boundaries_and_recheck_before_gps_capture(): void
    {
        // The common shift equals office hours (default 09:00-18:00 IST):
        // boundaries are exact, with no per-employee grace window.
        [$user, $password] = $this->createActiveEmployee('time-window@example.test');
        DB::table('employees')->where('id', $user->employee->id)->update(['employment_started_at' => '2026-12-01']);
        $request = HttpRequest::create('/login', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $decisionService = app(\App\Services\Employees\LoginLocationDecisionService::class);

        try {
            $beforeStart = CarbonImmutable::parse('2026-12-09T03:29:59Z'); // 08:59:59 IST
            CarbonImmutable::setTestNow($beforeStart);
            $this->assertSame('LOCATION_NOT_REQUIRED_OFF_HOURS', $decisionService->decide($user, $request, $beforeStart)['reason_code']);

            $atStart = CarbonImmutable::parse('2026-12-09T03:30:00Z'); // 09:00 IST
            CarbonImmutable::setTestNow($atStart);
            $this->assertSame('LOCATION_REQUIRED', $decisionService->decide($user, $request, $atStart)['reason_code']);

            $beforeEnd = CarbonImmutable::parse('2026-12-09T12:29:00Z'); // 17:59 IST
            CarbonImmutable::setTestNow($beforeEnd);
            $this->assertSame('LOCATION_REQUIRED', $decisionService->decide($user, $request, $beforeEnd)['reason_code']);

            $challengeStart = CarbonImmutable::parse('2026-12-09T12:29:30Z'); // 17:59:30 IST
            CarbonImmutable::setTestNow($challengeStart);
            $response = parent::postJson('/login', ['email' => $user->email, 'password' => $password])
                ->assertStatus(428)->assertJsonPath('code', 'location_required');

            $afterEnd = CarbonImmutable::parse('2026-12-09T12:30:30Z'); // 18:00:30 IST
            CarbonImmutable::setTestNow($afterEnd);
            parent::postJson('/auth/login-requirements', [
                'requirements_token' => $response->json('data.requirements_token'),
            ])->assertOk()->assertJsonPath('data.location_required', false)
                ->assertJsonPath('data.reason_code', 'LOCATION_NOT_REQUIRED_OFF_HOURS');

            parent::postJson('/login', ['email' => $user->email, 'password' => $password])->assertOk();
            $audit = DB::table('audit_logs')->where('action', 'auth.login_location_decision')->orderByDesc('id')->first();
            $this->assertSame('LOCATION_NOT_REQUIRED_OFF_HOURS', json_decode((string) $audit->after_state, true)['reason_code']);
            $this->assertStringNotContainsString('19.076', (string) $audit->after_state);
            $this->assertSame('not_provided', DB::table('attendance_location_records')->where('event_type', 'login')->value('verification_status'));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_missing_or_invalid_location_never_creates_a_session(): void
    {
        $this->freezeInsideOfficeHours();
        config(['auth.location.max_accuracy_meters' => 100]);
        [$user, $password] = $this->createActiveEmployee();
        $credentials = ['email' => $user->email, 'password' => $password];

        $this->postJsonWithoutAutoLocation('/login', $credentials)->assertStatus(428)->assertJsonPath('code', 'location_required');
        $this->assertGuest('web');

        parent::postJson('/login', $credentials + ['location' => [
            'latitude' => 19.076, 'longitude' => 72.8777, 'accuracy_meters' => 500,
            'captured_at' => CarbonImmutable::now('UTC')->subHour()->toIso8601String(),
        ]])->assertUnprocessable()->assertJsonPath('code', 'location_low_accuracy');
        $this->assertGuest('web');
        $decisionReasons = DB::table('audit_logs')->where('action', 'auth.login_location_decision')
            ->orderBy('id')->get(['after_state'])->map(function (object $audit): ?string {
                return json_decode((string) $audit->after_state, true)['reason_code'] ?? null;
            })->all();
        $this->assertContains('LOCATION_REQUIRED', $decisionReasons);
        $this->assertContains('LOCATION_LOW_ACCURACY', $decisionReasons);
    }

    public function test_active_wfh_exemption_allows_locationless_login_then_revocation_invalidates_session(): void
    {
        [$user, $password] = $this->createActiveEmployee();
        $now = CarbonImmutable::now('UTC');
        $requestId = DB::table('employee_wfh_requests')->insertGetId([
            'employee_id' => $user->employee->id,
            'status' => 'approved',
            'starts_at_utc' => $now->subMinute(),
            'ends_at_utc' => $now->addHour(),
        ]);

        $this->postJsonWithoutAutoLocation('/login', ['email' => $user->email, 'password' => $password])->assertOk();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'auth.wfh_exemption_used')->count());
        $this->assertSame($user->id, session('auth.wfh_exempt'));
        $frontendHeaders = ['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/'];
        $this->getJson('/api/v1/me', $frontendHeaders)->assertOk();

        DB::table('employee_wfh_requests')->where('id', $requestId)->update([
            'status' => 'revoked', 'revoked_at_utc' => CarbonImmutable::now('UTC'),
        ]);
        $this->getJson('/api/v1/me', $frontendHeaders)->assertUnauthorized();
        $this->assertGuest('web');
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'auth.wfh_exemption_invalidated')->count());
    }

    #[DataProvider('nonExemptWfhCases')]
    public function test_non_effective_wfh_cannot_bypass_location(string $status, int $startMinutes, int $endMinutes, bool $revoked): void
    {
        $this->freezeInsideOfficeHours();
        [$user, $password] = $this->createActiveEmployee();
        $now = CarbonImmutable::now('UTC');
        DB::table('employee_wfh_requests')->insert([
            'employee_id' => $user->employee->id,
            'status' => $status,
            'starts_at_utc' => $now->addMinutes($startMinutes),
            'ends_at_utc' => $now->addMinutes($endMinutes),
            'revoked_at_utc' => $revoked ? $now : null,
        ]);

        parent::postJson('/login', ['email' => $user->email, 'password' => $password])
            ->assertStatus(428)->assertJsonPath('code', 'location_required');
        $this->assertGuest('web');
    }

    public static function nonExemptWfhCases(): array
    {
        return [
            'pending' => ['pending', -1, 60, false],
            'rejected' => ['rejected', -1, 60, false],
            'cancelled' => ['cancelled', -1, 60, false],
            'revoked' => ['revoked', -1, 60, true],
            'expired' => ['approved', -120, -1, false],
            'future' => ['approved', 60, 120, false],
        ];
    }

    public function test_invalid_credentials_do_not_reveal_wfh_or_location_decisions(): void
    {
        [$user, $password] = $this->createActiveEmployee();
        $known = parent::postJson('/login', ['email' => $user->email, 'password' => $password.'wrong']);
        $unknown = parent::postJson('/login', ['email' => 'unknown@example.test', 'password' => $password]);

        $this->assertSame($known->status(), $unknown->status());
        $this->assertSame($known->json(), $unknown->json());
        $this->assertGuest('web');
    }

    public function test_client_supplied_exemption_flag_is_rejected_without_authentication(): void
    {
        [$user, $password] = $this->createActiveEmployee();

        parent::postJson('/login', [
            'email' => $user->email, 'password' => $password, 'wfh_exempt' => true,
        ])->assertUnprocessable();
        $this->assertGuest('web');
    }

    public function test_wfh_eligibility_failure_denies_locationless_login(): void
    {
        [$user, $password] = $this->createActiveEmployee();
        $resolver = $this->mock(WfhEligibilityResolver::class);
        $resolver->shouldReceive('isEligible')->once()->andThrow(new \RuntimeException('Test database unavailable'));

        parent::postJson('/login', ['email' => $user->email, 'password' => $password])->assertServiceUnavailable();
        $this->assertGuest('web');
    }

    public function test_wfh_exempt_session_expires_when_approval_window_ends(): void
    {
        [$user, $password] = $this->createActiveEmployee();
        $now = CarbonImmutable::now('UTC');
        $requestId = DB::table('employee_wfh_requests')->insertGetId([
            'employee_id' => $user->employee->id,
            'status' => 'approved',
            'starts_at_utc' => $now->subMinute(),
            'ends_at_utc' => $now->addHour(),
        ]);

        parent::postJson('/login', ['email' => $user->email, 'password' => $password])->assertOk();
        DB::table('employee_wfh_requests')->where('id', $requestId)->update(['ends_at_utc' => CarbonImmutable::now('UTC')->subSecond()]);
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertGuest('web');
    }

    public function test_confirmed_mfa_account_stays_guest_until_valid_totp_and_rotates_session(): void
    {
        [$user, $password] = $this->createActiveEmployee();
        $secret = $this->configureConfirmedMfa($user);
        $oldSessionId = $this->app['session']->driver()->getId();

        $challenge = $this->postJson('/login', ['email' => $user->email, 'password' => $password])
            ->assertAccepted()
            ->assertJsonPath('code', 'mfa_required');
        $this->assertStringContainsString('no-store', (string) $challenge->headers->get('Cache-Control'));
        $challengeId = $challenge->json('challenge_id');
        $this->assertGuest('web');
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertNotSame($oldSessionId, $this->app['session']->driver()->getId());

        $code = app(Google2FA::class)->getCurrentOtp($secret);
        $authenticatedSessionId = $this->app['session']->driver()->getId();
        $this->postJson('/two-factor-challenge', ['challenge_id' => $challengeId, 'code' => $code])->assertOk();

        $this->assertAuthenticatedAs($user->fresh(), 'web');
        $this->assertNotSame($authenticatedSessionId, $this->app['session']->driver()->getId());
        $this->assertSame($user->id, session('auth.mfa_verified.user_id'));
        $this->getJson('/api/v1/me')->assertOk();
        $audit = DB::table('audit_logs')->where('action', 'auth.mfa_login')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString($code, json_encode((array) $audit, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($secret, json_encode((array) $audit, JSON_THROW_ON_ERROR));
    }

    public function test_location_and_wfh_checks_happen_before_mfa_and_are_revalidated_at_completion(): void
    {
        $this->freezeInsideOfficeHours();
        [$user, $password] = $this->createActiveEmployee();
        $secret = $this->configureConfirmedMfa($user);
        $credentials = ['email' => $user->email, 'password' => $password];

        parent::postJson('/login', $credentials)->assertStatus(428)->assertJsonPath('code', 'location_required');
        $this->assertGuest('web');

        $now = CarbonImmutable::now('UTC');
        $requestId = DB::table('employee_wfh_requests')->insertGetId([
            'employee_id' => $user->employee->id,
            'status' => 'approved',
            'starts_at_utc' => $now->subMinute(),
            'ends_at_utc' => $now->addHour(),
        ]);
        $challenge = $this->postJsonWithoutAutoLocation('/login', $credentials)->assertAccepted();
        DB::table('employee_wfh_requests')->where('id', $requestId)->update([
            'status' => 'revoked',
            'revoked_at_utc' => CarbonImmutable::now('UTC'),
        ]);

        $this->postJsonWithoutAutoLocation('/two-factor-challenge', [
            'challenge_id' => $challenge->json('challenge_id'),
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertUnauthorized()->assertJsonPath('code', 'mfa_challenge_invalidated');
        $this->assertGuest('web');

        [$expiringUser, $expiringPassword] = $this->createActiveEmployee('wfh-expiring-mfa@example.test');
        $expiringSecret = $this->configureConfirmedMfa($expiringUser);
        $futureRequest = DB::table('employee_wfh_requests')->insertGetId([
            'employee_id' => $expiringUser->employee->id,
            'status' => 'approved',
            'starts_at_utc' => CarbonImmutable::now('UTC')->subMinute(),
            'ends_at_utc' => CarbonImmutable::now('UTC')->addHour(),
        ]);
        $expiryChallenge = parent::postJson('/login', [
            'email' => $expiringUser->email, 'password' => $expiringPassword,
        ])->assertAccepted();
        DB::table('employee_wfh_requests')->where('id', $futureRequest)->update([
            'ends_at_utc' => CarbonImmutable::now('UTC')->subSecond(),
        ]);
        parent::postJson('/two-factor-challenge', [
            'challenge_id' => $expiryChallenge->json('challenge_id'),
            'code' => app(Google2FA::class)->getCurrentOtp($expiringSecret),
        ])->assertUnauthorized()->assertJsonPath('code', 'mfa_challenge_invalidated');
        $this->assertGuest('web');
    }

    public function test_mfa_enrollment_requires_password_and_confirmation_before_enabled(): void
    {
        [$user, $password] = $this->createActiveEmployee();
        $this->withCredentials();
        $this->withHeader('Origin', 'http://localhost');
        $this->postJson('/login', [
            'email' => $user->email,
            'password' => $password,
            'location' => [
                'latitude' => 19.076,
                'longitude' => 72.8777,
                'accuracy_meters' => 20,
                'captured_at' => now('UTC')->toIso8601String(),
            ],
        ])->assertOk();

        $this->postJson('/api/v1/me/mfa/enrollment', ['current_password' => 'wrong-password'])->assertUnprocessable();
        $this->assertNull($user->fresh()->two_factor_secret);

        $setup = $this->postJson('/api/v1/me/mfa/enrollment', ['current_password' => $password])
            ->assertCreated()
            ->assertJsonPath('enabled', false)
            ->assertJsonPath('confirmed', false);
        $secret = $setup->json('secret');
        $this->assertNotEmpty($setup->json('qr_code_svg'));
        $this->assertNotSame($secret, $user->fresh()->two_factor_secret);
        $this->assertNull($user->fresh()->two_factor_confirmed_at);

        $code = app(Google2FA::class)->getCurrentOtp($secret);
        $this->postJson('/api/v1/me/mfa/enrollment/confirm', [
            'current_password' => $password,
            'code' => '000000',
        ])->assertUnprocessable();
        $this->assertNull($user->fresh()->two_factor_confirmed_at);

        $this->postJson('/api/v1/me/mfa/enrollment/confirm', [
            'current_password' => $password,
            'code' => $code,
        ])->assertOk()->assertJsonPath('enabled', true);
        $this->assertNotNull($user->fresh()->two_factor_confirmed_at);
        $this->assertCount(8, $user->fresh()->recoveryCodes());
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertGuest('web');
    }

    public function test_recovery_code_is_atomically_consumed_and_cannot_complete_a_second_challenge(): void
    {
        [$user, $password] = $this->createActiveEmployee();
        $this->configureConfirmedMfa($user);
        $recoveryCode = $user->fresh()->recoveryCodes()[0];

        $first = $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertAccepted();
        $this->postJson('/two-factor-challenge', [
            'challenge_id' => $first->json('challenge_id'),
            'recovery_code' => $recoveryCode,
        ])->assertOk();
        $this->postJson('/logout')->assertOk();

        CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->addSeconds(2));
        try {
            $second = $this->postJson('/login', ['email' => $user->email, 'password' => $password]);
            $this->assertSame(202, $second->status(), $second->getContent());
            $this->postJson('/two-factor-challenge', [
                'challenge_id' => $second->json('challenge_id'),
                'recovery_code' => $recoveryCode,
            ])->assertUnprocessable()->assertJsonPath('code', 'mfa_invalid_code');
            $this->assertGuest('web');
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_expired_or_changed_account_challenge_cannot_authenticate(): void
    {
        foreach (['expiry', 'password', 'deactivation', 'mfa_secret_change', 'recovery_rotation'] as $case) {
            [$user, $password] = $this->createActiveEmployee($case.'-mfa@example.test');
            $secret = $this->configureConfirmedMfa($user);
            $challenge = $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertAccepted();

            if ($case === 'password') {
                $token = Password::broker()->createToken($user);
                $this->postJson('/reset-password', [
                    'email' => $user->email,
                    'token' => $token,
                    'password' => 'ChangedPassword!456',
                    'password_confirmation' => 'ChangedPassword!456',
                ])->assertOk();
            } elseif ($case === 'deactivation') {
                $user->forceFill(['account_status' => 'suspended'])->save();
            } elseif ($case === 'mfa_secret_change') {
                $user->forceFill(['two_factor_secret' => Fortify::currentEncrypter()->encrypt(app(TwoFactorAuthenticationProvider::class)->generateSecretKey())])->save();
            } else {
                $user->forceFill([
                    'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode([
                        RecoveryCode::generate(),
                    ], JSON_THROW_ON_ERROR)),
                ])->save();
            }

            if ($case === 'expiry') {
                CarbonImmutable::setTestNow(CarbonImmutable::parse($challenge->json('expires_at'), 'UTC')->addSecond());
            }

            try {
                $response = parent::postJson('/two-factor-challenge', [
                    'challenge_id' => $challenge->json('challenge_id'),
                    'code' => app(Google2FA::class)->getCurrentOtp($secret),
                ]);
                $this->assertSame(401, $response->getStatusCode(), 'MFA challenge case failed: '.$case);
                $this->assertGuest('web');
            } finally {
                if ($case === 'expiry') {
                    CarbonImmutable::setTestNow();
                }
            }
        }
    }

    public function test_fresh_location_is_required_again_if_mfa_challenge_outlives_location_freshness(): void
    {
        [$user, $password] = $this->createActiveEmployee();
        DB::table('employees')->where('id', $user->employee()->value('id'))
            ->update(['employment_started_at' => '2026-12-01']);
        DB::table('employee_shift_assignments')->where('employee_id', $user->employee()->value('id'))
            ->update(['effective_from' => '2026-12-01']);
        $secret = $this->configureConfirmedMfa($user);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09T03:30:00Z'));
        try {
        $challenge = $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertAccepted();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09T03:33:00Z'));

        parent::postJson('/two-factor-challenge', [
            'challenge_id' => $challenge->json('challenge_id'),
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertStatus(428)->assertJsonPath('code', 'location_revalidation_required');
        $this->assertGuest('web');
        } finally {
            CarbonImmutable::setTestNow();
        }
    }


    public function test_mfa_rechecks_office_hours_and_drops_location_if_common_shift_ends_during_challenge(): void
    {
        [$user, $password] = $this->createActiveEmployee('mfa-window-change@example.test');
        $user = User::query()->with('employee')->findOrFail($user->getKey());
        $secret = $this->configureConfirmedMfa($user);
        DB::table('employees')->where('id', $user->employee->id)
            ->update(['employment_started_at' => '2026-12-01']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09T12:29:00Z')); // 17:59 IST

        try {
            $challenge = $this->postJson('/login', [
                'email' => $user->email, 'password' => $password,
                'location' => [
                    'latitude' => 19.076, 'longitude' => 72.8777, 'accuracy_meters' => 20,
                    'captured_at' => CarbonImmutable::now('UTC')->toIso8601String(),
                ],
            ])->assertAccepted();

            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09T12:32:00Z')); // 18:02 IST
            $this->postJson('/two-factor-challenge', [
                'challenge_id' => $challenge->json('challenge_id'),
                'code' => app(Google2FA::class)->getCurrentOtp($secret),
            ])->assertOk();

            $loginLocation = DB::table('attendance_location_records')->where('employee_id', $user->employee->id)
                ->where('event_type', 'login')->first();
            $this->assertNotNull($loginLocation);
            $this->assertSame('not_provided', $loginLocation->verification_status);
            $this->assertNull($loginLocation->latitude);
            $this->assertNull($loginLocation->longitude);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_mfa_exempt_wfh_login_is_authenticated_then_revocation_logs_it_out(): void
    {
        [$user, $password] = $this->createActiveEmployee();
        $secret = $this->configureConfirmedMfa($user);
        $now = CarbonImmutable::now('UTC');
        $requestId = DB::table('employee_wfh_requests')->insertGetId([
            'employee_id' => $user->employee->id,
            'status' => 'approved',
            'starts_at_utc' => $now->subMinute(),
            'ends_at_utc' => $now->addHour(),
        ]);

        $challenge = parent::postJson('/login', ['email' => $user->email, 'password' => $password])->assertAccepted();
        $this->postJson('/two-factor-challenge', [
            'challenge_id' => $challenge->json('challenge_id'),
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertOk();
        $this->assertSame($user->id, session('auth.wfh_exempt'));
        $this->getJson('/api/v1/me')->assertOk();

        DB::table('employee_wfh_requests')->where('id', $requestId)->update([
            'status' => 'revoked', 'revoked_at_utc' => CarbonImmutable::now('UTC'),
        ]);
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertGuest('web');
    }

    public function test_recovery_code_regeneration_requires_password_and_second_factor_and_replaces_old_codes(): void
    {
        [$user, $password] = $this->createActiveEmployee();
        $secret = $this->configureConfirmedMfa($user);
        $oldCodes = $user->fresh()->recoveryCodes();
        $challenge = $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertAccepted();
        $this->postJson('/two-factor-challenge', [
            'challenge_id' => $challenge->json('challenge_id'),
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertOk();

        $this->postJson('/api/v1/me/mfa/recovery-codes', [
            'current_password' => 'wrong-password', 'recovery_code' => $oldCodes[0],
        ])->assertUnprocessable();
        $new = $this->postJson('/api/v1/me/mfa/recovery-codes', [
            'current_password' => $password, 'recovery_code' => $oldCodes[0],
        ])->assertOk()->json('recovery_codes');
        $this->assertCount(8, $new);
        $this->assertNotSame($oldCodes, $new);
        $this->assertSame($new, $user->fresh()->recoveryCodes());

        $this->postJson('/api/v1/me/mfa/recovery-codes', [
            'current_password' => $password, 'recovery_code' => $oldCodes[1],
        ])->assertUnprocessable();
    }

    public function test_mfa_disable_requires_password_and_a_valid_second_factor(): void
    {
        [$user, $password] = $this->createActiveEmployee();
        $secret = $this->configureConfirmedMfa($user);
        $challenge = $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertAccepted();
        $this->postJson('/two-factor-challenge', [
            'challenge_id' => $challenge->json('challenge_id'),
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertOk();

        $this->deleteJson('/api/v1/me/mfa', [
            'current_password' => 'wrong-password',
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertUnprocessable();
        $this->assertNotNull($user->fresh()->two_factor_confirmed_at);

        $validCode = app(Google2FA::class)->oathTotp($secret, intdiv(time(), 30) + 1);
        $this->deleteJson('/api/v1/me/mfa', [
            'current_password' => $password,
            'code' => $validCode,
        ])->assertOk()->assertJsonPath('enabled', false);
        $this->assertNull($user->fresh()->two_factor_secret);
        $this->assertNull($user->fresh()->two_factor_recovery_codes);
        $this->assertGuest('web');
    }

    public function test_mfa_challenge_keeps_csrf_enforcement_and_rotates_the_csrf_token(): void
    {
        $this->app->bind(PreventRequestForgery::class, EnforcedCsrfTokenMiddleware::class);
        [$user, $password] = $this->createActiveEmployee();
        $secret = $this->configureConfirmedMfa($user);
        $token = Str::random(40);

        $challenge = $this->withSession(['_token' => $token])->postJson('/login', [
            'email' => $user->email,
            'password' => $password,
        ], ['X-CSRF-TOKEN' => $token])->assertAccepted();
        $this->assertNotSame($token, session()->token());
        $this->assertNotNull(collect($challenge->headers->getCookies())->first(
            fn ($cookie): bool => $cookie->getName() === 'XSRF-TOKEN',
        ));

        $data = [
            'challenge_id' => $challenge->json('challenge_id'),
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ];
        $this->postJson('/two-factor-challenge', $data)->assertStatus(419);

        $rotatedToken = session()->token();
        $this->withSession(['_token' => $rotatedToken])
            ->postJson('/two-factor-challenge', $data, ['X-CSRF-TOKEN' => $rotatedToken])
            ->assertOk();
    }

    public function test_invalid_totp_is_rate_limited_without_completing_the_challenge(): void
    {
        [$user, $password] = $this->createActiveEmployee();
        $secret = $this->configureConfirmedMfa($user);
        $challenge = $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertAccepted();
        $engine = app(Google2FA::class);
        $counter = intdiv(time(), 30);
        $validWindowCodes = array_map(
            fn (int $step): string => $engine->oathTotp($secret, max(0, $counter + $step)),
            [-1, 0, 1],
        );
        $invalidCode = null;
        for ($candidate = 0; $candidate < 1_000_000; $candidate++) {
            $formatted = str_pad((string) $candidate, 6, '0', STR_PAD_LEFT);
            if (! in_array($formatted, $validWindowCodes, true)) {
                $invalidCode = $formatted;
                break;
            }
        }
        $this->assertNotNull($invalidCode);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            parent::postJson('/two-factor-challenge', [
                'challenge_id' => $challenge->json('challenge_id'),
                'code' => $invalidCode,
            ])->assertUnprocessable()->assertJsonPath('code', 'mfa_invalid_code');
        }
        parent::postJson('/two-factor-challenge', [
            'challenge_id' => $challenge->json('challenge_id'),
            'code' => $invalidCode,
        ])->assertTooManyRequests();
        $this->assertGuest('web');
    }

    private function configureConfirmedMfa(User $user): string
    {
        $provider = app(TwoFactorAuthenticationProvider::class);
        $secret = $provider->generateSecretKey();
        $codes = array_map(static fn (): string => RecoveryCode::generate(), range(1, 8));
        $user->forceFill([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode($codes, JSON_THROW_ON_ERROR)),
            'two_factor_confirmed_at' => now('UTC'),
        ])->save();

        return $secret;
    }

    private function createOrganizationTables(): void
    {
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_user_id')->nullable();
            $table->string('action');
            $table->string('entity_type');
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->text('reason')->nullable();
            $table->text('before_state')->nullable();
            $table->text('after_state')->nullable();
            $table->dateTime('occurred_at_utc', 6);
        });

        Schema::create('employee_wfh_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->string('status');
            $table->dateTime('starts_at_utc', 6);
            $table->dateTime('ends_at_utc', 6);
            $table->dateTime('revoked_at_utc', 6)->nullable();
        });

        Schema::create('departments', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name')->unique();
            $table->string('status')->default('active');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('designations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('status')->default('active');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('offices', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedInteger('geofence_radius_meters')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('employee_onboarding_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedInteger('submission_version')->default(1);
            $table->string('status')->default('draft');
            $table->text('review_notes')->nullable();
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('designation_id')->constrained()->restrictOnDelete();
            $table->foreignId('office_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('employee_number')->unique();
            $table->date('employment_started_at');
            $table->date('employment_ended_at')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('employee_office_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->foreignId('office_id');
            $table->foreignId('assigned_by_user_id');
            $table->string('status');
            $table->dateTime('effective_from_utc', 6);
            $table->dateTime('effective_to_utc', 6)->nullable();
        });

        Schema::create('reporting_relationships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->foreignId('reports_to_employee_id');
            $table->string('relationship_type');
            $table->string('status')->default('active');
            $table->dateTime('effective_from');
            $table->dateTime('effective_to')->nullable();
        });
    }

    private function createAttendanceAccessTables(): void
    {
        Schema::create('desktop_devices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
        });

        Schema::create('system_access_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->char('session_fingerprint', 64)->unique();
            // Group 5 (Dec 2026): raw web session id, mirrors migration
            // 2026_12_12_200002 — recordLogin stores it so a session can
            // be revoked exactly.
            $table->string('web_session_id', 64)->nullable();
            // Real migration columns (2026_11_30_150708): the MySessions
            // list maps these — omitting them 500s on a populated list.
            $table->string('device_information', 255)->nullable();
            $table->string('browser_information', 512)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->dateTime('logged_in_at_utc', 6);
            $table->dateTime('logged_out_at_utc', 6)->nullable();
            $table->string('status')->default('active');
            $table->timestamps(6);
            $table->unique(['id', 'employee_id']);
        });

        Schema::create('attendance_location_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('system_access_session_id')->nullable();
            $table->foreignId('attendance_session_id')->nullable();
            $table->foreignId('approved_work_location_id')->nullable();
            $table->string('event_type', 32);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('accuracy_meters', 10, 2)->nullable();
            $table->dateTime('captured_at_utc', 6);
            $table->string('verification_status', 32)->default('pending');
            $table->timestamps(6);
            $table->foreign(['system_access_session_id', 'employee_id'], 'test_attendance_location_access_employee_fk')
                ->references(['id', 'employee_id'])->on('system_access_sessions')->restrictOnDelete();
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
            $table->timestamp('created_at', 6)->useCurrent();
            $table->index(['employee_id', 'evaluated_at_utc'], 'test_attendance_policy_employee_time_index');
            $table->index(['attendance_session_id', 'evaluated_at_utc'], 'test_attendance_policy_session_time_index');
            $table->index(['desktop_activity_interval_id', 'evaluated_at_utc'], 'test_attendance_policy_interval_time_index');
        });

        Schema::create('desktop_activity_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6);
        });

        Schema::create('attendance_days', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->date('work_date');
            $table->string('leave_status', 24)->nullable();
        });

    }

    private function createLoginScheduleTables(): void
    {
        Schema::create('shifts', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 32);
            $table->unsignedSmallInteger('version')->default(1);
            $table->string('name', 120);
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedSmallInteger('break_duration_minutes')->default(0);
            $table->unsignedSmallInteger('arrival_grace_minutes')->default(0);
            $table->unsignedSmallInteger('departure_grace_minutes')->default(0);
            $table->string('status')->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('weekly_work_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('department_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('code', 32);
            $table->unsignedSmallInteger('version')->default(1);
            $table->string('name', 120);
            $table->string('timezone', 64);
            $table->string('status')->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('weekly_work_schedule_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('weekly_work_schedule_id');
            $table->unsignedTinyInteger('day_of_week');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->boolean('is_weekly_off')->default(false);
            $table->timestamps();
        });
        Schema::create('weekly_work_schedule_day_shifts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('weekly_work_schedule_day_id');
            $table->unsignedBigInteger('shift_id');
            $table->timestamps();
            $table->unique(['weekly_work_schedule_day_id', 'shift_id'], 'test_weekly_schedule_day_shift_unique');
        });
        Schema::create('employee_shift_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->foreignId('weekly_work_schedule_id');
            $table->foreignId('assigned_by_user_id');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('status')->default('scheduled');
            $table->timestamps();
        });
        Schema::create('holidays', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('name');
            $table->date('holiday_date');
            $table->string('holiday_type')->default('company');
            $table->string('status')->default('active');
        });
        Schema::create('leave_applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->string('status');
            $table->date('starts_on');
            $table->date('ends_on');
        });
        Schema::create('official_duty_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->string('status');
            $table->boolean('field_access_approved')->default(false);
        });
        Schema::create('official_duty_intervals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('official_duty_request_id');
            $table->dateTime('starts_at_utc', 6);
            $table->dateTime('ends_at_utc', 6);
        });
        Schema::create('login_geofence_exemptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->text('reason');
            $table->dateTime('valid_from_utc', 6);
            $table->dateTime('valid_to_utc', 6);
            $table->string('status', 16)->default('approved');
            $table->dateTime('revoked_at_utc', 6)->nullable();
        });

        $now = CarbonImmutable::now('UTC');
        $this->defaultLoginShiftId = DB::table('shifts')->insertGetId([
            'code' => 'TEST-DAY', 'version' => 1, 'name' => 'Test Day', 'start_time' => '00:00:00', 'end_time' => '23:59:00',
            'break_duration_minutes' => 0, 'arrival_grace_minutes' => 0, 'departure_grace_minutes' => 0,
            'status' => 'published', 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->defaultLoginScheduleId = DB::table('weekly_work_schedules')->insertGetId([
            'code' => 'TEST-WEEK', 'version' => 1, 'name' => 'Test Week', 'timezone' => 'Asia/Kolkata', 'status' => 'published',
            'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        for ($day = 0; $day <= 6; $day++) {
            DB::table('weekly_work_schedule_days')->insert([
                'weekly_work_schedule_id' => $this->defaultLoginScheduleId,
                'day_of_week' => $day, 'shift_id' => $this->defaultLoginShiftId, 'is_weekly_off' => false,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    private function requestWithSession(string $sessionId): HttpRequest
    {
        $request = HttpRequest::create('/api/v1/me/workspaces', 'GET');
        $session = new Store('workspace_test', new ArraySessionHandler(120), $sessionId);
        $session->start();
        $request->setLaravelSession($session);

        return $request;
    }

    /** @return array{0: User, 1: string} */
    private function createActiveEmployee(string $email = 'active@example.test', array $overrides = []): array
    {
        $suffix = Str::lower(Str::random(10));
        $department = Department::query()->create([
            'code' => 'DEP-'.$suffix,
            'name' => 'Technology '.$suffix,
            'status' => 'active',
        ]);
        $designation = Designation::query()->create([
            'department_id' => $department->id,
            'code' => 'DES-'.$suffix,
            'name' => 'Engineer',
            'status' => 'active',
        ]);
        $office = Office::query()->create([
            'code' => 'OFF-'.$suffix,
            'name' => 'Mumbai Office',
            'latitude' => 19.076,
            'longitude' => 72.8777,
            'geofence_radius_meters' => 250,
            'status' => 'active',
        ]);
        $password = 'SecureTestPassword!123';
        $user = User::query()->create([
            'name' => 'Test User',
            'email' => $email,
            'password' => Hash::make($password),
        ]);
        $user->forceFill(array_replace([
            'account_status' => 'active',
            'must_change_password' => false,
            'email_verified_at' => now('UTC'),
            'password_changed_at' => now('UTC'),
        ], $overrides));
        $user->save();

        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'designation_id' => $designation->id,
            'office_id' => $office->id,
            'employee_number' => 'EEV-'.str_pad((string) ++$this->employeeSequence, 4, '0', STR_PAD_LEFT),
            'employment_started_at' => now('UTC')->toDateString(),
        ]);
        DB::table('employee_shift_assignments')->insert([
            'employee_id' => $employee->id,
            'weekly_work_schedule_id' => $this->defaultLoginScheduleId,
            'assigned_by_user_id' => $user->id,
            'effective_from' => CarbonImmutable::now('Asia/Kolkata')->subDay()->toDateString(),
            'status' => 'active',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $user->setRelation('employee', $employee);

        return [$user, $password];
    }

    private function assertHeader($response, string $header, string $value): void
    {
        $this->assertSame($value, $response->headers->get($header));
    }
}

class EnforcedCsrfTokenMiddleware extends PreventRequestForgery
{
    protected function runningUnitTests(): bool
    {
        return false;
    }
}
