<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\EmployeeEmploymentHistory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class EmployeeEmploymentHistoryService
{
    private const WRITABLE_FIELDS = [
        'company_name',
        'company_address',
        'joined_on',
        'left_on',
        'designation',
        'department',
        'reporting_manager_name',
        'reporting_manager_email',
        'reporting_manager_phone',
    ];

    private const ONBOARDING_COMPENSATION_FIELDS = [
        'last_drawn_annual_ctc',
        'last_drawn_monthly_ctc',
        'last_drawn_in_hand_salary',
    ];

    public function create(Employee $employee, array $attributes): EmployeeEmploymentHistory
    {
        return $this->persistCreate($employee, $attributes, false);
    }

    public function createForOnboarding(Employee $employee, array $attributes): EmployeeEmploymentHistory
    {
        return $this->persistCreate($employee, $attributes, true);
    }

    private function persistCreate(Employee $employee, array $attributes, bool $onboardingFlow): EmployeeEmploymentHistory
    {
        $fields = $this->writableFields($onboardingFlow);

        return DB::transaction(function () use ($employee, $attributes, $onboardingFlow, $fields): EmployeeEmploymentHistory {
            $lockedEmployee = $this->lockActiveEmployee($employee);
            $this->assertHistoryMutationAllowed($lockedEmployee, $onboardingFlow);
            $record = $lockedEmployee->employmentHistory()->make(Arr::only($attributes, $fields));
            $record->currency = 'INR';
            $this->validateDateRange($record);
            $record->save();

            return $record;
        }, 3);
    }

    public function update(
        Employee $employee,
        EmployeeEmploymentHistory $record,
        array $attributes,
    ): EmployeeEmploymentHistory {
        return $this->persistUpdate($employee, $record, $attributes, false);
    }

    public function updateForOnboarding(
        Employee $employee,
        EmployeeEmploymentHistory $record,
        array $attributes,
    ): EmployeeEmploymentHistory {
        return $this->persistUpdate($employee, $record, $attributes, true);
    }

    private function persistUpdate(
        Employee $employee,
        EmployeeEmploymentHistory $record,
        array $attributes,
        bool $onboardingFlow,
    ): EmployeeEmploymentHistory {
        $fields = $this->writableFields($onboardingFlow);

        return DB::transaction(function () use ($employee, $record, $attributes, $onboardingFlow, $fields): EmployeeEmploymentHistory {
            $lockedEmployee = $this->lockActiveEmployee($employee);
            $this->assertHistoryMutationAllowed($lockedEmployee, $onboardingFlow);
            $lockedRecord = $lockedEmployee->employmentHistory()
                ->whereKey($record->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $lockedRecord->fill(Arr::only($attributes, $fields));
            if ($onboardingFlow && $lockedRecord->isDirty(['company_name', 'joined_on', 'left_on', 'experience_kind'])
                && $lockedRecord->documents()->where('verification_status', 'verified')->exists()) {
                throw new ConflictHttpException('Verified employer evidence requires an authorized correction workflow before changing employer identity or dates.');
            }
            $this->validateDateRange($lockedRecord);
            $lockedRecord->save();

            return $lockedRecord;
        }, 3);
    }

    private function lockActiveEmployee(Employee $employee): Employee
    {
        $lockedEmployee = Employee::query()->whereKey($employee->getKey())->lockForUpdate()->firstOrFail();

        if ($lockedEmployee->status !== 'active' || $lockedEmployee->archived_at !== null) {
            throw new ConflictHttpException('Employment history can no longer be changed for this employee.');
        }

        return $lockedEmployee;
    }

    private function validateDateRange(EmployeeEmploymentHistory $record): void
    {
        if ($record->left_on !== null && $record->left_on->lessThan($record->joined_on)) {
            throw ValidationException::withMessages([
                'left_on' => 'The last working date must be on or after the joining date.',
            ]);
        }
    }

    private function assertHistoryMutationAllowed(Employee $employee, bool $onboardingFlow): void
    {
        if ($employee->employment_category === 'fresher'
            || ($onboardingFlow && $employee->employment_category !== 'experienced')) {
            throw ValidationException::withMessages([
                'employment_category' => 'Select Experienced before adding or changing previous-employer records.',
            ]);
        }

        if (! $onboardingFlow && $employee->employment_category !== null) {
            throw ValidationException::withMessages([
                'employment_history' => 'Use the owner-only onboarding employer form to change classified employment history.',
            ]);
        }
    }

    /** @return list<string> */
    private function writableFields(bool $onboardingFlow): array
    {
        return $onboardingFlow
            ? array_merge(self::WRITABLE_FIELDS, self::ONBOARDING_COMPENSATION_FIELDS, ['experience_kind'])
            : self::WRITABLE_FIELDS;
    }
}
