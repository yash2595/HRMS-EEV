<?php

namespace Tests\Unit;

use App\Services\Employees\OnboardingEmploymentClassificationValidator;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OnboardingEmploymentClassificationValidatorTest extends TestCase
{
    public static function validPayloads(): array
    {
        return [
            'fresher has no experience fields' => [['employment_category' => 'fresher']],
            'one month of experience is positive' => [[
                'employment_category' => 'experienced', 'declared_experience_years' => 0,
                'declared_experience_months' => 1, 'previous_employer_count' => 1,
            ]],
            'approved upper bounds' => [[
                'employment_category' => 'experienced', 'declared_experience_years' => 100,
                'declared_experience_months' => 11, 'previous_employer_count' => 100,
            ]],
        ];
    }

    public static function invalidPayloads(): array
    {
        return [
            'unknown category' => [['employment_category' => 'intern']],
            'experienced declaration incomplete' => [['employment_category' => 'experienced']],
            'zero total experience' => [[
                'employment_category' => 'experienced', 'declared_experience_years' => 0,
                'declared_experience_months' => 0, 'previous_employer_count' => 1,
            ]],
            'months exceed one year' => [[
                'employment_category' => 'experienced', 'declared_experience_years' => 1,
                'declared_experience_months' => 12, 'previous_employer_count' => 1,
            ]],
            'employer count is zero' => [[
                'employment_category' => 'experienced', 'declared_experience_years' => 1,
                'declared_experience_months' => 0, 'previous_employer_count' => 0,
            ]],
            'employer count exceeds limit' => [[
                'employment_category' => 'experienced', 'declared_experience_years' => 1,
                'declared_experience_months' => 0, 'previous_employer_count' => 101,
            ]],
            'fresher cannot submit experience fields' => [[
                'employment_category' => 'fresher', 'declared_experience_years' => 0,
            ]],
            'fresher cannot submit null experience fields' => [[
                'employment_category' => 'fresher', 'declared_experience_years' => null,
            ]],
            'unapproved field' => [['employment_category' => 'fresher', 'employment_type' => 'Experienced']],
        ];
    }

    #[DataProvider('validPayloads')]
    public function test_accepts_only_complete_valid_category_payloads(array $payload): void
    {
        $this->assertSame($payload, app(OnboardingEmploymentClassificationValidator::class)->validate($payload));
    }

    #[DataProvider('invalidPayloads')]
    public function test_rejects_invalid_or_incompatible_category_payloads(array $payload): void
    {
        try {
            app(OnboardingEmploymentClassificationValidator::class)->validate($payload);
            $this->fail('Invalid employment classification payload was accepted.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }
}
