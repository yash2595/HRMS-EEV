<?php

namespace App\Http\Requests\Employees;

use App\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateEmployeeEducationRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee
            && $this->user()?->can('viewEducationRecords', $employee) === true;
    }

    public function rules(): array
    {
        return [
            'qualification' => ['sometimes', 'required', 'string', 'max:160'],
            'course' => ['sometimes', 'nullable', 'string', 'max:160'],
            'institution' => ['sometimes', 'required', 'string', 'max:190'],
            'board_or_university' => ['sometimes', 'nullable', 'string', 'max:190'],
            'passing_year' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:65535'],
            'score_type' => ['sometimes', 'nullable', 'string', 'in:percentage,cgpa,other'],
            'score_value' => ['sometimes', 'nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:9999.999'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $inputFields = array_keys($this->getInputSource()->all());
            $allowedFields = array_keys($this->rules());

            foreach (array_diff($inputFields, $allowedFields) as $field) {
                $validator->errors()->add($field, 'This field is not allowed for self-service education records.');
            }

            if (array_intersect($inputFields, $allowedFields) === []) {
                $validator->errors()->add('education_record', 'At least one approved academic field must be provided.');
            }

            $this->validateScorePair($validator, $inputFields);
        });
    }

    private function validateScorePair(Validator $validator, array $inputFields): void
    {
        $hasType = in_array('score_type', $inputFields, true);
        $hasValue = in_array('score_value', $inputFields, true);

        if ($hasType !== $hasValue) {
            $validator->errors()->add('score_value', 'Score type and score value must be provided together.');

            return;
        }

        $scoreType = $this->input('score_type');
        $scoreValue = $this->input('score_value');

        if ($hasType && (($scoreType === null) !== ($scoreValue === null))) {
            $validator->errors()->add('score_value', 'Score type and score value must both be set or both be empty.');
        }

        if ($scoreType === 'percentage' && is_numeric($scoreValue) && (float) $scoreValue > 100) {
            $validator->errors()->add('score_value', 'Percentage cannot exceed 100.');
        }
    }
}
