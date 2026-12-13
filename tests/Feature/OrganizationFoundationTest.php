<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Office;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use Tests\TestCase;

class OrganizationFoundationTest extends TestCase
{
    private ?object $testConnection = null;

    private ?string $previousDefaultConnection = null;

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
            $this->markTestSkipped('A dedicated isolated MySQL test database is required.');
        }

        $this->previousDefaultConnection = config('database.default');

        config([
            'database.connections.organization_test' => [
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
            ],
        ]);

        DB::purge('organization_test');
        DB::setDefaultConnection('organization_test');
        $this->testConnection = DB::connection('organization_test');

        $connectionInfo = $this->testConnection->selectOne(
            'SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name'
        );

        $this->assertSame($settings['database'], $connectionInfo->schema_name);
        $this->assertNotSame('eev_workforce', $connectionInfo->schema_name);
        $this->assertNotSame('eev_app', explode('@', $connectionInfo->account_name)[0]);

        $cipher = $this->testConnection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        $this->assertNotEmpty($cipher->Value ?? null, 'The isolated MySQL test connection must use TLS.');

        foreach (['departments', 'designations', 'offices', 'teams', 'employees', 'team_members', 'reporting_relationships'] as $table) {
            $this->assertTrue(Schema::connection('organization_test')->hasTable($table));
        }

        $this->testConnection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->testConnection !== null && $this->testConnection->transactionLevel() > 0) {
            $this->testConnection->rollBack();
        }

        DB::setDefaultConnection($this->previousDefaultConnection ?? 'sqlite');
        DB::purge('organization_test');

        parent::tearDown();
    }

    public function test_departments_designations_offices_and_teams_are_related(): void
    {
        $department = Department::query()->create([
            'code' => $this->uniqueCode('DEP'),
            'name' => 'Operations '.$this->suffix(),
        ]);

        $designation = $department->designations()->create([
            'code' => $this->uniqueCode('DSG'),
            'name' => 'Coordinator '.$this->suffix(),
        ]);

        $office = Office::query()->create([
            'code' => $this->uniqueCode('OFF'),
            'name' => 'Central Office '.$this->suffix(),
            'latitude' => 12.9715987,
            'longitude' => 77.5945627,
            'geofence_radius_meters' => 250,
        ]);

        $team = $department->teams()->create([
            'office_id' => $office->getKey(),
            'code' => $this->uniqueCode('TEM'),
            'name' => 'Operations Team '.$this->suffix(),
        ]);

        $department->refresh();
        $designation->refresh();
        $office->refresh();
        $team->refresh();

        $this->assertSame('active', $department->status);
        $this->assertSame('active', $designation->status);
        $this->assertSame('active', $office->status);
        $this->assertSame('active', $team->status);
        $this->assertTrue($designation->department->is($department));
        $this->assertTrue($team->department->is($department));
        $this->assertTrue($team->office->is($office));
        $this->assertCount(1, $department->designations);
        $this->assertCount(1, $department->teams);
        $this->assertCount(1, $office->teams);
        $this->assertSame('12.9715987', $office->latitude);
        $this->assertSame('77.5945627', $office->longitude);
    }

    public function test_database_rejects_duplicate_codes_invalid_geofences_and_orphan_foreign_keys(): void
    {
        $department = Department::query()->create([
            'code' => $this->uniqueCode('DEP'),
            'name' => 'Engineering '.$this->suffix(),
        ]);

        $this->assertQueryRejected(fn () => Department::query()->create([
            'code' => $department->code,
            'name' => 'Duplicate '.$this->suffix(),
        ]));

        $this->assertQueryRejected(fn () => Designation::query()->create([
            'department_id' => PHP_INT_MAX,
            'code' => $this->uniqueCode('DSG'),
            'name' => 'Orphan '.$this->suffix(),
        ]));

        $this->assertQueryRejected(fn () => Office::query()->create([
            'code' => $this->uniqueCode('OFF'),
            'name' => 'Invalid Latitude '.$this->suffix(),
            'latitude' => 91,
            'longitude' => 20,
            'geofence_radius_meters' => 150,
        ]));

        $this->assertQueryRejected(fn () => Office::query()->create([
            'code' => $this->uniqueCode('OFF'),
            'name' => 'Partial Geofence '.$this->suffix(),
            'latitude' => 12,
        ]));
    }

    public function test_soft_deletion_preserves_references_and_foreign_keys_restrict_hard_deletion(): void
    {
        $department = Department::query()->create([
            'code' => $this->uniqueCode('DEP'),
            'name' => 'Support '.$this->suffix(),
        ]);

        $office = Office::query()->create([
            'code' => $this->uniqueCode('OFF'),
            'name' => 'Support Office '.$this->suffix(),
        ]);

        $team = $department->teams()->create([
            'office_id' => $office->getKey(),
            'code' => $this->uniqueCode('TEM'),
            'name' => 'Support Team '.$this->suffix(),
        ]);

        $department->delete();
        $office->delete();

        $this->assertSoftDeleted($department);
        $this->assertSoftDeleted($office);
        $this->assertNull(Department::query()->find($department->getKey()));
        $this->assertNull(Office::query()->find($office->getKey()));
        $this->assertSame($department->getKey(), $team->fresh()->department_id);
        $this->assertSame($office->getKey(), $team->fresh()->office_id);

        $this->assertQueryRejected(fn () => Department::withTrashed()->findOrFail($department->getKey())->forceDelete());
        $this->assertQueryRejected(fn () => Office::withTrashed()->findOrFail($office->getKey())->forceDelete());
    }

    private function assertQueryRejected(callable $operation): void
    {
        try {
            $operation();
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Expected MySQL to reject data violating a database constraint.');
    }

    private function uniqueCode(string $prefix): string
    {
        return $prefix.'-'.strtoupper($this->suffix());
    }

    private function suffix(): string
    {
        return bin2hex(random_bytes(4));
    }
}
