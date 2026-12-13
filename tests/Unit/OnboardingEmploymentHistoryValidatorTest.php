<?php

namespace Tests\Unit;

use App\Services\Employees\OnboardingEmploymentHistoryValidator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OnboardingEmploymentHistoryValidatorTest extends TestCase
{
    public function test_accepts_only_approved_previous_employer_fields(): void
    {
        $payload = [
            'company_name' => 'Synthetic Employer', 'company_address' => 'Synthetic address',
            'joined_on' => '2020-01-01', 'left_on' => '2022-01-01', 'designation' => 'Engineer',
            'department' => 'Synthetic department', 'reporting_manager_name' => 'Synthetic Manager',
            'reporting_manager_email' => 'manager@example.test', 'reporting_manager_phone' => '+91 9876543210',
            'last_drawn_annual_ctc' => '1200000.00', 'last_drawn_monthly_ctc' => '100000.00',
            'last_drawn_in_hand_salary' => '80000.00',
        ];

        $this->assertSame($payload, app(OnboardingEmploymentHistoryValidator::class)->validateCreate($payload));
    }

    public function test_rejects_unapproved_fields_invalid_money_and_inconsistent_dates(): void
    {
        $validator = app(OnboardingEmploymentHistoryValidator::class);
        foreach ([
            ['company_name' => 'Synthetic Employer', 'joined_on' => '2020-01-01', 'reason_for_leaving' => 'not approved'],
            ['company_name' => 'Synthetic Employer', 'joined_on' => '2020-01-01', 'last_drawn_monthly_ctc' => '-1'],
            ['company_name' => 'Synthetic Employer', 'joined_on' => '2022-01-01', 'left_on' => '2021-01-01'],
            ['company_name' => 'Synthetic Employer', 'joined_on' => '2020-01-01', 'reporting_manager_email' => 'invalid'],
        ] as $payload) {
            try {
                $validator->validateCreate($payload);
                $this->fail('Invalid or unapproved employer data was accepted.');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
    }

    public function test_order_requires_a_nonempty_unique_set_of_positive_integer_ids(): void
    {
        $validator = app(OnboardingEmploymentHistoryValidator::class);
        $this->assertSame(['record_ids' => [3, 1, 2]], $validator->validateOrder(['record_ids' => [3, 1, 2]]));

        foreach ([
            ['record_ids' => []], ['record_ids' => [1, 1]], ['record_ids' => [0]],
            ['record_ids' => ['first' => 1]], ['record_ids' => [1 => 1, 3 => 2]],
            ['record_ids' => [1], 'employee_id' => 42],
        ] as $payload) {
            try {
                $validator->validateOrder($payload);
                $this->fail('Invalid employer ordering was accepted.');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
    }
}
