<?php

namespace Tests\Unit;

use App\Services\Attendance\AttendanceReconciliationRuleEngine;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AttendanceReconciliationRuleEngineTest extends TestCase
{
    public function test_default_rules_cover_all_eight_binary_combinations(): void
    {
        $engine = new AttendanceReconciliationRuleEngine;
        $rules = $engine->validate($engine->defaults());

        self::assertCount(8, $rules);
        foreach ($rules as $rule) {
            self::assertSame($rule['result_status'], $engine->evaluate(
                $rule['biometric_status'], $rule['system_login_status'], $rule['tcr_status'], $rules));
        }
        self::assertSame('verified', $engine->evaluate('present', 'completed', 'submitted', $rules));
        self::assertSame('exception', $engine->evaluate('present', 'missing', 'submitted', $rules));
        self::assertSame('exception', $engine->evaluate('missing', 'completed', 'submitted', $rules));
        self::assertSame('tcr_pending', $engine->evaluate('present', 'completed', 'missing', $rules));
        self::assertSame('review_required', $engine->evaluate('missing', 'missing', 'missing', $rules));
        self::assertSame('review_required', $engine->evaluate('partial', 'completed', 'submitted', $rules));
    }

    public function test_incomplete_and_conflicting_rule_sets_are_rejected(): void
    {
        $engine = new AttendanceReconciliationRuleEngine;
        $rules = $engine->defaults();
        array_pop($rules);
        $this->expectException(ValidationException::class);
        $engine->validate($rules);
    }

    public function test_duplicate_source_combinations_are_rejected(): void
    {
        $engine = new AttendanceReconciliationRuleEngine;
        $rules = $engine->defaults();
        $rules[1] = $rules[0];
        $this->expectException(ValidationException::class);
        $engine->validate($rules);
    }
}
