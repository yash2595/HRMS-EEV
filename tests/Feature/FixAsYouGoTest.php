<?php

namespace Tests\Feature;

use App\Services\Employees\AuditHashChain;
use App\Services\Employees\AuthenticationSecurityAudit;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\BuildsLoginTestSchema;
use Tests\TestCase;

/**
 * Fix-as-you-go (Dec 2026 — Worker J): regression tests for the issues
 * Worker F deferred and the H5 enrolment gap.
 *
 * - M1: route-level permission/role gates on the /admin/* slice +
 *   enumeration test (every admin route gated or explicitly exempt).
 * - M6: POST /api/v1/me/sessions/revoke-all ("log out everywhere").
 * - M7: audit hash-chain (chained insert, tamper detection, backfill,
 *   verifier command).
 * - L4: session expire_on_close / secure-cookie defaults by env.
 * - H5: logged-out MFA enrolment (unenrolled Admin enrols without a
 *   session, then hard enforcement lets them in via the MFA challenge).
 * - D:  `hrms:production-check` command.
 */
class FixAsYouGoTest extends TestCase
{
    use BuildsLoginTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'cache.stores.mfa' => ['driver' => 'array', 'serialize' => false],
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
        $this->assertCount(1, $sanctumMigrations);
        $this->runMigration(str_replace(base_path().DIRECTORY_SEPARATOR, '', $sanctumMigrations[0]));
        $permissionMigrations = glob(base_path('database/migrations/*_create_permission_tables.php')) ?: [];
        $this->assertCount(1, $permissionMigrations);
        $this->runMigration(str_replace(base_path().DIRECTORY_SEPARATOR, '', $permissionMigrations[0]));
        $this->createOrganizationTables();
        $this->createLoginScheduleTables();
        $this->createAttendanceAccessTables();

        // The test schema's audit_logs mirrors the pre-chain migration:
        // add the columns the real migrations add so the chain can be
        // exercised end to end.
        foreach (['actor_role' => 'string', 'ip_address' => 'string', 'prev_hash' => 'string', 'entry_hash' => 'string'] as $column => $type) {
            if (! Schema::hasColumn('audit_logs', $column)) {
                Schema::table('audit_logs', function ($table) use ($column): void {
                    $table->string($column, 64)->nullable();
                });
            }
        }

