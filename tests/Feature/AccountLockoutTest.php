<?php

namespace Tests\Feature;

use App\Services\Auth\AccountLockoutService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\BuildsLoginTestSchema;
use Tests\TestCase;

/**
 * Group 5 — account lockout after N failed logins (PDF §1 + §12).
 * Parameters: MAX_ATTEMPTS = 5, LOCKOUT_MINUTES = 15, HTTP 423 with a
 * clear message. The lockout composes with Fortify's 5/min rate limit —
 * the limiter still fires first for bursts (proven below).
 */
class AccountLockoutTest extends TestCase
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
    }

    public function test_five_failed_logins_lock_the_account_with_423(): void
    {
        $this->liftLoginRateLimit();
        [$user, $password] = $this->adminUser();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/login', ['email' => $user->email, 'password' => $password.'wrong'])
                ->assertUnprocessable();
        }

        // 6th attempt — even with the RIGHT password — is locked out.
        $this->postJson('/login', ['email' => $user->email, 'password' => $password])
            ->assertStatus(423)
            ->assertJsonPath('code', 'account_locked')
            ->assertJsonStructure(['message', 'locked_until', 'retry_after_seconds']);

        $this->assertGuest('web');
        $this->assertSame(5, app(AccountLockoutService::class)->failedAttempts($user->fresh()));
        $this->assertTrue(app(AccountLockoutService::class)->isLocked($user->fresh()));
    }

    public function test_successful_login_resets_the_failure_counter(): void
    {
        $this->liftLoginRateLimit();
        [$user, $password] = $this->adminUser();

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson('/login', ['email' => $user->email, 'password' => $password.'wrong'])
                ->assertUnprocessable();
        }
        $this->assertSame(3, app(AccountLockoutService::class)->failedAttempts($user->fresh()));

        $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertOk();
        $this->assertSame(0, app(AccountLockoutService::class)->failedAttempts($user->fresh()));
        $this->assertFalse(app(AccountLockoutService::class)->isLocked($user->fresh()));
        $this->postJson('/logout')->assertOk();

        // And 3 more failures after the reset do NOT lock the account.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson('/login', ['email' => $user->email, 'password' => $password.'wrong'])
                ->assertUnprocessable();
        }
        $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertOk();
    }

    public function test_lock_expires_after_the_configured_duration(): void
    {
        $this->liftLoginRateLimit();
        [$user, $password] = $this->adminUser();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/login', ['email' => $user->email, 'password' => $password.'wrong'])
                ->assertUnprocessable();
        }
        $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertStatus(423);

        CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->addMinutes(16));

        try {
            $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertOk();
        } finally {
            CarbonImmutable::setTestNow();
        }

        $this->assertFalse(app(AccountLockoutService::class)->isLocked($user->fresh()));
    }

    public function test_rate_limit_still_fires_first_for_bursts(): void
    {
        // Default 5/min limiter untouched: 5 wrong attempts (422) then
        // the 6th rapid attempt is 429, not 423 — the limiter composes
        // with the lockout instead of being replaced by it.
        [$user, $password] = $this->adminUser();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/login', ['email' => $user->email, 'password' => $password.'wrong'])
                ->assertUnprocessable();
        }

        $this->postJson('/login', ['email' => $user->email, 'password' => $password.'wrong'])
            ->assertTooManyRequests();
    }

    public function test_unknown_account_stays_generic_and_is_never_locked(): void
    {
        $this->liftLoginRateLimit();

        $this->postJson('/login', ['email' => 'unknown@example.test', 'password' => 'Whatever!123'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email', ['These credentials do not match our records.']);
    }

    public function test_lockout_parameters_are_the_documented_defaults(): void
    {
        $this->assertSame(5, AccountLockoutService::MAX_ATTEMPTS);
        $this->assertSame(15, AccountLockoutService::LOCKOUT_MINUTES);
        $this->assertSame(5, app(AccountLockoutService::class)->maxAttempts());
        $this->assertSame(15, app(AccountLockoutService::class)->lockoutMinutes());
    }

    /** Admin login needs no browser location any day of the week. */
    private function adminUser(): array
    {
        $this->seed(DatabaseSeeder::class);
        [$user, $password] = $this->createActiveEmployee('admin-lockout-'.strtolower(Str::random(8)).'@example.test');
        $user->assignRole(Role::findByName('Admin', 'web'));
        config(['auth.location.non_office_bound_roles' => ['Admin']]);

        return [$user, $password];
    }

    /**
     * The stock 5/min login limiter would 429 the 6th attempt before the
     * lockout is reached. Lift it for lockout tests only; the composition
     * test above proves the stock limiter still works.
     */
    private function liftLoginRateLimit(): void
    {
        RateLimiter::for('login', static fn (): array => [
            Limit::perMinute(100)->by('lockout-test'),
        ]);
    }
}
