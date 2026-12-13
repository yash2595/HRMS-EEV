<?php

namespace App\Services\Employees;

use App\Http\Requests\Employees\StoreEmployeeEducationRecordRequest;
use App\Http\Requests\Employees\UpdateEmployeeEducationRecordRequest;
use App\Models\Employee;
use App\Models\EmployeeEducationRecord;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OnboardingEducationService
{
    private const EXTRA = ['specialization', 'qualification_status', 'score_max'];

    private const DOCUMENTS = [
        'certificate_document_id' => 'education_certificate',
        'marksheet_document_id' => 'education_marksheet',
    ];

    public function __construct(
        private readonly EmployeeEducationRecordService $records,
        private readonly OnboardingPersonalInformation $onboarding,
        private readonly OrganizationAudit $audit,
    ) {}

    private function rules(bool $create): array
    {
        $rules = $create ? (new StoreEmployeeEducationRecordRequest)->rules() : (new UpdateEmployeeEducationRecordRequest)->rules();

        return array_replace($rules, [
            'passing_year' => ['sometimes', 'nullable', 'integer', 'min:1900', 'max:'.now()->year],
            'score_type' => ['sometimes', 'nullable', Rule::in(['percentage', 'cgpa'])],
            'specialization' => ['sometimes', 'nullable', 'string', 'max:160'],
            'qualification_status' => ['sometimes', 'nullable', Rule::in(config('education.statuses'))],
            'score_max' => ['sometimes', 'nullable', 'numeric', 'decimal:0,3', 'min:0.001', 'max:9999.999'],
            'certificate_document_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'marksheet_document_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
    }

    private function snapshot(EmployeeEducationRecord $record): array
    {
        $result = [];
        foreach (array_keys($this->rules(true)) as $field) {
            $result[$field] = $record->getAttribute($field);
        }

        return $result;
    }

    private function validateCombined(array $merged, array $input): array
    {
        $errors = [];
        $status = $merged['qualification_status'] ?? null;
        $year = $merged['passing_year'] ?? null;
        if ($status === 'completed' && $year === null) {
            $errors['passing_year'] = 'A completed qualification needs its passing year.';
        }
        if (in_array($status, ['pursuing', 'discontinued'], true) && $year !== null) {
            $errors['passing_year'] = 'Only completed qualifications can have a passing year.';
        }
        $hasType = array_key_exists('score_type', $input);
        $hasValue = array_key_exists('score_value', $input);
        if ($hasType !== $hasValue) {
            $errors['score_value'] = 'Provide score type and value together.';
        }
        $type = $merged['score_type'] ?? null;
        $value = $merged['score_value'] ?? null;
        $max = $merged['score_max'] ?? null;
        if ($hasType && $type === null && $value === null && ! array_key_exists('score_max', $input)) {
            $max = null;
            $merged['score_max'] = null;
        }
        if (($type === null) !== ($value === null)) {
            $errors['score_value'] = 'Score type and value must both be present or both be empty.';
        }
        if ($type === null && $max !== null) {
            $errors['score_max'] = 'A grading maximum requires a score.';
        } elseif ($type === 'percentage') {
            if ($value === null || ! is_numeric($value) || (float) $value < 0 || (float) $value > 100) {
                $errors['score_value'] = 'Percentage must be between zero and 100.';
            }
            if (array_key_exists('score_max', $input) && $max !== null && (float) $max !== 100.0) {
                $errors['score_max'] = 'Percentage uses a maximum of 100.';
            }
            if (array_intersect(array_keys($input), ['score_type', 'score_value', 'score_max']) !== []) {
                $merged['score_max'] = 100;
            }
        } elseif ($type === 'cgpa') {
            if (! is_numeric($max) || ! in_array((float) $max, array_map('floatval', config('education.cgpa_scales')), true)) {
                $errors['score_max'] = 'Choose an approved CGPA scale: 4 or 10.';
            } elseif ($value === null || ! is_numeric($value) || (float) $value < 0 || (float) $value > (float) $max) {
                $errors['score_value'] = 'CGPA must be between zero and its selected maximum.';
            }
        } elseif ($type !== null) {
            $errors['score_type'] = 'Choose percentage or CGPA.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $merged;
    }

    private function validateDocument(User $actor, Employee $employee, string $field, int $id): void
    {
        $document = $employee->documents()->whereKey($id)->lockForUpdate()->first();
        if (! $document || $document->document_type !== self::DOCUMENTS[$field]
            || ! in_array($document->verification_status, ['pending', 'verified'], true)) {
            throw ValidationException::withMessages([$field => 'Choose an available matching document belonging to this employee.']);
        }
        app(EmployeeDocumentService::class)->assertAvailableForLink($actor, $employee, $document);
    }

    public function save(User $actor, array $input, ?int $id = null): EmployeeEducationRecord
    {
        $rules = $this->rules($id === null);
        if ($input === [] || array_diff(array_keys($input), array_keys($rules)) !== []) {
            throw ValidationException::withMessages(['education_record' => 'Provide only approved education fields.']);
        }
        $data = Validator::make($input, $rules)->validate();

        return DB::transaction(function () use ($actor, $data, $id): EmployeeEducationRecord {
            $employee = Employee::query()->where('user_id', $actor->id)->lockForUpdate()->firstOrFail();
            $user = User::query()->lockForUpdate()->findOrFail($actor->id);
            $this->onboarding->assertEditable($user, $employee);
            $existing = $id === null ? new EmployeeEducationRecord : $employee->educationRecords()->whereKey($id)->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize($id === null ? 'createEducationRecord' : 'updateEducationRecord', $id === null ? $employee : [$employee, $existing]);
            $merged = $this->validateCombined(array_replace($this->snapshot($existing), $data), $data);
            $attributes = array_diff_key($data, array_flip(array_merge(self::EXTRA, array_keys(self::DOCUMENTS))));
            $record = $id === null ? $this->records->create($employee, $attributes) : $this->records->update($employee, $existing, $attributes);
            $record->forceFill(array_intersect_key($merged, array_flip(self::EXTRA)));
            if ($record->isDirty(self::EXTRA)) {
                $record->certificate_document_id = null;
                $record->marksheet_document_id = null;
            }
            foreach (self::DOCUMENTS as $field => $type) {
                if (array_key_exists($field, $data)) {
                    if ($data[$field] !== null) {
                        $this->validateDocument($user, $employee, $field, (int) $data[$field]);
                    }
                    $record->setAttribute($field, $data[$field]);
                }
            }
            $record->save();
            $this->audit->record($user, 'onboarding.education_saved', 'education_record', $record->id, null, [
                'employee_id' => $employee->id, 'fields' => array_keys($data),
                'certificate_document_id' => $record->certificate_document_id,
                'marksheet_document_id' => $record->marksheet_document_id,
            ]);

            return $record;
        }, 3);
    }

    public function validateForSubmission(User $actor, int $id): array
    {
        return DB::transaction(function () use ($actor, $id): array {
            $employee = Employee::query()->where('user_id', $actor->id)->lockForUpdate()->firstOrFail();
            $user = User::query()->lockForUpdate()->findOrFail($actor->id);
            $this->onboarding->assertEditable($user, $employee);
            $record = $employee->educationRecords()->whereKey($id)->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('viewEducationRecords', $employee);
            $this->assertCompleteRecord($user, $employee, $record);
            $this->audit->record($user, 'onboarding.education_validated', 'education_record', $record->id, null, ['employee_id' => $employee->id]);

            return ['record_id' => $record->id, 'ready_for_submission' => true];
        }, 3);
    }

    private function assertCompleteRecord(User $actor, Employee $employee, EmployeeEducationRecord $record): void
    {
        $snapshot = $this->snapshot($record);
        Validator::make($snapshot, $this->rules(true))->validate();
        $this->validateCombined($snapshot, []);
        foreach (['qualification', 'course', 'institution', 'board_or_university', 'score_type', 'score_value'] as $field) {
            $value = $record->getAttribute($field);
            if ($value === null || trim((string) $value) === '') {
                throw ValidationException::withMessages([$field => 'Complete this required education field before submission.']);
            }
        }
        if ($record->qualification_status === null || $record->verification_status === 'rejected') {
            throw ValidationException::withMessages(['education_record' => 'Complete the qualification status and correct any rejected record first.']);
        }
        if ($record->qualification_status === 'completed' && $record->passing_year === null) {
            throw ValidationException::withMessages(['passing_year' => 'A completed qualification needs its passing year.']);
        }
        if ($record->score_type === 'cgpa' && $record->score_max === null) {
            throw ValidationException::withMessages(['score_max' => 'Choose the maximum CGPA scale.']);
        }
        $requireEvidence = (bool) config('employee-documents.require_education_evidence', false);
        foreach (EducationEvidenceRequirements::fields($record) as $field) {
            if ($record->getAttribute($field) === null) {
                if ($requireEvidence) {
                    throw ValidationException::withMessages([$field => 'Attach the required evidence before submission.']);
                }

                continue;
            }
            $this->validateDocument($actor, $employee, $field, (int) $record->getAttribute($field));
        }
    }

    public function validateForReview(User $reviewer, Employee $employee): void
    {
        // Internal final-review operation. No new cross-employee profile mutation API.
        Gate::forUser($reviewer)->authorize('provision', Employee::class);
        abort_unless(in_array(app(WorkspaceContext::class)->activeRoleName($reviewer), ['HR', 'Admin'], true), 403);
        abort_if((int) $employee->user_id === (int) $reviewer->id, 403);
        $locked = Employee::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();
        foreach ($locked->educationRecords()->lockForUpdate()->get() as $record) {
            // Document policy separately requires the current HR/Admin workspace's
            // explicit cross-employee download permission before checking each blob.
            $this->assertCompleteRecord($reviewer, $locked, $record);
        }
    }
}
