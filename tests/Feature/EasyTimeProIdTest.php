<?php

namespace Tests\Feature;

use App\Models\BiometricDevice;
use App\Models\BiometricDeviceEmployeeMapping;
use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use App\Services\Biometrics\BiometricAttendanceFileParser;
use App\Services\Biometrics\BiometricAuthorizationService;
use App\Services\Biometrics\BiometricMappingService;
use App\Services\Employees\EmployeeOfficeAssignmentResolver;
use App\Services\Employees\EmployeeProvisioningService;
use App\Services\Employees\OrganizationAudit;
use App\Support\EasyTimeProId;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Yash's rule (2026-12-17): easy TimePro ID = HRMS Employee ID,
 * mandatory at invitation, unique, biometric mapping auto-created.
 */
class EasyTimeProIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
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
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('designation_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('employee_number', 32)->unique();
            $table->date('employment_started_at');
            $table->date('employment_ended_at')->nullable();
            $table->string('status', 20)->default('active');
            $table->dateTime('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('biometric_devices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('office_id');
            $table->unsignedBigInteger('registered_by_user_id')->nullable();
            $table->string('code', 64);
            $table->string('name', 120);
            $table->string('source_timezone', 64)->default('Asia/Kolkata');
            $table->string('status', 20)->default('active');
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
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_role', 64)->nullable();
            $table->string('action', 128);
            $table->string('entity_type', 64);
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->text('before_state')->nullable();
            $table->text('after_state')->nullable();
            $table->string('ip_address', 64)->nullable();
            $table->string('reason', 500)->nullable();
            $table->dateTime('occurred_at_utc', 6)->nullable();
        });
        Office::query()->forceCreate(['id' => 1, 'code' => 'HQ', 'name' => 'Head Office', 'status' => 'active']);
    }

    protected function tearDown(): void
    {
        foreach (['audit_logs', 'biometric_device_employee_mappings', 'biometric_devices', 'employees', 'offices', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    private function payload(array $overrides = []): array
    {
        return [
            'full_name' => 'New Hire',
            'easy_timepro_id' => '1001',
            'official_email' => 'new@example.test',
            'mobile_number' => '+91 98765 43210',
            'department_id' => 1,
            'designation_id' => 1,
            'office_id' => 1,
            'reporting_manager_employee_id' => 1,
            'joining_date' => '2026-12-20',
            'pre_onboarding_date' => '2026-12-15',
            'employment_type' => 'Full-time',
            ...$overrides,
        ];
    }

    public function test_invitation_requires_easy_timepro_id_in_valid_format(): void
    {
        $service = app(EmployeeProvisioningService::class);

        $missing = $this->payload();
        unset($missing['easy_timepro_id']);
        try {
            $service->validateProvisioningInput($missing);
            $this->fail('Missing easy TimePro ID must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('easy_timepro_id', $exception->errors());
        }

        foreach (['', 'has space', '-leading', str_repeat('A', 33), 'slash/id'] as $bad) {
            try {
                $service->validateProvisioningInput($this->payload(['easy_timepro_id' => $bad]));
                $this->fail("Invalid easy TimePro ID [{$bad}] must be rejected.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('easy_timepro_id', $exception->errors());
            }
        }

        $validated = $service->validateProvisioningInput($this->payload(['easy_timepro_id' => '  TP-1001.a ']));
        $this->assertSame('TP-1001.a', $validated['easy_timepro_id']);
    }

    public function test_duplicate_easy_timepro_id_is_rejected_case_insensitively(): void
    {
        Employee::query()->forceCreate([
            'office_id' => 1, 'employee_number' => 'TP-1001',
            'employment_started_at' => '2026-01-01', 'status' => 'active',
        ]);

        try {
            app(EmployeeProvisioningService::class)
                ->validateProvisioningInput($this->payload(['easy_timepro_id' => 'tp-1001']));
            $this->fail('Duplicate easy TimePro ID must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertSame(EasyTimeProId::DUPLICATE_MESSAGE, $exception->errors()['easy_timepro_id'][0]);
        }
    }

    public function test_biometric_mapping_is_auto_created_from_the_id_and_synced_on_change(): void
    {
        $actor = User::query()->forceCreate(['name' => 'Admin', 'email' => 'admin@example.test']);
        $device = BiometricDevice::query()->forceCreate([
            'office_id' => 1, 'code' => 'GATE-1', 'name' => 'Gate device', 'status' => 'active',
        ]);
        $employee = Employee::query()->forceCreate([
            'office_id' => 1, 'employee_number' => '1001',
            'employment_started_at' => '2026-12-01', 'status' => 'active',
        ]);
        $mappings = new BiometricMappingService(
            $this->mock(BiometricAuthorizationService::class, fn (MockInterface $mock) => $mock->shouldIgnoreMissing()),
            $this->mock(OrganizationAudit::class, fn (MockInterface $mock) => $mock->shouldIgnoreMissing()),
            new EmployeeOfficeAssignmentResolver,
        );

        $this->assertSame(1, $mappings->autoMapEmployee($actor, $employee));
        $mapping = BiometricDeviceEmployeeMapping::query()->sole();
        $this->assertSame('1001', $mapping->external_employee_identifier);
        $this->assertSame($device->id, $mapping->device_id);
        // Idempotent: second call creates nothing.
        $this->assertSame(0, $mappings->autoMapEmployee($actor, $employee));

        // Admin ID change: live mapping follows the new ID.
        $employee->employee_number = '1002';
        $employee->save();
        $this->assertSame(1, $mappings->syncExternalIdentifier($actor, $employee, '1001', '1002'));
        $this->assertSame('1002', $mapping->fresh()->external_employee_identifier);
    }

    public function test_attendance_excel_easy_timepro_id_column_is_recognised(): void
    {
        $csv = "easy_timepro_id,timestamp\n1001,2026-12-11 09:00:00\n1001,2026-12-11 18:00:00\n";
        $rows = (new BiometricAttendanceFileParser)->parse(
            UploadedFile::fake()->createWithContent('attendance.csv', $csv),
        );
        $this->assertCount(2, $rows);
        $this->assertSame('1001', $rows[0]['employee_identifier']);
    }
}
