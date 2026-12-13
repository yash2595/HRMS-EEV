<?php

namespace Tests\Unit;

use App\Models\Employee;
use App\Models\EmployeeAddress;
use App\Models\EmployeeEducationRecord;
use App\Models\EmployeeEmergencyContact;
use App\Models\User;
use App\Policies\EmployeePolicy;
use App\Services\Employees\EmployeeScopedAuthorization;
use DateTimeImmutable;
use Illuminate\Auth\Access\Gate;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use LogicException;
use PHPUnit\Framework\TestCase;

class EmployeePolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $resolver = new ConnectionResolver;
        $resolver->addConnection('test', new MySqlConnection(
            static fn () => throw new LogicException('Policy tests must not open a database connection.'),
            'eev_workforce_test',
            '',
            ['driver' => 'mysql'],
        ));
        $resolver->setDefaultConnection('test');

        Model::setConnectionResolver($resolver);
    }

    protected function tearDown(): void
    {
        Model::unsetConnectionResolver();

        parent::tearDown();
    }

    public function test_laravel_discovers_the_employee_policy_by_convention(): void
    {
        $gate = new Gate(new Container, static fn () => null);

        $this->assertInstanceOf(EmployeePolicy::class, $gate->getPolicyFor(Employee::class));
    }

    public function test_only_an_active_employee_can_view_their_own_active_profile(): void
    {
        $actor = $this->activeUser(42);
        $employee = $this->activeEmployee(42);

        $this->assertTrue($this->gateFor($actor)->allows('viewProfile', $employee));
        $this->assertTrue($this->gateFor($actor)->allows('updateProfile', $employee));
    }

    public function test_employee_cannot_view_another_employees_profile(): void
    {
        $actor = $this->activeUser(42);
        $otherEmployee = $this->activeEmployee(43);

        $this->assertFalse($this->gateFor($actor)->allows('viewProfile', $otherEmployee));
        $this->assertFalse($this->gateFor($actor)->allows('updateProfile', $otherEmployee));
    }

    public function test_unauthenticated_users_cannot_view_a_profile(): void
    {
        $gate = new Gate(new Container, static fn () => null);

        $this->assertFalse($gate->allows('viewProfile', $this->activeEmployee(42)));
    }

    public function test_inactive_or_archived_accounts_and_employees_are_denied(): void
    {
        $employee = $this->activeEmployee(42);
        $policy = $this->policy();

        $suspendedUser = $this->activeUser(42);
        $suspendedUser->account_status = 'suspended';

        $deletedUser = $this->activeUser(42);
        $deletedUser->deleted_at = new DateTimeImmutable;

        $inactiveEmployee = $this->activeEmployee(42);
        $inactiveEmployee->status = 'inactive';

        $archivedEmployee = $this->activeEmployee(42);
        $archivedEmployee->status = 'archived';
        $archivedEmployee->archived_at = new DateTimeImmutable;

        $this->assertFalse($policy->viewProfile($suspendedUser, $employee));
        $this->assertFalse($policy->viewProfile($deletedUser, $employee));
        $this->assertFalse($policy->viewProfile($this->activeUser(42), $inactiveEmployee));
        $this->assertFalse($policy->viewProfile($this->activeUser(42), $archivedEmployee));
    }

    public function test_employee_address_access_is_owned_and_limited_to_active_unverified_records(): void
    {
        $actor = $this->activeUser(42);
        $employee = $this->activeEmployee(42);
        $policy = $this->policy();
        $unverifiedAddress = $this->address(42, 'unverified', null);

        $this->assertTrue($policy->viewAddresses($actor, $employee));
        $this->assertTrue($policy->createAddress($actor, $employee));
        $this->assertTrue($policy->updateAddress($actor, $employee, $unverifiedAddress));
        $this->assertTrue($policy->deleteAddress($actor, $employee, $unverifiedAddress));

        $verifiedAddress = $this->address(42, 'verified', null);
        $pendingAddress = $this->address(42, 'pending', null);
        $closedAddress = $this->address(42, 'unverified', '2026-11-30');
        $otherEmployeeAddress = $this->address(43, 'unverified', null);

        $this->assertFalse($policy->updateAddress($actor, $employee, $verifiedAddress));
        $this->assertFalse($policy->deleteAddress($actor, $employee, $verifiedAddress));
        $this->assertFalse($policy->updateAddress($actor, $employee, $pendingAddress));
        $this->assertFalse($policy->deleteAddress($actor, $employee, $pendingAddress));
        $this->assertFalse($policy->updateAddress($actor, $employee, $closedAddress));
        $this->assertFalse($policy->deleteAddress($actor, $employee, $closedAddress));
        $this->assertFalse($policy->updateAddress($actor, $employee, $otherEmployeeAddress));
        $this->assertFalse($policy->deleteAddress($actor, $employee, $otherEmployeeAddress));
    }

    public function test_emergency_contact_access_is_limited_to_the_active_employee_owner(): void
    {
        $actor = $this->activeUser(42);
        $employee = $this->activeEmployee(42);
        $policy = $this->policy();
        $activeContact = $this->emergencyContact(42, null);

        $this->assertTrue($policy->viewEmergencyContacts($actor, $employee));
        $this->assertTrue($policy->createEmergencyContact($actor, $employee));
        $this->assertTrue($policy->updateEmergencyContact($actor, $employee, $activeContact));
        $this->assertTrue($policy->deleteEmergencyContact($actor, $employee, $activeContact));

        $closedContact = $this->emergencyContact(42, '2026-11-30');
        $otherEmployeeContact = $this->emergencyContact(43, null);

        $this->assertFalse($policy->updateEmergencyContact($actor, $employee, $closedContact));
        $this->assertFalse($policy->deleteEmergencyContact($actor, $employee, $closedContact));
        $this->assertFalse($policy->updateEmergencyContact($actor, $employee, $otherEmployeeContact));
        $this->assertFalse($policy->deleteEmergencyContact($actor, $employee, $otherEmployeeContact));
        $this->assertFalse($policy->viewEmergencyContacts($this->activeUser(43), $employee));
    }

    public function test_education_record_access_respects_owner_and_review_status(): void
    {
        $actor = $this->activeUser(42);
        $employee = $this->activeEmployee(42);
        $policy = $this->policy();
        $pendingRecord = $this->educationRecord(42, 'pending', null);

        $this->assertTrue($policy->viewEducationRecords($actor, $employee));
        $this->assertTrue($policy->createEducationRecord($actor, $employee));
        $this->assertTrue($policy->updateEducationRecord($actor, $employee, $pendingRecord));
        $this->assertTrue($policy->deleteEducationRecord($actor, $employee, $pendingRecord));

        $rejectedRecord = $this->educationRecord(42, 'rejected', null);
        $verifiedRecord = $this->educationRecord(42, 'verified', null);
        $linkedRecord = $this->educationRecord(42, 'pending', 94);
        $otherEmployeeRecord = $this->educationRecord(43, 'pending', null);

        $this->assertTrue($policy->updateEducationRecord($actor, $employee, $rejectedRecord));
        $this->assertFalse($policy->deleteEducationRecord($actor, $employee, $rejectedRecord));
        $this->assertFalse($policy->updateEducationRecord($actor, $employee, $verifiedRecord));
        $this->assertFalse($policy->deleteEducationRecord($actor, $employee, $verifiedRecord));
        $this->assertFalse($policy->deleteEducationRecord($actor, $employee, $linkedRecord));
        $this->assertFalse($policy->updateEducationRecord($actor, $employee, $otherEmployeeRecord));
        $this->assertFalse($policy->deleteEducationRecord($actor, $employee, $otherEmployeeRecord));
        $this->assertFalse($policy->viewEducationRecords($this->activeUser(43), $employee));
    }

    private function policy(): EmployeePolicy
    {
        $scope = $this->createStub(EmployeeScopedAuthorization::class);
        $scope->method('containsEmployee')->willReturn(true);

        return new EmployeePolicy($scope);
    }

    private function gateFor(User $actor): Gate
    {
        $container = new Container;
        $container->instance(EmployeePolicy::class, $this->policy());

        return new Gate($container, static fn () => $actor);
    }

    private function activeUser(int $id): User
    {
        $user = new User;
        $user->setAttribute('id', $id);
        $user->account_status = 'active';

        return $user;
    }

    private function activeEmployee(int $userId): Employee
    {
        $employee = new Employee;
        $employee->setAttribute('id', $userId);
        $employee->user_id = $userId;
        $employee->status = 'active';
        $employee->archived_at = null;

        return $employee;
    }

    private function address(int $employeeId, string $verificationStatus, ?string $effectiveTo): EmployeeAddress
    {
        $address = new EmployeeAddress;
        $address->setAttribute('employee_id', $employeeId);
        $address->setAttribute('verification_status', $verificationStatus);
        $address->setAttribute('effective_to', $effectiveTo);

        return $address;
    }

    private function emergencyContact(int $employeeId, ?string $effectiveTo): EmployeeEmergencyContact
    {
        $contact = new EmployeeEmergencyContact;
        $contact->setAttribute('employee_id', $employeeId);
        $contact->setAttribute('effective_to', $effectiveTo);

        return $contact;
    }

    private function educationRecord(
        int $employeeId,
        string $verificationStatus,
        ?int $certificateDocumentId,
    ): EmployeeEducationRecord {
        $record = new EmployeeEducationRecord;
        $record->setAttribute('employee_id', $employeeId);
        $record->setAttribute('verification_status', $verificationStatus);
        $record->setAttribute('certificate_document_id', $certificateDocumentId);

        return $record;
    }
}
