<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\BiometricAttendancePunch;
use App\Models\BiometricDevice;
use App\Models\BiometricIngestionBatch;
use App\Models\BiometricIngestionRecord;
use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\AttendanceScheduleContextResolver;
use App\Services\Biometrics\BiometricAttendanceSessionSyncService;
use App\Services\Biometrics\BiometricAuthorizationService;
use App\Services\Biometrics\BiometricIngestionService;
use App\Services\Biometrics\BiometricTimestampNormalizer;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Employees\EmployeeOfficeAssignmentResolver;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Regression coverage for two live ADMS bugs found during verification:
 *
 * 1. Batch detail 500: BiometricIngestionService::batch() typed its eager-load
 *    closure as Eloquent\Builder, but Laravel passes the HasMany relation.
 * 2. Punch mis-link: an out-of-order check-OUT punch (earlier than an open
 *    manual session's check-in) was attached as that session's check_in_punch_id.
 */
class BiometricSessionSyncRegressionTest extends TestCase
{
    /** @var list<array{action: string, after: mixed}> */
    private array $capturedAudits = [];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('account_status', 20)->default('active');
            $table->string('password');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable()->unique();
            $table->unsignedBigInteger('designation_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('employee_number', 32)->unique();
            $table->date('employment_started_at');
            $table->date('employment_ended_at')->nullable();
            $table->string('status', 20)->default('active');
            $table->dateTime('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('employee_office_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('office_id');
            $table->unsignedBigInteger('assigned_by_user_id')->nullable();
            $table->string('status', 20)->default('scheduled');
            $table->dateTime('effective_from_utc', 6);
            $table->dateTime('effective_to_utc', 6)->nullable();
            $table->timestamps();
        });

        Schema::create('biometric_devices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('office_id');
            $table->unsignedBigInteger('registered_by_user_id')->nullable();
            $table->string('code', 64);
            $table->string('name', 120);
            $table->string('manufacturer', 80)->nullable();
            $table->string('model', 80)->nullable();
            $table->string('serial_number', 120)->nullable();
            $table->string('source_timezone', 64);
            $table->string('status', 20)->default('active');
            $table->dateTime('last_seen_at', 6)->nullable();
            $table->dateTime('last_synced_at', 6)->nullable();
            $table->dateTime('archived_at', 6)->nullable();
            $table->timestamps(6);
        });

        Schema::create('biometric_ingestion_batches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('device_id');
            $table->unsignedBigInteger('issued_by_user_id')->nullable();
            $table->string('source', 20);
            $table->char('idempotency_key', 64);
            $table->char('request_fingerprint', 64);
            $table->string('status', 32)->default('queued');
            $table->unsignedInteger('records_seen')->default(0);
            $table->unsignedInteger('records_accepted')->default(0);
            $table->unsignedInteger('records_unmapped')->default(0);
            $table->unsignedInteger('records_duplicate')->default(0);
            $table->unsignedInteger('records_ambiguous')->default(0);
            $table->unsignedInteger('records_rejected')->default(0);
            $table->string('checkpoint_before', 512)->nullable();
            $table->string('checkpoint_after', 512)->nullable();
            $table->unsignedSmallInteger('retry_count')->default(0);
            $table->dateTime('retry_after', 6)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->dateTime('started_at', 6)->nullable();
            $table->dateTime('completed_at', 6)->nullable();
            $table->timestamps(6);
        });

        Schema::create('biometric_ingestion_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('batch_id');
            $table->unsignedBigInteger('device_id');
            $table->unsignedInteger('row_number');
            $table->string('source_record_id', 191)->nullable();
            $table->string('external_employee_identifier', 128)->nullable();
            $table->string('original_timestamp', 64)->nullable();
            $table->string('source_timezone', 64)->nullable();
            $table->dateTime('occurred_at_utc', 6)->nullable();
            $table->string('source_event_type', 32)->nullable();
            $table->char('event_fingerprint', 64)->nullable();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->unsignedBigInteger('mapping_id')->nullable();
            $table->string('result', 32);
            $table->unsignedBigInteger('duplicate_of_record_id')->nullable();
            $table->string('safe_error_code', 64)->nullable();
            $table->dateTime('created_at', 6)->nullable();
        });

        Schema::create('biometric_attendance_punches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('ingestion_record_id')->unique();
            $table->unsignedBigInteger('device_id');
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->unsignedBigInteger('mapping_id')->nullable();
            $table->string('source_record_id', 191)->nullable();
            $table->dateTime('occurred_at_utc', 6);
            $table->string('classification', 32);
            $table->unsignedBigInteger('possible_duplicate_of_punch_id')->nullable();
            $table->dateTime('created_at', 6)->nullable();
        });

        Schema::create('attendance_days', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->date('work_date');
            $table->string('work_timezone', 64);
            $table->string('status', 20)->default('open');
            $table->timestamps(6);
        });

        Schema::create('attendance_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedSmallInteger('session_number');
            $table->dateTime('check_in_at_utc', 6)->nullable();
            $table->string('check_in_source', 32)->nullable();
            $table->unsignedBigInteger('check_in_punch_id')->nullable();
            $table->dateTime('check_out_at_utc', 6)->nullable();
            $table->string('check_out_source', 32)->nullable();
            $table->unsignedBigInteger('check_out_punch_id')->nullable();
            $table->string('work_mode', 20)->default('office');
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps(6);
        });

        Schema::create('attendance_work_summaries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('submitted_by_user_id')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamps(6);
        });

        Schema::create('attendance_break_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id')->nullable();
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('started_by_user_id')->nullable();
            $table->unsignedBigInteger('ended_by_user_id')->nullable();
            $table->string('break_type', 20)->default('unscheduled');
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6)->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps(6);
        });

        Schema::create('attendance_work_mode_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_day_id')->nullable();
            $table->unsignedBigInteger('attendance_session_id');
            $table->string('mode', 32);
            $table->string('non_system_category', 64)->nullable();
            $table->string('description')->nullable();
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6)->nullable();
            $table->unsignedBigInteger('ended_by_user_id')->nullable();
            $table->string('ended_reason', 32)->nullable();
            $table->timestamps(6);
        });

        Schema::create('employee_task_time_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('project_task_id')->nullable();
            $table->unsignedBigInteger('project_task_assignment_id')->nullable();
            $table->unsignedBigInteger('attendance_day_id')->nullable();
            $table->unsignedBigInteger('attendance_session_id')->nullable();
            $table->unsignedBigInteger('system_access_session_id')->nullable();
            $table->unsignedBigInteger('official_duty_request_id')->nullable();
            $table->unsignedBigInteger('desktop_device_id')->nullable();
            $table->string('source', 20)->nullable();
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6)->nullable();
            $table->string('end_reason', 64)->nullable();
            $table->unsignedBigInteger('ended_by_user_id')->nullable();
            $table->string('ended_event_id', 64)->nullable();
            $table->char('ended_event_hash', 64)->nullable();
            $table->timestamps(6);
        });
    }

    protected function tearDown(): void
    {
        foreach ([
            'employee_task_time_intervals',
            'attendance_work_mode_intervals',
            'attendance_break_sessions',
            'attendance_work_summaries',
            'attendance_sessions',
            'attendance_days',
            'biometric_attendance_punches',
            'biometric_ingestion_records',
            'biometric_ingestion_batches',
            'biometric_devices',
            'employee_office_assignments',
            'employees',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_batch_detail_loads_records_in_row_number_order(): void
    {
        $actor = new User(['id' => 1, 'email' => 'admin@example.test', 'account_status' => 'active']);
        $authorization = $this->mock(BiometricAuthorizationService::class, function (MockInterface $mock) use ($actor): void {
            $mock->shouldReceive('activeActor')->andReturn($actor);
            $mock->shouldReceive('assertDeviceScope')->once();
        });

        $service = new BiometricIngestionService(
            $authorization,
            $this->mock(BiometricTimestampNormalizer::class),
            $this->mock(EmployeeOfficeAssignmentResolver::class),
            $this->mock(BiometricAttendanceSessionSyncService::class),
        );

        $device = BiometricDevice::query()->forceCreate([
            'office_id' => 1,
            'code' => 'DEV-1',
            'name' => 'Test device',
            'source_timezone' => 'Asia/Kolkata',
            'status' => 'active',
        ]);
        $batch = BiometricIngestionBatch::query()->forceCreate([
            'device_id' => $device->id,
            'issued_by_user_id' => 1,
            'source' => 'manual_import',
            'idempotency_key' => str_repeat('a', 64),
            'request_fingerprint' => str_repeat('b', 64),
            'status' => 'completed',
            'records_seen' => 2,
            'records_accepted' => 2,
            'started_at' => '2026-12-11 12:00:00.000000',
            'completed_at' => '2026-12-11 12:00:01.000000',
        ]);
        BiometricIngestionRecord::query()->forceCreate([
            'batch_id' => $batch->id, 'device_id' => $device->id, 'row_number' => 2,
            'result' => 'accepted', 'created_at' => '2026-12-11 12:00:00.000000',
        ]);
        BiometricIngestionRecord::query()->forceCreate([
            'batch_id' => $batch->id, 'device_id' => $device->id, 'row_number' => 1,
            'result' => 'accepted', 'created_at' => '2026-12-11 12:00:00.000000',
        ]);

        $loaded = $service->batch($actor, (int) $batch->id);

        $this->assertSame((int) $batch->id, (int) $loaded->id);
        $this->assertSame([1, 2], $loaded->records->pluck('row_number')->all());
    }

    public function test_earlier_check_out_punch_is_never_attached_as_check_in_punch(): void
    {
        // Live repro: check-out punch 12:35 UTC, open manual session checked in 18:20:23 UTC.
        $this->syncPunchAgainstOpenManualSession('check_out', '2026-12-11 12:35:00.000000');

        $session = AttendanceSession::query()->firstOrFail();
        $this->assertNull($session->check_in_punch_id);
        $this->assertNull($session->check_out_at_utc);
        $this->assertNull($session->check_out_punch_id);
        $this->assertSame('active', $session->status);
    }

    public function test_later_biometric_punch_never_closes_portal_open_session(): void
    {
        // Batch A2: portal (manual_entry) session = user-only clock-out.
        // A biometric punch must not close it or open a second session;
        // it is linked in a portal-session conflict flag instead.
        $punchId = $this->syncPunchAgainstOpenManualSession('check_out', '2026-12-11 19:00:00.000000');

        $session = AttendanceSession::query()->sole();
        $this->assertNull($session->check_in_punch_id);
        $this->assertNull($session->check_out_at_utc);
        $this->assertNull($session->check_out_punch_id);
        $conflicts = array_filter($this->capturedAudits,
            fn (array $audit): bool => $audit['action'] === 'attendance.biometric.portal_session_conflict');
        $this->assertCount(1, $conflicts);
        $this->assertSame($punchId, array_values($conflicts)[0]['after']['punch_id']);
    }

    public function test_biometric_close_ends_break_mode_and_task_timer_at_same_boundary(): void
    {
        $punchId = $this->syncPunchAgainstOpenManualSession(
            'check_out', '2026-12-11 19:00:00.000000', 'biometric', withOpenChildren: true);

        $session = AttendanceSession::query()->sole();
        $this->assertSame('2026-12-11 19:00:00.000000', $session->check_out_at_utc->format('Y-m-d H:i:s.u'));
        $this->assertSame('biometric', $session->check_out_source);
        $this->assertSame($punchId, (int) $session->check_out_punch_id);

        $break = DB::table('attendance_break_sessions')->sole();
        $this->assertSame('ended', $break->status);
        $this->assertSame('2026-12-11 19:00:00.000000', $break->ended_at_utc);

        $mode = DB::table('attendance_work_mode_intervals')->sole();
        $this->assertSame('2026-12-11 19:00:00.000000', $mode->ended_at_utc);
        $this->assertSame('session_ended', $mode->ended_reason);

        $task = DB::table('employee_task_time_intervals')->sole();
        $this->assertSame('2026-12-11 19:00:00.000000', $task->ended_at_utc);
        $this->assertSame('attendance_session_ended', $task->end_reason);
    }

    /**
     * @return int the punch id that was synced
     */
    private function syncPunchAgainstOpenManualSession(string $eventType, string $occurredAtUtc, string $checkInSource = 'manual_entry', bool $withOpenChildren = false): int
    {
        $punchId = null;

        DB::transaction(function () use ($eventType, $occurredAtUtc, $checkInSource, $withOpenChildren, &$punchId): void {
            $owner = User::query()->forceCreate([
                'name' => 'Session Owner', 'email' => 'owner@example.test',
                'account_status' => 'active', 'password' => 'not-a-real-password',
            ]);
            $employee = Employee::query()->forceCreate([
                'user_id' => $withOpenChildren ? $owner->id : 999999,
                'office_id' => 1,
                'employee_number' => 'EEV-999',
                'employment_started_at' => '2026-12-10',
                'status' => 'active',
            ]);

            $device = BiometricDevice::query()->forceCreate([
                'office_id' => 1,
                'code' => 'DEV-1',
                'name' => 'Test device',
                'source_timezone' => 'Asia/Kolkata',
                'status' => 'active',
            ]);
            $batch = BiometricIngestionBatch::query()->forceCreate([
                'device_id' => $device->id,
                'issued_by_user_id' => 1,
                'source' => 'manual_import',
                'idempotency_key' => str_repeat('a', 64),
                'request_fingerprint' => str_repeat('b', 64),
                'status' => 'completed',
                'records_seen' => 1,
                'records_accepted' => 1,
                'started_at' => '2026-12-11 12:00:00.000000',
                'completed_at' => '2026-12-11 12:00:01.000000',
            ]);
            $record = BiometricIngestionRecord::query()->forceCreate([
                'batch_id' => $batch->id, 'device_id' => $device->id, 'row_number' => 1,
                'employee_id' => $employee->id, 'occurred_at_utc' => $occurredAtUtc,
                'source_event_type' => $eventType, 'result' => 'accepted',
                'created_at' => '2026-12-11 12:00:00.000000',
            ]);
            $punch = BiometricAttendancePunch::query()->forceCreate([
                'ingestion_record_id' => $record->id,
                'device_id' => $device->id,
                'employee_id' => $employee->id,
                'occurred_at_utc' => $occurredAtUtc,
                'classification' => 'accepted',
                'created_at' => '2026-12-11 12:00:00.000000',
            ]);
            $punchId = (int) $punch->id;

            $day = AttendanceDay::query()->forceCreate([
                'employee_id' => $employee->id,
                'office_id' => 1,
                'work_date' => '2026-12-11',
                'work_timezone' => 'Asia/Kolkata',
            ]);
            $openSession = AttendanceSession::query()->forceCreate([
                'attendance_day_id' => $day->id,
                'employee_id' => $employee->id,
                'session_number' => 1,
                'check_in_at_utc' => '2026-12-11 18:20:23.530138',
                'check_in_source' => $checkInSource,
                'work_mode' => 'office',
                'office_id' => 1,
            ]);
            if ($withOpenChildren) {
                DB::table('attendance_break_sessions')->insert([
                    'attendance_day_id' => $day->id, 'attendance_session_id' => $openSession->id,
                    'employee_id' => $employee->id, 'started_by_user_id' => $owner->id,
                    'break_type' => 'unscheduled', 'started_at_utc' => '2026-12-11 18:45:00.000000',
                    'status' => 'active',
                ]);
                DB::table('attendance_work_mode_intervals')->insert([
                    'employee_id' => $employee->id, 'attendance_day_id' => $day->id,
                    'attendance_session_id' => $openSession->id, 'mode' => 'SYSTEM_WORK',
                    'started_at_utc' => '2026-12-11 18:20:23.530138',
                ]);
                DB::table('employee_task_time_intervals')->insert([
                    'employee_id' => $employee->id, 'attendance_day_id' => $day->id,
                    'attendance_session_id' => $openSession->id, 'source' => 'browser',
                    'started_at_utc' => '2026-12-11 18:30:00.000000',
                ]);
            }

            $scheduleContext = $this->mock(AttendanceScheduleContextResolver::class, function (MockInterface $mock): void {
                $mock->shouldReceive('forInstant')->andReturn([
                    'schedule' => ['timezone' => 'Asia/Kolkata'],
                    'work_date' => '2026-12-11',
                    'shift' => ['id' => null],
                ]);
            });

            $audit = $this->mock(OrganizationAudit::class, function (MockInterface $mock): void {
                $mock->shouldIgnoreMissing();
                $mock->shouldReceive('recordSystem')->andReturnUsing(
                    function (string $action, string $entityType, ?int $entityId, ?array $after = null): void {
                        $this->capturedAudits[] = ['action' => $action, 'after' => $after];
                    });
            });
            // WorkModeService (biometric close) resolves its audit from
            // the container; give it the same capturing mock.
            app()->instance(OrganizationAudit::class, $audit);
            $service = new BiometricAttendanceSessionSyncService(
                $scheduleContext,
                new EmployeeOfficeAssignmentResolver(),
                $this->mock(DesktopSessionHandoffService::class, fn (MockInterface $mock) => $mock->shouldIgnoreMissing()),
                $audit,
            );

            $service->syncAcceptedPunch(
                $punch,
                $device,
                $employee,
                CarbonImmutable::parse($occurredAtUtc, 'UTC'),
                $eventType,
            );
        });

        return $punchId;
    }
}