        if (! Schema::hasTable('jobs')) {
            Schema::create('jobs', function ($table): void {
                $table->bigIncrements('id');
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
        }
        if (! Schema::hasTable('failed_jobs')) {
            Schema::create('failed_jobs', function ($table): void {
                $table->id();
                $table->string('uuid')->unique();
                $table->text('connection');
                $table->text('queue');
                $table->longText('payload');
                $table->longText('exception');
                $table->timestamp('failed_at')->useCurrent();
            });
        }
    }

    // ---------------------------------------------------------------- M6

    public function test_revoke_all_signs_out_other_sessions_and_tokens_but_keeps_current(): void
    {
        [$user] = $this->createActiveEmployee('revoke-all@example.test');
        $user = $this->asRole($user, 'Employee');
        $currentToken = $user->createToken('laptop');
        $otherToken = $user->createToken('phone');

        DB::table('system_access_sessions')->insert([
            'employee_id' => $user->employee->getKey(),
            'session_fingerprint' => hash('sha256', 'other-browser-session'),
            'web_session_id' => 'other-browser-session',
            'ip_address' => '127.0.0.1',
            'logged_in_at_utc' => CarbonImmutable::now('UTC')->subHour(),
            'status' => 'active',
            'created_at' => CarbonImmutable::now('UTC'),
            'updated_at' => CarbonImmutable::now('UTC'),
        ]);
        DB::table('sessions')->insert([
            'id' => 'other-browser-session',
            'user_id' => $user->getKey(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Test',
            'payload' => 'x',
            'last_activity' => time(),
        ]);

        $this->withToken($currentToken->plainTextToken)
            ->postJson('/api/v1/me/sessions/revoke-all')
            ->assertOk()
            ->assertJsonPath('data.revoked_web_sessions', 1)
            ->assertJsonPath('data.revoked_api_tokens', 1);

        $this->assertDatabaseHas('system_access_sessions', [
            'web_session_id' => 'other-browser-session',
            'status' => 'revoked',
        ]);
        $this->assertDatabaseMissing('sessions', ['id' => 'other-browser-session']);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $otherToken->accessToken->getKey()]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $currentToken->accessToken->getKey()]);
    }

    public function test_session_list_and_revoke_all_work_from_a_cookie_session(): void
    {
        // Pre-existing Group 5 bug, found live by Worker J: index()
        // called getKey() on currentAccessToken(), which is a
        // TransientToken (no id) for cookie sessions — 500 for every
        // browser session. Only Bearer-token calls ever worked.
        [$user] = $this->createActiveEmployee('revoke-all-cookie@example.test');
        $user = $this->asRole($user, 'Employee');
        $user->createToken('phone');

        \Laravel\Sanctum\Sanctum::actingAs($user->fresh(), [], 'web');
        $this->getJson('/api/v1/me/sessions')->assertOk();

        $this->postJson('/api/v1/me/sessions/revoke-all')
            ->assertOk()
            ->assertJsonPath('data.revoked_api_tokens', 1);
    }

    // ---------------------------------------------------------------- M7

    public function test_audit_chain_links_rows_and_verifies(): void
    {
        [$user] = $this->createActiveEmployee('audit-chain@example.test');
        $user = $this->asRole($user, 'Employee');

        app(OrganizationAudit::class)->record($user, 'test.first', 'user', (int) $user->getKey(), null, ['a' => 1]);
        app(AuthenticationSecurityAudit::class)->record($user, 'auth.login_failed', 'invalid_credentials');
        app(OrganizationAudit::class)->recordSystem('test.system', 'user', (int) $user->getKey(), ['b' => 2]);

        $result = AuditHashChain::verify();
        $this->assertSame(3, $result['checked']);
        $this->assertSame(3, $result['chained']);
        $this->assertSame([], $result['broken']);

        $first = DB::table('audit_logs')->orderBy('id')->first();
        $this->assertSame(AuditHashChain::GENESIS_PREV_HASH, $first->prev_hash);
        $this->assertSame(64, strlen((string) $first->entry_hash));
    }

    public function test_audit_chain_detects_tampering(): void
    {
        [$user] = $this->createActiveEmployee('audit-tamper@example.test');
        $user = $this->asRole($user, 'Employee');

        app(OrganizationAudit::class)->record($user, 'test.first', 'user', (int) $user->getKey());
        app(OrganizationAudit::class)->record($user, 'test.second', 'user', (int) $user->getKey());
        $secondId = (int) DB::table('audit_logs')->orderByDesc('id')->value('id');

        // Tamper: rewrite the second row's action in place.
        DB::table('audit_logs')->where('id', $secondId)->update(['action' => 'test.forged']);

        $result = AuditHashChain::verify();
        $this->assertSame([$secondId], $result['broken']);

        $this->assertSame(1, Artisan::call('audit:verify-hash-chain'));
        $this->assertStringContainsString('BROKEN', Artisan::output());
    }

    public function test_audit_chain_backfills_legacy_rows(): void
    {
        [$user] = $this->createActiveEmployee('audit-backfill@example.test');
        $user = $this->asRole($user, 'Employee');

        // A legacy row written before the chain existed (NULL hashes).
        DB::table('audit_logs')->insert([
            'actor_user_id' => $user->getKey(),
            'action' => 'test.legacy',
            'entity_type' => 'user',
            'entity_id' => $user->getKey(),
            'occurred_at_utc' => CarbonImmutable::now('UTC'),
        ]);
        app(OrganizationAudit::class)->record($user, 'test.chained', 'user', (int) $user->getKey());

        $before = AuditHashChain::verify();
        $this->assertSame(1, $before['unchained']);
        $this->assertSame(1, $before['chained']);
        $this->assertSame([], $before['broken']);

        $this->assertSame(0, Artisan::call('audit:verify-hash-chain', ['--backfill' => true]));

        $after = AuditHashChain::verify();
        $this->assertSame(0, $after['unchained']);
        $this->assertSame(2, $after['chained']);
        $this->assertSame([], $after['broken']);
    }

    // ------------------------------------------------- M7 (L-final-integration)
    //
    // MySQL JSON columns NORMALIZE the stored document (object keys sorted
    // alphabetically, spaces after ':' and ','), so a hash computed over the
    // writer's compact string never matched the read-back string: on MySQL
    // every row carrying JSON state verified BROKEN. Simulate exactly that
    // normalization on SQLite (TEXT, no normalization) and require verify()
    // to still pass.

    public function test_audit_chain_survives_mysql_json_normalization(): void
    {
        [$user] = $this->createActiveEmployee('audit-mysql-json@example.test');
        $user = $this->asRole($user, 'Employee');

        app(OrganizationAudit::class)->record($user, 'test.mysql_json', 'user', (int) $user->getKey(), null, [
            'server_now_utc' => '2026-12-12T18:50:30+00:00',
            'window_state' => 'off_hours',
            'device' => 'curl/8.5.0',
            'allowed' => true,
        ]);

        $id = (int) DB::table('audit_logs')->orderByDesc('id')->value('id');

        // What MySQL returns for the same document: keys sorted, spaces added.
        DB::table('audit_logs')->where('id', $id)->update([
            'after_state' => '{"allowed": true, "device": "curl/8.5.0", "server_now_utc": "2026-12-12T18:50:30+00:00", "window_state": "off_hours"}',
        ]);

        $result = AuditHashChain::verify();
        $this->assertSame([], $result['broken'], 'MySQL JSON normalization must not read as tampering');
        $this->assertSame(1, $result['chained']);
    }

    // ---------------------------------------------------------------- L4

    public function test_session_cookie_defaults_by_environment(): void
    {
        $show = static function (array $env): array {
            $result = Process::env($env)->run(['php', 'artisan', 'config:show', 'session']);
            $result->throw();
            $values = [];
            foreach (explode("\n", $result->output()) as $line) {
                if (preg_match('/^\s*(expire_on_close|secure|lifetime)\s+\.+ (.+?)\s*$/', $line, $m) === 1) {
                    $values[$m[1]] = trim($m[2]);
                }
            }

            return $values;
        };

        // Hermetic vs the local .env: every session env key is passed
        // explicitly (blank = unset) so developer .env values can never
        // leak into these assertions.
        $blank = ['SESSION_EXPIRE_ON_CLOSE' => '', 'SESSION_LIFETIME' => '', 'SESSION_SECURE_COOKIE' => ''];

        // Local default: session survives browser close, 480-min lifetime.
        $local = $show(['APP_ENV' => 'local'] + $blank);
        $this->assertSame('false', $local['expire_on_close'] ?? null);
        $this->assertSame('false', $local['secure'] ?? null);
        $this->assertSame('480', $local['lifetime'] ?? null);

        // Production with blank env (2026-12-14 decision): expire_on_close
        // false (survives browser close), secure cookie true, 480-min
        // lifetime — a blank dashboard/.env entry counts as unset.
        $prod = $show(['APP_ENV' => 'production'] + $blank);
        $this->assertSame('false', $prod['expire_on_close'] ?? null);
        $this->assertSame('true', $prod['secure'] ?? null);
        $this->assertSame('480', $prod['lifetime'] ?? null);

        // Explicit env always wins, even in production.
        $optOut = $show(['APP_ENV' => 'production', 'SESSION_EXPIRE_ON_CLOSE' => 'true', 'SESSION_LIFETIME' => '60', 'SESSION_SECURE_COOKIE' => '']);
        $this->assertSame('true', $optOut['expire_on_close'] ?? null);
        $this->assertSame('60', $optOut['lifetime'] ?? null);
        $this->assertSame('true', $optOut['secure'] ?? null);
    }

    // ---------------------------------------------------------------- H5

    /** Admin login needs no browser location any day of the week. */
    private function adminUser(string $prefix): array
    {
        $this->seed(DatabaseSeeder::class);
        [$user, $password] = $this->createActiveEmployee($prefix.'-'.strtolower(Str::random(8)).'@example.test');
        $user->assignRole(Role::findByName('Admin', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['auth.location.non_office_bound_roles' => ['Admin']]);

        return [$user, $password];
    }

    public function test_enforce_mode_issues_enrolment_token_then_logged_out_enrolment_unblocks_login(): void
    {
        config(['auth-security.mfa.enforce' => true]);
        [$user, $password] = $this->adminUser('admin-enrol');

        // 1. Unenrolled admin under enforcement: 403 + enrolment token.
        $denied = $this->postJson('/login', ['email' => $user->email, 'password' => $password])
            ->assertForbidden()
            ->assertJsonPath('code', 'mfa_required');
        $token = (string) $denied->json('enrolment_token');
        $this->assertSame(64, strlen($token));
        $this->assertSame('/api/v1/auth/mfa/enrolment', $denied->json('enrolment_url'));
        $this->assertGuest('web');

        // 2. Bad token -> 419 (start over at login).
        $this->postJson('/api/v1/auth/mfa/enrolment/start', [
            'enrolment_token' => str_repeat('a', 64),
            'current_password' => $password,
        ])->assertStatus(419);

        // 3. Re-login to get a fresh token (the 419 consumed the pending
        // record), then wrong password -> 422.
        $denied = $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertForbidden();
        $token = (string) $denied->json('enrolment_token');
        $this->postJson('/api/v1/auth/mfa/enrolment/start', [
            'enrolment_token' => $token,
            'current_password' => $password.'wrong',
        ])->assertUnprocessable();

        // 4. Start with the right password -> 201 secret + QR.
        $started = $this->postJson('/api/v1/auth/mfa/enrolment/start', [
            'enrolment_token' => $token,
            'current_password' => $password,
        ])->assertCreated();
        $secret = (string) $started->json('secret');
        $this->assertNotSame('', $secret);
        $this->assertNotSame('', (string) $started->json('qr_code_svg'));

        // 5. Confirm with a wrong code -> 422; with the live TOTP -> 200.
        $this->postJson('/api/v1/auth/mfa/enrolment/confirm', [
            'enrolment_token' => $token,
            'code' => '000000',
        ])->assertUnprocessable();
        $this->postJson('/api/v1/auth/mfa/enrolment/confirm', [
            'enrolment_token' => $token,
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertOk()->assertJsonPath('enrolled', true);
        $this->assertNotNull($user->fresh()->two_factor_confirmed_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.mfa_enrollment_confirmed']);

        // 6. Now enrolled: login is the normal MFA challenge (202), not
        // the 403 — and completing it signs the admin in (200).
        // Fortify's TOTP verification is replay-proof (verifyKeyNewer):
        // the code used at confirm cannot be reused in the same 30s
        // window, so wait for the next window before challenging.
        sleep(30 - (time() % 30) + 1);
        $challenge = $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertAccepted();
        $this->postJson('/two-factor-challenge', [
            'challenge_id' => $challenge->json('challenge_id'),
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertOk();
        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_enforce_mode_still_blocks_a_second_unenrolled_admin(): void
    {
        config(['auth-security.mfa.enforce' => true]);
        [$first, $firstPassword] = $this->adminUser('admin-enrol-a');
        [$second, $secondPassword] = $this->adminUser('admin-enrol-b');

        // Enrol the first admin through the logged-out flow.
        $token = (string) $this->postJson('/login', ['email' => $first->email, 'password' => $firstPassword])
            ->assertForbidden()->json('enrolment_token');
        $secret = (string) $this->postJson('/api/v1/auth/mfa/enrolment/start', [
            'enrolment_token' => $token, 'current_password' => $firstPassword,
        ])->assertCreated()->json('secret');
        $this->postJson('/api/v1/auth/mfa/enrolment/confirm', [
            'enrolment_token' => $token,
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertOk();

        // The second admin never enrolled: still 403, with a token.
        $this->postJson('/login', ['email' => $second->email, 'password' => $secondPassword])
            ->assertForbidden()
            ->assertJsonPath('code', 'mfa_required')
            ->assertJsonStructure(['enrolment_token']);

        // And the enrolled first admin is NOT 403 any more.
        $this->postJson('/login', ['email' => $first->email, 'password' => $firstPassword])->assertAccepted();
    }

    public function test_enrolment_confirm_without_start_is_rejected(): void
    {
        config(['auth-security.mfa.enforce' => true]);
        [$user, $password] = $this->adminUser('admin-enrol-c');

        $token = (string) $this->postJson('/login', ['email' => $user->email, 'password' => $password])
            ->assertForbidden()->json('enrolment_token');

        $this->postJson('/api/v1/auth/mfa/enrolment/confirm', [
            'enrolment_token' => $token,
            'code' => '123456',
        ])->assertStatus(409);
    }

    // ---------------------------------------------------------------- M1

    /**
     * Every /admin/* route must carry a route-level permission or role
     * gate, or be on the documented exemption list with the inline
     * check that still guards it. A new admin route without either
     * fails this test — add the gate, or justify the exemption here.
     */
    public function test_admin_routes_are_gated_or_explicitly_exempt(): void
    {
        $exempt = [
            // Scope-based review (manager/TL/HR/Admin OF THAT EMPLOYEE)
            // via AttendanceAuthorization::assertCanReviewEmployee —
            // no single permission or role expresses it.
            'api.v1.admin.idle-exclusions.store' => 'IdleExceptionService::createDirectExclusion asserts assertCanReviewEmployee',
            'api.v1.admin.idle-exclusions.revoke' => 'IdleExceptionService::revokeExclusion asserts assertCanReviewEmployee',
        ];

        $routes = \Illuminate\Support\Facades\Route::getRoutes();
        $ungated = [];
        $gated = 0;
        $adminTotal = 0;

        foreach ($routes as $route) {
            $uri = $route->uri();
            if (! str_contains($uri, 'admin')) {
                continue;
            }
            $adminTotal++;
            $name = (string) $route->getName();
            $middleware = $route->gatherMiddleware();
            $hasGate = false;
            foreach ($middleware as $item) {
                $item = (string) $item;
                if (str_starts_with($item, 'permission:') || str_starts_with($item, 'role:')
                    || str_contains($item, 'PermissionMiddleware') || str_contains($item, 'RoleMiddleware')) {
                    $hasGate = true;
                    break;
                }
            }
            if ($hasGate) {
                $gated++;
                continue;
            }
            if (isset($exempt[$name])) {
                continue;
            }
            $ungated[] = $route->methods()[0].' '.$uri.' ('.$name.')';
        }

        $this->assertGreaterThanOrEqual(41, $gated, 'Expected at least 41 gated admin routes.');
        $this->assertSame([], $ungated, 'Admin routes without a route-level gate or exemption: '.implode('; ', $ungated));
        $this->assertSame($adminTotal, $gated + count($exempt), 'Exemption list drifted: an exempt route is now gated (remove it) or a new admin route appeared.');
    }

    public function test_employee_cannot_reach_admin_configuration_routes(): void
    {
        $this->seed(DatabaseSeeder::class);
        [$user] = $this->createActiveEmployee('employee-admin-gate@example.test');
        $user->assignRole(Role::findByName('Employee', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        \Laravel\Sanctum\Sanctum::actingAs($user->fresh(), [], 'web');
        $this->getJson('/api/v1/admin/system-settings')->assertForbidden();
        $this->getJson('/api/v1/admin/policy-settings')->assertForbidden();
        $this->getJson('/api/v1/attendance/admin/records')->assertForbidden();
    }

    // ---------------------------------------------------------------- D

    public function test_production_check_reports_pass_when_healthy(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://eev-workforce-api.onrender.com',
            'mail.default' => 'hostinger',
            'queue.default' => 'database',
        ]);
        putenv('EEV_DESKTOP_ALLOW_LOOPBACK_HTTP=false');
        $_ENV['EEV_DESKTOP_ALLOW_LOOPBACK_HTTP'] = 'false';
        $ca = tempnam(sys_get_temp_dir(), 'aiven-ca-');
        file_put_contents((string) $ca, 'fake-ca');
        putenv('MYSQL_ATTR_SSL_CA='.$ca);
        $_ENV['MYSQL_ATTR_SSL_CA'] = $ca;

        try {
            $exit = Artisan::call('hrms:production-check', ['--json' => true]);
            $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            @unlink((string) $ca);
            putenv('MYSQL_ATTR_SSL_CA');
            unset($_ENV['MYSQL_ATTR_SSL_CA']);
            putenv('EEV_DESKTOP_ALLOW_LOOPBACK_HTTP');
            unset($_ENV['EEV_DESKTOP_ALLOW_LOOPBACK_HTTP']);
        }

        $this->assertSame(0, $exit, Artisan::output());
        $this->assertSame(0, $payload['failed']);
        $byCheck = collect($payload['checks'])->keyBy('check');
        $this->assertSame('PASS', $byCheck['debug']['status']);
        $this->assertSame('PASS', $byCheck['app-url']['status']);
        $this->assertSame('PASS', $byCheck['queue-connection']['status']);
        $this->assertSame('PASS', $byCheck['queue-jobs']['status']);
        $this->assertSame('PASS', $byCheck['storage-writable']['status']);
        $this->assertSame('PASS', $byCheck['smtp']['status']);
        $this->assertSame('PASS', $byCheck['db-cert']['status']);
    }

    public function test_production_check_fails_on_debug_and_log_mailer(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => true,
            'mail.default' => 'log',
            'queue.default' => 'database',
        ]);
        putenv('EEV_DESKTOP_ALLOW_LOOPBACK_HTTP=true');
        $_ENV['EEV_DESKTOP_ALLOW_LOOPBACK_HTTP'] = 'true';

        try {
            $exit = Artisan::call('hrms:production-check', ['--json' => true]);
            $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            putenv('EEV_DESKTOP_ALLOW_LOOPBACK_HTTP');
            unset($_ENV['EEV_DESKTOP_ALLOW_LOOPBACK_HTTP']);
        }

        $this->assertSame(1, $exit);
        $this->assertGreaterThanOrEqual(3, $payload['failed']);
        $byCheck = collect($payload['checks'])->keyBy('check');
        $this->assertSame('FAIL', $byCheck['debug']['status']);
        $this->assertSame('FAIL', $byCheck['smtp']['status']);
        $this->assertSame('FAIL', $byCheck['desktop-loopback-http']['status']);
    }
}
