<?php

namespace Tests\Unit;

use App\Services\Projects\EmployeeProjectCostingService;
use App\Services\Projects\FinancialDecimal;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProjectFinanceCalculationTest extends TestCase
{
    public function test_money_arithmetic_keeps_decimal_precision_and_rounds_half_up(): void
    {
        self::assertSame('33.3333', FinancialDecimal::round(FinancialDecimal::divide('100.00', '3', 8), 4));
        self::assertSame('1.2346', FinancialDecimal::round('1.23455', 4));
        self::assertSame('79.17', EmployeeProjectCostingService::calculateCost('9000.00', 180, 95)['allocated_cost']);
        self::assertSame('0.01', EmployeeProjectCostingService::calculateCost('1.00', 60, 30)['allocated_cost']);
        self::assertSame('33.3333', EmployeeProjectCostingService::calculateCost('6000.00', 180, 60)['hourly_cost_rate']);
        self::assertSame(['hourly_cost_rate' => '843.7500', 'allocated_cost' => '1054.69'], EmployeeProjectCostingService::calculateCost('135000.00', 160, 75));
    }

    public function test_profit_margin_is_defined_for_negative_profit_and_zero_revenue(): void
    {
        self::assertSame('-20.0000', FinancialDecimal::percent('-20.00', '100.00'));
        self::assertNull(FinancialDecimal::percent('0.00', '0.00'));
    }

    #[DataProvider('invalidMoneyValues')]
    public function test_invalid_or_floating_point_money_values_are_rejected(mixed $amount): void
    {
        $this->expectException(ValidationException::class);
        FinancialDecimal::amount($amount, true);
    }

    public static function invalidMoneyValues(): array
    {
        return [
            'binary float' => [0.1],
            'negative amount' => ['-1.00'],
            'too many decimal digits' => ['1.001'],
            'precision overflow' => ['100000000000000.00'],
            'empty amount' => [''],
        ];
    }

    public function test_cost_calculation_rejects_invalid_cost_basis_and_duration(): void
    {
        try {
            EmployeeProjectCostingService::calculateCost('1000.00', 0, 60);
            self::fail('A zero cost basis must be rejected.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('approved_minutes', $exception->errors());
        }

        $this->expectException(ValidationException::class);
        EmployeeProjectCostingService::calculateCost('1000.00', 160, 0);
    }
}
