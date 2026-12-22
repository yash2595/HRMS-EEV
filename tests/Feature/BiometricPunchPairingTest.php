<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\BiometricAttendancePunch;
use App\Models\BiometricDevice;
use App\Models\BiometricDeviceEmployeeMapping;
use App\Models\Employee;
use App\Models\Office;
use App\Services\Attendance\AttendanceScheduleContextResolver;
use App\Services\Biometrics\BiometricAttendanceSessionSyncService;
use App\Services\Biometrics\BiometricAuthorizationService;
use App\Services\Biometrics\BiometricIngestionService;
use App\Services\Biometrics\BiometricPunchPairingService;
use App\Services\Biometrics\BiometricTimestampNormalizer;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Employees\EmployeeOfficeAssignmentResolver;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * End-to-end punch pairing through real ingestion (Yash's rule,
 * 2026-12-17): the device only shows a clock-IN punch, so every record
 * below is labelled check_in and pairing is purely by order —
 * 1st = in, 2nd = out, 3rd = in, 4th = out, worked = between.
 */
class BiometricPunchPairingTest extends TestCase
{
    private BiometricDevice $device;

    private int $batchSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();

        Office::query()->forceCreate(['id' => 1, 'code' => 'HQ', 'name' => 'Head Office', 'status' => 'active']);
        // No matching user row: after-commit reconciliation refresh is skipped.
        $employee = Employee::query()->forceCreate([
            'user_id' => 999999,
            'office_id' => 1,
            'employee_number' => 'EEV-1001',
            'employment_started_at' => '2026-01-01',
            'status' => 'active',
        ]);
        $this->device = BiometricDevice::query()->forceCreate([
            'office_id' => 1,
            'code' => 'ADMS-1',
            'name' => 'Gate device',
            'source_timezone' => 'Asia/Kolkata',
            'status' => 'active',
        ]);
        BiometricDeviceEmployeeMapping::query()->forceCreate([
            'device_id' => $this->device->id,
            'employee_id' => $employee->id,
            'external_employee_identifier' => 'BIO-1001',
            'effective_from' => '2026-01-01 00:00:00.000000',
            'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([
            'attendance_work_summaries', 'attendance_sessions', 'attendance_days',
            'biometric_attendance_punches', 'biometric_ingestion_records',
            'biometric_ingestion_batches', 'biometric_device_employee_mappings',
            'biometric_devices', 'employee_office_assignments', 'employees',
            'designations', 'offices', 'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_four_clock_in_punches_make_two_pairs_with_exact_worked_seconds(): void
    {
        $this->ingest([
            '2026-12-11 09:00:00', // in
            '2026-12-11 13:00:30', // out (device still says check_in)
            '2026-12-11 14:00:00', // in
            '2026-12-11 18:30:45', // out
        ]);

        $sessions = AttendanceSession::query()->orderBy('id')->get();
        $this->assertCount(2, $sessions);

        $this->assertSame('2026-12-11 03:30:00.000000', $sessions[0]->check_in_at_utc->format('Y-m-d H:i:s.u'));
        $this->assertSame('2026-12-11 07:30:30.000000', $sessions[0]->check_out_at_utc->format('Y-m-d H:i:s.u'));
        $this->assertSame('biometric', $sessions[0]->check_in_source);
        $this->assertSame('biometric', $sessions[0]->check_out_source);
        $this->assertSame(14430, $this->workedSeconds($sessions[0])); // 4h 0m 30s

        $this->assertSame(16245, $this->workedSeconds($sessions[1])); // 4h 30m 45s
        $this->assertSame(30675, $this->workedSeconds($sessions[0]) + $this->workedSeconds($sessions[1]));

        // Every punch linked exactly once, in order.
        $punchIds = BiometricAttendancePunch::query()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $this->assertSame($punchIds, [
            (int) $sessions[0]->check_in_punch_id,
            (int) $sessions[0]->check_out_punch_id,
            (int) $sessions[1]->check_in_punch_id,
            (int) $sessions[1]->check_out_punch_id,
        ]);
    }

    public function test_rapid_duplicates_are_ignored_and_do_not_extend_grace_or_toggle(): void
    {
        $this->ingest([
            '2026-12-11 09:00:00', // in
            '2026-12-11 09:00:45', // rapid duplicate: ignored, pair stays open
            '2026-12-11 09:02:00', // exactly 120s grace: still ignored
            '2026-12-11 09:02:01', // 121s: real punch, closes pair
            '2026-12-11 09:03:00', // 59s after close: ignored, does not reopen
            '2026-12-11 09:04:30', // 149s after close (90s after ignored dup): opens pair 2
        ]);

        // All raw punches stored as evidence...
        $this->assertSame(6, BiometricAttendancePunch::query()->count());

        // ...but only effective punches pair.
        $sessions = AttendanceSession::query()->orderBy('id')->get();
        $this->assertCount(2, $sessions);
        $this->assertSame(121, $this->workedSeconds($sessions[0]));
        $this->assertSame('2026-12-11 03:34:30.000000', $sessions[1]->check_in_at_utc->format('Y-m-d H:i:s.u'));
        // Odd punch: pair 2 stays open, never auto-closed.
        $this->assertNull($sessions[1]->check_out_at_utc);
        $this->assertNull($sessions[1]->check_out_punch_id);
    }

    public function test_open_pair_closes_next_morning_within_cap(): void
    {
        $this->ingest(['2026-12-11 22:00:00']);
        $this->ingest(['2026-12-12 06:00:00']);

        $session = AttendanceSession::query()->sole();
        $this->assertSame(28800, $this->workedSeconds($session)); // exactly 8h
        $this->assertSame('2026-12-11', $session->attendanceDay->work_date->toDateString());
    }

    public function test_stale_open_pair_is_left_open_and_no_second_session_ever_opens(): void
    {
        $this->ingest([
            '2026-12-11 09:00:00', // in, punch-out forgotten
            '2026-12-12 09:00:00', // 24h later (> 18h cap): flagged, NO second open session
            '2026-12-12 18:00:00', // still stale: flagged again, still one session
        ]);

        $sessions = AttendanceSession::query()->orderBy('id')->get();
        $this->assertCount(1, $sessions, 'A stale open pair must never get a second open session beside it.');
        $this->assertNull($sessions[0]->check_out_at_utc, 'Stale pair must never be auto-closed.');
        $this->assertNull($sessions[0]->check_out_punch_id);
        // Raw punches are all kept as evidence.
        $this->assertSame(3, BiometricAttendancePunch::query()->count());
    }

    public function test_explicit_check_out_without_open_pair_opens_no_session(): void
    {
        $this->ingest(['2026-12-11 18:00:00'], null, 'check_out');

        $this->assertSame(0, AttendanceSession::query()->count(), 'Missing check-in must not open a session at the out time.');
        $this->assertSame(1, BiometricAttendancePunch::query()->count(), 'Raw punch stays as evidence.');

        // A later real IN/OUT pair still works normally.
        $this->ingest(['2026-12-12 09:00:00', '2026-12-12 18:00:00']);
        $session = AttendanceSession::query()->sole();
        $this->assertSame(32400, $this->workedSeconds($session));
    }

    public function test_future_punch_is_rejected_and_creates_nothing(): void
    {
        $futureLocal = CarbonImmutable::now('Asia/Kolkata')->addDay()->format('Y-m-d H:i:s');
        $batch = $this->ingestion(null)->ingestAutomaticBatch(
            (int) $this->device->id,
            hash('sha256', 'pairing-future-punch'),
            [[
                'source_record_id' => 'FUTURE-1',
                'employee_identifier' => 'BIO-1001',
                'timestamp' => $futureLocal,
                'timezone' => 'Asia/Kolkata',
                'event_type' => 'check_in',
            ]],
        );

        $this->assertSame(0, $batch->records_accepted);
        $this->assertSame(1, $batch->records_rejected);
        $this->assertSame('future_punch', \App\Models\BiometricIngestionRecord::query()->sole()->safe_error_code);
        $this->assertSame(0, BiometricAttendancePunch::query()->count());
        $this->assertSame(0, AttendanceSession::query()->count());
    }

    public function test_shuffled_batch_is_paired_chronologically(): void
    {
        $this->ingest([
            '2026-12-11 18:00:00',
            '2026-12-11 09:00:00',
            '2026-12-11 14:00:00',
            '2026-12-11 13:00:00',
        ]);

        $sessions = AttendanceSession::query()->orderBy('check_in_at_utc')->get();
        $this->assertCount(2, $sessions);
        $this->assertSame(14400, $this->workedSeconds($sessions[0])); // 09:00-13:00
        $this->assertSame(14400, $this->workedSeconds($sessions[1])); // 14:00-18:00
    }

    public function test_duplicate_grace_is_configurable(): void
    {
        // Zero grace: a punch 30s later is a real OUT, not a duplicate.
        $this->ingest(
            ['2026-12-11 09:00:00', '2026-12-11 09:00:30'],
            new BiometricPunchPairingService(duplicateGraceSeconds: 0, maxOpenPairSeconds: 18 * 3600),
        );

        $session = AttendanceSession::query()->sole();
        $this->assertSame(30, $this->workedSeconds($session));
    }

    /** @param list<string> $localTimestamps Asia/Kolkata wall times, labelled check_in like the real device unless overridden */
    private function ingest(array $localTimestamps, ?BiometricPunchPairingService $pairing = null, string $eventType = 'check_in'): void
    {
        $records = [];
        foreach ($localTimestamps as $index => $timestamp) {
            $records[] = [
                'source_record_id' => 'PAIR-'.$this->batchSequence.'-'.$index.'-'.str_replace([' ', ':'], ['T', ''], $timestamp),
                'employee_identifier' => 'BIO-1001',
                'timestamp' => $timestamp,
                'timezone' => 'Asia/Kolkata',
                'event_type' => $eventType,
            ];
        }

        $batch = $this->ingestion($pairing)->ingestAutomaticBatch(
            (int) $this->device->id,
            hash('sha256', 'pairing-test-'.$this->batchSequence++),
            $records,
        );
        $this->assertSame(count($records), $batch->records_accepted);
    }

    private function ingestion(?BiometricPunchPairingService $pairing): BiometricIngestionService
    {
        $scheduleContext = $this->mock(AttendanceScheduleContextResolver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('forInstant')->andReturnUsing(
                fn (Employee $employee, CarbonImmutable $at): array => [
                    'schedule' => ['timezone' => 'Asia/Kolkata'],
                    'work_date' => $at->setTimezone('Asia/Kolkata')->toDateString(),
                    'shift' => ['id' => null],
                ],
            );
        });
        $desktopHandoffs = $this->mock(DesktopSessionHandoffService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('freshPairedDeviceForEmployee')
                ->andReturn(['device_id' => 77, 'heartbeat_at_utc' => null]);
            $mock->shouldReceive('activeDesktopClockInExemption')->andReturn(null);
        });
        $officeAssignments = new EmployeeOfficeAssignmentResolver;

        return new BiometricIngestionService(
            $this->mock(BiometricAuthorizationService::class, fn (MockInterface $mock) => $mock->shouldIgnoreMissing()),
            new BiometricTimestampNormalizer,
            $officeAssignments,
            new BiometricAttendanceSessionSyncService(
                $scheduleContext,
                $officeAssignments,
                $desktopHandoffs,
                $this->mock(OrganizationAudit::class, fn (MockInterface $mock) => $mock->shouldIgnoreMissing()),
                $pairing ?? new BiometricPunchPairingService(120, 18 * 3600),
            ),
        );
    }

    private function workedSeconds(AttendanceSession $session): int
    {
        return BiometricPunchPairingService::workedSeconds(
            CarbonImmutable::instance($session->check_in_at_utc),
            CarbonImmutable::instance($session->check_out_at_utc),
        );
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('account_status', 20)->default('active');
            $table->string('password')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('offices', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64)->nullable();
            $table->string('name', 120)->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('designations', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120)->nullable();
            $table->timestamps();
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
        Schema::create('biometric_device_employee_mappings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('device_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('assigned_by_user_id')->nullable();
            $table->string('external_employee_identifier', 128);
            $table->dateTime('effective_from', 6);
            $table->dateTime('effective_to', 6)->nullable();
            $table->string('status', 20)->default('active');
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
            $table->unsignedBigInteger('desktop_device_id')->nullable();
            $table->boolean('desktop_pairing_enforced')->default(false);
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
    }
}
