<?php

namespace App\Http\Requests\Employees;

use App\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateEmployeeEmergencyContactRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee
            && $this->user()?->can('viewEmergencyContacts', $employee) === true;
    }

    public function rules(): array
    {
        return [
            'contact_name' => ['sometimes', 'required', 'string', 'max:160'],
            'relationship' => ['sometimes', 'required', 'string', 'max:80'],
            'phone_number' => ['sometimes', 'required', 'string', 'max:32'],
            'alternate_phone_number' => ['sometimes', 'nullable', 'string', 'max:32'],
            'is_primary' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $inputFields = array_keys($this->getInputSource()->all());
            $allowedFields = array_keys($this->rules());

            foreach (array_diff($inputFields, $allowedFields) as $field) {
                $validator->errors()->add($field, 'This field is not allowed for self-service emergency contacts.');
            }

            if (array_intersect($inputFields, array_keys($this->rules())) === []) {
                $validator->errors()->add('emergency_contact', 'At least one approved contact field must be provided.');
            }
        });
    }
}
