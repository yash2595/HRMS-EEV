<?php

namespace App\Services\Attendance;

use Illuminate\Validation\ValidationException;

/** Pure rule validation and matching for daily attendance reconciliation. */
class AttendanceReconciliationRuleEngine
{
    private const RESULTS = ['verified', 'exception', 'tcr_pending', 'review_required'];

    /** @return list<array{biometric_status:string,system_login_status:string,tcr_status:string,result_status:string}> */
    public function defaults(): array
    {
        $rules = [];
        foreach (['present', 'missing'] as $biometric) {
            foreach (['completed', 'missing'] as $system) {
                foreach (['submitted', 'missing'] as $tcr) {
                    $result = match ([$biometric, $system, $tcr]) {
                        ['present', 'completed', 'submitted'] => 'verified',
                        ['present', 'missing', 'submitted'], ['missing', 'completed', 'submitted'] => 'exception',
                        ['present', 'completed', 'missing'] => 'tcr_pending',
                        default => 'review_required',
                    };
                    $rules[] = [
                        'biometric_status' => $biometric,
                        'system_login_status' => $system,
                        'tcr_status' => $tcr,
                        'result_status' => $result,
                    ];
                }
            }
        }

        return $rules;
    }

    /** @param array<mixed> $rules
     *  @return list<array{biometric_status:string,system_login_status:string,tcr_status:string,result_status:string}>
     */
    public function validate(array $rules): array
    {
        $expected = [];
        foreach (['present', 'missing'] as $biometric) {
            foreach (['completed', 'missing'] as $system) {
                foreach (['submitted', 'missing'] as $tcr) {
                    $expected[] = $this->key($biometric, $system, $tcr);
                }
            }
        }

        $normalized = [];
        foreach ($rules as $rule) {
            if (! is_array($rule)
                || ! in_array($rule['biometric_status'] ?? null, ['present', 'missing'], true)
                || ! in_array($rule['system_login_status'] ?? null, ['completed', 'missing'], true)
                || ! in_array($rule['tcr_status'] ?? null, ['submitted', 'missing'], true)
                || ! in_array($rule['result_status'] ?? null, self::RESULTS, true)) {
                throw ValidationException::withMessages(['rules' => 'Each rule must use supported source statuses and a valid result.']);
            }

            $key = $this->key($rule['biometric_status'], $rule['system_login_status'], $rule['tcr_status']);
            if (isset($normalized[$key])) {
                throw ValidationException::withMessages(['rules' => 'The rule set contains duplicate or conflicting source combinations.']);
            }

            $normalized[$key] = [
                'biometric_status' => $rule['biometric_status'],
                'system_login_status' => $rule['system_login_status'],
                'tcr_status' => $rule['tcr_status'],
                'result_status' => $rule['result_status'],
            ];
        }

        if (count($normalized) !== 8 || array_diff($expected, array_keys($normalized)) !== []) {
            throw ValidationException::withMessages(['rules' => 'The rule set must define all eight present/missing source combinations.']);
        }

        return array_values($normalized);
    }

    /** @param list<array<string, string>> $rules */
    public function evaluate(string $biometric, string $systemLogin, string $tcr, array $rules): string
    {
        if (! in_array($biometric, ['present', 'missing'], true)
            || ! in_array($systemLogin, ['completed', 'missing'], true)
            || ! in_array($tcr, ['submitted', 'missing'], true)) {
            return 'review_required';
        }

        foreach ($rules as $rule) {
            if ($rule['biometric_status'] === $biometric
                && $rule['system_login_status'] === $systemLogin
                && $rule['tcr_status'] === $tcr) {
                return $rule['result_status'];
            }
        }

        return 'review_required';
    }

    private function key(string $biometric, string $system, string $tcr): string
    {
        return implode('|', [$biometric, $system, $tcr]);
    }
}
