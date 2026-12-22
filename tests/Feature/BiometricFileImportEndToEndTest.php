<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\BiometricAttendancePunch;
use App\Models\BiometricDevice;
use App\Models\BiometricDeviceEmployeeMapping;
use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use App\Services\Attendance\AttendanceScheduleContextResolver;
use App\Services\Biometrics\BiometricAttendanceFileParser;
use App\Services\Biometrics\BiometricAttendanceImportService;
use App\Services\Biometrics\BiometricAttendanceSessionSyncService;
use App\Services\Biometrics\BiometricAuthorizationService;
use App\Services\Biometrics\BiometricIngestionService;
use App\Services\Biometrics\BiometricTimestampNormalizer;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Employees\EmployeeOfficeAssignmentResolver;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * End-to-end file-import verification that runs without the isolated MySQL
 * database BiometricFoundationTest requires (that suite skips when
 * ORG_TEST_DB_* is unset, which left the import path unverified in normal
 * runs). Only authorization scope checks, the schedule context and the
 * desktop-pairing lookup are mocked; the CSV parser, preview/confirm flow,
 * ingestion dedupe, employee mapping and check-in/out session linking are
 * the real services against a scratch SQLite schema.
 */
class BiometricFileImportEndToEndTest extends TestCase
{
    private User $actor;

    private BiometricDevice $device;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();

