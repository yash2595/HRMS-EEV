<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\ReportingRelationship;
use App\Models\Team;
use App\Models\User;
use App\Services\Attendance\AttendanceQueryService;
use App\Services\Attendance\OfficialDutyService;
use App\Services\Employees\CentralApprovalService;
use App\Services\Employees\OfficialDutyEligibilityResolver;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use PDO;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OfficialDutyTest extends TestCase
{
    private const CONNECTION = 'official_duty_isolated_mysql';

    private ?string $previousConnection = null;

    private bool $transactionOpen = false;

    protected function setUp(): void
    {
        parent::setUp();
        $settings = [];
        foreach (['HOST', 'PORT', 'DATABASE', 'USERNAME', 'PASSWORD', 'SSL_CA'] as $name) {
            $settings[$name] = getenv('ORG_TEST_DB_'.$name) ?: null;
        }
        if (in_array(null, $settings, true)) {
            $this->markTestSkipped('The isolated MySQL test connection is required.');
        }
        self::assertSame(['127.0.0.1', '13318', 'eev_workforce_test', 'eev_test_runner'],
            array_map(fn (string $key) => $settings[$key], ['HOST', 'PORT', 'DATABASE', 'USERNAME']));
        $this->previousConnection = config('database.default');
        config(['database.connections.'.self::CONNECTION => [
            'driver' => 'mysql', 'url' => null, 'host' => $settings['HOST'], 'port' => $settings['PORT'],
            'database' => $settings['DATABASE'], 'username' => $settings['USERNAME'], 'password' => $settings['PASSWORD'],
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
            'strict' => true, 'engine' => 'InnoDB', 'timezone' => '+00:00',
            'options' => [PDO::MYSQL_ATTR_SSL_CA => $settings['SSL_CA'], PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
        ]]);
        DB::purge(self::CONNECTION);
        DB::setDefaultConnection(self::CONNECTION);
        $db = DB::connection(self::CONNECTION);
        $identity = $db->selectOne('SELECT VERSION() AS version, DATABASE() AS schema_name, CURRENT_USER() AS account_name, @@port AS port');
        self::assertStringStartsWith('8.4.13', $identity->version);
        self::assertSame('eev_workforce_test', $identity->schema_name);
        self::assertSame('eev_test_runner@127.0.0.1', $identity->account_name);
        self::assertSame(13318, (int) $identity->port);
        self::assertNotSame('', (string) $db->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value);
        self::assertSame(1, $db->table('migrations')->where('migration', '2026_12_03_074352_create_official_duty_requests_and_intervals')->count());
        $this->seed(DatabaseSeeder::class);
        $db->beginTransaction();
        $this->transactionOpen = true;
    }

    protected function tearDown(): void
    {
        if ($this->transactionOpen) {
            DB::connection(self::CONNECTION)->rollBack();
        }
        if ($this->previousConnection !== null) {
            DB::setDefaultConnection($this->previousConnection);
            DB::purge(self::CONNECTION);
        }
        parent::tearDown();
    }

    public function test_request_approval_history_and_overlapping_periods(): void
    {
        [$user, $employee] = $this->employee('Employee');
        [$manager, $managerEmployee] = $this->employee('Manager');
        $relationship = ReportingRelationship::query()->create([
            'employee_id' => $employee->id, 'reports_to_employee_id' => $managerEmployee->id,
            'relationship_type' => 'primary', 'effective_from' => CarbonImmutable::now('UTC')->subDay(),
        ]);
        $relationship->forceFill(['status' => 'active'])->save();
        $local = CarbonImmutable::now('Asia/Kolkata')->addDay()->startOfDay();
        $payload = [
            'duty_date' => $local->toDateString(), 'work_timezone' => 'Asia/Kolkata',
            'purpose' => 'Client site review', 'period_type' => 'full_day', 'intervals' => [
                ['starts_at' => $local->addHours(10)->format('Y-m-d\TH:i:sP'),
                    'ends_at' => $local->addHours(12)->format('Y-m-d\TH:i:sP'), 'visit_location' => 'Client office'],
                ['starts_at' => $local->addHours(14)->format('Y-m-d\TH:i:sP'),
                    'ends_at' => $local->addHours(16)->format('Y-m-d\TH:i:sP'), 'visit_location' => 'Field site'],
            ],
        ];
        $service = app(OfficialDutyService::class);
        $this->selectWorkspaceForTest($user, 'Employee');
        $request = $service->submit($user, $payload);
        self::assertSame('pending', $request->status);
        self::assertCount(2, $request->intervals);
        self::assertSame(1, DB::table('approval_records')->where('request_type', 'official_duty')->where('request_id', $request->id)->count());
        $this->expectException(ValidationException::class);
        $service->submit($user, $payload);
    }

    public function test_manager_decision_is_scoped_and_cannot_self_approve(): void
    {
        [$user, $employee] = $this->employee('Employee');
        [$manager, $managerEmployee] = $this->employee('Manager');
        [$otherManager] = $this->employee('Manager');
        $relationship = ReportingRelationship::query()->create([
            'employee_id' => $employee->id, 'reports_to_employee_id' => $managerEmployee->id,
            'relationship_type' => 'primary', 'effective_from' => CarbonImmutable::now('UTC')->subDay(),
        ]);
        $relationship->forceFill(['status' => 'active'])->save();
        $local = CarbonImmutable::now('Asia/Kolkata')->addDay()->startOfDay();
        $service = app(OfficialDutyService::class);
        $this->selectWorkspaceForTest($user, 'Employee');
        $request = $service->submit($user, [
            'duty_date' => $local->toDateString(), 'work_timezone' => 'Asia/Kolkata', 'purpose' => 'Official visit', 'period_type' => 'partial_day',
            'intervals' => [['starts_at' => $local->addHours(10)->format('Y-m-d\TH:i:sP'),
                'ends_at' => $local->addHours(12)->format('Y-m-d\TH:i:sP'), 'visit_location' => 'Client office']],
        ]);
        $this->selectWorkspaceForTest($otherManager, 'Manager');
        try {
            $service->decide($otherManager, $request->id, 'approved', null, true);
            self::fail('An unrelated manager must not approve.');
        } catch (HttpException) {
            self::assertSame('pending', $request->fresh()->status);
        }
        $this->selectWorkspaceForTest($manager, 'Manager');
        self::assertContains($request->id, collect(app(CentralApprovalService::class)->queue($manager, ['category' => 'official_duty'])['data'])
            ->pluck('request_id')->all());
        $approved = $service->decide($manager, $request->id, 'approved', null, true);
        self::assertSame('approved', $approved->status);
        self::assertTrue($approved->field_access_approved);
        $detail = app(CentralApprovalService::class)->detail($manager, 'official_duty', $request->id);
        self::assertCount(1, $detail['request']['intervals']);
        self::assertSame('Client office', $detail['request']['intervals'][0]['visit_location']);
        self::assertSame(['created', 'approved'], DB::table('approval_record_history')
            ->whereIn('approval_record_id', DB::table('approval_records')->where('request_type', 'official_duty')->where('request_id', $request->id)->select('id'))
            ->orderBy('event_number')->pluck('event_type')->all());
    }

    public function test_approved_field_duty_bypasses_login_office_geofence_for_its_valid_interval(): void
    {
        [$user, $employee] = $this->employee('Employee');
        [$manager, $managerEmployee] = $this->employee('Manager');
        $relationship = ReportingRelationship::query()->create([
            'employee_id' => $employee->id, 'reports_to_employee_id' => $managerEmployee->id,
            'relationship_type' => 'primary', 'effective_from' => CarbonImmutable::now('UTC')->subDay(),
        ]);
        $relationship->forceFill(['status' => 'active'])->save();
        $now = CarbonImmutable::now('Asia/Kolkata');
        $service = app(OfficialDutyService::class);
        $this->selectWorkspaceForTest($user, 'Employee');
        $request = $service->submit($user, [
            'duty_date' => $now->toDateString(), 'work_timezone' => 'Asia/Kolkata', 'purpose' => 'Field inspection', 'period_type' => 'partial_day',
            'intervals' => [['starts_at' => $now->subMinutes(5)->format('Y-m-d\TH:i:sP'),
                'ends_at' => $now->addHour()->format('Y-m-d\TH:i:sP'), 'visit_location' => 'Inspection site']],
        ]);
        $this->selectWorkspaceForTest($manager, 'Manager');
        $service->decide($manager, $request->id, 'approved', null, true);
        self::assertTrue($user->fresh()->canCompleteAuthentication());
        self::assertSame('approved', $request->fresh()->status);
        self::assertTrue($request->fresh()->field_access_approved);
        self::assertTrue($request->intervals()->firstOrFail()->starts_at_utc->lessThanOrEqualTo(CarbonImmutable::now('UTC')));
        self::assertTrue($request->intervals()->firstOrFail()->ends_at_utc->greaterThan(CarbonImmutable::now('UTC')));
        self::assertSame($request->id, (int) DB::table('official_duty_requests as requests')
            ->join('official_duty_intervals as intervals', 'intervals.official_duty_request_id', '=', 'requests.id')
            ->where('requests.employee_id', $employee->id)->where('requests.status', 'approved')
            ->where('requests.field_access_approved', true)->value('requests.id'));
        $instant = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        self::assertSame(1, DB::table('official_duty_intervals')->where('official_duty_request_id', $request->id)
            ->where('starts_at_utc', '<=', $instant)->count());
        self::assertSame(1, DB::table('official_duty_intervals')->where('official_duty_request_id', $request->id)
            ->where('ends_at_utc', '>', $instant)->count());
        self::assertSame($request->id, app(OfficialDutyEligibilityResolver::class)->approvedFieldAccessId($employee, CarbonImmutable::now('UTC')));

        $this->selectWorkspaceForTest($user, 'Employee');
        $summary = app(AttendanceQueryService::class)->summary($user, $employee->id, $now->toDateString());
        self::assertSame([$request->id], $summary['official_duty']['request_ids']);
        self::assertGreaterThanOrEqual(4, $summary['official_duty']['recognized_total_minutes']);
        self::assertNull($summary['evidence']);

        $this->postJson('/login', ['email' => $user->email, 'password' => 'DutyTestPassword!123'])->assertOk();
        self::assertSame('LOCATION_NOT_REQUIRED_EXEMPT', json_decode((string) DB::table('audit_logs')
            ->where('action', 'auth.login_location_decision')->where('reason', 'LOCATION_NOT_REQUIRED_EXEMPT')
            ->orderByDesc('id')->value('after_state'), true)['reason_code']);
        self::assertSame('not_provided', DB::table('attendance_location_records')->where('employee_id', $employee->id)
            ->where('event_type', 'login')->value('verification_status'));
        self::assertNull(session('auth.field_duty_id'));

        $this->selectWorkspaceForTest($manager, 'Manager');
        $service->revoke($manager, $request->id, 'Assignment withdrawn');
        self::assertNull(app(OfficialDutyEligibilityResolver::class)->approvedFieldAccessId($employee, CarbonImmutable::now('UTC')));
    }

    public function test_api_rejects_client_identity_and_unrelated_review(): void
    {
        [$user, $employee] = $this->employee('Employee');
        [$manager, $managerEmployee] = $this->employee('Manager');
        [$otherManager] = $this->employee('Manager');
        $relationship = ReportingRelationship::query()->create([
            'employee_id' => $employee->id, 'reports_to_employee_id' => $managerEmployee->id,
            'relationship_type' => 'primary', 'effective_from' => CarbonImmutable::now('UTC')->subDay(),
        ]);
        $relationship->forceFill(['status' => 'active'])->save();
        $tomorrow = CarbonImmutable::now('Asia/Kolkata')->addDay()->startOfDay();
        $payload = [
            'duty_date' => $tomorrow->toDateString(), 'work_timezone' => 'Asia/Kolkata', 'purpose' => 'Customer visit', 'period_type' => 'partial_day',
            'intervals' => [['starts_at' => $tomorrow->addHours(10)->format('Y-m-d\TH:i:sP'),
                'ends_at' => $tomorrow->addHours(12)->format('Y-m-d\TH:i:sP'), 'visit_location' => 'Customer site']],
        ];
        Auth::forgetGuards();
        Sanctum::actingAs($user, [], 'web');
        $this->postJson('/api/v1/official-duty-requests', $payload + ['employee_id' => $managerEmployee->id])->assertUnprocessable();
        $response = $this->postJson('/api/v1/official-duty-requests', $payload)->assertCreated()->assertJsonPath('employee_id', $employee->id);
        $id = $response->json('id');
        Auth::forgetGuards();
        Sanctum::actingAs($otherManager, [], 'web');
        $this->postJson("/api/v1/official-duty-requests/{$id}/decision", ['decision' => 'approved'])
            ->assertNotFound();
        Auth::forgetGuards();
        Sanctum::actingAs($manager, [], 'web');
        $this->postJson("/api/v1/official-duty-requests/{$id}/decision", ['decision' => 'approved'])
            ->assertOk()->assertJsonPath('status', 'approved');
    }

    public function test_concurrent_submissions_accept_only_one_overlapping_request(): void
    {
        [$user, $employee] = $this->employee('Employee');
        $designationId = $employee->designation_id;
        $departmentId = $employee->designation->department_id;
        DB::connection(self::CONNECTION)->commit();
        $this->transactionOpen = false;
        $local = CarbonImmutable::now('Asia/Kolkata')->addDay()->startOfDay();
        $payload = json_encode([
            'duty_date' => $local->toDateString(), 'work_timezone' => 'Asia/Kolkata', 'purpose' => 'Parallel field assignment', 'period_type' => 'partial_day',
            'intervals' => [['starts_at' => $local->addHours(10)->format('Y-m-d\TH:i:sP'),
                'ends_at' => $local->addHours(12)->format('Y-m-d\TH:i:sP'), 'visit_location' => 'Customer site']],
        ], JSON_THROW_ON_ERROR);
        $environment = getenv();
        self::assertIsArray($environment);
        $environment['TEST_DUTY_USER_ID'] = (string) $user->id;
        $environment['TEST_DUTY_PAYLOAD'] = $payload;
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (getenv('ORG_TEST_DB_HOST') !== '127.0.0.1' || getenv('ORG_TEST_DB_PORT') !== '13318'
                || getenv('ORG_TEST_DB_DATABASE') !== 'eev_workforce_test' || getenv('ORG_TEST_DB_USERNAME') !== 'eev_test_runner') exit(2);
            $mysql = config('database.connections.mysql');
            $mysql['host'] = getenv('ORG_TEST_DB_HOST'); $mysql['port'] = getenv('ORG_TEST_DB_PORT');
            $mysql['database'] = getenv('ORG_TEST_DB_DATABASE'); $mysql['username'] = getenv('ORG_TEST_DB_USERNAME');
            $mysql['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $mysql['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
            config(['database.default' => 'official_duty_race', 'database.connections.official_duty_race' => $mysql]);
            Illuminate\Support\Facades\DB::purge('official_duty_race');
            $db = Illuminate\Support\Facades\DB::connection('official_duty_race');
            $identity = $db->selectOne('SELECT VERSION() AS version, DATABASE() AS db, CURRENT_USER() AS account');
            if (!str_starts_with($identity->version, '8.4.13') || $identity->db !== 'eev_workforce_test'
                || $identity->account !== 'eev_test_runner@127.0.0.1'
                || !$db->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value) exit(3);
            $user = App\Models\User::query()->findOrFail((int) getenv('TEST_DUTY_USER_ID'));
            $role = $user->roles()->where('roles.name', 'Employee')->firstOrFail();
            $request = app('request');
            $request->attributes->set('workspace.user_id', (int) $user->id);
            $request->attributes->set('workspace.role_id', (int) $role->id);
            $request->attributes->set('workspace.role_name', 'Employee');
            $request->attributes->set('workspace.invalidated', false);
            if (fgets(STDIN) === false) exit(4);
            try {
                app(App\Services\Attendance\OfficialDutyService::class)->submit($user, json_decode(getenv('TEST_DUTY_PAYLOAD'), true, 512, JSON_THROW_ON_ERROR));
                echo "CREATED\n";
            } catch (Illuminate\Validation\ValidationException) {
                echo "CONFLICT\n";
            }
            PHP;
        $processes = [];
        try {
            for ($i = 0; $i < 2; $i++) {
                $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $environment);
                self::assertIsResource($process);
                $processes[] = [$process, $pipes];
            }
            foreach ($processes as [, $pipes]) {
                fwrite($pipes[0], "go\n");
                fclose($pipes[0]);
            }
            $results = [];
            foreach ($processes as [$process, $pipes]) {
                $results[] = trim((string) stream_get_contents($pipes[1]));
                fclose($pipes[1]);
                $error = stream_get_contents($pipes[2]);
                fclose($pipes[2]);
                self::assertSame('', $error);
                self::assertSame(0, proc_close($process));
            }
            $processes = [];
            sort($results);
            self::assertSame(['CONFLICT', 'CREATED'], $results);
            self::assertSame(1, DB::table('official_duty_requests')->where('employee_id', $employee->id)->count());
        } finally {
            foreach ($processes as [$process, $pipes]) {
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                if (is_resource($process)) {
                    proc_terminate($process);
                    proc_close($process);
                }
            }
            $ids = DB::table('official_duty_requests')->where('employee_id', $employee->id)->pluck('id');
            $approvalIds = DB::table('approval_records')->where('request_type', 'official_duty')->whereIn('request_id', $ids)->pluck('id');
            DB::table('approval_record_history')->whereIn('approval_record_id', $approvalIds)->delete();
            DB::table('approval_records')->whereIn('id', $approvalIds)->delete();
            DB::table('audit_logs')->where('entity_type', 'official_duty_request')->whereIn('entity_id', $ids)->delete();
            DB::table('official_duty_intervals')->whereIn('official_duty_request_id', $ids)->delete();
            DB::table('official_duty_requests')->whereIn('id', $ids)->delete();
            DB::table('model_has_roles')->where('model_id', $user->id)->where('model_type', $user->getMorphClass())->delete();
            DB::table('employees')->where('id', $employee->id)->delete();
            DB::table('users')->where('id', $user->id)->delete();
            DB::table('designations')->where('id', $designationId)->delete();
            DB::table('departments')->where('id', $departmentId)->delete();
        }
    }

    public function test_concurrent_manager_decisions_write_one_terminal_transition(): void
    {
        [$employeeUser, $employee] = $this->employee('Employee');
        [$manager, $managerEmployee] = $this->employee('Manager');
        $departmentIds = [$employee->designation->department_id, $managerEmployee->designation->department_id];
        $relationship = ReportingRelationship::query()->create([
            'employee_id' => $employee->id, 'reports_to_employee_id' => $managerEmployee->id,
            'relationship_type' => 'primary', 'effective_from' => CarbonImmutable::now('UTC')->subDay(),
        ]);
        $relationship->forceFill(['status' => 'active'])->save();
        $day = CarbonImmutable::now('Asia/Kolkata')->addDay()->startOfDay();
        $this->selectWorkspaceForTest($employeeUser, 'Employee');
        $request = app(OfficialDutyService::class)->submit($employeeUser, [
            'duty_date' => $day->toDateString(), 'period_type' => 'partial_day', 'work_timezone' => 'Asia/Kolkata',
            'purpose' => 'Concurrent decision test', 'intervals' => [[
                'starts_at' => $day->addHours(9)->format('Y-m-d\\TH:i:sP'),
                'ends_at' => $day->addHours(10)->format('Y-m-d\\TH:i:sP'), 'visit_location' => 'Customer site',
            ]],
        ]);
        DB::connection(self::CONNECTION)->commit();
        $this->transactionOpen = false;

        $environment = getenv();
        self::assertIsArray($environment);
        $environment['TEST_DUTY_MANAGER_ID'] = (string) $manager->id;
        $environment['TEST_DUTY_REQUEST_ID'] = (string) $request->id;
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (getenv('ORG_TEST_DB_HOST') !== '127.0.0.1' || getenv('ORG_TEST_DB_PORT') !== '13318'
                || getenv('ORG_TEST_DB_DATABASE') !== 'eev_workforce_test' || getenv('ORG_TEST_DB_USERNAME') !== 'eev_test_runner') exit(2);
            $mysql = config('database.connections.mysql');
            $mysql['host'] = getenv('ORG_TEST_DB_HOST'); $mysql['port'] = getenv('ORG_TEST_DB_PORT');
            $mysql['database'] = getenv('ORG_TEST_DB_DATABASE'); $mysql['username'] = getenv('ORG_TEST_DB_USERNAME');
            $mysql['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $mysql['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
            config(['database.default' => 'official_duty_decision_race', 'database.connections.official_duty_decision_race' => $mysql]);
            Illuminate\Support\Facades\DB::purge('official_duty_decision_race');
            $db = Illuminate\Support\Facades\DB::connection('official_duty_decision_race');
            $identity = $db->selectOne('SELECT VERSION() AS version, DATABASE() AS db, CURRENT_USER() AS account');
            if (!str_starts_with($identity->version, '8.4.13') || $identity->db !== 'eev_workforce_test'
                || $identity->account !== 'eev_test_runner@127.0.0.1'
                || !$db->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value) exit(3);
            $user = App\Models\User::query()->findOrFail((int) getenv('TEST_DUTY_MANAGER_ID'));
            $role = $user->roles()->where('roles.name', 'Manager')->firstOrFail();
            $request = app('request');
            $request->attributes->set('workspace.user_id', (int) $user->id);
            $request->attributes->set('workspace.role_id', (int) $role->id);
            $request->attributes->set('workspace.role_name', 'Manager');
            $request->attributes->set('workspace.invalidated', false);
            if (fgets(STDIN) === false) exit(4);
            try {
                app(App\Services\Attendance\OfficialDutyService::class)->decide($user,
                    (int) getenv('TEST_DUTY_REQUEST_ID'), getenv('TEST_DUTY_DECISION'), 'Concurrent decision test', false);
                echo strtoupper(getenv('TEST_DUTY_DECISION'))."\n";
            } catch (Illuminate\Validation\ValidationException) {
                echo "CONFLICT\n";
            }
            PHP;

        $processes = [];
        try {
            foreach (['approved', 'rejected'] as $decision) {
                $workerEnvironment = $environment;
                $workerEnvironment['TEST_DUTY_DECISION'] = $decision;
                $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $workerEnvironment);
                self::assertIsResource($process);
                $processes[] = [$process, $pipes];
            }
            foreach ($processes as [, $pipes]) {
                fwrite($pipes[0], "go\n");
                fclose($pipes[0]);
            }
            $results = [];
            foreach ($processes as [$process, $pipes]) {
                $results[] = trim((string) stream_get_contents($pipes[1]));
                fclose($pipes[1]);
                $error = stream_get_contents($pipes[2]);
                fclose($pipes[2]);
                self::assertSame('', $error);
                self::assertSame(0, proc_close($process));
            }
            $processes = [];
            sort($results);
            self::assertSame(1, count(array_intersect($results, ['APPROVED', 'REJECTED'])));
            self::assertSame(1, count(array_filter($results, static fn (string $result): bool => $result === 'CONFLICT')));
            $final = $request->fresh();
            self::assertContains($final->status, ['approved', 'rejected']);
            self::assertSame(['created', $final->status], $final->approvalRecord()->firstOrFail()->history()->pluck('event_type')->all());
        } finally {
            foreach ($processes as [$process, $pipes]) {
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                if (is_resource($process)) {
                    proc_terminate($process);
                    proc_close($process);
                }
            }
            $approvalIds = DB::table('approval_records')->where('request_type', 'official_duty')
                ->where('request_id', $request->id)->pluck('id');
            DB::table('approval_record_history')->whereIn('approval_record_id', $approvalIds)->delete();
            DB::table('approval_records')->whereIn('id', $approvalIds)->delete();
            DB::table('audit_logs')->where('entity_type', 'official_duty_request')->where('entity_id', $request->id)->delete();
            DB::table('notifications')->where('category', 'official_duty')->where('reference_id', $request->id)->delete();
            DB::table('official_duty_intervals')->where('official_duty_request_id', $request->id)->delete();
            DB::table('official_duty_requests')->where('id', $request->id)->delete();
            DB::table('reporting_relationships')->where('employee_id', $employee->id)
                ->orWhere('reports_to_employee_id', $managerEmployee->id)->delete();
            DB::table('model_has_roles')->whereIn('model_id', [$employeeUser->id, $manager->id])
                ->where('model_type', $employeeUser->getMorphClass())->delete();
            DB::table('employees')->whereIn('id', [$employee->id, $managerEmployee->id])->delete();
            DB::table('users')->whereIn('id', [$employeeUser->id, $manager->id])->delete();
            DB::table('designations')->whereIn('id', [$employee->designation_id, $managerEmployee->designation_id])->delete();
            DB::table('departments')->whereIn('id', $departmentIds)->delete();
        }
    }

    public function test_team_leader_scope_requires_effective_leadership_assignment(): void
    {
        [$employeeUser, $employee] = $this->employee('Employee');
        [$teamLeader, $teamLeaderEmployee] = $this->employee('Team Leader');
        [$unassignedLeader, $unassignedLeaderEmployee] = $this->employee('Team Leader');
        [$admin] = $this->employee('Admin');
        $team = Team::query()->create([
            'department_id' => $teamLeaderEmployee->designation->department_id,
            'code' => 'DUTY-TEAM-'.strtoupper(bin2hex(random_bytes(4))),
            'name' => 'Official duty team '.strtoupper(bin2hex(random_bytes(3))),
            'status' => 'active',
        ]);
        $effectiveFrom = CarbonImmutable::now('UTC')->subDay();
        foreach ([$employee, $teamLeaderEmployee, $unassignedLeaderEmployee] as $member) {
            DB::table('team_members')->insert([
                'employee_id' => $member->id, 'team_id' => $team->id, 'membership_type' => 'primary',
                'status' => 'active', 'effective_from' => $effectiveFrom,
                'created_at' => $effectiveFrom, 'updated_at' => $effectiveFrom,
            ]);
        }
        DB::table('team_lead_assignments')->insert([
            'team_id' => $team->id, 'employee_id' => $teamLeaderEmployee->id,
            'assigned_by_user_id' => $admin->id, 'status' => 'active',
            'effective_from' => $effectiveFrom, 'created_at' => $effectiveFrom, 'updated_at' => $effectiveFrom,
        ]);

        $day = CarbonImmutable::now('Asia/Kolkata')->addDay()->startOfDay();
        $this->selectWorkspaceForTest($employeeUser, 'Employee');
        $request = app(OfficialDutyService::class)->submit($employeeUser, [
            'duty_date' => $day->toDateString(), 'period_type' => 'partial_day', 'work_timezone' => 'Asia/Kolkata',
            'purpose' => 'Team leader scoped review', 'intervals' => [[
                'starts_at' => $day->addHours(9)->format('Y-m-d\\TH:i:sP'),
                'ends_at' => $day->addHours(10)->format('Y-m-d\\TH:i:sP'), 'visit_location' => 'Customer site',
            ]],
        ]);

        $this->selectWorkspaceForTest($unassignedLeader, 'Team Leader');
        $service = app(OfficialDutyService::class);
        self::assertSame(0, $service->review($unassignedLeader, 20)->total());
        try {
            $service->decide($unassignedLeader, $request->id, 'approved', null, false);
            self::fail('A team member without an effective team-lead assignment must not approve.');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->getStatusCode());
        }

        $this->selectWorkspaceForTest($teamLeader, 'Team Leader');
        self::assertSame(1, $service->review($teamLeader, 20)->total());
        $queue = app(CentralApprovalService::class)->queue($teamLeader, ['category' => 'official_duty']);
        self::assertContains($request->id, collect($queue['data'])->pluck('request_id')->all());
        self::assertSame(1, DB::table('notifications')->where('notifiable_id', $teamLeader->id)
            ->where('category', 'official_duty')->where('reference_id', $request->id)->count());
        self::assertSame('approved', $service->decide($teamLeader, $request->id, 'approved', null, false)->status);
    }

    public function test_pending_requests_can_be_cancelled_or_rejected_with_audited_reasons(): void
    {
        [$employeeUser, $employee] = $this->employee('Employee');
        [$manager, $managerEmployee] = $this->employee('Manager');
        $relationship = ReportingRelationship::query()->create([
            'employee_id' => $employee->id, 'reports_to_employee_id' => $managerEmployee->id,
            'relationship_type' => 'primary', 'effective_from' => CarbonImmutable::now('UTC')->subDay(),
        ]);
        $relationship->forceFill(['status' => 'active'])->save();
        $day = CarbonImmutable::now('Asia/Kolkata')->addDay()->startOfDay();
        $service = app(OfficialDutyService::class);
        $this->selectWorkspaceForTest($employeeUser, 'Employee');
        $cancelled = $service->submit($employeeUser, [
            'duty_date' => $day->toDateString(), 'period_type' => 'full_day', 'work_timezone' => 'Asia/Kolkata',
            'purpose' => 'Visit later cancelled', 'intervals' => [[
                'starts_at' => $day->addHours(9)->format('Y-m-d\\TH:i:sP'),
                'ends_at' => $day->addHours(10)->format('Y-m-d\\TH:i:sP'), 'visit_location' => 'Client site',
            ]],
        ]);
        $cancelled = $service->cancel($employeeUser, $cancelled->id, 'Visit rescheduled');
        self::assertSame('cancelled', $cancelled->status);
        self::assertSame('Visit rescheduled', $cancelled->cancellation_reason);

        $this->selectWorkspaceForTest($employeeUser, 'Employee');
        $rejected = $service->submit($employeeUser, [
            'duty_date' => $day->addDays(1)->toDateString(), 'period_type' => 'partial_day', 'work_timezone' => 'Asia/Kolkata',
            'purpose' => 'Visit later rejected', 'intervals' => [[
                'starts_at' => $day->addDays(1)->addHours(9)->format('Y-m-d\\TH:i:sP'),
                'ends_at' => $day->addDays(1)->addHours(10)->format('Y-m-d\\TH:i:sP'), 'visit_location' => 'Client site',
            ]],
        ]);
        $this->selectWorkspaceForTest($manager, 'Manager');
        $rejected = $service->decide($manager, $rejected->id, 'rejected', 'Client visit is out of scope.', false);
        self::assertSame('rejected', $rejected->status);
        self::assertSame('Client visit is out of scope.', $rejected->decision_reason);
        self::assertSame(['created', 'rejected'], $rejected->approvalRecord()->firstOrFail()->history()->pluck('event_type')->all());
    }

    public function test_official_duty_cannot_overlap_an_approved_wfh_period(): void
    {
        [$user] = $this->employee('Employee');
        [$manager] = $this->employee('Manager');
        $day = CarbonImmutable::now('Asia/Kolkata')->addDay()->startOfDay();
        $start = $day->addHours(9)->utc();
        $end = $day->addHours(12)->utc();
        DB::table('employee_wfh_requests')->insert([
            'employee_id' => $user->employee->id, 'requested_by_user_id' => $user->id,
            'period_type' => 'partial_day', 'reason' => 'Approved remote work period', 'work_timezone' => 'Asia/Kolkata',
            'starts_at_utc' => $start, 'ends_at_utc' => $end, 'status' => 'approved',
            'requested_at_utc' => CarbonImmutable::now('UTC'), 'decided_by_user_id' => $manager->id,
            'decided_at_utc' => CarbonImmutable::now('UTC'), 'created_at' => CarbonImmutable::now('UTC'),
            'updated_at' => CarbonImmutable::now('UTC'),
        ]);
        $this->selectWorkspaceForTest($user, 'Employee');
        try {
            app(OfficialDutyService::class)->submit($user, [
                'duty_date' => $day->toDateString(), 'period_type' => 'partial_day', 'work_timezone' => 'Asia/Kolkata',
                'purpose' => 'Overlapping field visit', 'intervals' => [[
                    'starts_at' => $start->addHour()->setTimezone('Asia/Kolkata')->format('Y-m-d\\TH:i:sP'),
                    'ends_at' => $end->setTimezone('Asia/Kolkata')->format('Y-m-d\\TH:i:sP'), 'visit_location' => 'Client site',
                ]],
            ]);
            self::fail('Official duty cannot overlap an approved WFH period.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('intervals', $exception->errors());
        }
        self::assertSame(0, DB::table('official_duty_requests')->where('employee_id', $user->employee->id)->count());
    }

    public function test_supporting_document_is_employee_owned_and_timezone_offset_must_match(): void
    {
        [$user, $employee] = $this->employee('Employee');
        [, $otherEmployee] = $this->employee('Employee');
        $now = CarbonImmutable::now('Asia/Kolkata')->addDay()->startOfDay();
        $document = DB::table('employee_documents')->insertGetId([
            'employee_id' => $employee->id, 'uploaded_by_user_id' => $user->id,
            'document_type' => 'official_duty_evidence', 'storage_disk' => 'private',
            'storage_key' => 'official-duty/'.strtolower(bin2hex(random_bytes(8))),
            'original_filename' => 'evidence.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 100,
            'verification_status' => 'pending', 'uploaded_at_utc' => CarbonImmutable::now('UTC'),
            'created_at' => CarbonImmutable::now('UTC'), 'updated_at' => CarbonImmutable::now('UTC'),
        ]);
        $otherDocument = DB::table('employee_documents')->insertGetId([
            'employee_id' => $otherEmployee->id, 'document_type' => 'official_duty_evidence',
            'storage_disk' => 'private', 'storage_key' => 'official-duty/'.strtolower(bin2hex(random_bytes(8))),
            'original_filename' => 'other-evidence.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 100,
            'verification_status' => 'pending', 'uploaded_at_utc' => CarbonImmutable::now('UTC'),
            'created_at' => CarbonImmutable::now('UTC'), 'updated_at' => CarbonImmutable::now('UTC'),
        ]);
        $personalDocument = DB::table('employee_documents')->insertGetId([
            'employee_id' => $employee->id, 'uploaded_by_user_id' => $user->id,
            'document_type' => 'identity_document', 'storage_disk' => 'private',
            'storage_key' => 'employee-private/'.strtolower(bin2hex(random_bytes(8))),
            'original_filename' => 'identity.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 100,
            'verification_status' => 'verified', 'uploaded_at_utc' => CarbonImmutable::now('UTC'),
            'created_at' => CarbonImmutable::now('UTC'), 'updated_at' => CarbonImmutable::now('UTC'),
        ]);
        $payload = [
            'duty_date' => $now->toDateString(), 'period_type' => 'partial_day', 'work_timezone' => 'Asia/Kolkata',
            'purpose' => 'Evidence ownership check', 'supporting_document_id' => $document,
            'intervals' => [['starts_at' => $now->addHours(9)->format('Y-m-d\\TH:i:sP'),
                'ends_at' => $now->addHours(10)->format('Y-m-d\\TH:i:sP'), 'visit_location' => 'Client location']],
        ];
        $this->selectWorkspaceForTest($user, 'Employee');
        try {
            app(OfficialDutyService::class)->submit($user, array_replace($payload, ['supporting_document_id' => $personalDocument]));
            self::fail('An employee identity document must not be shared as duty evidence.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('supporting_document_id', $exception->errors());
        }
        try {
            app(OfficialDutyService::class)->submit($user, array_replace($payload, ['supporting_document_id' => $otherDocument]));
            self::fail('A different employee document must not be attached.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('supporting_document_id', $exception->errors());
        }
        $saved = app(OfficialDutyService::class)->submit($user, $payload);
        self::assertSame((int) $document, (int) $saved->supporting_document_id);
        self::assertSame('partial_day', $saved->period_type);
        $this->expectException(ValidationException::class);
        app(OfficialDutyService::class)->submit($user, array_replace($payload, [
            'duty_date' => $now->addDays(2)->toDateString(),
            'intervals' => [['starts_at' => $now->addDays(2)->addHours(9)->format('Y-m-d\\TH:i:s').'+00:00',
                'ends_at' => $now->addDays(2)->addHours(10)->format('Y-m-d\\TH:i:s').'+00:00', 'visit_location' => 'Client location']],
        ]));
    }

    public function test_manager_correction_preserves_prior_values_in_audit_and_approval_history(): void
    {
        [$user, $employee] = $this->employee('Employee');
        [$manager, $managerEmployee] = $this->employee('Manager');
        $relationship = ReportingRelationship::query()->create([
            'employee_id' => $employee->id, 'reports_to_employee_id' => $managerEmployee->id,
            'relationship_type' => 'primary', 'effective_from' => CarbonImmutable::now('UTC')->subDay(),
        ]);
        $relationship->forceFill(['status' => 'active'])->save();
        $day = CarbonImmutable::now('Asia/Kolkata')->addDay()->startOfDay();
        $service = app(OfficialDutyService::class);
        $this->selectWorkspaceForTest($user, 'Employee');
        $request = $service->submit($user, [
            'duty_date' => $day->toDateString(), 'period_type' => 'partial_day', 'work_timezone' => 'Asia/Kolkata',
            'purpose' => 'Original visit', 'intervals' => [[
                'starts_at' => $day->addHours(9)->format('Y-m-d\\TH:i:sP'),
                'ends_at' => $day->addHours(10)->format('Y-m-d\\TH:i:sP'), 'visit_location' => 'First site',
            ]],
        ]);
        $this->selectWorkspaceForTest($manager, 'Manager');
        $corrected = $service->correct($manager, $request->id, [
            'duty_date' => $day->toDateString(), 'period_type' => 'partial_day', 'work_timezone' => 'Asia/Kolkata',
            'purpose' => 'Corrected visit', 'intervals' => [[
                'starts_at' => $day->addHours(11)->format('Y-m-d\\TH:i:sP'),
                'ends_at' => $day->addHours(12)->format('Y-m-d\\TH:i:sP'), 'visit_location' => 'Second site',
            ]],
        ], 'Client rescheduled the visit');
        self::assertSame('Corrected visit', $corrected->purpose);
        self::assertSame('Second site', $corrected->intervals->first()->visit_location);
        $audit = DB::table('audit_logs')->where('entity_type', 'official_duty_request')->where('entity_id', $request->id)
            ->where('action', 'official_duty.corrected')->first();
        self::assertSame('Original visit', json_decode($audit->before_state, true, flags: JSON_THROW_ON_ERROR)['purpose']);
        self::assertSame('Client rescheduled the visit', json_decode($audit->after_state, true, flags: JSON_THROW_ON_ERROR)['correction_reason']);
        self::assertSame('commented', DB::table('approval_record_history')->whereIn('approval_record_id',
            DB::table('approval_records')->where('request_type', 'official_duty')->where('request_id', $request->id)->select('id'))
            ->orderByDesc('event_number')->value('event_type'));
    }

    private function employee(string $role): array
    {
        $suffix = strtoupper(bin2hex(random_bytes(5)));
        $department = Department::query()->create(['code' => 'DUTY-'.$suffix, 'name' => 'Duty department '.$suffix]);
        $designation = Designation::query()->create(['department_id' => $department->id,
            'code' => 'DUTY-'.$suffix, 'name' => 'Duty designation '.$suffix]);
        $user = User::query()->create(['name' => 'Duty user '.$suffix, 'email' => 'duty-'.$suffix.'@example.test',
            'password' => 'DutyTestPassword!123']);
        $user->forceFill(['account_status' => 'active', 'email_verified_at' => CarbonImmutable::now('UTC'),
            'must_change_password' => false])->save();
        $user->assignRole(Role::findByName($role, 'web'));
        $employee = Employee::query()->create(['user_id' => $user->id, 'designation_id' => $designation->id,
            'employee_number' => 'DUTY-'.$suffix, 'employment_started_at' => CarbonImmutable::now('UTC')->subYear()->toDateString()]);

        return [$user->fresh(), $employee];
    }
}
