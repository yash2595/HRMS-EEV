<?php

namespace App\Http\Requests\Employees;

use App\Models\Employee;
use Illuminate\Validation\Validator;

class UpdateEmployeeEmploymentHistoryRequest extends StoreEmployeeEmploymentHistoryRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee
            && $this->user()?->can('viewEmploymentHistory', $employee) === true;
    }

    public function rules(): array
    {
        $rules = parent::rules();
        $rules['company_name'] = ['sometimes', 'required', 'string', 'max:190'];
        $rules['joined_on'] = ['sometimes', 'required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'];
        // The service checks the final date pair against the locked persisted record.
        $rules['left_on'] = ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'];

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);

        $validator->after(function (Validator $validator): void {
            if (array_intersect(array_keys($this->all()), array_keys($this->rules())) === []) {
                $validator->errors()->add('employment_history', 'At least one approved employment field must be provided.');
            }
        });
    }
}