        $this->actor = User::query()->forceCreate([
            'name' => 'Import Admin',
            'email' => 'import-admin@example.test',
            'account_status' => 'active',
            'password' => 'not-a-real-password',
        ]);
        Office::query()->forceCreate(['id' => 1, 'code' => 'HQ', 'name' => 'Head Office', 'status' => 'active']);
        // No matching user row: the after-commit reconciliation refresh is skipped.
        $this->employee = Employee::query()->forceCreate([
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
            'employee_id' => $this->employee->id,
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

    public function test_csv_import_creates_punches_dedupes_and_links_check_in_and_out(): void
    {
        $imports = $this->importService(pairedDesktop: true);
        $csv = "employee_identifier,timestamp,timezone,event_type,source_record_id\n"
            ."BIO-1001,2026-12-11 09:00:00,Asia/Kolkata,0,FILE-IN-1\n"
            ."BIO-1001,2026-12-11 18:00:00,Asia/Kolkata,1,FILE-OUT-1\n"
            ."BIO-1001,2026-12-11 09:00:00,Asia/Kolkata,0,FILE-IN-1\n"
            ."BIO-4040,2026-12-11 09:05:00,Asia/Kolkata,0,FILE-UNMAPPED-1\n"
            ."BIO-1001,not-a-time,Asia/Kolkata,0,FILE-BAD-1\n";

        $preview = $imports->preview($this->actor, (int) $this->device->id, $this->csvFile($csv));
        $this->assertSame(5, $preview['rows_seen']);
        // Dry-run preview (A2): unknown BIO-4040 and the bad timestamp
        // are invalid at preview; only the 3 known rows are valid.
        $this->assertSame(3, $preview['rows_valid']);
        $this->assertSame(2, $preview['rows_invalid']);
        $this->assertSame(
            ['unknown_employee_identifier', 'invalid_source_timestamp'],
            array_column($preview['row_errors'], 'error_code'),
        );
        $this->assertSame(0, BiometricAttendancePunch::query()->count(), 'Preview must not create punches.');

        $batch = $imports->confirm($this->actor, (int) $this->device->id, $preview['preview_key'], $this->csvFile($csv));
        $this->assertSame('completed_with_errors', $batch->status);
        $this->assertSame(2, $batch->records_accepted);
        $this->assertSame(1, $batch->records_duplicate);
        $this->assertSame(1, $batch->records_unmapped);
        $this->assertSame(1, $batch->records_rejected);

        // Duplicate row creates no second punch; unmapped punch is kept, unlinked.
        $this->assertSame(3, BiometricAttendancePunch::query()->count());
        $checkInPunch = BiometricAttendancePunch::query()->where('source_record_id', 'FILE-IN-1')->firstOrFail();
        $checkOutPunch = BiometricAttendancePunch::query()->where('source_record_id', 'FILE-OUT-1')->firstOrFail();
        $this->assertSame('2026-12-11 03:30:00.000000', $checkInPunch->occurred_at_utc->format('Y-m-d H:i:s.u'));
        $this->assertSame((int) $this->employee->id, (int) $checkInPunch->employee_id);
        $unmapped = BiometricAttendancePunch::query()->where('source_record_id', 'FILE-UNMAPPED-1')->firstOrFail();
        $this->assertSame('unmapped', $unmapped->classification);
        $this->assertNull($unmapped->employee_id);

        // Check-in punch opened the session, check-out punch closed the same one.
        $session = AttendanceSession::query()->sole();
        $this->assertSame((int) $checkInPunch->id, (int) $session->check_in_punch_id);
        $this->assertSame('2026-12-11 03:30:00.000000', $session->check_in_at_utc->format('Y-m-d H:i:s.u'));
        $this->assertSame('biometric', $session->check_in_source);
        $this->assertSame((int) $checkOutPunch->id, (int) $session->check_out_punch_id);
        $this->assertSame('2026-12-11 12:30:00.000000', $session->check_out_at_utc->format('Y-m-d H:i:s.u'));
        $this->assertSame('biometric', $session->check_out_source);

        // Re-confirming the same preview is an idempotent replay.
        $replayed = $imports->confirm($this->actor, (int) $this->device->id, $preview['preview_key'], $this->csvFile($csv));
        $this->assertSame((int) $batch->id, (int) $replayed->id);
        $this->assertSame(3, BiometricAttendancePunch::query()->count());
        $this->assertSame(1, AttendanceSession::query()->count());

        // Re-importing the same file under a fresh preview dedupes every
        // known source_record_id instead of double-counting attendance.
        $secondPreview = $imports->preview($this->actor, (int) $this->device->id, $this->csvFile($csv));
        $secondBatch = $imports->confirm($this->actor, (int) $this->device->id, $secondPreview['preview_key'], $this->csvFile($csv));
        $this->assertSame(0, $secondBatch->records_accepted);
        // Both FILE-IN-1 rows, FILE-OUT-1 and FILE-UNMAPPED-1 all dedupe.
        $this->assertSame(4, $secondBatch->records_duplicate);
        $this->assertSame(1, $secondBatch->records_rejected);
        $this->assertSame(3, BiometricAttendancePunch::query()->count());
        $this->assertSame(1, AttendanceSession::query()->count());
    }

    public function test_preview_dry_run_flags_unknown_scope_and_future_rows(): void
    {
        $futureLocal = CarbonImmutable::now('Asia/Kolkata')->addDay()->format('Y-m-d H:i:s');
        $csv = "employee_identifier,timestamp,timezone,event_type,source_record_id\n"
            ."BIO-1001,2026-12-11 09:00:00,Asia/Kolkata,0,PREVIEW-OK\n"
            ."BIO-4040,2026-12-11 09:05:00,Asia/Kolkata,0,PREVIEW-UNKNOWN\n"
            ."BIO-1001,{$futureLocal},Asia/Kolkata,0,PREVIEW-FUTURE\n";

        $preview = $this->importService(pairedDesktop: true)
            ->preview($this->actor, (int) $this->device->id, $this->csvFile($csv));
        $this->assertSame(3, $preview['rows_seen']);
        $this->assertSame(1, $preview['rows_valid']);
        $this->assertSame(2, $preview['rows_invalid']);
        $this->assertSame(
            ['unknown_employee_identifier', 'future_punch'],
            array_column($preview['row_errors'], 'error_code'),
        );
        $this->assertSame(0, BiometricAttendancePunch::query()->count(), 'Preview dry-run writes nothing.');

        // Same known row, actor without employee scope: invalid too.
        $scopedOut = $this->importService(pairedDesktop: true, employeeScopeAllowed: false)
            ->preview($this->actor, (int) $this->device->id, $this->csvFile(
                "employee_identifier,timestamp,timezone,event_type,source_record_id\n"
                ."BIO-1001,2026-12-11 09:00:00,Asia/Kolkata,0,PREVIEW-SCOPE\n"));
        $this->assertSame(0, $scopedOut['rows_valid']);
        $this->assertSame(1, $scopedOut['rows_invalid']);
        $this->assertSame('outside_authorized_scope', $scopedOut['row_errors'][0]['error_code']);
    }

    public function test_manager_excel_import_without_paired_desktop_still_opens_attendance_session(): void
    {
        $imports = $this->importService(pairedDesktop: false);
        $csv = "employee_identifier,timestamp,timezone,event_type,source_record_id\n"
            ."BIO-1001,2026-12-11 09:00:00,Asia/Kolkata,0,FILE-IN-UNPAIRED\n";

        $preview = $imports->preview($this->actor, (int) $this->device->id, $this->csvFile($csv));
        $batch = $imports->confirm($this->actor, (int) $this->device->id, $preview['preview_key'], $this->csvFile($csv));

        $this->assertSame(1, $batch->records_accepted);
        $this->assertSame(1, BiometricAttendancePunch::query()->count());
        // Manager Excel upload is the attendance record itself: the actual
        // clock-in must fetch even without a paired desktop.
        $session = AttendanceSession::query()->sole();
        $this->assertSame('2026-12-11 03:30:00.000000', $session->check_in_at_utc->format('Y-m-d H:i:s.u'));
        $this->assertNull($session->check_out_at_utc);
    }

    public function test_manager_excel_employee_code_clock_in_out_pair_exact_worked_time_and_reupload_dedupes(): void
    {
        $imports = $this->importService(pairedDesktop: false);
        // easy TimePro ID = HRMS Employee ID (no device mapping for
        // EEV-1001), easy_timepro_id column, lowercase value must still
        // match, explicit clock_in/clock_out, two pairs in one day.
        $csv = "easy_timepro_id,date,clock_in,clock_out,timezone,source_record_id\n"
            ."eev-1001,2026-12-11,09:00:00,13:00:00,Asia/Kolkata,DAY-A\n"
            ."eev-1001,2026-12-11,14:00:00,18:30:00,Asia/Kolkata,DAY-B\n";

        $preview = $imports->preview($this->actor, (int) $this->device->id, $this->csvFile($csv));
        $this->assertSame(4, $preview['rows_seen']);
        $this->assertSame(4, $preview['rows_valid']);
        $batch = $imports->confirm($this->actor, (int) $this->device->id, $preview['preview_key'], $this->csvFile($csv));
        $this->assertSame(4, $batch->records_accepted);
        $this->assertSame(0, $batch->records_unmapped);

        $sessions = AttendanceSession::query()->orderBy('check_in_at_utc')->get();
        $this->assertCount(2, $sessions);
        $worked = $sessions->sum(fn (AttendanceSession $session): int => $session->check_out_at_utc->getTimestamp() - $session->check_in_at_utc->getTimestamp());
        // 09:00-13:00 (4h) + 14:00-18:30 (4.5h) = 30600 exact seconds.
        $this->assertSame(30600, $worked);

        $again = $imports->preview($this->actor, (int) $this->device->id, $this->csvFile($csv));
        $second = $imports->confirm($this->actor, (int) $this->device->id, $again['preview_key'], $this->csvFile($csv));
        $this->assertSame(0, $second->records_accepted);
        $this->assertSame(4, $second->records_duplicate);
        $this->assertSame(2, AttendanceSession::query()->count());
    }

    public function test_rows_without_source_record_id_become_ambiguous_duplicates_not_double_sessions(): void
    {
        $imports = $this->importService(pairedDesktop: true);
        $csv = "employee_identifier,timestamp,timezone,event_type\n"
            ."BIO-1001,2026-12-11 09:00:00,Asia/Kolkata,0\n";

        $first = $imports->preview($this->actor, (int) $this->device->id, $this->csvFile($csv));
        $imports->confirm($this->actor, (int) $this->device->id, $first['preview_key'], $this->csvFile($csv));
        $second = $imports->preview($this->actor, (int) $this->device->id, $this->csvFile($csv));
        $secondBatch = $imports->confirm($this->actor, (int) $this->device->id, $second['preview_key'], $this->csvFile($csv));

        $this->assertSame(1, $secondBatch->records_ambiguous);
        $this->assertSame(0, $secondBatch->records_accepted);
        $punches = BiometricAttendancePunch::query()->orderBy('id')->get();
        $this->assertCount(2, $punches);
        $this->assertSame('ambiguous_duplicate', $punches[1]->classification);
        $this->assertSame((int) $punches[0]->id, (int) $punches[1]->possible_duplicate_of_punch_id);
        $this->assertSame(1, AttendanceSession::query()->count());
    }

    private function csvFile(string $contents): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('attendance.csv', $contents);
    }

    private function importService(bool $pairedDesktop, bool $employeeScopeAllowed = true): BiometricAttendanceImportService
    {
        $actor = $this->actor;
        $authorization = $this->mock(BiometricAuthorizationService::class, function (MockInterface $mock) use ($actor, $employeeScopeAllowed): void {
            $mock->shouldReceive('activeActor')->andReturn($actor);
            $mock->shouldReceive('assertDeviceScope');
            if ($employeeScopeAllowed) {
                $mock->shouldReceive('assertEmployeeScope');
            } else {
                $mock->shouldReceive('assertEmployeeScope')
                    ->andThrow(new \Illuminate\Auth\Access\AuthorizationException('outside scope'));
            }
        });
        $scheduleContext = $this->mock(AttendanceScheduleContextResolver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('forInstant')->andReturnUsing(
                fn (Employee $employee, CarbonImmutable $at): array => [
                    'schedule' => ['timezone' => 'Asia/Kolkata'],
                    'work_date' => $at->setTimezone('Asia/Kolkata')->toDateString(),
                    'shift' => ['id' => null],
                ],
            );
        });
        $desktopHandoffs = $this->mock(DesktopSessionHandoffService::class, function (MockInterface $mock) use ($pairedDesktop): void {
            $mock->shouldReceive('freshPairedDeviceForEmployee')
                ->andReturn($pairedDesktop ? ['device_id' => 77, 'heartbeat_at_utc' => null] : null);
            $mock->shouldReceive('activeDesktopClockInExemption')->andReturn(null);
        });

        $officeAssignments = new EmployeeOfficeAssignmentResolver;
        $ingestion = new BiometricIngestionService(
            $authorization,
            new BiometricTimestampNormalizer,
            $officeAssignments,
            new BiometricAttendanceSessionSyncService(
                $scheduleContext,
                $officeAssignments,
                $desktopHandoffs,
                $this->mock(OrganizationAudit::class, fn (MockInterface $mock) => $mock->shouldIgnoreMissing()),
            ),
        );

        return new BiometricAttendanceImportService(
            new BiometricAttendanceFileParser,
            $authorization,
            $ingestion,
            new BiometricTimestampNormalizer,
        );
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('account_status', 20)->default('active');
            $table->string('password');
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
