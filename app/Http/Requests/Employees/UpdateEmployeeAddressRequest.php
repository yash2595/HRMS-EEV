<?php

namespace App\Http\Requests\Employees;

use App\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateEmployeeAddressRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee
            && $this->user()?->can('viewAddresses', $employee) === true;
    }

    public function rules(): array
    {
        return [
            'address_type' => ['sometimes', 'required', 'string', 'in:current,permanent'],
            'line_1' => ['sometimes', 'required', 'string', 'max:190'],
            'line_2' => ['sometimes', 'nullable', 'string', 'max:190'],
            'locality' => ['sometimes', 'nullable', 'string', 'max:120'],
            'city' => ['sometimes', 'required', 'string', 'max:120'],
            'district' => ['sometimes', 'nullable', 'string', 'max:120'],
            'state' => ['sometimes', 'required', 'string', 'max:120'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'max:24'],
            'country_code' => ['sometimes', 'string', 'size:2', 'regex:/^[A-Z]{2}$/'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $inputFields = array_keys($this->getInputSource()->all());
            $allowedFields = array_keys($this->rules());

            foreach (array_diff($inputFields, $allowedFields) as $field) {
                $validator->errors()->add($field, 'This field is not allowed for self-service address updates.');
            }

            if (array_intersect($inputFields, array_keys($this->rules())) === []) {
                $validator->errors()->add('address', 'At least one approved address field must be provided.');
            }
        });
    }
}
