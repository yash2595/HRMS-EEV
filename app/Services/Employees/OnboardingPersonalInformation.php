<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OnboardingPersonalInformation
{
    public function __construct(private readonly OrganizationAudit $audit) {}

    public function assertEditable(User $actor, Employee $employee): void
    {
        Gate::forUser($actor)->authorize('updateProfile', $employee);
        $query = DB::table('employee_onboarding_records')->where('employee_id', $employee->id)
            ->orderByDesc('submission_version');
        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }
        $record = $query->first();
        abort_unless($record && in_array($record->status, ['draft', 'in_progress', 'correction_required'], true), 403);
    }

    public function show(User $actor): array
    {
        $employee = $actor->employee()->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);
        $details = $employee->personalDetails;
        $photo = $employee->documents()->where('document_type', 'passport_photo')
            ->where('verification_status', '!=', 'rejected')->latest('id')->first();

        return [
            'full_name' => $actor->name,
            'father_name' => $details?->father_name, 'mother_name' => $details?->mother_name,
            'date_of_birth' => $details?->date_of_birth?->toDateString(), 'gender' => $details?->gender,
            'personal_email' => $details?->personal_email, 'mobile_number' => $details?->mobile_number,
            'alternate_number' => $details?->alternate_number, 'photo_document_id' => $photo?->id,
        ];
    }

    public function update(User $actor, array $input): array
    {
        $rules = [
            'full_name' => ['sometimes', 'required', 'string', 'max:160'],
            'father_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'mother_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'date_of_birth' => ['sometimes', 'required', 'date_format:Y-m-d', 'before:today'],
            'gender' => ['sometimes', 'required', 'string', Rule::in(['male', 'female', 'other', 'prefer_not_to_say'])],
            'personal_email' => ['sometimes', 'nullable', 'email:rfc', 'max:254'],
            'mobile_number' => ['sometimes', 'required', 'string', 'regex:/^\+?[0-9][0-9 ()-]{6,30}$/D'],
            'alternate_number' => ['sometimes', 'nullable', 'string', 'regex:/^\+?[0-9][0-9 ()-]{6,30}$/D'],
        ];
        if ($input === [] || array_diff(array_keys($input), array_keys($rules)) !== []) {
            throw ValidationException::withMessages(['profile' => 'Provide only approved personal information fields.']);
        }
        // Personal alternate number is optional (Yash, 2026-12-21): a blank
        // field saves as null; a provided value still gets format validation.
        if (array_key_exists('alternate_number', $input) && is_string($input['alternate_number']) && trim($input['alternate_number']) === '') {
            $input['alternate_number'] = null;
        }
        $data = Validator::make($input, $rules)->validate();

        $result = DB::transaction(function () use ($actor, $data): array {
            $employee = Employee::query()->where('user_id', $actor->id)->lockForUpdate()->firstOrFail();
            $user = User::query()->lockForUpdate()->findOrFail($actor->id);
            $this->assertEditable($user, $employee);
            if (array_key_exists('full_name', $data)) {
                $user->name = $data['full_name'];
                $user->save();
            }
            $attributes = array_diff_key($data, ['full_name' => true]);
            if ($attributes !== []) {
                $employee->personalDetails()->updateOrCreate([], $attributes);
            }
            $this->audit->record($user, 'onboarding.personal_information_updated', 'employee', $employee->id, null, [
                'fields' => array_keys($data),
            ]);

            return $this->show($user);
        });

        // Master Drive details snapshot, new versioned file (Admin-only,
        // append-only, queued). No-op while disabled/unchanged.
        $updatedEmployee = Employee::query()->where('user_id', $actor->id)->first();
        if ($updatedEmployee !== null) {
            app(\App\Services\Drive\EmployeeDriveSyncService::class)
                ->queueSnapshot($updatedEmployee, $actor);
        }

        return $result;
    }
}
