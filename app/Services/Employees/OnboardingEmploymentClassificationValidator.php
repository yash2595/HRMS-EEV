<?php

namespace App\Services\Employees;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OnboardingEmploymentClassificationValidator
{
    private const EXPERIENCE_FIELDS = [
        'declared_experience_years',
        'declared_experience_months',
        'previous_employer_count',
    ];

    public function validate(array $input): array
    {
        $unknownFields = array_diff(array_keys($input), ['employment_category', ...self::EXPERIENCE_FIELDS]);
        if ($unknownFields !== []) {
            throw ValidationException::withMessages(array_fill_keys($unknownFields, 'This field is not allowed.'));
        }

        $category = $input['employment_category'] ?? null;
        $experienced = $category === 'experienced';
        if ($category === 'fresher') {
            $incompatibleFields = array_intersect(self::EXPERIENCE_FIELDS, array_keys($input));
            if ($incompatibleFields !== []) {
                throw ValidationException::withMessages(array_fill_keys(
                    $incompatibleFields,
                    'Fresher onboarding cannot include declared experience fields.'
                ));
            }
        }

        $validator = Validator::make($input, [
            'employment_category' => ['required', 'string', Rule::in(['fresher', 'experienced'])],
            'declared_experience_years' => [
                Rule::requiredIf($experienced), Rule::prohibitedIf(! $experienced), 'integer', 'min:0', 'max:100',
            ],
            'declared_experience_months' => [
                Rule::requiredIf($experienced), Rule::prohibitedIf(! $experienced), 'integer', 'min:0', 'max:11',
            ],
            'previous_employer_count' => [
                Rule::requiredIf($experienced), Rule::prohibitedIf(! $experienced), 'integer', 'min:1', 'max:100',
            ],
        ]);
        $validator->after(function ($validator) use ($input, $experienced): void {
            if ($experienced
                && isset($input['declared_experience_years'], $input['declared_experience_months'])
                && (int) $input['declared_experience_years'] === 0
                && (int) $input['declared_experience_months'] === 0) {
                $validator->errors()->add('declared_experience_months', 'Experienced employees must declare more than zero total experience.');
            }
        });

        return $validator->validate();
    }
}
