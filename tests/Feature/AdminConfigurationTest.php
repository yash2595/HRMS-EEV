<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\AutomationControlService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Sanctum\Sanctum;
use PDO;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AdminConfigurationTest extends TestCase
{
    private ?string $previousConnection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $settings = [];
        foreach (['HOST', 'PORT', 'DATABASE', 'USERNAME', 'PASSWORD', 'SSL_CA'] as $key) {
            $settings[$key] = getenv('ORG_TEST_DB_'.$key) ?: null;
        }
        if (in_array(null, $settings, true)) {
            $this->markTestSkipped('The verified isolated MySQL environment is required.');
        }
        $this->assertSame('127.0.0.1', $settings['HOST']);
        $this->assertSame('13318', $settings['PORT']);
        $this->assertSame('eev_workforce_test', $settings['DATABASE']);
        $this->assertSame('eev_test_runner', $settings['USERNAME']);
        $this->previousConnection = config('database.default');
        config(['database.connections.admin_configuration_test' => [
            'driver' => 'mysql', 'host' => $settings['HOST'], 'port' => $settings['PORT'],
            'database' => $settings['DATABASE'], 'username' => $settings['USERNAME'],
            'password' => $settings['PASSWORD'], 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '', 'strict' => true, 'engine' => 'InnoDB', 'timezone' => '+00:00',
            'options' => [PDO::MYSQL_ATTR_SSL_CA => $settings['SSL_CA'], PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
        ]]);
        DB::purge('admin_configuration_test');
        DB::setDefaultConnection('admin_configuration_test');
        $identity = DB::selectOne('SELECT VERSION() version, DATABASE() schema_name, CURRENT_USER() account_name');
        $this->assertStringStartsWith('8.4.13', $identity->version);
        $this->assertSame('eev_workforce_test', $identity->schema_name);
        $this->assertSame('eev_test_runner@127.0.0.1', $identity->account_name);
        $this->assertNotEmpty(DB::selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value);
        $this->seed(DatabaseSeeder::class);
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->previousConnection !== null) {
            DB::rollBack();
            DB::setDefaultConnection($this->previousConnection);
            DB::purge('admin_configuration_test');
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
        parent::tearDown();
    }

    public function test_admin_can_version_notification_rule_and_stale_update_is_rejected(): void
    {
        $admin = $this->actor('Admin');
        $this->authenticate($admin, 'Admin');
        $this->getJson('/api/v1/admin/notification-rules')->assertOk()
            ->assertJsonPath('data.0.version', 0);
        $payload = $this->payload();
        $this->putJson('/api/v1/admin/notification-rules/approval.reminder', $payload)
            ->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.after_minutes', 30);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'system.notification_rule.configured')->count());
        $this->putJson('/api/v1/admin/notification-rules/approval.reminder', $payload)->assertStatus(409);
        $this->putJson('/api/v1/admin/notification-rules/approval.reminder', [
            ...$payload, 'expected_version' => 1, 'after_minutes' => 45,
        ])->assertOk()->assertJsonPath('data.version', 2);
        $this->getJson('/api/v1/admin/notification-rules/approval.reminder/history')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.1.status', 'retired');
    }

    public function test_non_admin_roles_and_admin_outside_admin_workspace_are_denied(): void
    {
        foreach (['Employee', 'Team Leader', 'Manager', 'HR'] as $role) {
            $user = $this->actor($role);
            $this->authenticate($user, $role);
            $this->getJson('/api/v1/admin/notification-rules')->assertForbidden();
            $this->putJson('/api/v1/admin/notification-rules/approval.reminder', $this->payload())
                ->assertForbidden();
            $this->getJson('/api/v1/admin/automations')->assertForbidden();
            $this->putJson('/api/v1/admin/automations/approval_reminders', [
                'expected_version' => 0, 'enabled' => true, 'current_password' => 'TestPassword!123456',
                'reason' => 'Enable the approved reporting manager reminder schedule.',
            ])->assertForbidden();
        }
        $admin = $this->actor('Admin');
        $admin->assignRole(Role::findByName('HR', 'web'));
        $this->authenticate($admin, 'Admin');
        $this->getJson('/api/v1/me/workspaces')->assertOk()->assertJsonCount(1, 'data.workspaces')
            ->assertJsonPath('data.active_workspace.name', 'Admin');
        $this->withSession(['auth.active_workspace_role_id' => [
            'user_id' => (int) $admin->id,
            'role_id' => (int) Role::findByName('HR', 'web')->id,
        ]]);
        $this->getJson('/api/v1/admin/system-settings')->assertStatus(409)
            ->assertJsonPath('code', 'workspace_invalidated');
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => Role::findByName('HR', 'web')->id])->assertNotFound();
    }

    public function test_invalid_keys_channels_timings_and_password_do_not_change_configuration(): void
    {
        $admin = $this->actor('Admin');
        $this->authenticate($admin, 'Admin');
        $this->putJson('/api/v1/admin/notification-rules/unapproved.event', $this->payload())->assertNotFound();
        $this->putJson('/api/v1/admin/notification-rules/approval.reminder', [
            ...$this->payload(), 'channels' => ['email'],
        ])->assertStatus(422);
        $this->putJson('/api/v1/admin/notification-rules/approval.reminder', [
            ...$this->payload(), 'after_minutes' => 0,
        ])->assertStatus(422);
        $this->putJson('/api/v1/admin/notification-rules/approval.reminder', [
            ...$this->payload(), 'current_password' => 'incorrect',
        ])->assertStatus(422);
        $this->putJson('/api/v1/admin/notification-rules/approval.reminder', [
            ...$this->payload(), 'external_secret_reference' => 'not-allowed',
        ])->assertStatus(422);
        $this->assertSame(0, DB::table('notification_rules')->where('event_key', 'approval.reminder')->count());
        $this->getJson('/api/v1/admin/system-settings')->assertOk()
            ->assertJsonMissingPath('data.security.secret');
    }

    public function test_mfa_enabled_admin_requires_valid_fresh_code(): void
    {
        $admin = $this->actor('Admin');
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
        $admin->forceFill([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
            'two_factor_confirmed_at' => now('UTC'),
        ])->save();
        $this->authenticate($admin->fresh(), 'Admin');
        $admin = $admin->fresh();
        $this->withSession(['auth.mfa_verified' => [
            'user_id' => $admin->getKey(),
            'secret_digest' => hash('sha256', (string) $admin->two_factor_secret),
            'confirmed_at' => $admin->two_factor_confirmed_at->format('Y-m-d H:i:s.u'),
        ]]);
        $endpoint = '/api/v1/admin/notification-rules/approval.reminder';
        $this->putJson($endpoint, $this->payload())->assertStatus(422)->assertJsonValidationErrors('mfa_code');
        $this->putJson($endpoint, [...$this->payload(), 'mfa_code' => '000000'])
            ->assertStatus(422)->assertJsonValidationErrors('mfa_code');
        $code = app(Google2FA::class)->getCurrentOtp($secret);
        $this->putJson($endpoint, [...$this->payload(), 'mfa_code' => $code])
            ->assertOk()->assertJsonPath('data.version', 1);
        $this->putJson($endpoint, [...$this->payload(), 'expected_version' => 1, 'mfa_code' => $code])
            ->assertStatus(422)->assertJsonValidationErrors('mfa_code');
    }

    public function test_automation_rules_are_admin_controlled_and_scheduled_execution_is_idempotent(): void
    {
        $admin = $this->actor('Admin');
        $this->authenticate($admin, 'Admin');
        $this->getJson('/api/v1/admin/automations')->assertOk()->assertJsonCount(3, 'data');

        $payload = [
            'expected_version' => 0,
            'enabled' => true,
            'current_password' => 'TestPassword!123456',
            'reason' => 'Enable the approved session summary reminder schedule.',
        ];
        $configured = $this->putJson('/api/v1/admin/automations/work_summary_reminders', $payload)
            ->assertOk()->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.type', 'work_summary_reminders');
        $ruleId = (int) $configured->json('data.id');
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'automation.rule.configured')->count());

        $automations = app(AutomationControlService::class);
        $this->assertSame(1, $automations->runDue());
        $this->assertSame(0, $automations->runDue());
        $executions = DB::table('automation_executions')->where('automation_rule_id', $ruleId)->get();
        $this->assertCount(1, $executions);
        $this->assertSame('succeeded', $executions->first()->status);

        $this->putJson('/api/v1/admin/automations/work_summary_reminders', [
            ...$payload, 'expected_version' => 0, 'enabled' => false,
        ])->assertStatus(409);
        $this->putJson('/api/v1/admin/automations/leave_approval_reminders', $payload)->assertNotFound();
        $this->putJson('/api/v1/admin/automations/approval_reminders', [
            ...$payload, 'after_minutes' => 1,
        ])->assertStatus(422);
    }

    public function test_automation_retries_have_a_global_two_retry_limit_per_execution_lineage(): void
    {
        $admin = $this->actor('Admin');
        $this->authenticate($admin, 'Admin');
        $payload = [
            'expected_version' => 0, 'enabled' => true,
            'current_password' => 'TestPassword!123456',
            'reason' => 'Enable the approved attendance exception reminder schedule.',
        ];
        $ruleId = (int) $this->putJson('/api/v1/admin/automations/attendance_exception_reminders', $payload)
            ->assertOk()->json('data.id');
        $now = CarbonImmutable::now('UTC');
        $rootId = DB::table('automation_executions')->insertGetId([
            'automation_rule_id' => $ruleId, 'idempotency_key' => hash('sha256', 'automation-root-'.bin2hex(random_bytes(12))),
            'status' => 'failed', 'attempt_count' => 1,
            'failure_code' => 'reminder_execution_failed', 'triggered_at_utc' => $now->subMinute(),
            'started_at_utc' => $now->subMinute(), 'completed_at_utc' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $proof = ['current_password' => 'TestPassword!123456'];
        $first = app(AutomationControlService::class)->retry($admin, $rootId, $proof);
        $this->failRetry($first['id'], $now);
        $second = app(AutomationControlService::class)->retry($admin, $rootId, $proof);
        $this->failRetry($second['id'], $now);

        $this->postJson('/api/v1/admin/automations/executions/'.$second['id'].'/retry', $proof)
            ->assertStatus(409);
        $this->assertSame(2, DB::table('automation_executions')->where('source_entity_type', 'retry_of')
            ->where('source_entity_id', $rootId)->count());
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'automation.execution.retry_queued')->count());
    }

    public function test_mfa_enabled_admin_must_confirm_automation_changes_with_a_fresh_code(): void
    {
        $admin = $this->actor('Admin');
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
        $admin->forceFill([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
            'two_factor_confirmed_at' => now('UTC'),
        ])->save();
        $this->authenticate($admin->fresh(), 'Admin');
        $admin = $admin->fresh();
        $this->withSession(['auth.mfa_verified' => [
            'user_id' => $admin->getKey(),
            'secret_digest' => hash('sha256', (string) $admin->two_factor_secret),
            'confirmed_at' => $admin->two_factor_confirmed_at->format('Y-m-d H:i:s.u'),
        ]]);
        $endpoint = '/api/v1/admin/automations/approval_reminders';
        $payload = [
            'expected_version' => 0, 'enabled' => true,
            'current_password' => 'TestPassword!123456',
            'reason' => 'Enable the approved reporting manager reminder schedule.',
        ];
        $this->putJson($endpoint, $payload)->assertStatus(422)->assertJsonValidationErrors('mfa_code');
        $this->putJson($endpoint, [...$payload, 'mfa_code' => '000000'])
            ->assertStatus(422)->assertJsonValidationErrors('mfa_code');
        $code = app(Google2FA::class)->getCurrentOtp($secret);
        $this->putJson($endpoint, [...$payload, 'mfa_code' => $code])->assertOk();
        $this->putJson($endpoint, [...$payload, 'mfa_code' => $code])->assertStatus(422)
            ->assertJsonValidationErrors('mfa_code');
    }

    private function payload(): array
    {
        return [
            'expected_version' => 0, 'enabled' => true, 'channels' => ['in_app'],
            'after_minutes' => 30, 'repeat_minutes' => 60, 'delay_minutes' => 0,
            'current_password' => 'TestPassword!123456', 'reason' => 'Adjust reminder timing for approved operations.',
        ];
    }

    private function failRetry(int $executionId, CarbonImmutable $now): void
    {
        DB::table('automation_executions')->where('id', $executionId)->update([
            'status' => 'failed', 'attempt_count' => 1, 'failure_code' => 'reminder_execution_failed',
            'started_at_utc' => $now, 'completed_at_utc' => $now, 'updated_at' => $now,
        ]);
    }

    private function actor(string $role): User
    {
        $suffix = strtoupper(bin2hex(random_bytes(5)));
        $department = Department::query()->create(['code' => 'CFG-'.$suffix, 'name' => 'Configuration '.$suffix]);
        $designation = Designation::query()->create(['department_id' => $department->id,
            'code' => 'CFG-'.$suffix, 'name' => 'Configuration role '.$suffix]);
        $user = User::query()->create([
            'name' => 'Config '.$role, 'email' => bin2hex(random_bytes(8)).'@example.test',
            'password' => 'TestPassword!123456',
        ]);
        $user->forceFill(['account_status' => 'active', 'email_verified_at' => now('UTC'),
            'must_change_password' => false, 'password_changed_at' => now('UTC')])->save();
        $user->assignRole(Role::findByName($role, 'web'));
        Employee::query()->create(['user_id' => $user->id, 'designation_id' => $designation->id,
            'employee_number' => 'CFG-'.strtoupper(bin2hex(random_bytes(5))),
            'employment_started_at' => now('UTC')->subYear()->toDateString()]);

        return $user;
    }

    private function authenticate(User $user, string $role): void
    {
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($user, $role);
        Sanctum::actingAs($user, [], 'web');
    }
}
