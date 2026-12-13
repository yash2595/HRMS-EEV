<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Office;
use App\Models\ReportingRelationship;
use App\Models\Team;
use App\Models\TeamLeadAssignment;
use App\Models\TeamMember;
use App\Models\User;
use App\Services\Employees\EmployeeArchiveService;
use App\Services\Employees\ReportingRelationshipService;
use App\Services\Employees\TeamLeadershipService;
use App\Services\Employees\TeamMembershipService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Sanctum\Sanctum;
use PDO;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class OrganizationManagementTest extends TestCase
{
    private ?object $connection = null;

    private ?string $previousConnection = null;

    /** @var array<string, list<int>> */
    private array $created = [
        'users' => [], 'employees' => [], 'departments' => [], 'designations' => [], 'offices' => [], 'teams' => [],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $settings = [
            'host' => getenv('ORG_TEST_DB_HOST') ?: null,
            'port' => getenv('ORG_TEST_DB_PORT') ?: null,
            'database' => getenv('ORG_TEST_DB_DATABASE') ?: null,
            'username' => getenv('ORG_TEST_DB_USERNAME') ?: null,
            'password' => getenv('ORG_TEST_DB_PASSWORD') ?: null,
            'ssl_ca' => getenv('ORG_TEST_DB_SSL_CA') ?: null,
        ];

        if (in_array(null, $settings, true)) {
            $this->markTestSkipped('The established isolated MySQL environment is required.');
        }

        $this->previousConnection = config('database.default');
        config(['database.connections.organization_management_test' => [
            'driver' => 'mysql',
            'host' => $settings['host'],
            'port' => $settings['port'],
            'database' => $settings['database'],
            'username' => $settings['username'],
            'password' => $settings['password'],
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => 'InnoDB',
            'timezone' => '+00:00',
            'options' => [
                PDO::MYSQL_ATTR_SSL_CA => $settings['ssl_ca'],
                PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
            ],
        ]]);
        DB::purge('organization_management_test');
        DB::setDefaultConnection('organization_management_test');
        $this->connection = DB::connection('organization_management_test');

        $identity = $this->connection->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');
        $this->assertSame('eev_workforce_test', $identity->schema_name);
        $this->assertNotSame('eev_workforce', $identity->schema_name);
        $this->assertSame('eev_test_runner', explode('@', $identity->account_name)[0]);
        $cipher = $this->connection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        $this->assertNotEmpty($cipher->Value ?? null, 'Organization integration tests require verified TLS.');
        $this->assertSame(154, (int) $this->connection->table('information_schema.tables')
            ->where('table_schema', $settings['database'])->where('table_type', 'BASE TABLE')->count());

        $this->seed(DatabaseSeeder::class);
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            if ($this->created['users'] !== [] || $this->created['employees'] !== []) {
                $this->connection->table('audit_logs')
                    ->whereIn('actor_user_id', $this->created['users'] === [] ? [0] : $this->created['users'])
                    ->orWhere(function ($query): void {
                        $query->where('entity_type', 'employee')
                            ->whereIn('entity_id', $this->created['employees'] === [] ? [0] : $this->created['employees']);
                    })->delete();
            }
            if ($this->created['employees'] !== []) {
                $this->connection->table('employee_invitations')->whereIn('employee_id', $this->created['employees'])->delete();
                $this->connection->table('employee_wfh_requests')->whereIn('employee_id', $this->created['employees'])->delete();
                $this->connection->table('official_duty_intervals')->whereIn('employee_id', $this->created['employees'])->delete();
                $this->connection->table('official_duty_requests')->whereIn('employee_id', $this->created['employees'])->delete();
                $this->connection->table('system_access_sessions')->whereIn('employee_id', $this->created['employees'])->delete();
                $this->connection->table('desktop_devices')->whereIn('employee_id', $this->created['employees'])->delete();
            }
            if ($this->created['users'] !== []) {
                $this->connection->table('notifications')->where('notifiable_type', User::class)
                    ->whereIn('notifiable_id', $this->created['users'])->delete();
                $this->connection->table('sessions')->whereIn('user_id', $this->created['users'])->delete();
                $this->connection->table('personal_access_tokens')->where('tokenable_type', User::class)
                    ->whereIn('tokenable_id', $this->created['users'])->delete();
            }
            if ($this->created['users'] !== []) {
                $this->connection->table('audit_logs')->whereIn('actor_user_id', $this->created['users'])->delete();
            }
            if ($this->created['employees'] !== [] || $this->created['teams'] !== []) {
                $this->connection->table('team_lead_assignments')
                    ->whereIn('employee_id', $this->created['employees'] === [] ? [0] : $this->created['employees'])
                    ->orWhereIn('team_id', $this->created['teams'] === [] ? [0] : $this->created['teams'])
                    ->delete();
            }
            if ($this->created['employees'] !== []) {
                $this->connection->table('reporting_relationships')
                    ->whereIn('employee_id', $this->created['employees'])
                    ->orWhereIn('reports_to_employee_id', $this->created['employees'])->delete();
                $this->connection->table('team_members')->whereIn('employee_id', $this->created['employees'])->delete();
                $this->connection->table('employees')->whereIn('id', $this->created['employees'])->delete();
            }
            if ($this->created['users'] !== []) {
                $this->connection->table('model_has_roles')->where('model_type', User::class)->whereIn('model_id', $this->created['users'])->delete();
                $this->connection->table('users')->whereIn('id', $this->created['users'])->delete();
            }
            foreach (['teams', 'designations', 'offices', 'departments'] as $table) {
                if ($this->created[$table] !== []) {
                    $this->connection->table($table)->whereIn('id', $this->created[$table])->delete();
                }
            }
        }

        DB::setDefaultConnection($this->previousConnection ?? 'sqlite');
        DB::purge('organization_management_test');
        parent::tearDown();
    }

    public function test_admin_can_manage_organization_catalog_with_safe_validation_and_archival(): void
    {
        $base = $this->createOrganization();
        $admin = $this->createEmployee($base['designation'], $base['office'], 'Admin');
        $admin['user']->forceFill(['password' => 'geofence-test-password'])->save();
        $this->authenticate($admin['user'], 'Admin');

        $department = $this->postJson('/api/v1/organization/departments', [
            'code' => $this->code('DEP'), 'name' => 'Research '.$this->suffix(),
        ])->assertCreated()->json('data');
        $this->assertSame('active', $department['status']);
        $this->assertGreaterThan(0, $this->getJson('/api/v1/organization/departments?q=Research')->assertOk()->json('meta.total'));

        $designation = $this->postJson('/api/v1/organization/designations', [
            'department_id' => $department['id'], 'code' => $this->code('DSG'), 'name' => 'Research lead',
        ])->assertCreated()->json('data');
        $officeCode = $this->code('OFF');
        $this->postJson('/api/v1/organization/offices', [
            'code' => $officeCode, 'name' => 'Research office', 'latitude' => 19.076,
        ])->assertUnprocessable()->assertJsonValidationErrors('geofence');

        $office = $this->postJson('/api/v1/organization/offices', [
            'code' => $officeCode,
            'name' => 'Research office',
            'city' => 'Pune',
            'country_code' => 'IN',
            'latitude' => 18.5204,
            'longitude' => 73.8567,
            'geofence_radius_meters' => 250,
            'current_password' => 'geofence-test-password',
            'change_reason' => 'Initial verified office geofence setup',
        ])->assertCreated()->json('data');
        Role::findByName('Admin', 'web')->revokePermissionTo('organization.offices.geofence.manage');
        $this->patchJson('/api/v1/organization/offices/'.$office['id'], ['geofence_radius_meters' => 300])->assertForbidden();
        Role::findByName('Admin', 'web')->givePermissionTo('organization.offices.geofence.manage');
        $this->patchJson('/api/v1/organization/offices/'.$office['id'], [
            'geofence_radius_meters' => 300,
            'current_password' => 'geofence-test-password',
            'change_reason' => 'Approved office radius adjustment',
        ])
            ->assertOk()->assertJsonPath('data.geofence_radius_meters', 300);
        $audit = $this->connection->table('audit_logs')->where('action', 'organization.offices.updated')
            ->where('entity_id', $office['id'])->orderByDesc('id')->first();
        $this->assertSame(250, json_decode($audit->before_state, true)['geofence_radius_meters']);
        $this->assertSame(300, json_decode($audit->after_state, true)['geofence_radius_meters']);
        $this->assertSame('Approved office radius adjustment', json_decode($audit->after_state, true)['change_reason']);
        $team = $this->postJson('/api/v1/organization/teams', [
            'department_id' => $department['id'], 'office_id' => $office['id'],
            'code' => $this->code('TEM'), 'name' => 'Research operations',
        ])->assertCreated()->json('data');
        $this->patchJson('/api/v1/organization/teams/'.$team['id'], ['name' => 'Research operations updated'])
            ->assertOk()->assertJsonPath('data.name', 'Research operations updated');

        $this->deleteJson('/api/v1/organization/departments/'.$department['id'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_geofence_mutations_require_admin_workspace_reauthentication_and_audited_reason(): void
    {
        $base = $this->createOrganization();
        $admin = $this->createEmployee($base['designation'], $base['office'], 'Admin');
        $hr = $this->createEmployee($base['designation'], $base['office'], 'HR');
        $admin['user']->forceFill(['password' => 'geofence-test-password'])->save();
        $hrRole = Role::findByName('HR', 'web');
        $hrRole->givePermissionTo('organization.offices.geofence.manage');

        try {
            $this->authenticate($admin['user'], 'Admin');
            $office = $this->postJson('/api/v1/organization/offices', [
                'code' => $this->code('OFF'), 'name' => 'Admin geofence office',
                'latitude' => 12.9716, 'longitude' => 77.5946, 'geofence_radius_meters' => 150,
                'current_password' => 'geofence-test-password', 'change_reason' => 'Initial approved geofence',
            ])->assertCreated()->json('data');

            $this->authenticate($hr['user'], 'HR');
            $this->getJson('/api/v1/organization/offices?q='.urlencode($office['code']))->assertOk()
                ->assertJsonMissingPath('data.0.latitude')->assertJsonMissingPath('data.0.longitude')
                ->assertJsonMissingPath('data.0.geofence_radius_meters');
            $this->patchJson('/api/v1/organization/offices/'.$office['id'], [
                'latitude' => 13.0, 'longitude' => 77.6, 'geofence_radius_meters' => 200,
                'current_password' => 'geofence-test-password', 'change_reason' => 'Attempted HR geofence change',
            ])->assertForbidden();
            $this->patchJson('/api/v1/organization/offices/'.$office['id'], [
                'status' => 'inactive', 'current_password' => 'geofence-test-password',
                'change_reason' => 'Attempted HR enforcement change',
            ])->assertForbidden();
            $this->postJson('/api/v1/organization/offices', [
                'code' => $this->code('OFF'), 'name' => 'Unauthorized HR office', 'country_code' => 'IN',
                'latitude' => 13.0, 'longitude' => 77.6, 'geofence_radius_meters' => 200,
                'current_password' => 'geofence-test-password', 'change_reason' => 'Attempted HR geofence creation',
            ])->assertForbidden();
            $this->deleteJson('/api/v1/organization/offices/'.$office['id'])->assertForbidden();

            foreach (['Manager', 'Team Leader', 'Employee'] as $roleName) {
                $nonAdmin = $this->createEmployee($base['designation'], $base['office'], $roleName);
                $this->authenticate($nonAdmin['user'], $roleName);
                $this->patchJson('/api/v1/organization/offices/'.$office['id'], [
                    'latitude' => 13.0, 'longitude' => 77.6, 'geofence_radius_meters' => 200,
                    'current_password' => 'geofence-test-password', 'change_reason' => 'Attempted non-admin change',
                ])->assertForbidden();
                $this->postJson('/api/v1/organization/offices', [
                    'code' => $this->code('OFF'), 'name' => 'Unauthorized '.$roleName.' office', 'country_code' => 'IN',
                    'latitude' => 13.0, 'longitude' => 77.6, 'geofence_radius_meters' => 200,
                    'current_password' => 'geofence-test-password', 'change_reason' => 'Attempted non-admin office creation',
                ])->assertForbidden();
            }

            $this->authenticate($admin['user'], 'Admin');
            $this->getJson('/api/v1/organization/offices?q='.urlencode($office['code']))->assertOk()
                ->assertJsonPath('data.0.latitude', '12.9716000')->assertJsonPath('data.0.longitude', '77.5946000')
                ->assertJsonPath('data.0.geofence_radius_meters', 150);
            $this->patchJson('/api/v1/organization/offices/'.$office['id'], [
                'latitude' => 13.0, 'longitude' => 77.6, 'geofence_radius_meters' => 200,
                'change_reason' => 'Missing re-authentication proof',
            ])->assertUnprocessable()->assertJsonValidationErrors('current_password');
            $this->patchJson('/api/v1/organization/offices/'.$office['id'], [
                'latitude' => 13.0, 'longitude' => 77.6, 'geofence_radius_meters' => 200,
                'current_password' => 'wrong-password', 'change_reason' => 'Rejected invalid password proof',
            ])->assertUnprocessable()->assertJsonValidationErrors('current_password');
            $this->patchJson('/api/v1/organization/offices/'.$office['id'], [
                'latitude' => 13.0, 'longitude' => 77.6, 'geofence_radius_meters' => 200,
                'current_password' => 'geofence-test-password', 'change_reason' => '   ',
            ])->assertUnprocessable()->assertJsonValidationErrors('change_reason');

            $this->patchJson('/api/v1/organization/offices/'.$office['id'], [
                'latitude' => 13.0, 'longitude' => 77.6, 'geofence_radius_meters' => 200,
                'current_password' => 'geofence-test-password', 'change_reason' => 'Verified Admin location update',
            ])->assertOk();
            $audit = $this->connection->table('audit_logs')->where('action', 'organization.offices.updated')
                ->where('entity_id', $office['id'])->orderByDesc('id')->first();
            $this->assertSame('Verified Admin location update', json_decode($audit->after_state, true)['change_reason']);
            $this->assertStringNotContainsString('geofence-test-password', $audit->after_state);
        } finally {
            $hrRole->revokePermissionTo('organization.offices.geofence.manage');
        }
    }

    public function test_archival_is_soft_and_preserves_referenced_history(): void
    {
        $base = $this->createOrganization();
        $admin = $this->createEmployee($base['designation'], $base['office'], 'Admin');
        $admin['user']->forceFill(['password' => 'geofence-test-password'])->save();
        $this->authenticate($admin['user'], 'Admin');
        $department = $this->postJson('/api/v1/organization/departments', [
            'code' => $this->code('DEP'), 'name' => 'Archive '.$this->suffix(),
        ])->assertCreated()->json('data');
        $designation = $this->postJson('/api/v1/organization/designations', [
            'department_id' => $department['id'], 'code' => $this->code('DSG'), 'name' => 'Archive role',
        ])->assertCreated()->json('data');
        $office = $this->postJson('/api/v1/organization/offices', [
            'code' => $this->code('OFF'), 'name' => 'Archive office',
        ])->assertCreated()->json('data');
        $team = $this->postJson('/api/v1/organization/teams', [
            'department_id' => $department['id'], 'office_id' => $office['id'],
            'code' => $this->code('TEM'), 'name' => 'Archive team',
        ])->assertCreated()->json('data');

        $this->deleteJson('/api/v1/organization/teams/'.$team['id'])->assertOk()->assertJsonPath('data.archived', true);
        $this->deleteJson('/api/v1/organization/designations/'.$designation['id'])->assertOk();
        $this->deleteJson('/api/v1/organization/offices/'.$office['id'], [
            'current_password' => 'geofence-test-password',
            'change_reason' => 'Retiring office configuration',
        ])->assertOk();
        $this->deleteJson('/api/v1/organization/departments/'.$department['id'])->assertOk();

        $this->assertSame(154, (int) $this->connection->table('information_schema.tables')
            ->where('table_schema', 'eev_workforce_test')->where('table_type', 'BASE TABLE')->count());
    }

    public function test_catalog_rejects_duplicate_codes_and_search_is_paginated(): void
    {
        $base = $this->createOrganization();
        $admin = $this->createEmployee($base['designation'], $base['office'], 'Admin');
        $this->authenticate($admin['user'], 'Admin');
        $code = $this->code('DEP');
        $name = 'Indexed search '.$this->suffix();
        $this->postJson('/api/v1/organization/departments', ['code' => $code, 'name' => $name])->assertCreated();
        $this->postJson('/api/v1/organization/departments', ['code' => $code, 'name' => 'Duplicate '.$this->suffix()])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->getJson('/api/v1/organization/departments?q='.urlencode($name).'&per_page=1')
            ->assertOk()->assertJsonPath('meta.per_page', 1)->assertJsonPath('meta.total', 1);
    }

    public function test_employee_workspace_is_denied_organization_catalog_access_by_default(): void
    {
        $organization = $this->createOrganization();
        $employee = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $this->authenticate($employee['user'], 'Employee');

        $this->getJson('/api/v1/organization/departments')->assertForbidden();
        $this->postJson('/api/v1/organization/departments', [
            'code' => $this->code('DEP'), 'name' => 'Unauthorized '.$this->suffix(),
        ])->assertForbidden();
    }

    public function test_reporting_change_immediately_removes_a_former_manager_scope(): void
    {
        $organization = $this->createOrganization();
        $manager = $this->createEmployee($organization['designation'], $organization['office'], 'Manager');
        $newManager = $this->createEmployee($organization['designation'], $organization['office'], 'Manager');
        $report = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $now = CarbonImmutable::now('UTC')->subDays(2);

        app(TeamMembershipService::class)->assign($report['employee']->id, $organization['team']->id, 'primary', $now);
        app(ReportingRelationshipService::class)->assign($report['employee']->id, $manager['employee']->id, 'primary', $now);
        $this->authenticate($manager['user'], 'Manager');
        $this->getJson('/api/v1/organization/employees/'.$report['employee']->id.'/team-history')->assertOk();

        $admin = $this->createEmployee($organization['designation'], $organization['office'], 'Admin');
        $this->authenticate($admin['user'], 'Admin');
        $effectiveFrom = CarbonImmutable::now('UTC')->subSecond()->toIso8601String();
        $this->postJson('/api/v1/organization/reporting-relationships', [
            'employee_id' => $report['employee']->id,
            'reports_to_employee_id' => $newManager['employee']->id,
            'relationship_type' => 'primary',
            'effective_from' => $effectiveFrom,
        ])->assertCreated();

        $this->authenticate($manager['user'], 'Manager');
        $this->getJson('/api/v1/organization/employees/'.$report['employee']->id.'/team-history')->assertNotFound();
        $this->assertSame(2, ReportingRelationship::query()->where('employee_id', $report['employee']->id)->count());
    }

    public function test_concurrent_primary_team_assignments_are_serialized_on_isolated_mysql(): void
    {
        $organization = $this->createOrganization();
        $secondTeam = $organization['department']->teams()->create([
            'office_id' => $organization['office']->id,
            'code' => $this->code('TEM'),
            'name' => 'Concurrent team '.$this->suffix(),
        ]);
        $this->created['teams'][] = $secondTeam->id;
        $employee = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $env = getenv();
        $this->assertIsArray($env);
        $projectRoot = dirname(__DIR__, 2);
        $env['ORG_STRUCTURE_EMPLOYEE_ID'] = (string) $employee['employee']->id;
        $env['ORG_STRUCTURE_TEAM_A_ID'] = (string) $organization['team']->id;
        $env['ORG_STRUCTURE_TEAM_B_ID'] = (string) $secondTeam->id;
        $env['ORG_STRUCTURE_EFFECTIVE_FROM'] = CarbonImmutable::now('UTC')->addDays(3)->toIso8601String();
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $connection = config('database.connections.mysql');
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'][PDO::MYSQL_ATTR_SSL_CA] = getenv('ORG_TEST_DB_SSL_CA');
            $connection['options'][PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
            config(['database.default' => 'mysql', 'database.connections.mysql' => $connection]);
            Illuminate\Support\Facades\DB::purge('mysql');
            try {
                app(App\Services\Employees\TeamMembershipService::class)->assign(
                    (int) getenv('ORG_STRUCTURE_EMPLOYEE_ID'),
                    (int) getenv('ORG_STRUCTURE_TEAM_A_ID'),
                    'primary',
                    Carbon\CarbonImmutable::parse(getenv('ORG_STRUCTURE_EFFECTIVE_FROM'))->utc(),
                );
                echo 'created';
            } catch (Illuminate\Validation\ValidationException) {
                echo 'rejected';
            } catch (Throwable $exception) {
                echo 'error:'.get_class($exception);
                exit(1);
            }
            PHP;
        $workerB = str_replace('ORG_STRUCTURE_TEAM_A_ID', 'ORG_STRUCTURE_TEAM_B_ID', $worker);

        $processes = [];
        foreach ([$worker, $workerB] as $code) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $projectRoot, $env);
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }

        $outcomes = [];
        foreach ($processes as [$process, $pipes]) {
            $outcomes[] = trim(stream_get_contents($pipes[1]));
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame('', $stderr);
            $this->assertSame(0, proc_close($process));
        }

        $this->assertEqualsCanonicalizing(['created', 'rejected'], $outcomes);
        $this->assertSame(1, TeamMember::query()
            ->where('employee_id', $employee['employee']->id)
            ->where('membership_type', 'primary')
            ->whereIn('status', ['active', 'scheduled'])
            ->count());
    }

    public function test_future_team_transfers_preserve_current_and_future_effective_windows(): void
    {
        $organization = $this->createOrganization();
        $secondTeam = $organization['department']->teams()->create([
            'office_id' => $organization['office']->id,
            'code' => $this->code('TEM'), 'name' => 'Future transfer one '.$this->suffix(),
        ]);
        $thirdTeam = $organization['department']->teams()->create([
            'office_id' => $organization['office']->id,
            'code' => $this->code('TEM'), 'name' => 'Future transfer two '.$this->suffix(),
        ]);
        $this->created['teams'][] = $secondTeam->id;
        $this->created['teams'][] = $thirdTeam->id;
        $employee = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $service = app(TeamMembershipService::class);
        $originalStart = CarbonImmutable::now('UTC')->subDays(2);
        $service->assign($employee['employee']->id, $organization['team']->id, 'primary', $originalStart);

        $firstStart = CarbonImmutable::now('UTC')->addDay();
        $service->assign($employee['employee']->id, $secondTeam->id, 'primary', $firstStart);
        $this->assertSame('active', TeamMember::query()->where('team_id', $organization['team']->id)->firstOrFail()->status);

        try {
            CarbonImmutable::setTestNow($firstStart->addMinute());
            $secondStart = CarbonImmutable::now('UTC')->addHour();
            $service->assign($employee['employee']->id, $thirdTeam->id, 'primary', $secondStart);
            $this->assertSame(1, TeamMember::query()->effectiveAt(CarbonImmutable::now('UTC'))->where('employee_id', $employee['employee']->id)->count());
            $this->assertSame($secondTeam->id, TeamMember::query()->effectiveAt(CarbonImmutable::now('UTC'))->where('employee_id', $employee['employee']->id)->value('team_id'));

            CarbonImmutable::setTestNow($secondStart->addMinute());
            $thirdStart = CarbonImmutable::now('UTC')->addHour();
            $service->assign($employee['employee']->id, $organization['team']->id, 'primary', $thirdStart);
            $this->assertSame(1, TeamMember::query()->effectiveAt(CarbonImmutable::now('UTC'))->where('employee_id', $employee['employee']->id)->count());
            $this->assertSame($thirdTeam->id, TeamMember::query()->effectiveAt(CarbonImmutable::now('UTC'))->where('employee_id', $employee['employee']->id)->value('team_id'));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_reporting_chart_scales_over_synthetic_hierarchy_with_existing_indexes(): void
    {
        $organization = $this->createOrganization();
        $manager = $this->createEmployee($organization['designation'], $organization['office'], 'Manager');
        $now = CarbonImmutable::now('UTC');
        $passwordHash = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
        $emailAddresses = [];
        $users = [];
        for ($index = 0; $index < 32; $index++) {
            $email = 'hierarchy-'.$this->suffix().'-'.$index.'@example.test';
            $emailAddresses[] = $email;
            $users[] = [
                'name' => 'Synthetic report '.$index,
                'email' => $email,
                'email_verified_at' => $now,
                'account_status' => 'active',
                'must_change_password' => false,
                'password_changed_at' => $now,
                'password' => $passwordHash,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('users')->insert($users);
        $userRows = DB::table('users')->whereIn('email', $emailAddresses)->get(['id', 'email']);
        $userIds = $userRows->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        array_push($this->created['users'], ...$userIds);

        $employeeRows = [];
        foreach ($userRows as $index => $user) {
            $employeeRows[] = [
                'user_id' => $user->id,
                'designation_id' => $organization['designation']->id,
                'office_id' => $organization['office']->id,
                'employee_number' => $this->code('EMP'),
                'employment_started_at' => $now->subYear()->toDateString(),
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('employees')->insert($employeeRows);
        $reporteeIds = DB::table('employees')->whereIn('user_id', $userIds)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        array_push($this->created['employees'], ...$reporteeIds);

        $relationshipRows = [];
        foreach ($reporteeIds as $reporteeId) {
            $relationshipRows[] = [
                'employee_id' => $reporteeId,
                'reports_to_employee_id' => $manager['employee']->id,
                'relationship_type' => 'primary',
                'status' => 'active',
                'effective_from' => $now->subDays(10),
                'effective_to' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('reporting_relationships')->insert($relationshipRows);
        $primaryMembershipRows = [];
        foreach ([$manager['employee']->id, ...$reporteeIds] as $employeeId) {
            $primaryMembershipRows[] = [
                'employee_id' => $employeeId,
                'team_id' => $organization['team']->id,
                'membership_type' => 'primary',
                'status' => 'active',
                'effective_from' => $now->subDays(10),
                'effective_to' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('team_members')->insert($primaryMembershipRows);

        $this->authenticate($manager['user'], 'Manager');
        $queryCount = 0;
        DB::listen(static function () use (&$queryCount): void {
            $queryCount++;
        });
        $chart = $this->getJson('/api/v1/organization/chart?per_page=20')->assertOk();

        $this->assertSame(33, $chart->json('meta.total'));
        $this->assertSame(20, $chart->json('meta.per_page'));
        $this->assertCount(20, $chart->json('data'));
        $this->assertLessThan(40, $queryCount, 'Hierarchy retrieval must not issue one query per employee.');

        $backgroundManager = $this->createEmployee($organization['designation'], $organization['office'], 'Manager');
        $backgroundTeams = [];
        foreach (range(0, 15) as $index) {
            $backgroundTeam = $organization['department']->teams()->create([
                'office_id' => $organization['office']->id,
                'code' => $this->code('TEM'),
                'name' => 'Background team '.$index.' '.$this->suffix(),
            ]);
            $backgroundTeams[] = $backgroundTeam->id;
            $this->created['teams'][] = $backgroundTeam->id;
        }

        $backgroundEmails = [];
        $backgroundUsers = [];
        for ($index = 0; $index < 512; $index++) {
            $email = 'background-'.$this->suffix().'-'.$index.'@example.test';
            $backgroundEmails[] = $email;
            $backgroundUsers[] = [
                'name' => 'Synthetic background '.$index,
                'email' => $email,
                'email_verified_at' => $now,
                'account_status' => 'active',
                'must_change_password' => false,
                'password_changed_at' => $now,
                'password' => $passwordHash,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('users')->insert($backgroundUsers);
        $backgroundUserIds = DB::table('users')->whereIn('email', $backgroundEmails)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        array_push($this->created['users'], ...$backgroundUserIds);

        $backgroundEmployeeRows = [];
        foreach ($backgroundUserIds as $userId) {
            $backgroundEmployeeRows[] = [
                'user_id' => $userId,
                'designation_id' => $organization['designation']->id,
                'office_id' => $organization['office']->id,
                'employee_number' => $this->code('EMP'),
                'employment_started_at' => $now->subYear()->toDateString(),
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('employees')->insert($backgroundEmployeeRows);
        $backgroundEmployeeIds = DB::table('employees')->whereIn('user_id', $backgroundUserIds)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        array_push($this->created['employees'], ...$backgroundEmployeeIds);

        $backgroundRelationships = [];
        $backgroundMemberships = [];
        foreach ($backgroundEmployeeIds as $index => $employeeId) {
            $backgroundRelationships[] = [
                'employee_id' => $employeeId,
                'reports_to_employee_id' => $backgroundManager['employee']->id,
                'relationship_type' => 'primary',
                'status' => 'active',
                'effective_from' => $now->subDays(10),
                'effective_to' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $backgroundMemberships[] = [
                'employee_id' => $employeeId,
                'team_id' => $backgroundTeams[$index % count($backgroundTeams)],
                'membership_type' => 'primary',
                'status' => 'active',
                'effective_from' => $now->subDays(10),
                'effective_to' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('reporting_relationships')->insert($backgroundRelationships);
        DB::table('team_members')->insert($backgroundMemberships);

        $scaledQueryCount = 0;
        DB::listen(static function () use (&$scaledQueryCount): void {
            $scaledQueryCount++;
        });
        $scaledChart = $this->getJson('/api/v1/organization/chart?per_page=20')->assertOk();
        $this->assertSame(33, $scaledChart->json('meta.total'));
        $this->assertLessThan(40, $scaledQueryCount, 'Hierarchy query count must remain bounded with background records.');

        $reportingPlan = $this->connection->selectOne(
            'EXPLAIN SELECT employee_id FROM reporting_relationships WHERE reports_to_employee_id = ? AND relationship_type = ? AND status = ? AND effective_from <= ? AND (effective_to IS NULL OR effective_to > ?)',
            [$manager['employee']->id, 'primary', 'active', $now, $now],
        );
        $this->assertSame('reporting_manager_status_from_index', $reportingPlan->key, 'Reporting plan: '.json_encode($reportingPlan));
        $teamPlan = $this->connection->selectOne(
            'EXPLAIN SELECT employee_id FROM team_members WHERE team_id = ? AND status = ? AND effective_from <= ? AND (effective_to IS NULL OR effective_to > ?)',
            [$organization['team']->id, 'active', $now, $now],
        );
        $this->assertSame('team_members_team_status_from_index', $teamPlan->key, 'Team-membership plan: '.json_encode($teamPlan));
    }

    public function test_manager_assignment_and_chart_are_scoped_to_current_reporting_and_team_boundaries(): void
    {
        $organization = $this->createOrganization();
        $secondTeam = $organization['department']->teams()->create([
            'office_id' => $organization['office']->id,
            'code' => $this->code('TEM'),
            'name' => 'Transfer team '.$this->suffix(),
        ]);
        $this->created['teams'][] = $secondTeam->id;
        $outsideTeam = $organization['department']->teams()->create([
            'office_id' => $organization['office']->id,
            'code' => $this->code('TEM'),
            'name' => 'Outside team '.$this->suffix(),
        ]);
        $this->created['teams'][] = $outsideTeam->id;

        $manager = $this->createEmployee($organization['designation'], $organization['office'], 'Manager');
        $report = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $unrelated = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $now = CarbonImmutable::now('UTC')->subDays(2);

        $teamMemberships = app(TeamMembershipService::class);
        $teamMemberships->assign($manager['employee']->id, $organization['team']->id, 'primary', $now);
        $teamMemberships->assign($manager['employee']->id, $secondTeam->id, 'secondary', $now);
        $teamMemberships->assign($report['employee']->id, $organization['team']->id, 'primary', $now);
        app(ReportingRelationshipService::class)->assign($report['employee']->id, $manager['employee']->id, 'primary', $now);
        $this->authenticate($manager['user'], 'Manager');

        $future = CarbonImmutable::now('UTC')->addHour()->toIso8601String();
        $this->postJson('/api/v1/organization/employees/'.$report['employee']->id.'/team-transfers', [
            'team_id' => $secondTeam->id, 'effective_from' => $future,
        ])->assertCreated()->assertJsonPath('data.status', 'scheduled');

        $history = $this->getJson('/api/v1/organization/employees/'.$report['employee']->id.'/team-history')
            ->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame(['id', 'team_id', 'team_code', 'team_name', 'membership_type', 'status', 'effective_from', 'effective_to'], array_keys($history->json('data.0')));
        $this->getJson('/api/v1/organization/employees/'.$report['employee']->id.'/reporting-history')
            ->assertOk()->assertJsonCount(1, 'data');

        $chart = $this->getJson('/api/v1/organization/chart?per_page=1')->assertOk();
        $this->assertSame(2, $chart->json('meta.total'));
        $this->assertSame('reporting_line', $chart->json('meta.scope'));
        $this->assertSame(['employee_id', 'employee_name', 'designation_name', 'reports_to_employee_id', 'reports_to_employee_name'], array_keys($chart->json('data.0')));
        $this->assertSame($manager['user']->name, $chart->json('data.0.employee_name'));
        $this->assertSame($organization['designation']->name, $chart->json('data.0.designation_name'));
        $this->assertArrayNotHasKey('email', $chart->json('data.0'));

        $fullChart = $this->getJson('/api/v1/organization/chart?per_page=20')->assertOk();
        $reportRow = collect($fullChart->json('data'))->firstWhere('employee_id', $report['employee']->id);
        $this->assertSame($report['user']->name, $reportRow['employee_name']);
        $this->assertSame($manager['user']->name, $reportRow['reports_to_employee_name']);

        $this->postJson('/api/v1/organization/employees/'.$unrelated['employee']->id.'/team-transfers', [
            'team_id' => $secondTeam->id, 'effective_from' => $future,
        ])->assertNotFound();
        $this->postJson('/api/v1/organization/employees/'.$report['employee']->id.'/team-transfers', [
            'team_id' => $outsideTeam->id, 'effective_from' => $future,
        ])->assertNotFound();
        $this->getJson('/api/v1/organization/teams/'.$outsideTeam->id.'/members')->assertNotFound();
        $this->assertSame(0, TeamMember::query()->where('employee_id', $unrelated['employee']->id)->where('team_id', $secondTeam->id)->count());
    }

    public function test_admin_can_assign_replace_remove_and_review_team_leadership_history(): void
    {
        $organization = $this->createOrganization();
        $admin = $this->createEmployee($organization['designation'], $organization['office'], 'Admin');
        $firstLeader = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $secondLeader = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $thirdLeader = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $membershipStart = CarbonImmutable::now('UTC')->subDay();
        $memberships = app(TeamMembershipService::class);
        $memberships->assign($firstLeader['employee']->id, $organization['team']->id, 'primary', $membershipStart);
        $memberships->assign($secondLeader['employee']->id, $organization['team']->id, 'primary', $membershipStart);
        $memberships->assign($thirdLeader['employee']->id, $organization['team']->id, 'primary', $membershipStart);
        $this->authenticate($admin['user'], 'Admin');

        $first = $this->postJson('/api/v1/organization/teams/'.$organization['team']->id.'/leader-assignments', [
            'employee_id' => $firstLeader['employee']->id,
        ])->assertCreated()->json('data');
        $this->assertSame('active', $first['status']);
        $this->getJson('/api/v1/organization/teams/'.$organization['team']->id.'/leader')
            ->assertOk()->assertJsonPath('data.employee_id', $firstLeader['employee']->id);
        $this->deleteJson('/api/v1/organization/teams/'.$organization['team']->id)->assertUnprocessable();

        $replacementAt = CarbonImmutable::now('UTC')->addMinutes(5);
        $second = $this->postJson('/api/v1/organization/teams/'.$organization['team']->id.'/leader-assignments', [
            'employee_id' => $secondLeader['employee']->id,
            'effective_from' => $replacementAt->format('Y-m-d\TH:i:s.uP'),
        ])->assertCreated()->json('data');
        $this->assertSame('scheduled', $second['status']);
        $this->assertSame($firstLeader['employee']->id, $this->getJson('/api/v1/organization/teams/'.$organization['team']->id.'/leader')->json('data.employee_id'));
        $this->postJson('/api/v1/organization/teams/'.$organization['team']->id.'/leader-assignments', [
            'employee_id' => $thirdLeader['employee']->id,
            'effective_from' => $replacementAt->subMinute()->format('Y-m-d\TH:i:s.uP'),
        ])->assertUnprocessable()->assertJsonValidationErrors('team_lead_assignment');

        $firstRecord = TeamLeadAssignment::query()->findOrFail($first['id']);
        $this->assertTrue($firstRecord->effective_to->equalTo($replacementAt));
        $this->assertSame('replaced', $firstRecord->termination_reason);
        $this->getJson('/api/v1/organization/teams/'.$organization['team']->id.'/leadership-history?per_page=1')
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('meta.per_page', 1);

        CarbonImmutable::setTestNow($replacementAt->addSecond());
        try {
            $this->getJson('/api/v1/organization/teams/'.$organization['team']->id.'/leader')
                ->assertOk()->assertJsonPath('data.employee_id', $secondLeader['employee']->id);
            $this->postJson('/api/v1/organization/teams/'.$organization['team']->id.'/leader-assignments/'.$second['id'].'/remove')
                ->assertOk()->assertJsonPath('data.status', 'ended');
            $this->getJson('/api/v1/organization/teams/'.$organization['team']->id.'/leader')
                ->assertOk()->assertJsonPath('data', null);
        } finally {
            CarbonImmutable::setTestNow();
        }

        $this->assertSame(['Employee'], $firstLeader['user']->fresh()->getRoleNames()->all());
        $this->assertSame(['Employee'], $secondLeader['user']->fresh()->getRoleNames()->all());
        $this->assertSame(3, (int) $this->connection->table('audit_logs')
            ->where('actor_user_id', $admin['user']->id)
            ->whereIn('action', [
                'organization.team_lead.assigned',
                'organization.team_lead.replaced',
                'organization.team_lead.removed',
            ])->count());
    }

    public function test_leadership_rejects_invalid_self_inactive_and_unauthorized_assignments(): void
    {
        $organization = $this->createOrganization();
        $admin = $this->createEmployee($organization['designation'], $organization['office'], 'Admin');
        $unassigned = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $inactive = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $inactive['employee']->status = 'inactive';
        $inactive['employee']->save();
        $disabled = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $disabled['user']->account_status = 'disabled';
        $disabled['user']->save();
        $manager = $this->createEmployee($organization['designation'], $organization['office'], 'Manager');
        $this->authenticate($admin['user'], 'Admin');

        $endpoint = '/api/v1/organization/teams/'.$organization['team']->id.'/leader-assignments';
        $this->postJson($endpoint, ['employee_id' => $unassigned['employee']->id])
            ->assertUnprocessable()->assertJsonValidationErrors('employee_id');
        $this->postJson($endpoint, ['employee_id' => $inactive['employee']->id])
            ->assertNotFound();
        $this->postJson($endpoint, ['employee_id' => $disabled['employee']->id])
            ->assertUnprocessable()->assertJsonValidationErrors('employee_id');
        $this->postJson($endpoint, ['employee_id' => $admin['employee']->id])
            ->assertUnprocessable()->assertJsonValidationErrors('employee_id');

        $this->authenticate($manager['user'], 'Manager');
        $this->postJson($endpoint, ['employee_id' => $unassigned['employee']->id])->assertNotFound();
        $this->assertSame(0, TeamLeadAssignment::query()->where('team_id', $organization['team']->id)->count());

        $admin['user']->assignRole(Role::findByName('Employee', 'web'));
        $this->authenticate($admin['user'], 'Admin');
        $this->getJson('/api/v1/me/workspaces')->assertOk()->assertJsonCount(1, 'data.workspaces')
            ->assertJsonPath('data.active_workspace.name', 'Admin');
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => Role::findByName('Employee', 'web')->id])->assertNotFound();

        $organization['team']->status = 'inactive';
        $organization['team']->delete();
        $this->authenticate($admin['user'], 'Admin');
        $this->postJson($endpoint, ['employee_id' => $unassigned['employee']->id])->assertNotFound();
    }

    public function test_membership_transfer_and_employee_archival_end_or_cancel_leadership_safely(): void
    {
        $organization = $this->createOrganization();
        $secondTeam = $organization['department']->teams()->create([
            'office_id' => $organization['office']->id,
            'code' => $this->code('TEM'),
            'name' => 'Leadership transfer '.$this->suffix(),
        ]);
        $this->created['teams'][] = $secondTeam->id;
        $admin = $this->createEmployee($organization['designation'], $organization['office'], 'Admin');
        $leader = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $toArchive = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $membershipStart = CarbonImmutable::now('UTC')->subDay();
        $memberships = app(TeamMembershipService::class);
        $memberships->assign($leader['employee']->id, $organization['team']->id, 'primary', $membershipStart);
        $memberships->assign($toArchive['employee']->id, $secondTeam->id, 'primary', $membershipStart);
        $this->authenticate($admin['user'], 'Admin');

        $current = $this->postJson('/api/v1/organization/teams/'.$organization['team']->id.'/leader-assignments', [
            'employee_id' => $leader['employee']->id,
        ])->assertCreated()->json('data');
        $transferAt = CarbonImmutable::now('UTC')->addMinutes(10);
        $this->postJson('/api/v1/organization/employees/'.$leader['employee']->id.'/team-transfers', [
            'team_id' => $secondTeam->id,
            'effective_from' => $transferAt->format('Y-m-d\TH:i:s.uP'),
        ])->assertCreated();

        $currentRecord = TeamLeadAssignment::query()->findOrFail($current['id']);
        $this->assertTrue($currentRecord->effective_to->equalTo($transferAt));
        $this->assertSame('membership_transfer', $currentRecord->termination_reason);

        $scheduled = $this->postJson('/api/v1/organization/teams/'.$secondTeam->id.'/leader-assignments', [
            'employee_id' => $toArchive['employee']->id,
            'effective_from' => $transferAt->format('Y-m-d\TH:i:s.uP'),
        ])->assertCreated()->json('data');
        app(EmployeeArchiveService::class)->archive(
            $toArchive['employee']->id,
            CarbonImmutable::now('UTC'),
            $admin['user'],
        );

        $scheduledRecord = TeamLeadAssignment::query()->findOrFail($scheduled['id']);
        $this->assertSame('cancelled', $scheduledRecord->status);
        $this->assertSame('employee_archived', $scheduledRecord->cancellation_reason);
        $this->assertNotNull($scheduledRecord->cancelled_at);
        $this->assertSame('disabled', $toArchive['user']->fresh()->account_status);
        $this->assertGreaterThanOrEqual(2, (int) $this->connection->table('audit_logs')
            ->where('actor_user_id', $admin['user']->id)
            ->whereIn('action', ['organization.team_lead.ended', 'organization.team_lead.cancelled'])->count());
    }

    public function test_cross_team_assignment_id_cannot_be_removed_through_another_team(): void
    {
        $organization = $this->createOrganization();
        $otherTeam = $organization['department']->teams()->create([
            'office_id' => $organization['office']->id,
            'code' => $this->code('TEM'),
            'name' => 'Other leadership scope '.$this->suffix(),
        ]);
        $this->created['teams'][] = $otherTeam->id;
        $admin = $this->createEmployee($organization['designation'], $organization['office'], 'Admin');
        $leader = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        app(TeamMembershipService::class)->assign(
            $leader['employee']->id,
            $organization['team']->id,
            'primary',
            CarbonImmutable::now('UTC')->subDay(),
        );
        $this->authenticate($admin['user'], 'Admin');

        $assignment = $this->postJson('/api/v1/organization/teams/'.$organization['team']->id.'/leader-assignments', [
            'employee_id' => $leader['employee']->id,
        ])->assertCreated()->json('data');
        $this->postJson('/api/v1/organization/teams/'.$otherTeam->id.'/leader-assignments/'.$assignment['id'].'/remove')
            ->assertNotFound();
        $this->assertSame('active', TeamLeadAssignment::query()->findOrFail($assignment['id'])->status);
    }

    public function test_mysql_enforces_unique_active_team_leader_and_valid_period_constraints(): void
    {
        $organization = $this->createOrganization();
        $admin = $this->createEmployee($organization['designation'], $organization['office'], 'Admin');
        $firstLeader = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $secondLeader = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $membershipStart = CarbonImmutable::now('UTC')->subDay();
        $memberships = app(TeamMembershipService::class);
        $memberships->assign($firstLeader['employee']->id, $organization['team']->id, 'primary', $membershipStart);
        $memberships->assign($secondLeader['employee']->id, $organization['team']->id, 'primary', $membershipStart);

        app(TeamLeadershipService::class)->assign(
            $organization['team']->id,
            $firstLeader['employee']->id,
            CarbonImmutable::now('UTC'),
            null,
            static function (Team $team, Employee $employee): void {},
            $admin['user'],
        );

        $start = CarbonImmutable::now('UTC')->addHour();
        try {
            $this->connection->table('team_lead_assignments')->insert([
                'team_id' => $organization['team']->id,
                'employee_id' => $secondLeader['employee']->id,
                'assigned_by_user_id' => $admin['user']->id,
                'status' => 'active',
                'effective_from' => $start,
                'created_at' => CarbonImmutable::now('UTC'),
                'updated_at' => CarbonImmutable::now('UTC'),
            ]);
            self::fail('The unique active leader constraint should reject a second active row.');
        } catch (QueryException $exception) {
            $this->assertSame(1062, (int) ($exception->errorInfo[1] ?? 0));
        }

        try {
            $this->connection->table('team_lead_assignments')->insert([
                'team_id' => $organization['team']->id,
                'employee_id' => $secondLeader['employee']->id,
                'assigned_by_user_id' => $admin['user']->id,
                'status' => 'scheduled',
                'effective_from' => $start,
                'effective_to' => $start,
                'created_at' => CarbonImmutable::now('UTC'),
                'updated_at' => CarbonImmutable::now('UTC'),
            ]);
            self::fail('The effective period check should reject an empty period.');
        } catch (QueryException $exception) {
            $this->assertSame(3819, (int) ($exception->errorInfo[1] ?? 0));
        }

        $this->assertSame(1, TeamLeadAssignment::query()->where('team_id', $organization['team']->id)->count());
    }

    public function test_concurrent_leader_assignments_serialize_and_only_one_succeeds(): void
    {
        $organization = $this->createOrganization();
        $admin = $this->createEmployee($organization['designation'], $organization['office'], 'Admin');
        $firstLeader = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $secondLeader = $this->createEmployee($organization['designation'], $organization['office'], 'Employee');
        $membershipStart = CarbonImmutable::now('UTC')->subDay();
        $memberships = app(TeamMembershipService::class);
        $memberships->assign($firstLeader['employee']->id, $organization['team']->id, 'primary', $membershipStart);
        $memberships->assign($secondLeader['employee']->id, $organization['team']->id, 'primary', $membershipStart);

        $start = CarbonImmutable::now('UTC')->addMinutes(20);
        $script = <<<'PHP'
            $root = $argv[1];
            require $root.'/vendor/autoload.php';
            $app = require $root.'/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $host = getenv('ORG_TEST_DB_HOST');
            $port = getenv('ORG_TEST_DB_PORT');
            $database = getenv('ORG_TEST_DB_DATABASE');
            if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'sqlite' || getenv('DB_DATABASE') !== ':memory:' || getenv('DB_URL') !== '' || $host !== '127.0.0.1' || $port !== '13318' || $database !== 'eev_workforce_test' || getenv('ORG_TEST_DB_USERNAME') !== 'eev_test_runner') {
                fwrite(STDERR, 'isolation guard rejected configuration');
                exit(10);
            }
            config(['database.connections.team_lead_concurrency_test' => [
                'driver' => 'mysql', 'host' => $host, 'port' => $port, 'database' => $database,
                'username' => getenv('ORG_TEST_DB_USERNAME'), 'password' => getenv('ORG_TEST_DB_PASSWORD'),
                'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
                'engine' => 'InnoDB', 'timezone' => '+00:00',
                'options' => [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
            ]]);
            Illuminate\Support\Facades\DB::purge('team_lead_concurrency_test');
            Illuminate\Support\Facades\DB::setDefaultConnection('team_lead_concurrency_test');
            try {
                $actor = App\Models\User::query()->findOrFail((int) $argv[4]);
                app(App\Services\Employees\TeamLeadershipService::class)->assign(
                    (int) $argv[2], (int) $argv[3], Carbon\CarbonImmutable::parse($argv[5])->utc(), null,
                    static function (App\Models\Team $team, App\Models\Employee $employee): void {}, $actor,
                );
                echo 'CREATED';
            } catch (Illuminate\Validation\ValidationException) {
                echo 'CONFLICT';
            } catch (Throwable $exception) {
                fwrite(STDERR, get_class($exception));
                exit(1);
            }
            PHP;

        $environment = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'DB_URL' => '',
            'ORG_TEST_DB_HOST' => (string) getenv('ORG_TEST_DB_HOST'),
            'ORG_TEST_DB_PORT' => (string) getenv('ORG_TEST_DB_PORT'),
            'ORG_TEST_DB_DATABASE' => (string) getenv('ORG_TEST_DB_DATABASE'),
            'ORG_TEST_DB_USERNAME' => (string) getenv('ORG_TEST_DB_USERNAME'),
            'ORG_TEST_DB_PASSWORD' => (string) getenv('ORG_TEST_DB_PASSWORD'),
            'ORG_TEST_DB_SSL_CA' => (string) getenv('ORG_TEST_DB_SSL_CA'),
        ];
        $arguments = [
            PHP_BINARY, '-r', $script, base_path(), (string) $organization['team']->id,
            (string) $firstLeader['employee']->id, (string) $admin['user']->id, $start->toIso8601String(),
        ];
        $first = new Process($arguments, base_path(), $environment, timeout: 30);
        $arguments[5] = (string) $secondLeader['employee']->id;
        $second = new Process($arguments, base_path(), $environment, timeout: 30);
        $lockName = 'eev_workforce_employee_structure_v1';
        $lock = $this->connection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName]);
        $this->assertSame(1, (int) $lock->acquired);

        try {
            $first->start();
            $second->start();
            usleep(700_000);
            $this->assertTrue($first->isRunning() && $second->isRunning(), 'Both independent requests must be waiting on the same structure lock.');
        } finally {
            $this->connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
        }

        $first->wait();
        $second->wait();
        $this->assertSame(0, $first->getExitCode(), $first->getErrorOutput());
        $this->assertSame(0, $second->getExitCode(), $second->getErrorOutput());
        $outcomes = [$first->getOutput(), $second->getOutput()];
        sort($outcomes);
        $this->assertSame(['CONFLICT', 'CREATED'], $outcomes);
        $this->assertSame(1, TeamLeadAssignment::query()->where('team_id', $organization['team']->id)->count());
    }

    public function test_admin_archive_revokes_access_and_restore_keeps_account_disabled(): void
    {
        $base = $this->createOrganization();
        $admin = $this->createEmployee($base['designation'], $base['office'], 'Admin');
        $target = $this->createEmployee($base['designation'], $base['office'], 'Employee');
        $admin['user']->forceFill(['password' => 'lifecycle-test-password'])->save();
        $now = CarbonImmutable::now('UTC');
        $this->connection->table('system_access_sessions')->insert([
            'employee_id' => $target['employee']->id,
            'session_fingerprint' => hash('sha256', bin2hex(random_bytes(16))),
            'logged_in_at_utc' => $now->subMinute(), 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->connection->table('sessions')->insert([
            'id' => bin2hex(random_bytes(20)), 'user_id' => $target['user']->id,
            'payload' => '', 'last_activity' => $now->timestamp,
        ]);
        $tokenId = $target['user']->createToken('lifecycle-test')->accessToken->getKey();
        $deviceId = $this->connection->table('desktop_devices')->insertGetId([
            'employee_id' => $target['employee']->id,
            'registered_by_user_id' => $target['user']->id,
            'client_device_uuid' => (string) Str::uuid(),
            'device_name' => 'Lifecycle synthetic device', 'platform' => 'windows',
            'status' => 'pending', 'enrollment_token_hash' => hash('sha256', bin2hex(random_bytes(32))),
            'enrollment_expires_at_utc' => $now->addMinutes(5),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $wfhId = $this->connection->table('employee_wfh_requests')->insertGetId([
            'employee_id' => $target['employee']->id, 'requested_by_user_id' => $target['user']->id,
            'period_type' => 'partial_day', 'reason' => 'Synthetic WFH lifecycle test',
            'work_timezone' => 'Asia/Kolkata', 'starts_at_utc' => $now->subMinutes(30),
            'ends_at_utc' => $now->addMinutes(30), 'status' => 'approved',
            'requested_at_utc' => $now->subHour(), 'decided_by_user_id' => $admin['user']->id,
            'decided_at_utc' => $now->subMinutes(45), 'created_at' => $now->subHour(), 'updated_at' => $now,
        ]);
        $dutyId = $this->connection->table('official_duty_requests')->insertGetId([
            'employee_id' => $target['employee']->id, 'employee_user_id' => $target['user']->id,
            'requested_by_user_id' => $target['user']->id, 'origin' => 'employee',
            'duty_date' => $now->addDay()->toDateString(), 'work_timezone' => 'Asia/Kolkata',
            'purpose' => 'Synthetic official duty lifecycle test', 'status' => 'approved',
            'field_access_approved' => true, 'requested_at_utc' => $now->subDay(),
            'decided_by_user_id' => $admin['user']->id, 'decided_at_utc' => $now->subHours(20),
            'created_at' => $now->subDay(), 'updated_at' => $now,
        ]);
        $this->connection->table('official_duty_intervals')->insert([
            'official_duty_request_id' => $dutyId, 'employee_id' => $target['employee']->id,
            'starts_at_utc' => $now->addDay(), 'ends_at_utc' => $now->addDay()->addHours(2),
            'visit_location' => 'Synthetic location', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->authenticate($admin['user'], 'Admin');
        $url = '/api/v1/employees/'.$target['employee']->id.'/archive';
        $proof = [
            'current_password' => 'lifecycle-test-password',
            'reason' => 'Authorized employee lifecycle test',
            'confirmation' => $target['employee']->employee_number,
        ];
        $this->postJson($url, array_diff_key($proof, ['current_password' => true]))->assertUnprocessable();
        $this->postJson($url, $proof)->assertOk()->assertJsonPath('data.status', 'archived');
        $this->assertSame('disabled', $target['user']->fresh()->account_status);
        $this->assertSame('revoked', $this->connection->table('system_access_sessions')
            ->where('employee_id', $target['employee']->id)->value('status'));
        $this->assertSame(0, $this->connection->table('sessions')->where('user_id', $target['user']->id)->count());
        $this->assertNotNull($this->connection->table('personal_access_tokens')->where('id', $tokenId)->value('expires_at'));
        $this->assertSame('revoked', $this->connection->table('desktop_devices')->where('id', $deviceId)->value('status'));
        $this->assertNotNull($this->connection->table('system_access_sessions')
            ->where('employee_id', $target['employee']->id)->value('logged_out_at_utc'));
        $this->getJson('/api/v1/employees/archived')->assertOk()
            ->assertJsonFragment(['employee_number' => $target['employee']->employee_number]);
        $this->getJson('/api/v1/employees/archived/'.$target['employee']->id)->assertOk()
            ->assertJsonPath('data.archive.reason', $proof['reason']);
        $this->postJson('/api/v1/employees/archived/'.$target['employee']->id.'/restore', $proof)
            ->assertOk()->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.account_status', 'disabled');
        $this->assertNull($target['employee']->fresh()->archived_at);
        $this->assertNull($target['employee']->fresh()->employment_ended_at);
        $this->assertSame(1, $this->connection->table('audit_logs')->where('action', 'employee.restored')
            ->where('entity_id', $target['employee']->id)->count());
        $this->assertSame('revoked', $this->connection->table('employee_wfh_requests')->where('id', $wfhId)->value('status'));
        $this->assertSame('revoked', $this->connection->table('official_duty_requests')->where('id', $dutyId)->value('status'));
    }

    public function test_concurrent_archive_requests_are_serialized_and_audited_once(): void
    {
        $base = $this->createOrganization();
        $admin = $this->createEmployee($base['designation'], $base['office'], 'Admin');
        $target = $this->createEmployee($base['designation'], $base['office'], 'Employee');
        $admin['user']->forceFill(['password' => 'lifecycle-test-password'])->save();

        $script = <<<'PHP'
            $root = $argv[1];
            require $root.'/vendor/autoload.php';
            $app = require $root.'/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $host = getenv('ORG_TEST_DB_HOST');
            $port = getenv('ORG_TEST_DB_PORT');
            $database = getenv('ORG_TEST_DB_DATABASE');
            if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'sqlite' || getenv('DB_DATABASE') !== ':memory:'
                || getenv('DB_URL') !== '' || $host !== '127.0.0.1' || $port !== '13318'
                || $database !== 'eev_workforce_test' || getenv('ORG_TEST_DB_USERNAME') !== 'eev_test_runner') {
                fwrite(STDERR, 'isolation guard rejected configuration');
                exit(10);
            }
            config(['database.connections.employee_lifecycle_concurrency_test' => [
                'driver' => 'mysql', 'host' => $host, 'port' => $port, 'database' => $database,
                'username' => getenv('ORG_TEST_DB_USERNAME'), 'password' => getenv('ORG_TEST_DB_PASSWORD'),
                'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
                'engine' => 'InnoDB', 'timezone' => '+00:00',
                'options' => [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
            ]]);
            Illuminate\Support\Facades\DB::purge('employee_lifecycle_concurrency_test');
            Illuminate\Support\Facades\DB::setDefaultConnection('employee_lifecycle_concurrency_test');
            try {
                $actor = App\Models\User::query()->findOrFail((int) $argv[2]);
                $role = $actor->roles()->where('roles.name', 'Admin')->where('roles.guard_name', 'web')->firstOrFail();
                $request = app('request');
                $request->attributes->set('workspace.user_id', (int) $actor->getKey());
                $request->attributes->set('workspace.role_id', (int) $role->getKey());
                $request->attributes->set('workspace.role_name', 'Admin');
                $request->attributes->set('workspace.invalidated', false);
                $proof = json_decode((string) getenv('EMPLOYEE_LIFECYCLE_PROOF'), true, 512, JSON_THROW_ON_ERROR);
                app(App\Services\Employees\EmployeeArchiveService::class)
                    ->archiveForAdmin($actor, (int) $argv[3], $proof);
                echo 'ARCHIVED';
            } catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
                if ($exception->getStatusCode() === 409) {
                    echo 'CONFLICT';
                } else {
                    fwrite(STDERR, get_class($exception));
                    exit(1);
                }
            } catch (Throwable $exception) {
                fwrite(STDERR, get_class($exception));
                exit(1);
            }
            PHP;

        $proof = [
            'current_password' => 'lifecycle-test-password',
            'reason' => 'Concurrent employee archive verification',
            'confirmation' => $target['employee']->employee_number,
        ];
        $environment = [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '',
            'ORG_TEST_DB_HOST' => (string) getenv('ORG_TEST_DB_HOST'),
            'ORG_TEST_DB_PORT' => (string) getenv('ORG_TEST_DB_PORT'),
            'ORG_TEST_DB_DATABASE' => (string) getenv('ORG_TEST_DB_DATABASE'),
            'ORG_TEST_DB_USERNAME' => (string) getenv('ORG_TEST_DB_USERNAME'),
            'ORG_TEST_DB_PASSWORD' => (string) getenv('ORG_TEST_DB_PASSWORD'),
            'ORG_TEST_DB_SSL_CA' => (string) getenv('ORG_TEST_DB_SSL_CA'),
            'EMPLOYEE_LIFECYCLE_PROOF' => json_encode($proof, JSON_THROW_ON_ERROR),
        ];
        $arguments = [PHP_BINARY, '-r', $script, base_path(), (string) $admin['user']->id,
            (string) $target['employee']->id];
        $first = new Process($arguments, base_path(), $environment, timeout: 45);
        $second = new Process($arguments, base_path(), $environment, timeout: 45);
        $lockName = 'eev_workforce_employee_structure_v1';
        $lock = $this->connection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName]);
        $this->assertSame(1, (int) $lock->acquired);
        try {
            $first->start();
            $second->start();
            usleep(700_000);
            $this->assertTrue($first->isRunning() && $second->isRunning(), 'Both requests must contend on the structure lock.');
        } finally {
            $this->connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
        }
        $first->wait();
        $second->wait();
        $this->assertSame(0, $first->getExitCode(), $first->getErrorOutput());
        $this->assertSame(0, $second->getExitCode(), $second->getErrorOutput());
        $outcomes = [$first->getOutput(), $second->getOutput()];
        sort($outcomes);
        $this->assertSame(['ARCHIVED', 'CONFLICT'], $outcomes);
        $this->assertSame('archived', $target['employee']->fresh()->status);
        $this->assertSame(1, $this->connection->table('audit_logs')->where('action', 'employee.archived')
            ->where('entity_id', $target['employee']->id)->count());
    }

    public function test_non_admin_and_self_archive_are_denied(): void
    {
        $base = $this->createOrganization();
        $admin = $this->createEmployee($base['designation'], $base['office'], 'Admin');
        $nonAdmins = [];
        foreach (['HR', 'Manager', 'Team Leader', 'Employee'] as $role) {
            $nonAdmins[$role] = $this->createEmployee($base['designation'], $base['office'], $role);
        }
        $admin['user']->forceFill(['password' => 'lifecycle-test-password'])->save();
        $proof = [
            'current_password' => 'lifecycle-test-password',
            'reason' => 'Authorized employee lifecycle test',
            'confirmation' => $admin['employee']->employee_number,
        ];
        foreach ($nonAdmins as $role => $identity) {
            $this->authenticate($identity['user'], $role);
            $this->postJson('/api/v1/employees/'.$admin['employee']->id.'/archive', $proof)->assertForbidden();
            $this->getJson('/api/v1/employees/archived')->assertForbidden();
        }
        $permission = Permission::findByName('employees.lifecycle.manage', 'web');
        foreach ($nonAdmins as $roleName => $identity) {
            $role = Role::findByName($roleName, 'web');
            $role->givePermissionTo($permission);
            try {
                $this->authenticate($identity['user'], $roleName);
                $this->postJson('/api/v1/employees/'.$admin['employee']->id.'/archive', $proof)->assertForbidden();
                $this->getJson('/api/v1/employees/archived')->assertForbidden();
            } finally {
                $role->revokePermissionTo($permission);
            }
        }
        $admin['user']->assignRole(Role::findByName('Employee', 'web'));
        $this->authenticate($admin['user']->fresh(), 'Admin');
        $this->getJson('/api/v1/me/workspaces')->assertOk()->assertJsonCount(1, 'data.workspaces')
            ->assertJsonPath('data.active_workspace.name', 'Admin');
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => Role::findByName('Employee', 'web')->id])->assertNotFound();
        $this->postJson('/api/v1/employees/'.$admin['employee']->id.'/archive', $proof)->assertForbidden();
        $this->assertSame('active', $admin['employee']->fresh()->status);
    }

    public function test_active_reporting_responsibility_blocks_archive_until_reassigned(): void
    {
        $base = $this->createOrganization();
        $admin = $this->createEmployee($base['designation'], $base['office'], 'Admin');
        $manager = $this->createEmployee($base['designation'], $base['office'], 'Manager');
        $report = $this->createEmployee($base['designation'], $base['office'], 'Employee');
        $admin['user']->forceFill(['password' => 'lifecycle-test-password'])->save();
        app(ReportingRelationshipService::class)->assign(
            $report['employee']->id, $manager['employee']->id, 'primary', CarbonImmutable::now('UTC')->subDay(),
        );
        $this->authenticate($admin['user'], 'Admin');
        $this->postJson('/api/v1/employees/'.$manager['employee']->id.'/archive', [
            'current_password' => 'lifecycle-test-password',
            'reason' => 'Manager responsibilities need reassignment',
            'confirmation' => $manager['employee']->employee_number,
        ])->assertStatus(409)->assertJsonFragment(['message' => 'Resolve employee dependencies before archive: {"direct_reports":1}']);
        $this->assertSame('active', $manager['employee']->fresh()->status);
    }

    public function test_reactivation_requires_new_invitation_and_never_revives_old_password(): void
    {
        $base = $this->createOrganization();
        $admin = $this->createEmployee($base['designation'], $base['office'], 'Admin');
        $target = $this->createEmployee($base['designation'], $base['office'], 'Employee');
        $admin['user']->forceFill(['password' => 'lifecycle-test-password'])->save();
        $target['user']->forceFill(['password' => 'old-employee-password'])->save();
        config(['app.invitation_url' => 'https://portal.example.test/activate', 'mail.default' => 'array']);
        Mail::fake();
        $this->authenticate($admin['user'], 'Admin');
        $proof = [
            'current_password' => 'lifecycle-test-password',
            'reason' => 'Employee reactivation requires new credentials',
            'confirmation' => $target['employee']->employee_number,
        ];
        $this->postJson('/api/v1/employees/'.$target['employee']->id.'/archive', $proof)->assertOk();
        $this->postJson('/api/v1/employees/archived/'.$target['employee']->id.'/restore', $proof)->assertOk();
        $this->postJson('/api/v1/employees/'.$target['employee']->id.'/reactivate', $proof)
            ->assertOk()->assertJsonPath('data.account_status', 'pending')
            ->assertJsonMissingPath('data.token');
        $user = $target['user']->fresh();
        $this->assertFalse(Hash::check('old-employee-password', $user->password));
        $this->assertFalse($user->canAuthenticate());
        $this->assertSame('pending', $this->connection->table('employee_invitations')
            ->where('employee_id', $target['employee']->id)->value('status'));
        $this->assertFalse($user->hasRole('Admin'));
    }

    public function test_archive_requires_fresh_mfa_proof_when_admin_has_mfa_enabled(): void
    {
        $base = $this->createOrganization();
        $admin = $this->createEmployee($base['designation'], $base['office'], 'Admin');
        $target = $this->createEmployee($base['designation'], $base['office'], 'Employee');
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
        $admin['user']->forceFill([
            'password' => 'lifecycle-test-password',
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
            'two_factor_confirmed_at' => CarbonImmutable::now('UTC'),
        ])->save();
        $this->selectWorkspaceForTest($admin['user']->fresh(), 'Admin');
        $proof = [
            'current_password' => 'lifecycle-test-password',
            'reason' => 'MFA protected employee archive action',
            'confirmation' => $target['employee']->employee_number,
        ];
        try {
            app(EmployeeArchiveService::class)->archiveForAdmin($admin['user']->fresh(), $target['employee']->id, $proof);
            $this->fail('MFA proof must be required.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('mfa_code', $exception->errors());
        }
        $proof['mfa_code'] = app(Google2FA::class)->getCurrentOtp($secret);
        $archived = app(EmployeeArchiveService::class)->archiveForAdmin(
            $admin['user']->fresh(), $target['employee']->id, $proof,
        );
        $this->assertSame('archived', $archived->status);
        try {
            app(EmployeeArchiveService::class)->restoreForAdmin($admin['user']->fresh(), $target['employee']->id, $proof);
            $this->fail('An MFA code cannot be reused for a second sensitive action.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('mfa_code', $exception->errors());
        }
    }

    private function createOrganization(): array
    {
        $department = Department::query()->create(['code' => $this->code('DEP'), 'name' => 'Department '.$this->suffix()]);
        $this->created['departments'][] = $department->id;
        $designation = $department->designations()->create(['code' => $this->code('DSG'), 'name' => 'Designation '.$this->suffix()]);
        $this->created['designations'][] = $designation->id;
        $office = Office::query()->create(['code' => $this->code('OFF'), 'name' => 'Office '.$this->suffix()]);
        $this->created['offices'][] = $office->id;
        $team = $department->teams()->create(['office_id' => $office->id, 'code' => $this->code('TEM'), 'name' => 'Team '.$this->suffix()]);
        $this->created['teams'][] = $team->id;

        return compact('department', 'designation', 'office', 'team');
    }

    /** @return array{user: User, employee: Employee} */
    private function createEmployee(Designation $designation, Office $office, string $roleName): array
    {
        $user = User::query()->create([
            'name' => 'Test '.$roleName,
            'email' => strtolower($roleName).'-'.bin2hex(random_bytes(6)).'@example.test',
            'password' => bin2hex(random_bytes(24)),
        ]);
        $user->forceFill([
            'account_status' => 'active',
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'must_change_password' => false,
            'password_changed_at' => CarbonImmutable::now('UTC'),
        ])->save();
        $user->assignRole(Role::findByName($roleName, 'web'));
        $this->created['users'][] = (int) $user->getKey();

        $employee = Employee::query()->create([
            'user_id' => $user->getKey(),
            'designation_id' => $designation->getKey(),
            'office_id' => $office->getKey(),
            'employee_number' => $this->code('EMP'),
            'employment_started_at' => CarbonImmutable::now('UTC')->subYear()->toDateString(),
        ]);
        $this->created['employees'][] = (int) $employee->getKey();

        return ['user' => $user->fresh(), 'employee' => $employee];
    }

    private function authenticate(User $user, string $role): void
    {
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($user, $role);
        Sanctum::actingAs($user, [], 'web');
    }

    private function code(string $prefix): string
    {
        return $prefix.'-'.strtoupper(bin2hex(random_bytes(5)));
    }

    private function suffix(): string
    {
        return bin2hex(random_bytes(4));
    }
}
