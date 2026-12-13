<?php

namespace App\Services\Projects;

use Illuminate\Validation\ValidationException;

final class FinancialDecimal
{
    public static function amount(mixed $value, bool $allowZero = false): string
    {
        if (! is_string($value) && ! is_int($value)) {
            throw ValidationException::withMessages(['amount' => 'Amounts must be decimal strings with at most two fractional digits.']);
        }

        $value = (string) $value;
        if (! preg_match('/^(?:0|[1-9]\d{0,13})(?:\.\d{1,2})?$/D', $value)) {
            throw ValidationException::withMessages(['amount' => 'Amount is outside the supported monetary precision.']);
        }

        $normalized = bcadd($value, '0', 2);
        if (! $allowZero && bccomp($normalized, '0', 2) <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be greater than zero.']);
        }

        return $normalized;
    }

    public static function add(string $left, string $right): string
    {
        return bcadd($left, $right, 2);
    }

    public static function subtract(string $left, string $right): string
    {
        return bcsub($left, $right, 2);
    }

    public static function multiply(string $left, string $right, int $scale = 8): string
    {
        return bcmul($left, $right, $scale);
    }

    public static function divide(string $left, string $right, int $scale = 8): string
    {
        if (bccomp($right, '0', max(2, $scale)) === 0) {
            throw ValidationException::withMessages(['calculation' => 'The configured financial denominator must be greater than zero.']);
        }

        return bcdiv($left, $right, $scale);
    }

    public static function round(string $value, int $scale): string
    {
        $raw = bcadd($value, '0', $scale + 1);
        $absolute = str_starts_with($raw, '-') ? substr($raw, 1) : $raw;
        $fraction = str_contains($absolute, '.') ? explode('.', $absolute, 2)[1] : '';
        $fraction = str_pad($fraction, $scale + 1, '0');
        $roundingDigit = $fraction[$scale] ?? '0';
        $truncated = bcadd($value, '0', $scale);
        if ($roundingDigit < '5') {
            return $truncated;
        }

        $unit = $scale === 0 ? '1' : '0.'.str_repeat('0', $scale - 1).'1';

        return str_starts_with($value, '-')
            ? bcsub($truncated, $unit, $scale)
            : bcadd($truncated, $unit, $scale);
    }

    public static function cents(string $amount): string
    {
        return bcmul($amount, '100', 0);
    }

    public static function fromCents(string $cents): string
    {
        return bcdiv($cents, '100', 2);
    }

    public static function percent(string $numerator, string $denominator): ?string
    {
        if (bccomp($denominator, '0', 2) === 0) {
            return null;
        }

        return self::round(bcmul(bcdiv($numerator, $denominator, 10), '100', 8), 4);
    }
}
