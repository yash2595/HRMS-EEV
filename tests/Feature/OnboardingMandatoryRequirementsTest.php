<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeEmergencyContactService;
use App\Services\Employees\EmployeeOnboardingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Onboarding fields/documents are compulsory (2026-12-17). Final
 * alternate-number rule (Yash, 2026-12-21): the employee's personal
 * alternate number is OPTIONAL, but the emergency contact's primary
 * AND alternate numbers are both COMPULSORY. The submit/review gate
 * must reject incomplete profiles even when the frontend is bypassed.
 */
class OnboardingMandatoryRequirementsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('users', function (Blueprint $t): void {
            $t->id(); $t->string('name'); $t->string('email')->nullable();
            $t->string('password')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('employees', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('employee_personal_details', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('employee_id');
            foreach (['father_name', 'mother_name', 'gender', 'personal_email', 'mobile_number', 'alternate_number'] as $f) {
                $t->string($f)->nullable();
            }
            $t->date('date_of_birth')->nullable(); $t->timestamps();
        });
        Schema::create('employee_addresses', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('employee_id'); $t->string('address_type');
            foreach (['line_1', 'line_2', 'locality', 'city', 'district', 'state', 'postal_code', 'country_code'] as $f) {
                $t->string($f)->nullable();
            }
            $t->unsignedBigInteger('proof_document_id')->nullable();
            $t->date('effective_from')->nullable(); $t->date('effective_to')->nullable(); $t->timestamps();
        });
        Schema::create('employee_emergency_contacts', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('employee_id');
            foreach (['contact_name', 'relationship', 'phone_number', 'alternate_phone_number'] as $f) {
                $t->string($f)->nullable();
            }
            $t->boolean('is_primary')->default(false);
            $t->date('effective_from')->nullable(); $t->date('effective_to')->nullable(); $t->timestamps();
        });
        Schema::create('employee_documents', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('employee_id');
            $t->string('document_type'); $t->string('verification_status')->default('pending');
            $t->timestamps();
        });
        Schema::create('educational_records', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('employee_id'); $t->timestamps();
        });
    }

    private function seedComplete(): array
    {
        DB::table('users')->insert(['id' => 1, 'name' => 'Asha']);
        DB::table('employees')->insert(['id' => 1, 'user_id' => 1]);
        DB::table('employee_personal_details')->insert([
            'employee_id' => 1, 'father_name' => 'F', 'mother_name' => 'M',
            'date_of_birth' => '2000-01-01', 'gender' => 'female',
            'personal_email' => 'asha@example.com', 'mobile_number' => '9876543210',
            'alternate_number' => '9876543211',
        ]);
        $proofId = DB::table('employee_documents')->insertGetId([
            'employee_id' => 1, 'document_type' => 'address_proof', 'verification_status' => 'pending',
        ]);
        foreach (['current', 'permanent'] as $type) {
            DB::table('employee_addresses')->insert([
                'employee_id' => 1, 'address_type' => $type, 'line_1' => '1 Main',
                'line_2' => 'Block A', 'locality' => 'Central', 'city' => 'Delhi',
                'district' => 'Delhi', 'state' => 'Delhi', 'postal_code' => '110001',
                'country_code' => 'IN', 'proof_document_id' => $proofId,
            ]);
        }
        DB::table('employee_emergency_contacts')->insert([
            'employee_id' => 1, 'contact_name' => 'C', 'relationship' => 'Parent',
            'phone_number' => '9876543210', 'alternate_phone_number' => '9876543212', 'is_primary' => 1,
        ]);
        foreach (['passport_photo', 'masked_aadhaar', 'pan_card', 'domicile_certificate', 'driving_licence', 'resume', 'bank_account_proof'] as $type) {
            DB::table('employee_documents')->insert([
                'employee_id' => 1, 'document_type' => $type, 'verification_status' => 'pending',
            ]);
        }
        DB::table('educational_records')->insert(['employee_id' => 1]);

        return [User::query()->findOrFail(1), Employee::query()->findOrFail(1)];
    }

    private function assertGate(User $user, Employee $employee): void
    {
        $method = new ReflectionMethod(EmployeeOnboardingService::class, 'assertProfileRequirementsComplete');
        $method->invoke(app(EmployeeOnboardingService::class), $user, $employee);
    }

    public function test_complete_profile_passes_the_mandatory_gate(): void
    {
        [$user, $employee] = $this->seedComplete();
        $this->assertGate($user, $employee);
        $this->assertTrue(true);
    }

    public function test_missing_photo_or_resume_blocks_submission_but_personal_alternate_number_is_optional(): void
    {
        [$user, $employee] = $this->seedComplete();

        // Personal alternate number is optional (Yash, 2026-12-21):
        // submit gate passes without it, and also with it (seeded value
        // already covered by test_complete_profile_passes_the_mandatory_gate).
        DB::table('employee_personal_details')->update(['alternate_number' => null]);
        $this->assertGate($user, $employee);
        DB::table('employee_personal_details')->update(['alternate_number' => '']);
        $this->assertGate($user, $employee);
        DB::table('employee_personal_details')->update(['alternate_number' => '9876543211']);

        DB::table('employee_documents')->where('document_type', 'passport_photo')->delete();
        try {
            $this->assertGate($user, $employee);
            $this->fail('Profile photograph must be compulsory.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('profile photograph', $e->errors()['documents'][0]);
        }

        DB::table('employee_documents')->insert(['employee_id' => 1, 'document_type' => 'passport_photo', 'verification_status' => 'pending']);
        DB::table('employee_documents')->where('document_type', 'resume')->update(['verification_status' => 'rejected']);
        try {
            $this->assertGate($user, $employee);
            $this->fail('Rejected resume must not satisfy the requirement.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('resume', $e->errors()['documents'][0]);
        }
    }

    public function test_missing_address_line2_proof_or_emergency_alternate_blocks(): void
    {
        [$user, $employee] = $this->seedComplete();

        DB::table('employee_addresses')->where('address_type', 'permanent')->update(['line_2' => null]);
        $this->expectGateFailure($user, $employee, 'addresses');
        DB::table('employee_addresses')->where('address_type', 'permanent')->update(['line_2' => 'Block A', 'proof_document_id' => null]);
        $this->expectGateFailure($user, $employee, 'documents');
        $proofId = DB::table('employee_documents')->where('document_type', 'address_proof')->value('id');
        DB::table('employee_addresses')->update(['proof_document_id' => $proofId]);
        // Emergency alternate phone is compulsory (Yash, 2026-12-21):
        // a saved primary contact without it blocks submission.
        DB::table('employee_emergency_contacts')->update(['alternate_phone_number' => null]);
        $this->expectGateFailure($user, $employee, 'emergency_contacts');
        DB::table('employee_emergency_contacts')->update(['alternate_phone_number' => '']);
        $this->expectGateFailure($user, $employee, 'emergency_contacts');
        DB::table('employee_emergency_contacts')->update(['alternate_phone_number' => '9876543212']);
        $this->assertGate($user, $employee);
        $this->assertTrue(true);
    }

    public function test_primary_emergency_contact_requires_alternate_number_at_save(): void
    {
        DB::table('users')->insert(['id' => 1, 'name' => 'Asha']);
        DB::table('employees')->insert(['id' => 1, 'user_id' => 1]);
        $employee = Employee::query()->findOrFail(1);
        $service = app(EmployeeEmergencyContactService::class);
        $base = ['contact_name' => 'C', 'relationship' => 'Parent', 'phone_number' => '9876543210'];

        // First contact becomes primary automatically: no alternate, no save.
        try {
            $service->create($employee, $base + ['is_primary' => false]);
            $this->fail('Primary emergency contact without alternate number must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('alternate_phone_number', $e->errors());
        }
        $primary = $service->create($employee, $base + ['alternate_phone_number' => '9876543212', 'is_primary' => true]);

        // Clearing the primary alternate is rejected; a non-primary
        // contact may omit it but cannot become primary without one.
        try {
            $service->update($employee, $primary, ['alternate_phone_number' => null]);
            $this->fail('Clearing primary alternate number must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('alternate_phone_number', $e->errors());
        }
        $other = $service->create($employee, ['contact_name' => 'D', 'relationship' => 'Sibling',
            'phone_number' => '9876543213', 'is_primary' => false]);
        try {
            $service->update($employee, $other, ['is_primary' => true]);
            $this->fail('Making a contact primary without alternate number must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('alternate_phone_number', $e->errors());
        }
        $service->update($employee, $other, ['alternate_phone_number' => '9876543214']);
        $service->update($employee, $other, ['is_primary' => true]);
        $this->assertTrue($other->fresh()->is_primary);
    }

    private function expectGateFailure(User $user, Employee $employee, string $key): void
    {
        try {
            $this->assertGate($user, $employee);
            $this->fail("Expected mandatory gate failure for {$key}.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());
        }
    }
}
