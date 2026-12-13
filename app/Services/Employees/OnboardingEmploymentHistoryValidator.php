<?php

namespace App\Services\Employees;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OnboardingEmploymentHistoryValidator
{
    private const EMPLOYER_FIELDS = [
        'company_name',
        'company_address',
        'joined_on',
        'left_on',
        'designation',
        'department',
        'reporting_manager_name',
        'reporting_manager_email',
        'reporting_manager_phone',
        'last_drawn_annual_ctc',
        'last_drawn_monthly_ctc',
        'last_drawn_in_hand_salary',
        'experience_kind',
    ];

    public function validateCreate(array $input): array
    {
        return $this->validateEmployer($input, true);
    }

    public function validateUpdate(array $input): array
    {
        return $this->validateEmployer($input, false);
    }

    public function validateOrder(array $input): array
    {
        if (array_diff(array_keys($input), ['record_ids']) !== []) {
            throw ValidationException::withMessages(['record_ids' => 'Provide only the employer record IDs in the requested order.']);
        }

        return Validator::make($input, [
            'record_ids' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'record_ids.*' => ['required', 'integer', 'min:1', 'distinct:strict'],
        ])->validate();
    }

    private function validateEmployer(array $input, bool $create): array
    {
        $unknownFields = array_diff(array_keys($input), self::EMPLOYER_FIELDS);
        if ($unknownFields !== []) {
            throw ValidationException::withMessages(array_fill_keys($unknownFields, 'This employer field is not approved.'));
        }

        $rules = [
            'company_name' => [$create ? 'required' : 'sometimes', 'string', 'max:190'],
            'company_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'joined_on' => [$create ? 'required' : 'sometimes', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'],
            'left_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'],
            'experience_kind' => ['sometimes', 'nullable', Rule::in(['professional', 'internship'])],
            'designation' => ['sometimes', 'nullable', 'string', 'max:160'],
            'department' => ['sometimes', 'nullable', 'string', 'max:160'],
            'reporting_manager_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'reporting_manager_email' => ['sometimes', 'nullable', 'email:rfc', 'max:254'],
            'reporting_manager_phone' => ['sometimes', 'nullable', 'string', 'regex:/^\+?[0-9][0-9 ()-]{6,30}$/D'],
            'last_drawn_annual_ctc' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999.99'],
            'last_drawn_monthly_ctc' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999.99'],
            'last_drawn_in_hand_salary' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999.99'],
        ];
        $rules['joined_on'][] = 'before_or_equal:today';
        $rules['left_on'][] = 'before_or_equal:today';

        if (! $create && $input === []) {
            throw ValidationException::withMessages(['employment_history' => 'Provide at least one approved employer field.']);
        }

        return Validator::make($input, $rules)->after(function ($validator) use ($input): void {
            if (array_key_exists('left_on', $input) && array_key_exists('joined_on', $input)
                && $input['left_on'] !== null && $input['left_on'] < $input['joined_on']) {
                $validator->errors()->add('left_on', 'The last working date must be on or after the joining date.');
            }
        })->validate();
    }
}
