<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\EmployeeEmploymentHistory;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class OnboardingEmploymentHistoryService
{
    public function __construct(
        private readonly OnboardingPersonalInformation $onboarding,
        private readonly OnboardingEmploymentHistoryValidator $validator,
        private readonly EmployeeEmploymentHistoryService $history,
        private readonly OrganizationAudit $audit,
        private readonly EmploymentExperienceCalculator $calculator,
    ) {}

    /** @return array{employee: Employee, records: Collection<int, EmployeeEmploymentHistory>} */
    public function show(User $actor): array
    {
        $employee = Employee::query()->where('user_id', $actor->getKey())->firstOrFail();
        Gate::forUser($actor)->authorize('viewEmploymentHistory', $employee);

        $records = $this->orderedRecords($employee->getKey());
        $onboarding = DB::table('employee_onboarding_records')->where('employee_id', $employee->getKey())
            ->orderByDesc('submission_version')->first();

        return ['employee' => $employee, 'records' => $records,
            'experience' => $this->experience($employee, $records, $onboarding)];
    }

    public function create(User $actor, array $input): EmployeeEmploymentHistory
    {
        $data = $this->validator->validateCreate($input);

        return DB::transaction(function () use ($actor, $data): EmployeeEmploymentHistory {
            [$employee, $user] = $this->lockOwner($actor);
            $this->assertExperienced($employee);
            Gate::forUser($user)->authorize('createEmploymentHistory', $employee);
            $records = $this->lockedRecords($employee);
            $limit = (int) $employee->previous_employer_count;
            if ($records->count() >= $limit) {
                throw ValidationException::withMessages([
                    'employment_history' => 'The declared number of previous employers has already been reached.',
                ]);
            }

            $record = $this->history->createForOnboarding($employee, $data);
            $this->reindex($employee, $records->push($record));
            $this->audit->record($user, 'onboarding.employment_history_created', 'employment_history', $record->id, null, [
                'employee_id' => $employee->id, 'fields' => array_keys($data),
            ]);

            return $record->refresh();
        }, 3);
    }

    public function update(User $actor, int $id, array $input): EmployeeEmploymentHistory
    {
        $data = $this->validator->validateUpdate($input);

        return DB::transaction(function () use ($actor, $id, $data): EmployeeEmploymentHistory {
            [$employee, $user] = $this->lockOwner($actor);
            $this->assertExperienced($employee);
            $record = $employee->employmentHistory()->whereKey($id)->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('updateEmploymentHistory', [$employee, $record]);
            $updated = $this->history->updateForOnboarding($employee, $record, $data);
            $this->audit->record($user, 'onboarding.employment_history_updated', 'employment_history', $updated->id, null, [
                'employee_id' => $employee->id, 'fields' => array_keys($data),
            ]);

            return $updated;
        }, 3);
    }

    public function delete(User $actor, int $id): void
    {
        try {
            DB::transaction(function () use ($actor, $id): void {
                [$employee, $user] = $this->lockOwner($actor);
                $this->assertExperienced($employee);
                $record = $employee->employmentHistory()->whereKey($id)->lockForUpdate()->firstOrFail();
                Gate::forUser($user)->authorize('updateEmploymentHistory', [$employee, $record]);
                $this->assertStillDraft($employee);

                $onboarding = $this->onboardingRecord($employee);
                if ((int) $onboarding->latest_employment_history_id === $id) {
                    DB::table('employee_onboarding_records')->where('id', $onboarding->id)->update([
                        'latest_employment_history_id' => null, 'employment_history_confirmed_hash' => null,
                        'updated_at' => now('UTC'),
                    ]);
                    $this->audit->record($user, 'onboarding.latest_employer_confirmation_cleared', 'employee_onboarding_record',
                        (int) $onboarding->id, ['employment_history_id' => $id], null);
                }
                $record->delete();
                $this->reindex($employee, $this->lockedRecords($employee));
                $this->audit->record($user, 'onboarding.employment_history_deleted', 'employment_history', $id, [
                    'employee_id' => $employee->id,
                ], null);
            }, 3);
        } catch (QueryException $exception) {
            if (in_array((int) ($exception->errorInfo[1] ?? 0), [1451, 1452], true)) {
                throw new ConflictHttpException('This employer record is linked to other onboarding data and cannot be removed.');
            }
            throw $exception;
        }
    }

    public function confirmLatest(User $actor, array $input): array
    {
        if (array_diff(array_keys($input), ['record_id', 'snapshot_hash']) !== []) {
            throw ValidationException::withMessages(['confirmation' => 'Provide only the employer ID and current snapshot hash.']);
        }
        $data = Validator::make($input, [
            'record_id' => ['required', 'integer', 'min:1'],
            'snapshot_hash' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],
        ])->validate();

        return DB::transaction(function () use ($actor, $data): array {
            [$employee, $user] = $this->lockOwner($actor);
            $this->assertExperienced($employee);
            $onboarding = $this->onboardingRecord($employee);
            $records = $this->lockedRecords($employee);
            $record = $records->first(fn (EmployeeEmploymentHistory $row): bool => (int) $row->id === (int) $data['record_id']);
            abort_if($record === null, 404);
            Gate::forUser($user)->authorize('updateEmploymentHistory', [$employee, $record]);
            $experience = $this->experience($employee, $records, $onboarding);
            if (! hash_equals($experience['snapshot_hash'], $data['snapshot_hash'])) {
                throw new ConflictHttpException('Employment history has changed. Reload it before confirming the latest employer.');
            }
            $this->assertCompleteTimeline($employee, $records, $experience);
            if (! in_array((int) $record->id, $experience['latest_employer_candidates'], true)) {
                throw ValidationException::withMessages(['record_id' => 'Choose a latest-employer candidate based on the validated last working dates.']);
            }
            if ($experience['confirmation']['status'] !== 'current'
                || (int) $onboarding->latest_employment_history_id !== (int) $record->id) {
                DB::table('employee_onboarding_records')->where('id', $onboarding->id)->update([
                    'latest_employment_history_id' => $record->id,
                    'employment_history_confirmed_hash' => $experience['snapshot_hash'], 'updated_at' => now('UTC'),
                ]);
                $this->audit->record($user, 'onboarding.latest_employer_confirmed', 'employee_onboarding_record',
                    (int) $onboarding->id, null, [
                        'employee_id' => $employee->id, 'employment_history_id' => $record->id,
                        'snapshot_hash' => $experience['snapshot_hash'], 'convention' => EmploymentExperienceCalculator::CONVENTION,
                    ]);
            }

            return $this->experience($employee, $records, $this->onboardingRecord($employee));
        }, 3);
    }

    public function assertReadyForSubmission(Employee $employee): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Employment readiness must be checked within the onboarding transaction.');
        }
        $employee = Employee::query()->whereKey($employee->getKey())->lockForUpdate()->firstOrFail();
        if ($employee->employment_category !== 'experienced') {
            return;
        }
        $onboarding = $this->onboardingRecord($employee);
        $records = $this->lockedRecords($employee);
        $experience = $this->experience($employee, $records, $onboarding);
        $this->assertCompleteTimeline($employee, $records, $experience);
        if ($experience['confirmation']['status'] !== 'current') {
            $candidates = $experience['latest_employer_candidates'] ?? [];
            $latestId = $candidates !== [] ? (int) $candidates[count($candidates) - 1] : null;
            if ($latestId === null) {
                throw ValidationException::withMessages([
                    'latest_employment_history_id' => 'Confirm the latest employer against the current employment history before continuing.',
                ]);
            }
            DB::table('employee_onboarding_records')->where('id', $onboarding->id)->update([
                'latest_employment_history_id' => $latestId,
                'employment_history_confirmed_hash' => $experience['snapshot_hash'],
                'updated_at' => now('UTC'),
            ]);
        }
    }

    private function assertCompleteTimeline(Employee $employee, Collection $records, array $experience): void
    {
        if ($records->count() !== (int) $employee->previous_employer_count) {
            throw ValidationException::withMessages(['previous_employer_count' => 'The declared employer count must match the saved records.']);
        }
        if (! $experience['is_complete'] || $records->isEmpty()) {
            throw ValidationException::withMessages([
                'employment_history' => 'Complete valid joining/last-working dates and classify each saved stint before continuing.',
            ]);
        }
    }

    private function onboardingRecord(Employee $employee): object
    {
        $query = DB::table('employee_onboarding_records')->where('employee_id', $employee->getKey())
            ->orderByDesc('submission_version');
        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }
        $record = $query->first();
        abort_if($record === null, 404);

        return $record;
    }

    private function experience(Employee $employee, Collection $records, ?object $onboarding): array
    {
        if ($records->count() > 100) {
            throw ValidationException::withMessages(['employment_history' => 'Employment history exceeds the supported 100-stint onboarding limit and needs review.']);
        }
        $timeline = $records->sortBy('id')->map(static fn (EmployeeEmploymentHistory $record): array => [
            'id' => (int) $record->id, 'joined_on' => $record->getRawOriginal('joined_on'),
            'left_on' => $record->getRawOriginal('left_on'), 'experience_kind' => $record->experience_kind,
        ])->values()->all();
        $result = $this->calculator->analyze($timeline, now(config('app.timezone'))->toDateString());
        $declaredMonths = $employee->declared_experience_years === null || $employee->declared_experience_months === null
            ? null : (int) $employee->declared_experience_years * 12 + (int) $employee->declared_experience_months;
        $hash = hash('sha256', json_encode([
            'convention' => EmploymentExperienceCalculator::CONVENTION, 'latest_scope' => 'all_saved_stints',
            'employee_id' => (int) $employee->id, 'onboarding_id' => $onboarding?->id,
            'submission_version' => $onboarding?->submission_version, 'category' => $employee->employment_category,
            'declared_months' => $declaredMonths, 'declared_count' => $employee->previous_employer_count,
            'timeline' => $timeline,
            'employer_names' => $records->sortBy('id')->pluck('company_name')->values()->all(),
        ], JSON_THROW_ON_ERROR));
        $confirmedId = $onboarding?->latest_employment_history_id;
        $confirmedHash = $onboarding?->employment_history_confirmed_hash;
        $confirmation = $employee->employment_category !== 'experienced' ? 'not_required' : 'missing';
        if ($confirmedId !== null && is_string($confirmedHash)) {
            $confirmation = hash_equals($hash, $confirmedHash) && $result['is_complete']
                && $records->count() === (int) $employee->previous_employer_count
                && in_array((int) $confirmedId, $result['latest_employer_candidates'], true) ? 'current' : 'stale';
        }
        $difference = $declaredMonths === null || ! $result['is_complete']
            ? null : $declaredMonths - $result['professional']['whole_months'];

        return $result + [
            'declared' => ['years' => $employee->declared_experience_years, 'months' => $employee->declared_experience_months,
                'whole_months' => $declaredMonths],
            'discrepancy' => [
                'status' => $difference === null ? 'not_comparable' : ($difference === 0 ? 'matches_whole_months' : 'review_required'),
                'declared_minus_calculated_months' => $difference,
                'calculated_remainder_days' => $result['professional']['remainder_days'],
            ],
            'internship_recognition' => 'separate_total_no_automatic_professional_credit',
            'snapshot_hash' => $hash,
            'confirmation' => ['status' => $confirmation, 'latest_employment_history_id' => $confirmedId === null ? null : (int) $confirmedId],
        ];
    }

    /** @return Collection<int, EmployeeEmploymentHistory> */
    public function reorder(User $actor, array $input): Collection
    {
        $data = $this->validator->validateOrder($input);

        return DB::transaction(function () use ($actor, $data): Collection {
            [$employee, $user] = $this->lockOwner($actor);
            $this->assertExperienced($employee);
            $this->assertStillDraft($employee);
            $records = $this->lockedRecords($employee);
            $requestedIds = array_map('intval', $data['record_ids']);
            $currentIds = $records->modelKeys();
            $sortedRequestedIds = $requestedIds;
            sort($sortedRequestedIds);
            sort($currentIds);
            if ($sortedRequestedIds !== $currentIds) {
                throw ValidationException::withMessages([
                    'record_ids' => 'Include each of your employer record IDs exactly once, with no missing or foreign records.',
                ]);
            }

            $this->reindexIds($employee, $requestedIds);
            $this->audit->record($user, 'onboarding.employment_history_reordered', 'employee', $employee->id, null, [
                'record_ids' => $requestedIds,
            ]);

            return $this->orderedRecords($employee->getKey());
        }, 3);
    }

    /** @return array{0: Employee, 1: User} */
    private function lockOwner(User $actor): array
    {
        $employee = Employee::query()->where('user_id', $actor->getKey())->lockForUpdate()->firstOrFail();
        $user = User::query()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
        Gate::forUser($user)->authorize('updateProfile', $employee);
        $this->onboarding->assertEditable($user, $employee);

        return [$employee, $user];
    }

    private function assertExperienced(Employee $employee): void
    {
        if ($employee->employment_category !== 'experienced'
            || $employee->previous_employer_count === null
            || (int) $employee->previous_employer_count < 1) {
            throw ValidationException::withMessages([
                'employment_category' => 'Choose Experienced and set the previous-employer count before editing employer records.',
            ]);
        }
    }

    private function assertStillDraft(Employee $employee): void
    {
        $records = DB::table('employee_onboarding_records')
            ->where('employee_id', $employee->getKey())
            ->orderBy('submission_version')
            ->lockForUpdate()
            ->get(['submitted_at_utc']);

        abort_if($records->isEmpty(), 404);
        if ($records->contains(fn (object $record): bool => $record->submitted_at_utc !== null)) {
            throw ValidationException::withMessages([
                'employment_history' => 'Employer records cannot be removed or reordered after onboarding is submitted.',
            ]);
        }
    }

    /** @return Collection<int, EmployeeEmploymentHistory> */
    private function lockedRecords(Employee $employee): Collection
    {
        return $employee->employmentHistory()
            ->orderByRaw('onboarding_sort_order IS NULL')
            ->orderBy('onboarding_sort_order')
            ->orderBy('joined_on')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /** @param Collection<int, EmployeeEmploymentHistory> $records */
    private function reindex(Employee $employee, Collection $records): void
    {
        $this->reindexIds($employee, $records->modelKeys());
    }

    /** @param list<int> $recordIds */
    private function reindexIds(Employee $employee, array $recordIds): void
    {
        // Clear first to avoid transient collisions in the employee/order unique key.
        $employee->employmentHistory()->update(['onboarding_sort_order' => null]);
        foreach ($recordIds as $index => $recordId) {
            $updated = $employee->employmentHistory()->whereKey($recordId)->update([
                'onboarding_sort_order' => $index + 1,
                'updated_at' => now(),
            ]);
            if ($updated !== 1) {
                throw new \LogicException('A locked employer row disappeared while assigning its order.');
            }
        }
    }

    /** @return Collection<int, EmployeeEmploymentHistory> */
    private function orderedRecords(int|string $employeeId): Collection
    {
        return EmployeeEmploymentHistory::query()->where('employee_id', $employeeId)
            ->orderByRaw('onboarding_sort_order IS NULL')
            ->orderBy('onboarding_sort_order')
            ->orderBy('joined_on')
            ->orderBy('id')
            ->get();
    }
}
