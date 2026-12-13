<?php

namespace App\Http\Requests\Employees;

use App\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreEmployeeEmploymentHistoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee
            && $this->user()?->can('createEmploymentHistory', $employee) === true;
    }

    public function rules(): array
    {
        return [
            'company_name' => ['required', 'string', 'max:190'],
            'company_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'joined_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'],
            'left_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:joined_on', 'before_or_equal:9999-12-31'],
            'designation' => ['sometimes', 'nullable', 'string', 'max:160'],
            'department' => ['sometimes', 'nullable', 'string', 'max:160'],
            'reporting_manager_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'reporting_manager_email' => ['sometimes', 'nullable', 'string', 'email:rfc', 'max:254'],
            'reporting_manager_phone' => ['sometimes', 'nullable', 'string', 'max:32'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), array_keys($this->rules())) as $field) {
                $validator->errors()->add($field, 'This field is not allowed for self-service employment history.');
            }
        });
    }
}
