<?php

namespace App\Http\Requests\Employees;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreProvisionedEmployeeRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'full_name' => is_string($this->input('full_name')) ? trim($this->input('full_name')) : $this->input('full_name'),
            'official_email' => is_string($this->input('official_email')) ? mb_strtolower(trim($this->input('official_email'))) : $this->input('official_email'),
            'mobile_number' => is_string($this->input('mobile_number')) ? trim($this->input('mobile_number')) : $this->input('mobile_number'),
            'employment_type' => is_string($this->input('employment_type')) ? trim($this->input('employment_type')) : $this->input('employment_type'),
        ]);
    }

    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor instanceof User && Gate::forUser($actor)->allows('provision', Employee::class);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $departmentId = $this->input('department_id');

        return [
            'full_name' => ['required', 'string', 'max:255'],
            'official_email' => ['required', 'string', 'email:rfc', 'max:254', Rule::unique('users', 'email')],
            'mobile_number' => ['required', 'string', 'max:32', 'regex:/^\+?[0-9][0-9 ()\-.]{6,30}$/'],
            'department_id' => [
                'required',
                'integer',
                'min:1',
                Rule::exists('departments', 'id')->where(fn ($query) => $query->where('status', 'active')->whereNull('deleted_at')),
            ],
            'designation_id' => [
                'required',
                'integer',
                'min:1',
                Rule::exists('designations', 'id')->where(
                    fn ($query) => $query
                        ->where('department_id', $departmentId)
                        ->where('status', 'active')
                        ->whereNull('deleted_at'),
                ),
            ],
            'office_id' => [
                'required',
                'nullable',
                'integer',
                'min:1',
                Rule::exists('offices', 'id')->where(fn ($query) => $query->where('status', 'active')->whereNull('deleted_at')),
            ],
            'reporting_manager_employee_id' => [
                'required',
                'integer',
                'min:1',
                Rule::exists('employees', 'id')->where(
                    fn ($query) => $query
                        ->where('status', 'active')
                        ->whereNull('archived_at')
                        ->whereNull('employment_ended_at'),
                ),
            ],
            'team_id' => [
                'sometimes',
                'nullable',
                'integer',
                'min:1',
                Rule::exists('teams', 'id')->where(
                    fn ($query) => $query
                        ->where('department_id', $departmentId)
                        ->where('status', 'active')
                        ->whereNull('deleted_at'),
                ),
            ],
            'joining_date' => ['required', 'date_format:Y-m-d'],
            'pre_onboarding_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:joining_date'],
            'employment_type' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z][A-Za-z0-9 _-]{0,31}$/'],
            'role' => ['sometimes', 'required', Rule::in(['Employee', 'HR', 'Manager'])],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $unexpectedFields = array_diff(array_keys($this->all()), array_keys($this->rules()));

            foreach ($unexpectedFields as $field) {
                $validator->errors()->add($field, 'This field is not allowed.');
            }
        });
    }
}
