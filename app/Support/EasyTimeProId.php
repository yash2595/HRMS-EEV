<?php

namespace App\Support;

/**
 * Yash's rule (2026-12-17): the easy TimePro (ZKTeco) employee ID IS
 * the HRMS Employee ID — one ID in both systems, captured mandatory at
 * invitation time, so attendance import can never mismatch. It is
 * stored in employees.employee_number (unique) and auto-mapped as the
 * biometric external identifier. Existing employees keep their current
 * ID until an Admin changes it (audited).
 */
final class EasyTimeProId
{
    /** 1-32 chars, starts alphanumeric, then letters/digits/dot/underscore/hyphen. No spaces. */
    public const PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,31}\z/';

    public const DUPLICATE_MESSAGE = 'This easy TimePro ID is already assigned to another employee. Enter a different ID — one ID can belong to only one employee.';

    public const FORMAT_MESSAGE = 'Enter the easy TimePro ID exactly as in easy TimePro (letters, numbers, dot, underscore or hyphen, no spaces, up to 32 characters). This becomes the HRMS Employee ID.';

    /** @return list<string> */
    public static function rules(): array
    {
        return ['required', 'string', 'max:32', 'regex:'.self::PATTERN];
    }

    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    /** Case-insensitive identity: "abc-1" and "ABC-1" are the same ID. */
    public static function identityKey(string $value): string
    {
        return mb_strtolower(trim($value));
    }
}
