<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class OnboardingEmploymentClassificationService
{
    private const EXPERIENCE_FIELDS = [
        'declared_experience_years',
        'declared_experience_months',
        'previous_employer_count',
    ];

    public function __construct(
        private readonly OnboardingPersonalInformation $onboarding,
        private readonly OnboardingEmploymentClassificationValidator $inputValidator,
        private readonly OrganizationAudit $audit,
    ) {}

    public function show(User $actor): array
    {
        $employee = Employee::query()->where('user_id', $actor->getKey())->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);

        return $this->representation($employee);
    }

    public function update(User $actor, array $input): array
    {
        $data = $this->inputValidator->validate($input);
        $category = $data['employment_category'];

        return DB::transaction(function () use ($actor, $category, $data): array {
            $employee = Employee::query()->where('user_id', $actor->getKey())->lockForUpdate()->firstOrFail();
            $user = User::query()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
            abort_unless((string) $employee->user_id === (string) $user->getKey(), 404);
            $this->onboarding->assertEditable($user, $employee);

            $record = DB::table('employee_onboarding_records')
                ->where('employee_id', $employee->getKey())
                ->orderByDesc('submission_version')
                ->lockForUpdate()
                ->first();
            abort_if($record === null, 404);

            if ($record->submitted_at_utc !== null && $employee->employment_category !== $category) {
                throw ValidationException::withMessages([
                    'employment_category' => 'Employment category cannot change after onboarding has been submitted for review.',
                ]);
            }

            $attributes = ['employment_category' => $category];
            if ($category === 'fresher') {
                $attributes += array_fill_keys(self::EXPERIENCE_FIELDS, null);
            } else {
                foreach (self::EXPERIENCE_FIELDS as $field) {
                    $attributes[$field] = (int) $data[$field];
                }
            }

            $before = [];
            foreach (array_keys($attributes) as $field) {
                $before[$field] = $employee->getAttribute($field);
            }
            $employee->forceFill($attributes)->save();
            $changedFields = array_keys(array_filter(
                $attributes,
                static fn (mixed $value, string $field): bool => $before[$field] !== $value,
                ARRAY_FILTER_USE_BOTH,
            ));

            if ($changedFields !== []) {
                $this->audit->record(
                    $user,
                    'onboarding.employment_classification_updated',
                    'employee',
                    (int) $employee->getKey(),
                    ['employment_category' => $before['employment_category'] ?? null],
                    ['employment_category' => $category, 'fields' => $changedFields],
                );
            }

            return $this->representation($employee->refresh());
        }, 3);
    }

    public function validateForSubmission(User $actor): void
    {
        $employee = Employee::query()->where('user_id', $actor->getKey())->lockForUpdate()->firstOrFail();
        $this->onboarding->assertEditable($actor, $employee);
        $this->assertComplete($employee);
        $this->assertDeclaredEmployerCountMatchesRecords($employee);
        app(OnboardingEmploymentHistoryService::class)->assertReadyForSubmission($employee);
    }

    public function validateForProfileSubmission(User $actor): void
    {
        $employee = Employee::query()->where('user_id', $actor->getKey())->lockForUpdate()->firstOrFail();
        $this->onboarding->assertEditable($actor, $employee);
        $this->assertComplete($employee);
    }

    public function validateForReview(Employee $employee): void
    {
        $lockedEmployee = Employee::query()->whereKey($employee->getKey())->lockForUpdate()->firstOrFail();
        $this->assertComplete($lockedEmployee);
        $this->assertDeclaredEmployerCountMatchesRecords($lockedEmployee);
        app(OnboardingEmploymentHistoryService::class)->assertReadyForSubmission($lockedEmployee);
    }

    public function assertDeclaredEmployerCountMatchesRecords(Employee $employee): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Employer-count verification must run inside the onboarding transaction.');
        }

        $lockedEmployee = Employee::query()->whereKey($employee->getKey())->lockForUpdate()->firstOrFail();
        if ($lockedEmployee->employment_category !== 'experienced') {
            return;
        }

        $recordIds = $lockedEmployee->employmentHistory()->orderBy('id')->lockForUpdate()->pluck('id');
        if ($recordIds->count() !== (int) $lockedEmployee->previous_employer_count) {
            throw ValidationException::withMessages([
                'previous_employer_count' => 'The declared employer count must match the saved previous-employer records.',
            ]);
        }
    }

    private function assertComplete(Employee $employee): void
    {
        if (! in_array($employee->employment_category, ['fresher', 'experienced'], true)) {
            throw ValidationException::withMessages(['employment_category' => 'Choose Fresher or Experienced before continuing.']);
        }

        if ($employee->employment_category === 'fresher') {
            if (array_filter(array_map(
                static fn (string $field): mixed => $employee->getAttribute($field),
                self::EXPERIENCE_FIELDS,
            ), static fn (mixed $value): bool => $value !== null) !== []) {
                throw ValidationException::withMessages(['employment_category' => 'Fresher records cannot include declared experience totals.']);
            }

            $employmentHistoryIds = $employee->employmentHistory()->orderBy('id')->lockForUpdate()->pluck('id');
            $activeEmploymentEvidence = $employee->documents()
                ->where('document_type', 'employment_proof')
                ->whereIn('verification_status', ['pending', 'verified'])
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id');

            if ($employmentHistoryIds->isNotEmpty() || $activeEmploymentEvidence->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'employment_category' => 'Existing employer records or employment proof need review. Choose Experienced so the records are not skipped.',
                ]);
            }

            return;
        }

        $years = $employee->declared_experience_years;
        $months = $employee->declared_experience_months;
        $employers = $employee->previous_employer_count;
        if ($years === null || $months === null || $employers === null
            || (int) $years < 0 || (int) $years > 100
            || (int) $months < 0 || (int) $months > 11
            || ((int) $years === 0 && (int) $months === 0)
            || (int) $employers < 1 || (int) $employers > 100) {
            throw ValidationException::withMessages([
                'employment_category' => 'Experienced employees need valid non-zero experience and a previous-employer count.',
            ]);
        }
    }

    private function representation(Employee $employee): array
    {
        return [
            'employment_category' => $employee->employment_category,
            'declared_experience_years' => $employee->declared_experience_years,
            'declared_experience_months' => $employee->declared_experience_months,
            'previous_employer_count' => $employee->previous_employer_count,
            'employment_history_count' => $employee->employmentHistory()->count(),
        ];
    }
}
