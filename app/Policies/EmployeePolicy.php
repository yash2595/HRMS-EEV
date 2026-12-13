<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\EmployeeAddress;
use App\Models\EmployeeEducationRecord;
use App\Models\EmployeeEmergencyContact;
use App\Models\EmployeeEmploymentHistory;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;

class EmployeePolicy
{
    public function __construct(private readonly EmployeeScopedAuthorization $scope) {}

    public function provision(User $actor): bool
    {
        return $actor->account_status === 'active'
            && ! $actor->trashed()
            && $this->scope->hasPermission($actor, 'employees.provision');
    }

    /**
     * Callers provide the existing operation permission and expressly allowed scopes.
     * This generic operation adds no implicit role-based bypass.
     *
     * @param  list<string>  $scopes
     */
    public function view(User $actor, Employee $employee, string $permission, array $scopes = ['self']): bool
    {
        return $this->scope->containsEmployee($actor, $permission, (int) $employee->getKey(), $scopes);
    }

    public function viewOrganizationChart(User $actor): bool
    {
        return $this->scope->hasPermission($actor, 'organization.chart.view')
            || $this->scope->hasPermission($actor, 'employees.chart.view');
    }

    public function viewProfile(?User $actor, Employee $employee): bool
    {
        return $this->isActiveOwner($actor, $employee);
    }

    public function updateProfile(?User $actor, Employee $employee): bool
    {
        return $this->isActiveOwner($actor, $employee, true);
    }

    public function viewAddresses(?User $actor, Employee $employee): bool
    {
        return $this->isActiveOwner($actor, $employee);
    }

    public function createAddress(?User $actor, Employee $employee): bool
    {
        return $this->isActiveOwner($actor, $employee, true);
    }

    public function updateAddress(?User $actor, Employee $employee, EmployeeAddress $address): bool
    {
        return $this->canManageAddress($actor, $employee, $address);
    }

    public function deleteAddress(?User $actor, Employee $employee, EmployeeAddress $address): bool
    {
        return $this->canManageAddress($actor, $employee, $address);
    }

    public function viewEmergencyContacts(?User $actor, Employee $employee): bool
    {
        return $this->isActiveOwner($actor, $employee);
    }

    public function createEmergencyContact(?User $actor, Employee $employee): bool
    {
        return $this->isActiveOwner($actor, $employee, true);
    }

    public function updateEmergencyContact(
        ?User $actor,
        Employee $employee,
        EmployeeEmergencyContact $contact,
    ): bool {
        return $this->canManageEmergencyContact($actor, $employee, $contact);
    }

    public function deleteEmergencyContact(
        ?User $actor,
        Employee $employee,
        EmployeeEmergencyContact $contact,
    ): bool {
        return $this->canManageEmergencyContact($actor, $employee, $contact);
    }

    public function viewEducationRecords(?User $actor, Employee $employee): bool
    {
        return $this->isActiveOwner($actor, $employee);
    }

    public function createEducationRecord(?User $actor, Employee $employee): bool
    {
        return $this->isActiveOwner($actor, $employee, true);
    }

    public function updateEducationRecord(
        ?User $actor,
        Employee $employee,
        EmployeeEducationRecord $record,
    ): bool {
        return $this->canManageEducationRecord($actor, $employee, $record)
            && in_array($record->verification_status, ['pending', 'rejected'], true);
    }

    public function deleteEducationRecord(
        ?User $actor,
        Employee $employee,
        EmployeeEducationRecord $record,
    ): bool {
        return $this->canManageEducationRecord($actor, $employee, $record)
            && $record->verification_status === 'pending'
            && $record->certificate_document_id === null
            && $record->getAttribute('marksheet_document_id') === null;
    }

    public function viewEmploymentHistory(?User $actor, Employee $employee): bool
    {
        return $this->isActiveOwner($actor, $employee);
    }

    public function createEmploymentHistory(?User $actor, Employee $employee): bool
    {
        return $employee->employment_category !== 'fresher'
            && $this->isActiveOwner($actor, $employee, true);
    }

    public function updateEmploymentHistory(
        ?User $actor,
        Employee $employee,
        EmployeeEmploymentHistory $record,
    ): bool {
        return $employee->employment_category !== 'fresher'
            && $this->isActiveOwner($actor, $employee, true)
            && (string) $record->employee_id === (string) $employee->getKey();
    }

    private function isActiveOwner(?User $actor, Employee $employee, bool $write = false): bool
    {
        if (
            $actor === null
            || $actor->account_status !== 'active'
            || $actor->trashed()
            || $employee->status !== 'active'
            || $employee->archived_at !== null
            || $employee->employment_ended_at !== null
            || $actor->getKey() === null
            || $employee->user_id === null
        ) {
            return false;
        }

        return (string) $employee->user_id === (string) $actor->getKey()
            && $this->scope->containsEmployee(
                $actor,
                $write ? 'employees.profile.manage-own' : 'employees.profile.view-own',
                (int) $employee->getKey(),
                ['self'],
            );
    }

    private function canManageAddress(?User $actor, Employee $employee, EmployeeAddress $address): bool
    {
        return $this->isActiveOwner($actor, $employee, true)
            && (string) $address->employee_id === (string) $employee->getKey()
            && $address->verification_status === 'unverified'
            && $address->effective_to === null;
    }

    private function canManageEmergencyContact(
        ?User $actor,
        Employee $employee,
        EmployeeEmergencyContact $contact,
    ): bool {
        return $this->isActiveOwner($actor, $employee, true)
            && (string) $contact->employee_id === (string) $employee->getKey()
            && $contact->effective_to === null;
    }

    private function canManageEducationRecord(
        ?User $actor,
        Employee $employee,
        EmployeeEducationRecord $record,
    ): bool {
        return $this->isActiveOwner($actor, $employee, true)
            && (string) $record->employee_id === (string) $employee->getKey();
    }
}
