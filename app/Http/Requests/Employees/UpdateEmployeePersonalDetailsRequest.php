<?php

namespace App\Http\Requests\Employees;

use App\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateEmployeePersonalDetailsRequest extends FormRequest
{
    private const WRITABLE_FIELDS = [
        'personal_email',
        'mobile_number',
        'alternate_number',
    ];

    public function authorize(): bool
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee
            && $this->user()?->can('updateProfile', $employee) === true;
    }

    public function rules(): array
    {
        return [
            'personal_email' => ['sometimes', 'nullable', 'string', 'email:rfc', 'max:254'],
            'mobile_number' => ['sometimes', 'nullable', 'string', 'max:32'],
            'alternate_number' => ['sometimes', 'nullable', 'string', 'max:32'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $inputFields = array_keys($this->getInputSource()->all());
            $allowedFields = array_keys($this->rules());

            foreach (array_diff($inputFields, $allowedFields) as $field) {
                $validator->errors()->add($field, 'This field is not allowed for self-service updates.');
            }

            if (array_intersect($inputFields, self::WRITABLE_FIELDS) === []) {
                $validator->errors()->add('profile', 'At least one approved profile field must be provided.');
            }
        });
    }
}
