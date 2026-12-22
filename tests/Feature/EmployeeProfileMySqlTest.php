<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeEducationRecordService;
use App\Services\Employees\EmployeeEmergencyContactService;
use App\Services\Employees\EmployeeEmploymentHistoryService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDO;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class EmployeeProfileMySqlTest extends TestCase
{
    private ?string $previousConnection = null;

    private array $created = ['employees' => [], 'users' => [], 'designations' => [], 'departments' => []];

    protected function setUp(): void
    {
        parent::setUp();

        $settings = [];
        foreach (['HOST', 'PORT', 'DATABASE', 'USERNAME', 'PASSWORD', 'SSL_CA'] as $setting) {
            $settings[$setting] = getenv('ORG_TEST_DB_'.$setting) ?: null;
        }
        if (in_array(null, $settings, true)) {
            $this->markTestSkipped('The dedicated isolated MySQL 8.4.13.1 test database is required.');
        }

        $this->previousConnection = config('database.default');
        config(['database.connections.profile_mysql_test' => [
            'driver' => 'mysql',
            'host' => $settings['HOST'],
            'port' => $settings['PORT'],
            'database' => $settings['DATABASE'],
            'username' => $settings['USERNAME'],
            'password' => $settings['PASSWORD'],
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
            'engine' => 'InnoDB',
            'timezone' => '+00:00',
            'options' => [PDO::MYSQL_ATTR_SSL_CA => $settings['SSL_CA'], PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
        ]]);
        DB::purge('profile_mysql_test');
        DB::setDefaultConnection('profile_mysql_test');
        $identity = DB::selectOne('SELECT VERSION() version, DATABASE() schema_name, CURRENT_USER() account_name');
        $this->assertSame('8.4.13', $identity->version);
        $this->assertSame('eev_workforce_test', $identity->schema_name);
        $this->assertSame('eev_test_runner@127.0.0.1', $identity->account_name);
        $this->assertNotEmpty(DB::selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value);
        $grants = implode(' ', array_map(static fn (object $grant): string => (string) array_values((array) $grant)[0], DB::select('SHOW GRANTS')));
        $this->assertStringContainsString('SELECT, INSERT, UPDATE, DELETE ON `eev_workforce_test`.*', $grants);
        $this->assertDoesNotMatchRegularExpression('/\b(CREATE|ALTER|DROP|GRANT OPTION)\b/i', $grants);
    }

    protected function tearDown(): void
    {
        if ($this->previousConnection !== null) {
            foreach (['employee_personal_details', 'employee_addresses', 'employee_emergency_contacts', 'educational_records', 'employment_history', 'employee_documents'] as $table) {
                if ($this->created['employees'] !== []) {
                    DB::table($table)->whereIn('employee_id', $this->created['employees'])->delete();
                }
            }
            foreach ($this->created as $table => $ids) {
                if ($ids !== []) {
                    DB::table($table)->whereIn('id', $ids)->delete();
                }
            }
            DB::setDefaultConnection($this->previousConnection);
            DB::purge('profile_mysql_test');
        }

        parent::tearDown();
    }

    public function test_mysql_enforces_employment_dates_salary_bounds_and_parent_foreign_key(): void
    {
        $employee = $this->employee();
        $base = ['employee_id' => $employee->id, 'company_name' => 'Synthetic Company', 'joined_on' => '2020-01-01'];
        $this->assertMySqlRejects(fn () => DB::table('employment_history')->insert($base + ['left_on' => '2019-12-31']), 3819);
        $this->assertMySqlRejects(fn () => DB::table('employment_history')->insert($base + ['last_drawn_annual_ctc' => -1]), 3819);
        $this->assertMySqlRejects(fn () => DB::table('employment_history')->insert(array_replace($base, ['company_name' => str_repeat('x', 191)])), 1406);
        $this->assertMySqlRejects(fn () => DB::table('employment_history')->insert(array_replace($base, ['employee_id' => PHP_INT_MAX])), 1452);
    }

    public function test_mysql_keeps_address_uniqueness_and_history_period_constraints(): void
    {
        $employee = $this->employee();
        $attributes = [
            'address_type' => 'current', 'line_1' => '12 Synthetic Road', 'city' => 'Pune',
            'state' => 'Maharashtra', 'effective_from' => '2020-01-01',
        ];
        $address = $employee->addresses()->create($attributes);
        $this->assertMySqlRejects(fn () => $employee->addresses()->create(array_replace($attributes, ['effective_from' => '2020-02-01'])), 1062);
        $this->assertMySqlRejects(fn () => DB::table('employee_addresses')->where('id', $address->id)->update(['effective_to' => '2019-12-31']), 3819);
        DB::table('employee_addresses')->where('id', $address->id)->update(['effective_to' => '2020-01-31']);
        $this->assertMySqlRejects(fn () => $employee->addresses()->create($attributes), 1062);
        $next = $employee->addresses()->create(array_replace($attributes, ['effective_from' => '2020-02-01']));
        $this->assertNotSame($address->id, $next->id);
        $this->assertSame(2, $employee->addresses()->count());
    }

    public function test_failed_emergency_contact_insert_rolls_back_primary_switch(): void
    {
        $employee = $this->employee();
        $service = new EmployeeEmergencyContactService;
        $attributes = ['contact_name' => 'Synthetic Contact', 'relationship' => 'sibling', 'phone_number' => '+910000000001', 'alternate_phone_number' => '+910000000011', 'is_primary' => true];
        $contact = $service->create($employee, $attributes);
        $this->assertMySqlRejects(fn () => $service->create($employee, $attributes), 1062);
        $this->assertTrue($contact->fresh()->is_primary);
        $this->assertSame(1, $employee->emergencyContacts()->count());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_mysql_education_identity_score_and_document_owner_constraints(): void
    {
        $employee = $this->employee();
        $otherEmployee = $this->employee();
        $attributes = ['qualification' => 'BSc', 'institution' => 'Synthetic University', 'passing_year' => 2020];
        $service = new EmployeeEducationRecordService;
        $record = $service->create($employee, $attributes);
        $this->assertMySqlRejects(fn () => $service->create($employee, $attributes), 1062);
        $this->assertMySqlRejects(fn () => DB::table('educational_records')->where('id', $record->id)->update(['score_value' => -1]), 3819);
        $documentId = DB::table('employee_documents')->insertGetId([
            'employee_id' => $otherEmployee->id,
            'document_type' => 'degree', 'storage_key' => 'synthetic/does-not-exist',
            'original_filename' => 'synthetic.pdf', 'size_bytes' => 1, 'uploaded_at_utc' => now(),
        ]);
        $this->assertMySqlRejects(fn () => DB::table('educational_records')->where('id', $record->id)->update(['certificate_document_id' => $documentId]), 1452);
        $this->assertNull($record->fresh()->certificate_document_id);
    }

    public function test_education_verified_state_is_rechecked_after_the_record_was_loaded(): void
    {
        $employee = $this->employee();
        $service = new EmployeeEducationRecordService;
        $record = $service->create($employee, ['qualification' => 'BSc', 'institution' => 'Synthetic University']);
        DB::table('educational_records')->where('id', $record->id)->update(['verification_status' => 'verified']);

        try {
            $service->update($employee, $record, ['institution' => 'Changed']);
            $this->fail('A stale model must not permit editing a verified record.');
        } catch (ConflictHttpException) {
            $this->assertSame('Synthetic University', $record->fresh()->institution);
            $this->assertSame(0, DB::transactionLevel());
        }
    }

    public function test_employment_partial_update_rechecks_current_dates_and_preserves_salary(): void
    {
        $employee = $this->employee();
        $service = new EmployeeEmploymentHistoryService;
        $record = $service->create($employee, ['company_name' => 'Synthetic Company', 'joined_on' => '2020-01-01']);
        DB::table('employment_history')->where('id', $record->id)->update(['joined_on' => '2022-01-01', 'last_drawn_annual_ctc' => 500000]);

        try {
            $service->update($employee, $record, ['left_on' => '2021-12-31', 'company_name' => 'Invalid']);
            $this->fail('A partial update must validate the latest stored date range.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('left_on', $exception->errors());
        }
        $updated = $service->update($employee, $record, ['designation' => 'Engineer', 'last_drawn_annual_ctc' => 1]);
        $this->assertSame('Synthetic Company', $updated->company_name);
        $this->assertSame('500000.00', $updated->last_drawn_annual_ctc);
        $this->assertSame('2022-01-01', $updated->joined_on->toDateString());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_concurrent_primary_contact_creations_both_succeed_with_one_active_primary(): void
    {
        $employee = $this->employee();
        $worker = <<<'PHP'
            set_time_limit(25);
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config(['database.default' => 'profile_worker', 'database.connections.profile_worker' => [
                'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '13318',
                'database' => 'eev_workforce_test', 'username' => 'eev_test_runner',
                'password' => getenv('ORG_TEST_DB_PASSWORD'), 'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true, 'timezone' => '+00:00',
                'options' => [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
            ]]);
            try {
                $db = $app->make('db');
                $db->statement('SET SESSION innodb_lock_wait_timeout = 5');
                while (microtime(true) < (float) getenv('PROFILE_WORKER_START')) { usleep(10000); }
                $employee = App\Models\Employee::query()->findOrFail((int) getenv('PROFILE_WORKER_EMPLOYEE'));
                (new App\Services\Employees\EmployeeEmergencyContactService)->create($employee, [
                    'contact_name' => 'Synthetic Contact '.getenv('PROFILE_WORKER_NUMBER'),
                    'relationship' => 'sibling', 'phone_number' => '+91000000000'.getenv('PROFILE_WORKER_NUMBER'), 'alternate_phone_number' => '+91000000001'.getenv('PROFILE_WORKER_NUMBER'), 'is_primary' => true,
                ]);
                echo 'created';
            } catch (Throwable $exception) {
                echo 'failed:'.get_class($exception);
                exit(1);
            }
            PHP;
        $environment = getenv();
        $this->assertIsArray($environment);
        $processes = [];
        $start = (string) (microtime(true) + 2);

        foreach ([1, 2] as $number) {
            $workerEnvironment = $environment;
            $workerEnvironment['PROFILE_WORKER_EMPLOYEE'] = (string) $employee->id;
            $workerEnvironment['PROFILE_WORKER_NUMBER'] = (string) $number;
            $workerEnvironment['PROFILE_WORKER_START'] = $start;
            $pipes = [];
            $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $workerEnvironment);
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            $this->assertSame('', $stderr);
            $this->assertSame(0, $exitCode, 'Concurrent contact creation returned: '.trim($stdout));
            $this->assertSame('created', $stdout);
        }
        $this->assertSame(2, $employee->emergencyContacts()->count());
        $this->assertSame(1, $employee->emergencyContacts()->whereNull('effective_to')->where('is_primary', true)->count());
    }

    private function employee(): Employee
    {
        $suffix = bin2hex(random_bytes(6));
        $department = Department::query()->create(['code' => 'DEP-'.$suffix, 'name' => 'Synthetic Department '.$suffix]);
        $this->created['departments'][] = $department->id;
        $designation = $department->designations()->create(['code' => 'DSG-'.$suffix, 'name' => 'Synthetic Designation '.$suffix]);
        $this->created['designations'][] = $designation->id;
        $user = User::query()->create(['name' => 'Synthetic Employee', 'email' => $suffix.'@example.test', 'password' => bin2hex(random_bytes(16))]);
        $this->created['users'][] = $user->id;
        $employee = Employee::query()->create([
            'user_id' => $user->id, 'designation_id' => $designation->id,
            'employee_number' => 'EMP-'.$suffix, 'employment_started_at' => '2019-01-01',
        ])->refresh();
        $this->created['employees'][] = $employee->id;

        return $employee;
    }

    private function assertMySqlRejects(callable $operation, int $driverCode): void
    {
        try {
            $operation();
        } catch (QueryException $exception) {
            $this->assertSame($driverCode, (int) ($exception->errorInfo[1] ?? 0));

            return;
        }
        $this->fail('MySQL accepted a record that should violate an actual schema constraint.');
    }
}
