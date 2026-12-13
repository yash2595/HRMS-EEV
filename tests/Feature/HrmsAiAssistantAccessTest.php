<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\User;
use App\Services\Ai\LocalOllamaClient;
use App\Services\Attendance\DailyTcrEvidenceReader;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PDO;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HrmsAiAssistantAccessTest extends TestCase
{
    private ?string $previousConnection = null;

    private bool $transactionStarted = false;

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
        config(['database.connections.hrms_ai_test' => [
            'driver' => 'mysql', 'host' => $settings['HOST'], 'port' => $settings['PORT'],
            'database' => $settings['DATABASE'], 'username' => $settings['USERNAME'],
            'password' => $settings['PASSWORD'], 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '', 'strict' => true, 'engine' => 'InnoDB', 'timezone' => '+00:00',
            'options' => [PDO::MYSQL_ATTR_SSL_CA => $settings['SSL_CA'], PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
        ]]);
        DB::purge('hrms_ai_test');
        DB::setDefaultConnection('hrms_ai_test');

        $identity = DB::selectOne('SELECT VERSION() version, DATABASE() schema_name, CURRENT_USER() account_name');
        $this->assertSame('8.4.13', $identity->version);
        $this->assertSame('eev_workforce_test', $identity->schema_name);
        $this->assertSame('eev_test_runner@127.0.0.1', $identity->account_name);
        $this->assertNotEmpty(DB::selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value);
        $grants = collect(DB::select('SHOW GRANTS'))->map(static fn (object $grant): string => (string) array_values((array) $grant)[0])->implode(' ');
        $this->assertStringContainsString('eev_workforce_test', $grants);
        $this->assertStringNotContainsString('ALL PRIVILEGES ON *.*', $grants);

        $this->seed(DatabaseSeeder::class);
        DB::beginTransaction();
        $this->transactionStarted = true;
    }

    protected function tearDown(): void
    {
        if ($this->previousConnection !== null) {
            if ($this->transactionStarted) {
                DB::rollBack();
            }
            DB::setDefaultConnection($this->previousConnection);
            DB::purge('hrms_ai_test');
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
        parent::tearDown();
    }

    public function test_ai_routes_require_authentication_and_the_active_workspace_permission(): void
    {
        $this->getJson('/api/v1/ai/capabilities')->assertUnauthorized();
        $user = $this->actorWithEmployeeAndManagerWorkspaces();

        $this->authenticate($user, 'Employee');
        $this->getJson('/api/v1/ai/capabilities')->assertOk()
            ->assertJsonPath('data.features.finance_insights.available', false);
        $this->postJson('/api/v1/ai/assist', ['feature' => 'finance_insights', 'project_id' => 1])
            ->assertForbidden();

        $managerRole = Role::findByName('Manager', 'web');
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => $managerRole->getKey()])
            ->assertOk()->assertJsonPath('data.active_workspace.name', 'Manager');
        $this->getJson('/api/v1/ai/capabilities')->assertOk()
            ->assertJsonPath('data.features.finance_insights.available', true);
    }

    public function test_tcr_endpoint_returns_reviewable_evidence_linked_suggestion_without_persisting_it(): void
    {
        config(['hrms_ai.enabled' => true]);
        $user = $this->actorWithEmployeeAndManagerWorkspaces();
        $this->authenticate($user, 'Employee');

        $evidence = $this->createMock(DailyTcrEvidenceReader::class);
        $evidence->expects($this->once())->method('forEmployeeOnWorkDate')->with(
            $this->isInstanceOf(User::class), $this->isType('int'), '2026-12-04', $this->isInstanceOf(CarbonImmutable::class),
        )->willReturn(['session_summaries' => [[
            'id' => 810, 'completed_work' => 'Reviewed a synthetic attendance discrepancy.',
            'regular_minutes' => 480, 'overtime_minutes' => 20,
        ]]]);
        $ollama = $this->createMock(LocalOllamaClient::class);
        $ollama->expects($this->once())->method('generate')->willReturn(['description' => 'Reviewed the recorded attendance discrepancy.']);
        $this->app->instance(DailyTcrEvidenceReader::class, $evidence);
        $this->app->instance(LocalOllamaClient::class, $ollama);

        $this->postJson('/api/v1/ai/assist', ['feature' => 'tcr_draft', 'work_date' => '2026-12-04'])
            ->assertOk()->assertJsonPath('data.saved', false)
            ->assertJsonPath('data.requires_human_review', true)
            ->assertJsonPath('data.source_references.0.id', 810)
            ->assertJsonPath('data.description', 'Reviewed the recorded attendance discrepancy.');
    }

    private function actorWithEmployeeAndManagerWorkspaces(): User
    {
        $suffix = strtoupper(bin2hex(random_bytes(5)));
        $department = Department::query()->create(['code' => 'AI-'.$suffix, 'name' => 'AI test '.$suffix]);
        $designation = Designation::query()->create(['department_id' => $department->id, 'code' => 'AI-'.$suffix, 'name' => 'AI test role '.$suffix]);
        $user = User::query()->create([
            'name' => 'Synthetic AI test', 'email' => strtolower($suffix).'@example.test', 'password' => 'TestPassword!123456',
        ]);
        $user->forceFill([
            'account_status' => 'active', 'email_verified_at' => now('UTC'),
            'must_change_password' => false, 'password_changed_at' => now('UTC'),
        ])->save();
        $user->assignRole(Role::findByName('Employee', 'web'));
        $user->assignRole(Role::findByName('Manager', 'web'));
        Employee::query()->create([
            'user_id' => $user->id, 'designation_id' => $designation->id,
            'employee_number' => 'AI-'.$suffix, 'employment_started_at' => now('UTC')->subYear()->toDateString(),
        ]);

        return $user;
    }

    private function authenticate(User $user, string $role): void
    {
        Auth::forgetGuards();
        $roleModel = $user->roles()->where('roles.name', $role)->where('roles.guard_name', 'web')->firstOrFail();
        $this->withSession(['auth.active_workspace_role_id' => [
            'user_id' => (int) $user->getKey(), 'role_id' => (int) $roleModel->getKey(),
        ]]);
        $this->selectWorkspaceForTest($user, $role);
        Sanctum::actingAs($user, [], 'web');
    }
}
