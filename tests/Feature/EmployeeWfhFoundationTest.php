<?php

namespace Tests\Feature;

use App\Models\ApprovalRecord;
use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\AttendanceWorkModeInterval;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\EmployeeWfhRequest;
use App\Models\Office;
use App\Models\ReportingRelationship;
use App\Models\Shift;
use App\Models\User;
use App\Models\WeeklyWorkSchedule;
use App\Models\WeeklyWorkScheduleDay;
use App\Services\Employees\EmployeeWfhRequestService;
use App\Services\Employees\WfhEligibilityResolver;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Illuminate\Cookie\CookieValuePrefix;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;
use Laravel\Sanctum\Sanctum;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeWfhFoundationTest extends TestCase
{
    private const TEST_LOGIN_PASSWORD = 'WfhIntegrationPassword!123';

    private ?object $connection = null;

    private ?string $previousConnection = null;

    private array $created = [
        'employees' => [], 'users' => [], 'departments' => [], 'designations' => [], 'shifts' => [],
        'offices' => [], 'schedules' => [], 'assignments' => [], 'relationships' => [],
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
        config(['database.connections.wfh_test' => [
            'driver' => 'mysql', 'host' => $settings['host'], 'port' => $settings['port'],
            'database' => $settings['database'], 'username' => $settings['username'], 'password' => $settings['password'],
            'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
            'engine' => 'InnoDB', 'timezone' => '+00:00',
            'options' => [PDO::MYSQL_ATTR_SSL_CA => $settings['ssl_ca'], PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
        ]]);
        DB::purge('wfh_test');
        DB::setDefaultConnection('wfh_test');
        $this->connection = DB::connection('wfh_test');

        $identity = $this->connection->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');
        $this->assertSame('eev_workforce_test', $identity->schema_name);
        $this->assertSame('eev_test_runner', explode('@', $identity->account_name)[0]);
        $this->assertNotSame('eev_workforce', $identity->schema_name);
        $this->assertNotSame('eev_app', explode('@', $identity->account_name)[0]);
        $this->assertNotEmpty($this->connection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value ?? null);
        foreach (['approval_records', 'approval_record_history', 'audit_logs', 'weekly_work_schedule_days'] as $table) {
            $this->assertTrue(Schema::connection('wfh_test')->hasTable($table), "Missing isolated WFH test table {$table}.");
        }
        if (! Schema::connection('wfh_test')->hasTable('employee_wfh_requests')) {
            $grants = array_map(
                static fn (object $grant): string => (string) array_values((array) $grant)[0],
                $this->connection->select('SHOW GRANTS'),
            );
            $hasSchemaDdl = collect($grants)->contains(static fn (string $grant): bool => preg_match('/\b(CREATE|ALTER|DROP|INDEX|REFERENCES|TRIGGER)\b/i', $grant) === 1
                && str_contains($grant, '`eev_workforce_test`.*'),
            );
            if (! $hasSchemaDdl) {
                $this->markTestSkipped('WFH MySQL integration is pending: the isolated test account is DML-only and the new migration has not been applied.');
            }
        }
        $this->assertTrue(Schema::connection('wfh_test')->hasTable('employee_wfh_requests'), 'Apply the WFH migration to isolated MySQL before executing integration tests.');

        $this->seed(DatabaseSeeder::class);
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            if ($this->created['users'] !== []) {
                $this->connection->table('sessions')->whereIn('user_id', $this->created['users'])->delete();
                $this->connection->table('model_has_roles')
                    ->whereIn('model_id', $this->created['users'])
                    ->where('model_type', User::class)
                    ->delete();
            }
            if ($this->created['employees'] !== []) {
                $requestIds = $this->connection->table('employee_wfh_requests')->whereIn('employee_id', $this->created['employees'])->pluck('id');
                if ($requestIds->isNotEmpty()) {
                    $approvalIds = $this->connection->table('approval_records')->where('request_type', 'employee_wfh')->whereIn('request_id', $requestIds)->pluck('id');
                    if ($approvalIds->isNotEmpty()) {
                        $this->connection->table('approval_record_history')->whereIn('approval_record_id', $approvalIds)->delete();
                        $this->connection->table('approval_records')->whereIn('id', $approvalIds)->delete();
                    }
                    $this->connection->table('audit_logs')->where('entity_type', 'employee_wfh_request')->whereIn('entity_id', $requestIds)->delete();
                    $this->connection->table('employee_wfh_requests')->whereIn('id', $requestIds)->delete();
                }
                $this->connection->table('audit_logs')->whereIn('actor_user_id', $this->created['users'])->delete();
                $this->connection->table('reporting_relationships')->whereIn('employee_id', $this->created['employees'])->delete();
                $this->connection->table('reporting_relationships')->whereIn('reports_to_employee_id', $this->created['employees'])->delete();
                $this->connection->table('employee_shift_assignments')->whereIn('employee_id', $this->created['employees'])->delete();
                if ($this->created['assignments'] !== []) {
                    $this->connection->table('employee_shift_assignments')->whereIn('id', $this->created['assignments'])->delete();
                }
                $this->connection->table('attendance_location_records')->whereIn('employee_id', $this->created['employees'])->delete();
                $sessionIds = $this->connection->table('attendance_sessions')->whereIn('employee_id', $this->created['employees'])->pluck('id');
                if ($sessionIds->isNotEmpty()) {
                    $intervalIds = $this->connection->table('attendance_work_mode_intervals')->whereIn('attendance_session_id', $sessionIds)->pluck('id');
                    if ($intervalIds->isNotEmpty()) {
                        $this->connection->table('audit_logs')->where('entity_type', 'attendance_work_mode_interval')->whereIn('entity_id', $intervalIds)->delete();
                        $this->connection->table('attendance_work_mode_intervals')->whereIn('id', $intervalIds)->delete();
                    }
                    $this->connection->table('attendance_break_sessions')->whereIn('attendance_session_id', $sessionIds)->delete();
                    $this->connection->table('attendance_sessions')->whereIn('id', $sessionIds)->delete();
                }
                $this->connection->table('attendance_days')->whereIn('employee_id', $this->created['employees'])->delete();
                $this->connection->table('system_access_sessions')->whereIn('employee_id', $this->created['employees'])->delete();
                $this->connection->table('employees')->whereIn('id', $this->created['employees'])->delete();
            }

            foreach (['schedules', 'shifts', 'offices', 'designations', 'departments', 'users'] as $group) {
                if ($this->created[$group] === []) {
                    continue;
                }
                if ($group === 'schedules') {
                    $this->connection->table('weekly_work_schedule_days')->whereIn('weekly_work_schedule_id', $this->created[$group])->delete();
                    $this->connection->table('weekly_work_schedules')->whereIn('id', $this->created[$group])->delete();
                } else {
                    $table = match ($group) {
                        'shifts' => 'shifts',
                        'offices' => 'offices',
                        'designations' => 'designations',
                        'departments' => 'departments',
                        'users' => 'users',
                    };
                    $this->connection->table($table)->whereIn('id', $this->created[$group])->delete();
                }
            }
        }

        DB::setDefaultConnection($this->previousConnection ?? 'sqlite');
        DB::purge('wfh_test');
        parent::tearDown();
    }

    public function test_employee_submits_self_scoped_request_and_reads_only_own_history(): void
    {
        [$employeeUser, $employee] = $this->createEmployee('Employee');
        $this->assignDaySchedule($employee, $employeeUser);
        $time = $this->scheduledWindow();

        $this->actingAsWithSanctum($employeeUser)
            ->postJson('/api/v1/wfh-requests', $time + [
                'employee_id' => $employee->id + 100,
                'period_type' => 'partial_day',
                'reason' => 'Personal appointment',
            ])
            ->assertUnprocessable();

        $this->actingAsWithSanctum($employeeUser)
            ->postJson('/api/v1/wfh-requests', $time + [
                'period_type' => 'partial_day',
                'reason' => 'Personal appointment',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.work_timezone', 'Asia/Kolkata');

        $request = EmployeeWfhRequest::query()->where('employee_id', $employee->id)->firstOrFail();
        $approval = ApprovalRecord::query()->where('request_type', 'employee_wfh')->where('request_id', $request->id)->firstOrFail();
        $this->assertSame('pending', $approval->decision);
        $this->assertSame(['created'], $approval->history()->pluck('event_type')->all());
        $this->assertSame(['wfh.requested'], $this->connection->table('audit_logs')->where('entity_id', $request->id)->pluck('action')->all());
        $this->actingAsWithSanctum($employeeUser)->getJson('/api/v1/wfh-requests')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_current_reporting_manager_approves_and_revokes_with_dynamic_eligibility(): void
    {
        [$employeeUser, $employee] = $this->createEmployee('Employee');
        [$managerUser, $manager] = $this->createEmployee('Manager');
        $this->assignDaySchedule($employee, $employeeUser);
        $this->reportTo($employee, $manager);
        $time = $this->scheduledWindow();
        $this->selectWorkspaceForTest($employeeUser, 'Employee');
        $request = app(EmployeeWfhRequestService::class)->submit($employeeUser, $time + [
            'period_type' => 'full_day', 'reason' => 'Planned home work day',
        ]);
        $resolver = app(WfhEligibilityResolver::class);

        $this->assertFalse($resolver->isEligible($employee, $request->starts_at_utc->subSecond()));
        $this->assertFalse($resolver->isEligible($employee, $request->starts_at_utc));
        $this->actingAsWithSanctum($managerUser)
            ->postJson('/api/v1/wfh-requests/'.$request->id.'/approve', ['reason' => 'Approved'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertTrue($resolver->isEligible($employee->fresh(), $request->starts_at_utc));
        $this->assertFalse($resolver->isEligible($employee->fresh(), $request->ends_at_utc));
        $sessionStart = $request->starts_at_utc->addMinute();
        [$session, $interval] = DB::transaction(function () use ($employee, $employeeUser, $sessionStart): array {
            $day = AttendanceDay::query()->create([
                'employee_id' => $employee->id,
                'work_date' => $sessionStart->setTimezone('Asia/Kolkata')->toDateString(),
                'work_timezone' => 'Asia/Kolkata',
            ]);
            $session = AttendanceSession::query()->create([
                'attendance_day_id' => $day->id,
                'employee_id' => $employee->id,
                'session_number' => 1,
                'check_in_at_utc' => $sessionStart,
                'check_in_source' => 'manual_entry',
                'work_mode' => 'remote',
            ]);
            $interval = new AttendanceWorkModeInterval;
            $interval->forceFill([
                'attendance_day_id' => $day->id,
                'attendance_session_id' => $session->id,
                'employee_id' => $employee->id,
                'started_by_user_id' => $employeeUser->id,
                'mode' => 'SYSTEM_WORK',
                'started_at_utc' => $sessionStart->addMinute(),
            ])->save();

            return [$session, $interval];
        });
        $revokedAt = $sessionStart->addMinutes(3);
        CarbonImmutable::setTestNow($revokedAt);
        $this->actingAsWithSanctum($managerUser)
            ->postJson('/api/v1/wfh-requests/'.$request->id.'/revoke', ['reason' => 'Office attendance required'])
            ->assertOk()
            ->assertJsonPath('data.status', 'revoked');
        CarbonImmutable::setTestNow();
        $this->assertFalse($resolver->isEligible($employee->fresh(), $request->starts_at_utc));
        $this->assertSame('access_revoked', $interval->fresh()->ended_reason);
        $this->assertSame($revokedAt->format('Y-m-d H:i:s.u'), $interval->fresh()->ended_at_utc->format('Y-m-d H:i:s.u'));
        $this->assertSame($managerUser->id, $interval->fresh()->ended_by_user_id);
        $this->assertNull($session->fresh()->check_out_at_utc);
        $this->assertSame(['created', 'approved'], $request->approvalRecord()->firstOrFail()->history()->pluck('event_type')->all());
        $this->assertSame(3, $this->connection->table('audit_logs')
            ->where('entity_type', 'employee_wfh_request')->where('entity_id', $request->id)->count());
    }

    public function test_central_wfh_queue_and_decision_keep_domain_approval_history_authoritative(): void
    {
        [$employeeUser, $employee] = $this->createEmployee('Employee');
        [$managerUser, $manager] = $this->createEmployee('Manager');
        $this->assignDaySchedule($employee, $employeeUser);
        $this->reportTo($employee, $manager);
        $this->selectWorkspaceForTest($employeeUser, 'Employee');
        $request = app(EmployeeWfhRequestService::class)->submit($employeeUser, $this->scheduledWindow() + [
            'period_type' => 'full_day', 'reason' => 'Central approval route test',
        ]);

        $this->actingAsWithSanctum($managerUser)
            ->getJson('/api/v1/approvals?category=wfh&status=pending')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.request_id', $request->id);
        $this->actingAsWithSanctum($managerUser)
            ->postJson('/api/v1/approvals/wfh/'.$request->id.'/decision', [
                'decision' => 'approved', 'reason' => 'Approved by current reporting manager',
            ])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame('approved', $request->fresh()->status);
        $this->assertSame(['created', 'approved'], $request->approvalRecord()->firstOrFail()->history()->pluck('event_type')->all());
        $this->actingAsWithSanctum($managerUser)
            ->postJson('/api/v1/approvals/wfh/'.$request->id.'/decision', [
                'decision' => 'rejected', 'reason' => 'A second decision is forbidden',
            ])->assertNotFound();
    }

    public function test_reporting_wfh_list_is_scoped_before_pagination_and_self_approval_is_denied_in_manager_workspace(): void
    {
        [$managerUser, $manager] = $this->createEmployee('Manager');
        [$directUser, $directReport] = $this->createEmployee('Employee');
        [$indirectUser, $indirectReport] = $this->createEmployee('Employee');
        [$unrelatedUser, $unrelated] = $this->createEmployee('Employee');
        $this->assignDaySchedule($directReport, $directUser);
        $this->assignDaySchedule($indirectReport, $indirectUser);
        $this->assignDaySchedule($unrelated, $unrelatedUser);
        $this->reportTo($directReport, $manager);
        $this->reportTo($indirectReport, $directReport);

        $requests = [];
        foreach ([[$directUser, $directReport], [$indirectUser, $indirectReport], [$unrelatedUser, $unrelated]] as [$employeeUser, $employee]) {
            $requests[$employee->id] = $this->actingAsWithSanctum($employeeUser)
                ->postJson('/api/v1/wfh-requests', $this->scheduledWindow() + [
                    'period_type' => 'full_day',
                    'reason' => 'Scoped authorization test',
                ])
                ->assertCreated()
                ->json('data.id');
        }

        $response = $this->actingAsWithSanctum($managerUser)
            ->getJson('/api/v1/reporting/wfh-requests?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1);
        $this->assertSame($directReport->employee_number, $response->json('data.0.employee.employee_number'));

        $this->actingAsWithSanctum($managerUser)
            ->postJson('/api/v1/wfh-requests/'.$requests[$indirectReport->id].'/approve')
            ->assertForbidden();
        $this->actingAsWithSanctum($managerUser)
            ->postJson('/api/v1/wfh-requests/'.$requests[$unrelated->id].'/approve')
            ->assertForbidden();
        $this->assertSame('pending', EmployeeWfhRequest::findOrFail($requests[$indirectReport->id])->status);
        $this->assertSame('pending', EmployeeWfhRequest::findOrFail($requests[$unrelated->id])->status);

        $directUser->assignRole(Role::findByName('Manager', 'web'));
        $ownRequest = $this->actingAsWithSanctum($directUser)
            ->postJson('/api/v1/wfh-requests', $this->scheduledWindow(16) + [
                'period_type' => 'full_day',
                'reason' => 'Self approval prevention test',
            ])
            ->assertCreated()
            ->json('data.id');
        $this->actingAsWithSanctum($directUser)
            ->putJson('/api/v1/me/workspace', ['workspace_id' => Role::findByName('Manager', 'web')->id])
            ->assertOk()
            ->assertJsonPath('data.active_workspace.name', 'Manager');
        $this->actingAsWithSanctum($directUser)
            ->postJson('/api/v1/wfh-requests/'.$ownRequest.'/approve')
            ->assertForbidden();
        $this->assertSame('pending', EmployeeWfhRequest::findOrFail($ownRequest)->status);
    }

    public function test_unrelated_manager_self_approval_and_changed_reporting_scope_are_denied(): void
    {
        [$employeeUser, $employee] = $this->createEmployee('Employee');
        [$managerUser, $manager] = $this->createEmployee('Team Leader');
        [, $unrelatedManager] = $this->createEmployee('Manager');
        $this->assignDaySchedule($employee, $employeeUser);
        $relationship = $this->reportTo($employee, $manager);
        $time = $this->scheduledWindow();
        $this->selectWorkspaceForTest($employeeUser, 'Employee');
        $request = app(EmployeeWfhRequestService::class)->submit($employeeUser, $time + [
            'period_type' => 'full_day', 'reason' => 'Planned day',
        ]);

        $this->actingAsWithSanctum(User::findOrFail($unrelatedManager->user_id))
            ->postJson('/api/v1/wfh-requests/'.$request->id.'/approve')
            ->assertForbidden();
        $this->assertSame('pending', $request->fresh()->status);

        $this->connection->table('reporting_relationships')->where('id', $relationship->id)->update([
            'status' => 'ended', 'effective_to' => CarbonImmutable::now('UTC'), 'updated_at' => CarbonImmutable::now('UTC'),
        ]);
        $this->actingAsWithSanctum($managerUser)
            ->postJson('/api/v1/wfh-requests/'.$request->id.'/reject', ['reason' => 'Changed reporting scope'])
            ->assertForbidden();
        $this->assertSame('pending', $request->fresh()->status);

        $employeeUser->assignRole(Role::findByName('Team Leader', 'web'));
        $this->actingAsWithSanctum($employeeUser->fresh())
            ->postJson('/api/v1/wfh-requests/'.$request->id.'/approve')
            ->assertForbidden();
        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_pending_rejection_cancellation_and_invalid_transitions_are_audited(): void
    {
        [$employeeUser, $employee] = $this->createEmployee('Employee');
        [$managerUser, $manager] = $this->createEmployee('Manager');
        $this->assignDaySchedule($employee, $employeeUser);
        $this->reportTo($employee, $manager);
        $this->selectWorkspaceForTest($employeeUser, 'Employee');
        $firstWindow = $this->scheduledWindow(10);
        $first = app(EmployeeWfhRequestService::class)->submit($employeeUser, $firstWindow + [
            'period_type' => 'full_day', 'reason' => 'Request for rejection',
        ]);
        $this->actingAsWithSanctum($managerUser)
            ->postJson('/api/v1/wfh-requests/'.$first->id.'/reject', ['reason' => 'Coverage required'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->actingAsWithSanctum($employeeUser)
            ->postJson('/api/v1/wfh-requests/'.$first->id.'/cancel')
            ->assertUnprocessable();

        $secondWindow = $this->scheduledWindow(12);
        $second = app(EmployeeWfhRequestService::class)->submit($employeeUser, $secondWindow + [
            'period_type' => 'partial_day', 'reason' => 'Request for cancellation',
        ]);
        $this->actingAsWithSanctum($employeeUser)
            ->postJson('/api/v1/wfh-requests/'.$second->id.'/cancel', ['reason' => 'Plan changed'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(['created', 'rejected'], $first->approvalRecord()->firstOrFail()->history()->pluck('event_type')->all());
        $this->assertSame(['created', 'cancelled'], $second->approvalRecord()->firstOrFail()->history()->pluck('event_type')->all());
        $this->assertSame(4, $this->connection->table('audit_logs')->whereIn('entity_id', [$first->id, $second->id])->count());
    }

    public function test_overlap_duplicate_and_schedule_boundary_requests_are_rejected(): void
    {
        [$employeeUser, $employee] = $this->createEmployee('Employee');
        $this->assignDaySchedule($employee, $employeeUser);
        $service = app(EmployeeWfhRequestService::class);
        $this->selectWorkspaceForTest($employeeUser, 'Employee');
        $window = $this->scheduledWindow();
        $request = $service->submit($employeeUser, $window + [
            'period_type' => 'full_day', 'reason' => 'First scheduled window',
        ]);

        try {
            $service->submit($employeeUser, $window + ['period_type' => 'full_day', 'reason' => 'Duplicate window']);
            $this->fail('Overlapping pending requests must be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $outsideDate = $this->nextWorkDate(12);
        $outsideShift = $this->timeWindow($outsideDate, $outsideDate, '07:00', '08:00');
        try {
            $service->submit($employeeUser, $outsideShift + ['period_type' => 'partial_day', 'reason' => 'Outside shift']);
            $this->fail('Partial requests outside the assigned shift must be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame('pending', $request->fresh()->status);
        $this->assertSame(1, EmployeeWfhRequest::query()->where('employee_id', $employee->id)->count());
    }

    public function test_off_days_timezone_mismatch_multi_day_and_overnight_rules(): void
    {
        [$employeeUser, $employee] = $this->createEmployee('Employee');
        $this->assignDaySchedule($employee, $employeeUser);
        $service = app(EmployeeWfhRequestService::class);
        $this->selectWorkspaceForTest($employeeUser, 'Employee');

        $sunday = CarbonImmutable::now('Asia/Kolkata')->addDays(8)->startOfDay();
        while ($sunday->dayOfWeek !== CarbonImmutable::SUNDAY) {
            $sunday = $sunday->addDay();
        }
        try {
            $service->submit($employeeUser, $this->timeWindow($sunday, $sunday->addDay(), '00:00', '00:00') + [
                'period_type' => 'full_day', 'reason' => 'Weekly off request',
            ]);
            $this->fail('Requests on a configured weekly off must be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $wrongTimezone = [
            'starts_at' => $this->localDate(4, 'UTC')->setTime(9, 0)->format('Y-m-d\\TH:i:sP'),
            'ends_at' => $this->localDate(4, 'UTC')->setTime(10, 0)->format('Y-m-d\\TH:i:sP'),
        ];
        try {
            $service->submit($employeeUser, $wrongTimezone + ['period_type' => 'partial_day', 'reason' => 'Wrong zone']);
            $this->fail('Client timezone offsets that do not match the assigned IANA timezone must be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $multiStart = $this->nextWorkDate(15)->startOfDay();
        while ($multiStart->dayOfWeek !== CarbonImmutable::MONDAY) {
            $multiStart = $multiStart->addDay();
        }
        $multiEnd = $multiStart->addDays(3)->startOfDay();
        try {
            $service->submit($employeeUser, $this->timeWindow($multiStart, $multiEnd, '00:00', '00:00') + [
                'period_type' => 'multi_day', 'reason' => 'Multiple scheduled days',
            ]);
            $this->assertSame(1, EmployeeWfhRequest::query()->where('employee_id', $employee->id)->count());
        } catch (ValidationException $exception) {
            $this->fail('A valid multi-day scheduled request should pass: '.$exception->getMessage());
        }

        [$nightUser, $nightEmployee] = $this->createEmployee('Employee');
        $this->assignDaySchedule($nightEmployee, $nightUser, '22:00', '06:00');
        $night = $this->nextWorkDate(12);
        $nightWindow = $this->timeWindow($night, $night->addDay(), '23:00', '01:00');
        $this->selectWorkspaceForTest($nightUser, 'Employee');
        $created = $service->submit($nightUser, $nightWindow + ['period_type' => 'partial_day', 'reason' => 'Overnight shift window']);
        $this->assertSame('Asia/Kolkata', $created->work_timezone);
    }

    public function test_inactive_employee_cannot_submit_and_database_rejects_invalid_period_or_identity(): void
    {
        [$employeeUser, $employee] = $this->createEmployee('Employee');
        $this->assignDaySchedule($employee, $employeeUser);
        $employee->status = 'inactive';
        $employee->save();

        $this->actingAsWithSanctum($employeeUser)
            ->postJson('/api/v1/wfh-requests', $this->scheduledWindow() + [
                'period_type' => 'partial_day', 'reason' => 'Should fail',
            ])
            ->assertUnauthorized();
        $this->assertSame(0, $this->connection->table('employee_wfh_requests')->where('employee_id', $employee->id)->count());

        $other = $this->createIdentity('Employee');
        $timestamps = ['created_at' => CarbonImmutable::now('UTC'), 'updated_at' => CarbonImmutable::now('UTC')];
        $invalid = [
            'employee_id' => $employee->id,
            'requested_by_user_id' => $other['user']->id,
            'period_type' => 'full_day', 'reason' => 'Invalid identity should fail',
            'work_timezone' => 'Asia/Kolkata',
            'starts_at_utc' => CarbonImmutable::now('UTC')->addDay(),
            'ends_at_utc' => CarbonImmutable::now('UTC')->addDay(),
            'status' => 'pending', 'requested_at_utc' => CarbonImmutable::now('UTC'),
        ] + $timestamps;

        $requestCountBeforeInvalidInsert = $this->connection->table('employee_wfh_requests')->count();

        try {
            $this->connection->table('employee_wfh_requests')->insert($invalid);
            $this->fail('The database must enforce employee/requester identity and start-before-end.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(
            $requestCountBeforeInvalidInsert,
            $this->connection->table('employee_wfh_requests')->count(),
            'A rejected request must not create a row or alter pre-existing isolated fixtures.',
        );
    }

    public function test_concurrent_overlapping_submissions_serialize_on_employee_row(): void
    {
        [$employeeUser, $employee] = $this->createEmployee('Employee');
        $this->assignDaySchedule($employee, $employeeUser);
        $window = $this->scheduledWindow(20);
        $gate = 'eev_wfh_gate_'.bin2hex(random_bytes(8));
        $this->assertSame(1, (int) $this->connection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$gate])->acquired);

        $env = getenv();
        $this->assertIsArray($env);
        $env['TEST_WFH_EMPLOYEE_ID'] = (string) $employee->id;
        $env['TEST_WFH_ACTOR_ID'] = (string) $employeeUser->id;
        $env['TEST_WFH_ROLE_ID'] = (string) Role::findByName('Employee', 'web')->id;
        $env['TEST_WFH_START'] = $window['starts_at'];
        $env['TEST_WFH_END'] = $window['ends_at'];
        $env['TEST_WFH_GATE'] = $gate;
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $request = Illuminate\Http\Request::create('/api/v1/wfh-requests', 'POST');
            $request->attributes->set('workspace.user_id', (int) getenv('TEST_WFH_ACTOR_ID'));
            $request->attributes->set('workspace.role_id', (int) getenv('TEST_WFH_ROLE_ID'));
            $request->attributes->set('workspace.role_name', 'Employee');
            $request->attributes->set('workspace.invalidated', false);
            $app->instance('request', $request);
            $connection = config('database.connections.mysql');
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
            config(['database.default' => 'wfh_worker', 'database.connections.wfh_worker' => $connection]);
            Illuminate\Support\Facades\DB::purge('wfh_worker');
            $db = Illuminate\Support\Facades\DB::connection('wfh_worker');
            if ($db->selectOne('SELECT DATABASE() AS selected_schema')->selected_schema !== 'eev_workforce_test'
                || empty($db->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value)) {
                exit(2);
            }
            echo "READY\n"; flush();
            while ($db->selectOne('SELECT IS_USED_LOCK(?) AS gate_owner', [getenv('TEST_WFH_GATE')])->gate_owner !== null) {
                usleep(1000);
            }
            try {
                app(App\Services\Employees\EmployeeWfhRequestService::class)->submit(
                    App\Models\User::findOrFail((int) getenv('TEST_WFH_ACTOR_ID')),
                    [
                        'period_type' => 'full_day',
                        'starts_at' => getenv('TEST_WFH_START'),
                        'ends_at' => getenv('TEST_WFH_END'),
                        'reason' => 'Concurrent isolated test request',
                    ],
                );
                echo 'CREATED';
            } catch (Illuminate\Validation\ValidationException) {
                echo 'REJECTED';
            } catch (Throwable $exception) {
                echo 'ERROR:'.get_class($exception);
                exit(3);
            }
            PHP;

        $processes = [];
        for ($index = 0; $index < 2; $index++) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), $env);
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }

        foreach ($processes as [, $pipes]) {
            $this->assertSame("READY\n", fgets($pipes[1]));
        }
        $this->connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$gate]);

        $outcomes = [];
        foreach ($processes as [$process, $pipes]) {
            $outcomes[] = trim(stream_get_contents($pipes[1]));
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame('', $stderr);
            $this->assertSame(0, proc_close($process));
        }
        $this->assertEqualsCanonicalizing(['CREATED', 'REJECTED'], $outcomes);
        $this->assertSame(1, EmployeeWfhRequest::query()->where('employee_id', $employee->id)->count());
    }

    public function test_concurrent_workspace_switches_serialize_per_user_and_keep_session_context_separate(): void
    {
        [$user] = $this->createEmployee('Employee');
        $managerRole = Role::findByName('Manager', 'web');
        $teamLeaderRole = Role::findByName('Team Leader', 'web');
        $user->assignRole($managerRole, $teamLeaderRole);
        $gate = 'eev_workspace_gate_'.bin2hex(random_bytes(8));
        $this->assertSame(1, (int) $this->connection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$gate])->acquired);

        $environment = getenv();
        $this->assertIsArray($environment);
        $environment['TEST_WORKSPACE_USER_ID'] = (string) $user->id;
        $environment['TEST_WORKSPACE_ROLE_ID'] = (string) $managerRole->id;
        $environment['TEST_WORKSPACE_GATE'] = $gate;

        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (getenv('ORG_TEST_DB_HOST') !== '127.0.0.1' || getenv('ORG_TEST_DB_PORT') !== '13318'
                || getenv('ORG_TEST_DB_DATABASE') !== 'eev_workforce_test' || getenv('ORG_TEST_DB_USERNAME') !== 'eev_test_runner') {
                exit(2);
            }
            $connection = config('database.connections.mysql');
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
            config(['database.default' => 'workspace_worker', 'database.connections.workspace_worker' => $connection]);
            Illuminate\Support\Facades\DB::purge('workspace_worker');
            $db = Illuminate\Support\Facades\DB::connection('workspace_worker');
            $identity = $db->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');
            if ($identity->schema_name !== 'eev_workforce_test' || $identity->account_name !== 'eev_test_runner@127.0.0.1'
                || empty($db->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value)) {
                exit(3);
            }
            $user = App\Models\User::findOrFail((int) getenv('TEST_WORKSPACE_USER_ID'));
            $request = Illuminate\Http\Request::create('/api/v1/me/workspace', 'PUT');
            $session = new Illuminate\Session\Store('workspace_test', new Illuminate\Session\ArraySessionHandler(120), bin2hex(random_bytes(20)));
            $session->start();
            $request->setLaravelSession($session);
            $context = app(App\Services\Employees\WorkspaceContext::class);
            $context->initialize($request, $user);
            echo "READY\n"; flush();
            while ($db->selectOne('SELECT IS_USED_LOCK(?) AS gate_owner', [getenv('TEST_WORKSPACE_GATE')])->gate_owner !== null) {
                usleep(1000);
            }
            echo "SWITCHING\n"; flush();
            $workspace = $context->switch($request, $user, (int) getenv('TEST_WORKSPACE_ROLE_ID'));
            echo 'SWITCHED:'.$workspace['name'].':'.$request->session()->get('auth.active_workspace_role_id')['role_id'];
            PHP;

        $processes = [];
        $this->connection->beginTransaction();
        try {
            $this->connection->table('users')->where('id', $user->id)->lockForUpdate()->first();
            for ($index = 0; $index < 2; $index++) {
                $pipes = [];
                $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $environment);
                $this->assertIsResource($process);
                fclose($pipes[0]);
                stream_set_timeout($pipes[1], 15);
                $processes[] = [$process, $pipes];
            }

            foreach ($processes as [, $pipes]) {
                $this->assertSame("READY\n", fgets($pipes[1]));
            }
            $this->connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$gate]);
            foreach ($processes as [, $pipes]) {
                $this->assertSame("SWITCHING\n", fgets($pipes[1]));
            }
            $this->connection->commit();

            $outcomes = [];
            foreach ($processes as [$process, $pipes]) {
                $outcomes[] = trim(stream_get_contents($pipes[1]));
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $this->assertSame('', $stderr);
                $this->assertSame(0, proc_close($process));
            }
            $this->assertSame(['SWITCHED:Manager:'.$managerRole->id, 'SWITCHED:Manager:'.$managerRole->id], $outcomes);
            $assignments = $this->connection->table('model_has_roles')
                ->where('model_id', $user->id)
                ->where('model_type', User::class)
                ->orderBy('role_id')
                ->pluck('role_id')
                ->all();
            $this->assertEqualsCanonicalizing([
                Role::findByName('Employee', 'web')->id,
                $managerRole->id,
                $teamLeaderRole->id,
            ], $assignments);
            $this->assertSame(2, $this->connection->table('audit_logs')
                ->where('actor_user_id', $user->id)
                ->where('action', 'auth.workspace_switched')
                ->count());
        } finally {
            if ($this->connection->transactionLevel() > 0) {
                $this->connection->rollBack();
            }
            $this->connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$gate]);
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
        }
    }

    public function test_mysql_backed_locationless_login_is_revoked_with_approved_wfh(): void
    {
        [$employeeUser, $employee] = $this->createEmployee('Employee');
        [$managerUser] = $this->createEmployee('Manager');
        $request = $this->approvedWfhFor($employee, $employeeUser, $managerUser);

        config(['session.driver' => 'database', 'session.connection' => 'wfh_test', 'session.table' => 'sessions']);
        $this->app['session']->forgetDrivers();

        $login = $this->postJson('/login', ['email' => $employeeUser->email, 'password' => self::TEST_LOGIN_PASSWORD]);
        $this->assertSame(200, $login->status(), $login->getContent());
        $sessionCookie = $login->getCookie(config('session.cookie'), decrypt: false);
        $this->assertNotNull($sessionCookie, 'Successful login must return a session cookie.');
        $sessionId = CookieValuePrefix::validate(
            config('session.cookie'),
            Crypt::decryptString($sessionCookie->getValue()),
            $this->app['encrypter']->getAllKeys(),
        );
        $this->assertNotNull($sessionId, 'The successful login cookie must pass integrity validation.');
        $this->withCookie(config('session.cookie'), $sessionId)->withCredentials();
        $this->assertSame(
            hash('sha256', $sessionId),
            $this->connection->table('system_access_sessions')->where('employee_id', $employee->id)->value('session_fingerprint'),
        );
        $this->assertSame($employeeUser->id, session('auth.wfh_exempt'));
        $this->assertNotEmpty($this->connection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value ?? null);
        $me = $this->getJson('/api/v1/me', ['Origin' => 'http://localhost']);
        $this->assertSame(200, $me->status(), $me->getContent());

        $request->forceFill([
            'status' => 'revoked',
            'revoked_by_user_id' => $managerUser->id,
            'revoked_at_utc' => CarbonImmutable::now('UTC'),
            'revocation_reason' => 'Revocation verification',
        ])->save();
        $this->getJson('/api/v1/me', ['Origin' => 'http://localhost'])->assertUnauthorized();
        $this->assertSame(1, $this->connection->table('audit_logs')->where('action', 'auth.wfh_exemption_invalidated')->where('actor_user_id', $employeeUser->id)->count());
    }

    public function test_concurrent_login_during_uncommitted_revocation_loses_access_after_commit(): void
    {
        [$employeeUser, $employee] = $this->createEmployee('Employee');
        [$managerUser] = $this->createEmployee('Manager');
        $request = $this->approvedWfhFor($employee, $employeeUser, $managerUser);
        $environment = getenv();
        $this->assertIsArray($environment);
        $environment['TEST_WFH_EMAIL'] = $employeeUser->email;
        $environment['TEST_WFH_PASSWORD'] = self::TEST_LOGIN_PASSWORD;

        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (getenv('ORG_TEST_DB_HOST') !== '127.0.0.1' || getenv('ORG_TEST_DB_PORT') !== '13318'
                || getenv('ORG_TEST_DB_DATABASE') !== 'eev_workforce_test' || getenv('ORG_TEST_DB_USERNAME') !== 'eev_test_runner') {
                exit(2);
            }
            $connection = config('database.connections.mysql');
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
            config(['database.default' => 'wfh_race', 'database.connections.wfh_race' => $connection,
                'session.driver' => 'database', 'session.connection' => 'wfh_race']);
            Illuminate\Support\Facades\DB::purge('wfh_race');
            $app['session']->forgetDrivers();
            $db = Illuminate\Support\Facades\DB::connection('wfh_race');
            $identity = $db->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');
            if ($identity->schema_name !== 'eev_workforce_test' || $identity->account_name !== 'eev_test_runner@127.0.0.1'
                || empty($db->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value)) {
                exit(3);
            }
            $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
            $login = Illuminate\Http\Request::create('/login', 'POST', [
                'email' => getenv('TEST_WFH_EMAIL'), 'password' => getenv('TEST_WFH_PASSWORD'),
            ], [], [], ['HTTP_ACCEPT' => 'application/json']);
            $response = $kernel->handle($login);
            $kernel->terminate($login, $response);
            echo 'LOGIN:'.$response->getStatusCode()."\n"; flush();
            if ($response->getStatusCode() !== 200 || fgets(STDIN) === false) {
                exit(4);
            }
            $protected = Illuminate\Http\Request::create('/api/v1/me', 'GET', [], [], [],
                ['HTTP_ACCEPT' => 'application/json', 'HTTP_REFERER' => 'http://localhost/']);
            $protectedResponse = $kernel->handle($protected);
            $kernel->terminate($protected, $protectedResponse);
            echo 'PROTECTED:'.$protectedResponse->getStatusCode()."\n";
            PHP;

        $process = null;
        $pipes = [];
        $this->connection->beginTransaction();
        try {
            $this->connection->table('employee_wfh_requests')->where('id', $request->id)->update([
                'status' => 'revoked',
                'revoked_by_user_id' => $managerUser->id,
                'revoked_at_utc' => CarbonImmutable::now('UTC'),
                'revocation_reason' => 'Concurrent revocation',
            ]);
            $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $environment);
            $this->assertIsResource($process);
            stream_set_timeout($pipes[1], 15);
            $this->assertSame('LOGIN:200', trim((string) fgets($pipes[1])));
            $this->connection->commit();
            fwrite($pipes[0], "go\n");
            fclose($pipes[0]);
            $this->assertSame('PROTECTED:401', trim((string) fgets($pipes[1])));
            $this->assertSame('', stream_get_contents($pipes[2]));
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process));
            $process = null;
        } finally {
            if ($this->connection->transactionLevel() > 0) {
                $this->connection->rollBack();
            }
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
    }

    #[DataProvider('concurrentMfaProofCases')]
    public function test_concurrent_mysql_mfa_challenges_consume_each_proof_only_once(string $proofField): void
    {
        [$employeeUser] = $this->createEmployee('Employee');
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
        $recoveryCodes = array_map(static fn (): string => RecoveryCode::generate(), range(1, 8));
        $employeeUser->forceFill([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode($recoveryCodes, JSON_THROW_ON_ERROR)),
            'two_factor_confirmed_at' => CarbonImmutable::now('UTC'),
        ])->save();

        $gate = 'eev_mfa_gate_'.bin2hex(random_bytes(8));
        $this->assertSame(1, (int) $this->connection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$gate])->acquired);
        $environment = getenv();
        $this->assertIsArray($environment);
        $environment['TEST_MFA_EMAIL'] = $employeeUser->email;
        $environment['TEST_MFA_PASSWORD'] = self::TEST_LOGIN_PASSWORD;
        $environment['TEST_MFA_PROOF_FIELD'] = $proofField;
        $environment['TEST_MFA_PROOF'] = $proofField === 'code'
            ? app(Google2FA::class)->getCurrentOtp($secret)
            : $recoveryCodes[0];
        $environment['TEST_MFA_GATE'] = $gate;

        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (getenv('ORG_TEST_DB_HOST') !== '127.0.0.1' || getenv('ORG_TEST_DB_PORT') !== '13318'
                || getenv('ORG_TEST_DB_DATABASE') !== 'eev_workforce_test' || getenv('ORG_TEST_DB_USERNAME') !== 'eev_test_runner') {
                exit(2);
            }
            $connection = config('database.connections.mysql');
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
            config(['database.default' => 'mfa_worker', 'database.connections.mfa_worker' => $connection,
                'session.driver' => 'database', 'session.connection' => 'mfa_worker', 'cache.default' => 'database']);
            Illuminate\Support\Facades\DB::purge('mfa_worker');
            $app['session']->forgetDrivers();
            $db = Illuminate\Support\Facades\DB::connection('mfa_worker');
            $identity = $db->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');
            if ($identity->schema_name !== 'eev_workforce_test' || $identity->account_name !== 'eev_test_runner@127.0.0.1'
                || empty($db->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value)) {
                exit(3);
            }
            $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
            $csrfRequest = Illuminate\Http\Request::create('/sanctum/csrf-cookie', 'GET');
            $csrfResponse = $kernel->handle($csrfRequest);
            $kernel->terminate($csrfRequest, $csrfResponse);
            $csrfCookies = collect($csrfResponse->headers->getCookies());
            $sessionName = config('session.cookie');
            $sessionCookie = $csrfCookies->first(fn ($cookie) => $cookie->getName() === $sessionName);
            $xsrfCookie = $csrfCookies->first(fn ($cookie) => $cookie->getName() === 'XSRF-TOKEN');
            if ($sessionCookie === null || $xsrfCookie === null) {
                exit(4);
            }
            $cookieHeader = $sessionName.'='.$sessionCookie->getValue().'; XSRF-TOKEN='.$xsrfCookie->getValue();
            $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_COOKIE' => $cookieHeader,
                'HTTP_X_XSRF_TOKEN' => $xsrfCookie->getValue(), 'HTTP_REFERER' => 'http://localhost/'];
            $login = Illuminate\Http\Request::create('/login', 'POST', [
                'email' => getenv('TEST_MFA_EMAIL'), 'password' => getenv('TEST_MFA_PASSWORD'),
                'location' => ['latitude' => 19.076, 'longitude' => 72.8777, 'accuracy_meters' => 20,
                    'captured_at' => Carbon\CarbonImmutable::now('UTC')->toIso8601String()],
            ], [], [], $server);
            $loginResponse = $kernel->handle($login);
            $kernel->terminate($login, $loginResponse);
            if ($loginResponse->getStatusCode() !== 202) {
                exit(5);
            }
            $challenge = json_decode($loginResponse->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $responseCookies = collect($loginResponse->headers->getCookies());
            $sessionCookie = $responseCookies->first(fn ($cookie) => $cookie->getName() === $sessionName);
            $xsrfCookie = $responseCookies->first(fn ($cookie) => $cookie->getName() === 'XSRF-TOKEN');
            if ($sessionCookie === null || $xsrfCookie === null) {
                exit(6);
            }
            $server['HTTP_COOKIE'] = $sessionName.'='.$sessionCookie->getValue().'; XSRF-TOKEN='.$xsrfCookie->getValue();
            $server['HTTP_X_XSRF_TOKEN'] = $xsrfCookie->getValue();
            echo "READY\n"; flush();
            while ($db->selectOne('SELECT IS_USED_LOCK(?) AS gate_owner', [getenv('TEST_MFA_GATE')])->gate_owner !== null) {
                usleep(1000);
            }
            $proof = [getenv('TEST_MFA_PROOF_FIELD') => getenv('TEST_MFA_PROOF')];
            $attempt = Illuminate\Http\Request::create('/two-factor-challenge', 'POST', [
                'challenge_id' => $challenge['challenge_id'],
            ] + $proof, [], [], $server);
            $attemptResponse = $kernel->handle($attempt);
            $kernel->terminate($attempt, $attemptResponse);
            echo $attemptResponse->getStatusCode() === 200 ? 'ACCEPTED' : (in_array($attemptResponse->getStatusCode(), [401, 422], true) ? 'REJECTED' : 'HTTP:'.$attemptResponse->getStatusCode());
            PHP;

        $processes = [];
        try {
            for ($index = 0; $index < 2; $index++) {
                $pipes = [];
                $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $environment);
                $this->assertIsResource($process);
                fclose($pipes[0]);
                stream_set_timeout($pipes[1], 30);
                $processes[] = [$process, $pipes];
            }

            foreach ($processes as [, $pipes]) {
                $this->assertSame("READY\n", fgets($pipes[1]));
            }
            $this->connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$gate]);

            $outcomes = [];
            foreach ($processes as [$process, $pipes]) {
                $outcomes[] = trim(stream_get_contents($pipes[1]));
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $this->assertSame('', $stderr);
                $this->assertSame(0, proc_close($process));
            }
            $this->assertEqualsCanonicalizing(['ACCEPTED', 'REJECTED'], $outcomes);
            $auditAction = $proofField === 'code' ? 'auth.mfa_login' : 'auth.mfa_recovery_login';
            $this->assertSame(1, $this->connection->table('audit_logs')->where('action', $auditAction)->where('actor_user_id', $employeeUser->id)->count());
        } finally {
            $this->connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$gate]);
        }
    }

    public static function concurrentMfaProofCases(): array
    {
        return [
            'TOTP cannot be replayed concurrently' => ['code'],
            'recovery codes are consumed atomically' => ['recovery_code'],
        ];
    }

    public function test_mysql_pending_rejected_cancelled_revoked_expired_and_future_wfh_do_not_exempt_login(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 10:00:00', 'Asia/Kolkata'));
        try {
        [$managerUser] = $this->createEmployee('Manager');
        $now = CarbonImmutable::now('UTC');
        $cases = [
            ['pending', -1, 60],
            ['rejected', -1, 60],
            ['cancelled', -1, 60],
            ['revoked', -1, 60],
            ['approved', -120, -1],
            ['approved', 60, 120],
        ];

        foreach ($cases as [$status, $starts, $ends]) {
            [$user, $employee] = $this->createEmployee('Employee');
            $this->assignDaySchedule($employee, $managerUser);
            $attributes = [
                'employee_id' => $employee->id,
                'requested_by_user_id' => $user->id,
                'period_type' => 'partial_day',
                'reason' => 'Isolated status verification',
                'work_timezone' => 'Asia/Kolkata',
                'starts_at_utc' => $now->addMinutes($starts),
                'ends_at_utc' => $now->addMinutes($ends),
                'status' => $status,
                'requested_at_utc' => $now->subHours(3),
            ];
            if (in_array($status, ['approved', 'rejected', 'revoked'], true)) {
                $attributes['decided_by_user_id'] = $managerUser->id;
                $attributes['decided_at_utc'] = $now->subMinutes(2);
                $attributes['decision_reason'] = 'Status verification';
            }
            if ($status === 'cancelled') {
                $attributes['cancelled_by_user_id'] = $user->id;
                $attributes['cancelled_at_utc'] = $now->subMinute();
            }
            if ($status === 'revoked') {
                $attributes['revoked_by_user_id'] = $managerUser->id;
                $attributes['revoked_at_utc'] = $now->subMinute();
                $attributes['revocation_reason'] = 'Status verification';
            }
            EmployeeWfhRequest::query()->create($attributes);

            $this->postJson('/login', ['email' => $user->email, 'password' => self::TEST_LOGIN_PASSWORD])
                ->assertStatus(428)->assertJsonPath('code', 'location_required');
            $this->assertGuest('web');
        }
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_admin_identity_without_employee_cannot_obtain_wfh_exemption(): void
    {
        $identity = $this->createIdentity('Admin');
        $this->postJson('/login', ['email' => $identity['user']->email, 'password' => self::TEST_LOGIN_PASSWORD])
            ->assertUnprocessable();
        $this->assertGuest('web');
    }

    private function approvedWfhFor(Employee $employee, User $requester, User $manager): EmployeeWfhRequest
    {
        $now = CarbonImmutable::now('UTC');

        return EmployeeWfhRequest::query()->create([
            'employee_id' => $employee->id,
            'requested_by_user_id' => $requester->id,
            'period_type' => 'partial_day',
            'reason' => 'Isolated login verification',
            'work_timezone' => 'Asia/Kolkata',
            'starts_at_utc' => $now->subMinute(),
            'ends_at_utc' => $now->addHour(),
            'status' => 'approved',
            'requested_at_utc' => $now->subHour(),
            'decided_by_user_id' => $manager->id,
            'decided_at_utc' => $now->subMinute(),
        ]);
    }

    private function actingAsWithSanctum(User $user): self
    {
        Auth::forgetGuards();
        Sanctum::actingAs($user, [], 'web');

        return $this;
    }

    private function createEmployee(string $role): array
    {
        $identity = $this->createIdentity($role);
        $office = Office::query()->create([
            'code' => 'WFH-OFF-'.strtoupper(bin2hex(random_bytes(5))),
            'name' => 'WFH geofence office '.strtoupper(bin2hex(random_bytes(5))),
            'latitude' => 19.076,
            'longitude' => 72.8777,
            'geofence_radius_meters' => 250,
        ]);
        $this->created['offices'][] = $office->id;
        $employee = Employee::query()->create([
            'user_id' => $identity['user']->id,
            'designation_id' => $identity['designation']->id,
            'office_id' => $office->id,
            'employee_number' => 'WFH-'.strtoupper(bin2hex(random_bytes(5))),
            'employment_started_at' => CarbonImmutable::now('UTC')->subYear()->toDateString(),
        ]);
        $this->created['employees'][] = $employee->id;

        return [$identity['user']->fresh(), $employee];
    }

    private function createIdentity(string $role): array
    {
        $suffix = strtoupper(bin2hex(random_bytes(5)));
        $department = Department::query()->create(['code' => 'WFH-'.$suffix, 'name' => 'WFH Department '.$suffix]);
        $designation = Designation::query()->create([
            'department_id' => $department->id, 'code' => 'WFH-'.$suffix, 'name' => 'WFH Designation '.$suffix,
        ]);
        $user = User::query()->create([
            'name' => 'WFH test '.$suffix,
            'email' => 'wfh-'.$suffix.'@example.test',
            'password' => self::TEST_LOGIN_PASSWORD,
        ]);
        $user->account_status = 'active';
        $user->email_verified_at = CarbonImmutable::now('UTC');
        $user->must_change_password = false;
        $user->save();
        $user->assignRole(Role::findByName($role, 'web'));
        $this->created['departments'][] = $department->id;
        $this->created['designations'][] = $designation->id;
        $this->created['users'][] = $user->id;

        return compact('user', 'department', 'designation');
    }

    private function assignDaySchedule(Employee $employee, User $assignedBy, string $start = '09:00', string $end = '17:00'): WeeklyWorkSchedule
    {
        $suffix = strtoupper(bin2hex(random_bytes(5)));
        $shift = Shift::query()->create([
            'code' => 'WFH-'.$suffix, 'version' => 1, 'name' => 'WFH test shift', 'start_time' => $start, 'end_time' => $end,
            'break_duration_minutes' => 30, 'arrival_grace_minutes' => 0, 'departure_grace_minutes' => 0,
        ]);
        $shift->status = 'published';
        $shift->published_at = CarbonImmutable::now('UTC');
        $shift->save();

        $schedule = WeeklyWorkSchedule::query()->create([
            'department_id' => $employee->designation->department_id,
            'code' => 'WFH-'.$suffix, 'version' => 1, 'name' => 'WFH test schedule', 'timezone' => 'Asia/Kolkata',
        ]);
        $schedule->status = 'published';
        $schedule->published_at = CarbonImmutable::now('UTC');
        $schedule->save();
        foreach (range(0, 6) as $day) {
            $off = in_array($day, [0, 6], true);
            WeeklyWorkScheduleDay::query()->create([
                'weekly_work_schedule_id' => $schedule->id,
                'day_of_week' => $day,
                'is_weekly_off' => $off,
                'shift_id' => $off ? null : $shift->id,
            ]);
        }
        $assignment = EmployeeShiftAssignment::query()->create([
            'employee_id' => $employee->id,
            'weekly_work_schedule_id' => $schedule->id,
            'assigned_by_user_id' => $assignedBy->id,
            'effective_from' => CarbonImmutable::now('Asia/Kolkata')->subYears(2)->toDateString(),
            'effective_to' => null,
        ]);
        $assignment->status = 'active';
        $assignment->save();

        $this->created['shifts'][] = $shift->id;
        $this->created['schedules'][] = $schedule->id;
        $this->created['assignments'][] = $assignment->id;

        return $schedule;
    }

    private function reportTo(Employee $employee, Employee $manager): ReportingRelationship
    {
        $relationship = ReportingRelationship::query()->create([
            'employee_id' => $employee->id,
            'reports_to_employee_id' => $manager->id,
            'relationship_type' => 'primary',
            'effective_from' => CarbonImmutable::now('UTC')->subDay(),
        ]);
        $relationship->status = 'active';
        $relationship->save();
        $this->created['relationships'][] = $relationship->id;

        return $relationship;
    }

    private function scheduledWindow(int $days = 12): array
    {
        $date = $this->nextWorkDate($days);

        return $this->timeWindow($date, $date, '09:00', '17:00');
    }

    private function nextWorkDate(int $days): CarbonImmutable
    {
        $date = CarbonImmutable::now('Asia/Kolkata')->addDays($days)->startOfDay();
        while (in_array($date->dayOfWeek, [CarbonImmutable::SATURDAY, CarbonImmutable::SUNDAY], true)) {
            $date = $date->addDay();
        }

        return $date;
    }

    private function localDate(int $days, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::now($timezone)->addDays($days)->startOfDay();
    }

    private function timeWindow(CarbonImmutable $startDate, CarbonImmutable $endDate, string $startTime, string $endTime): array
    {
        $start = CarbonImmutable::parse($startDate->toDateString().' '.$startTime, 'Asia/Kolkata');
        $end = CarbonImmutable::parse($endDate->toDateString().' '.$endTime, 'Asia/Kolkata');
        if (! $end->greaterThan($start)) {
            $end = $end->addDay();
        }

        return [
            'starts_at' => $start->format('Y-m-d\\TH:i:sP'),
            'ends_at' => $end->format('Y-m-d\\TH:i:sP'),
        ];
    }
}
