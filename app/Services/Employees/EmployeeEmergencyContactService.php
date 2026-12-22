<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\EmployeeEmergencyContact;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class EmployeeEmergencyContactService
{
    public function create(Employee $employee, array $attributes): EmployeeEmergencyContact
    {
        return DB::transaction(function () use ($employee, $attributes): EmployeeEmergencyContact {
            $lockedEmployee = Employee::query()
                ->whereKey($employee->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $attributes['is_primary'] = $this->toBoolean($attributes['is_primary'] ?? false);
            // The first active contact is always primary: onboarding needs
            // exactly one primary contact, and a candidate who saves one
            // contact must never be stuck because a form defaulted to "No".
            $hasActivePrimary = $lockedEmployee->emergencyContacts()
                ->whereNull('effective_to')
                ->where('is_primary', true)
                ->exists();
            if (! $hasActivePrimary) {
                $attributes['is_primary'] = true;
            }
            $this->assertPrimaryHasAlternateNumber(
                $attributes['is_primary'],
                $attributes['alternate_phone_number'] ?? null,
            );
            $attributes['effective_from'] = now()->toDateString();

            if ($attributes['is_primary']) {
                $this->unsetExistingPrimary($lockedEmployee);
            }

            $contact = $lockedEmployee->emergencyContacts()->make($attributes);
            $contact->save();

            return $contact;
        }, 3);
    }

    public function update(
        Employee $employee,
        EmployeeEmergencyContact $contact,
        array $attributes,
    ): EmployeeEmergencyContact {
        return DB::transaction(function () use ($employee, $contact, $attributes): EmployeeEmergencyContact {
            $lockedEmployee = Employee::query()
                ->whereKey($employee->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedContact = $lockedEmployee->emergencyContacts()
                ->whereKey($contact->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedContact->effective_to !== null) {
                throw new ConflictHttpException('This emergency contact is no longer active.');
            }

            if (array_key_exists('is_primary', $attributes)) {
                $attributes['is_primary'] = $this->toBoolean($attributes['is_primary']);
            }
            $this->assertPrimaryHasAlternateNumber(
                $attributes['is_primary'] ?? (bool) $lockedContact->is_primary,
                array_key_exists('alternate_phone_number', $attributes)
                    ? $attributes['alternate_phone_number']
                    : $lockedContact->alternate_phone_number,
            );
            if (($attributes['is_primary'] ?? false) === true) {
                $this->unsetExistingPrimary($lockedEmployee, $lockedContact->getKey());
            }

            $lockedContact->fill($attributes);
            $lockedContact->save();

            return $lockedContact;
        }, 3);
    }

    public function close(Employee $employee, EmployeeEmergencyContact $contact): void
    {
        DB::transaction(function () use ($employee, $contact): void {
            $lockedEmployee = Employee::query()
                ->whereKey($employee->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedContact = $lockedEmployee->emergencyContacts()
                ->whereKey($contact->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedContact->effective_to !== null) {
                throw new ConflictHttpException('This emergency contact is already closed.');
            }

            $endDate = now()->toDateString();
            $effectiveFrom = $lockedContact->effective_from?->toDateString();

            if ($effectiveFrom !== null && $endDate < $effectiveFrom) {
                $endDate = $effectiveFrom;
            }

            $lockedContact->effective_to = $endDate;
            $lockedContact->save();
        }, 3);
    }

    /**
     * The primary emergency contact must carry BOTH numbers (Yash,
     * 2026-12-21). Additional non-primary contacts may omit the alternate.
     */
    private function assertPrimaryHasAlternateNumber(bool $isPrimary, mixed $alternatePhoneNumber): void
    {
        if ($isPrimary && trim((string) ($alternatePhoneNumber ?? '')) === '') {
            throw ValidationException::withMessages([
                'alternate_phone_number' => 'Alternate phone number is required for the primary emergency contact.',
            ]);
        }
    }

    private function unsetExistingPrimary(Employee $employee, ?int $exceptContactId = null): void
    {
        $query = $employee->emergencyContacts()
            ->whereNull('effective_to')
            ->where('is_primary', true);

        if ($exceptContactId !== null) {
            $query->where('id', '!=', $exceptContactId);
        }

        foreach ($query->lockForUpdate()->get() as $existingPrimary) {
            $existingPrimary->is_primary = false;
            $existingPrimary->save();
        }
    }

    private function toBoolean(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
