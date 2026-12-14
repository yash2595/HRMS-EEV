<?php

namespace App\Services\Employees;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Admin company configuration (spec-compliance worker 2):
 *  - company_profiles CRUD (table existed with no route/UI)
 *  - incentive_rules config (table existed with no route/UI); rules are
 *    versioned per code, activating one retires the previous active
 *    version of the same code. No incentive formula is invented here —
 *    eligibility/calculation JSON is whatever Admin/HR approved.
 *  - probation period + location notice text via PolicySettings.
 *
 * Admin-only: same gate as the rest of Admin configuration
 * (AdminConfigurationService::assertAccess).
 */
class CompanyConfigService
{
    public function __construct(
        private readonly AdminConfigurationService $configuration,
        private readonly PolicySettings $policies,
        private readonly OrganizationAudit $audit,
    ) {}

    // -- Company profiles -------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function companyProfiles(User $actor): array
    {
        $this->configuration->assertAccess($actor);

        return DB::table('company_profiles')->orderBy('code')->limit(100)->get()
            ->map(fn (object $row): array => $this->companyProfileRow($row))->all();
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function createCompanyProfile(User $actor, array $data): array
    {
        $this->configuration->assertAccess($actor);

        return DB::transaction(function () use ($actor, $data): array {
            if (DB::table('company_profiles')->where('code', $data['code'])->exists()) {
                throw new ConflictHttpException('A company profile with that code already exists.');
            }
            $id = DB::table('company_profiles')->insertGetId($this->companyProfileValues($data) + [
                'code' => $data['code'], 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'company.profile.created', 'company_profile', $id, null,
                ['code' => $data['code'], 'status' => $data['status'] ?? 'active']);

            return $this->companyProfile($id);
        }, 3);
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function updateCompanyProfile(User $actor, int $id, array $data): array
    {
        $this->configuration->assertAccess($actor);

        return DB::transaction(function () use ($actor, $id, $data): array {
            $row = DB::table('company_profiles')->where('id', $id)->lockForUpdate()->first();
            abort_if($row === null, 404);
            $values = $this->companyProfileValues($data, partial: true);
            if ($values === []) {
                throw ValidationException::withMessages(['company_profile' => 'Provide at least one field to update.']);
            }
            DB::table('company_profiles')->where('id', $id)->update($values + ['updated_at' => now('UTC')]);
            $this->audit->record($actor, 'company.profile.updated', 'company_profile', $id,
                ['code' => $row->code], ['fields' => array_keys($values)]);

            return $this->companyProfile($id);
        }, 3);
    }

    // -- Incentive rules ----------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function incentiveRules(User $actor): array
    {
        $this->configuration->assertAccess($actor);

        return DB::table('incentive_rules')->orderBy('code')->orderByDesc('version')->limit(200)->get()
            ->map(fn (object $row): array => $this->incentiveRuleRow($row))->all();
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function createIncentiveRule(User $actor, array $data): array
    {
        $this->configuration->assertAccess($actor);

        return DB::transaction(function () use ($actor, $data): array {
            $version = (int) DB::table('incentive_rules')->where('code', $data['code'])->max('version') + 1;
            $status = $data['status'] ?? 'draft';
            if ($status === 'active') {
                DB::table('incentive_rules')->where('code', $data['code'])->where('status', 'active')
                    ->update(['status' => 'retired', 'updated_at' => now('UTC')]);
            }
            $id = DB::table('incentive_rules')->insertGetId([
                'code' => $data['code'], 'version' => $version, 'name' => trim($data['name']),
                'effective_from' => $data['effective_from'], 'effective_to' => $data['effective_to'] ?? null,
                'eligibility_and_calculation_rules' => json_encode($data['eligibility_and_calculation_rules'], JSON_THROW_ON_ERROR),
                'status' => $status,
                'approved_by_user_id' => $status === 'active' ? $actor->id : null,
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'incentive.rule.created', 'incentive_rule', $id, null,
                ['code' => $data['code'], 'version' => $version, 'status' => $status]);

            return $this->incentiveRule($id);
        }, 3);
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function updateIncentiveRule(User $actor, int $id, array $data): array
    {
        $this->configuration->assertAccess($actor);

        return DB::transaction(function () use ($actor, $id, $data): array {
            $row = DB::table('incentive_rules')->where('id', $id)->lockForUpdate()->first();
            abort_if($row === null, 404);
            $values = [];
            foreach (['name', 'effective_from', 'effective_to', 'status'] as $field) {
                if (array_key_exists($field, $data)) {
                    $values[$field] = $field === 'name' ? trim((string) $data[$field]) : $data[$field];
                }
            }
            if (array_key_exists('eligibility_and_calculation_rules', $data)) {
                $values['eligibility_and_calculation_rules'] = json_encode($data['eligibility_and_calculation_rules'], JSON_THROW_ON_ERROR);
            }
            if ($values === []) {
                throw ValidationException::withMessages(['incentive_rule' => 'Provide at least one field to update.']);
            }
            $from = $values['effective_from'] ?? $row->effective_from;
            $to = array_key_exists('effective_to', $values) ? $values['effective_to'] : $row->effective_to;
            if ($to !== null && $to < $from) {
                throw ValidationException::withMessages(['effective_to' => 'Effective-to cannot be before effective-from.']);
            }
            if (($values['status'] ?? null) === 'active' && $row->status !== 'active') {
                DB::table('incentive_rules')->where('code', $row->code)->where('status', 'active')->where('id', '!=', $id)
                    ->update(['status' => 'retired', 'updated_at' => now('UTC')]);
                $values['approved_by_user_id'] = $actor->id;
            }
            DB::table('incentive_rules')->where('id', $id)->update($values + ['updated_at' => now('UTC')]);
            $this->audit->record($actor, 'incentive.rule.updated', 'incentive_rule', $id,
                ['code' => $row->code, 'version' => (int) $row->version, 'status' => $row->status],
                ['fields' => array_keys($values), 'status' => $values['status'] ?? $row->status]);

            return $this->incentiveRule($id);
        }, 3);
    }

    // -- Probation + location notice policy values --------------------------

    /** @return array<string, mixed> */
    public function policyValues(User $actor): array
    {
        $this->configuration->assertAccess($actor);

        return [
            'probation_period_days' => $this->policies->employmentProbationPeriodDays(),
            'probation_period_days_configured' => $this->policies->storedValue('employment.probation_period_days') !== null,
            'location_notice_text' => $this->policies->locationNoticeText(),
            'location_notice_text_configured' => $this->policies->storedValue('location.notice_text') !== null,
            'location_notice_version' => app(LocationNoticeService::class)->noticeVersion(),
        ];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function updatePolicyValues(User $actor, array $data): array
    {
        $this->configuration->assertAccess($actor);
        $reason = trim((string) ($data['reason'] ?? ''));
        if (array_key_exists('probation_period_days', $data)) {
            $this->policies->configure($actor, 'employment.probation_period_days',
                $data['probation_period_days'], $reason, $this->audit);
        }
        if (array_key_exists('location_notice_text', $data)) {
            $this->policies->configure($actor, 'location.notice_text',
                $data['location_notice_text'], $reason, $this->audit);
        }

        return $this->policyValues($actor);
    }

    // -- Row helpers ----------------------------------------------------------

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function companyProfileValues(array $data, bool $partial = false): array
    {
        $values = [];
        foreach (['legal_name', 'display_name', 'registration_number', 'support_email', 'support_phone',
            'address', 'business_timezone', 'default_currency', 'status'] as $field) {
            if ($partial && ! array_key_exists($field, $data)) {
                continue;
            }
            $value = $data[$field] ?? null;
            if (is_string($value)) {
                $value = trim($value);
                $value = $value === '' && $field !== 'legal_name' ? null : $value;
            }
            if ($field === 'default_currency' && is_string($value)) {
                $value = strtoupper($value);
            }
            $values[$field] = $value;
        }
        if (! $partial) {
            $values['business_timezone'] ??= 'Asia/Kolkata';
            $values['default_currency'] ??= 'INR';
            $values['status'] ??= 'active';
        }

        return $values;
    }

    /** @return array<string, mixed> */
    private function companyProfile(int $id): array
    {
        $row = DB::table('company_profiles')->where('id', $id)->first();
        abort_if($row === null, 404);

        return $this->companyProfileRow($row);
    }

    /** @return array<string, mixed> */
    private function companyProfileRow(object $row): array
    {
        return [
            'id' => (int) $row->id, 'code' => $row->code, 'legal_name' => $row->legal_name,
            'display_name' => $row->display_name, 'registration_number' => $row->registration_number,
            'support_email' => $row->support_email, 'support_phone' => $row->support_phone,
            'address' => $row->address, 'business_timezone' => $row->business_timezone,
            'default_currency' => $row->default_currency, 'status' => $row->status,
            'updated_at_utc' => $row->updated_at,
        ];
    }

    /** @return array<string, mixed> */
    private function incentiveRule(int $id): array
    {
        $row = DB::table('incentive_rules')->where('id', $id)->first();
        abort_if($row === null, 404);

        return $this->incentiveRuleRow($row);
    }

    /** @return array<string, mixed> */
    private function incentiveRuleRow(object $row): array
    {
        return [
            'id' => (int) $row->id, 'code' => $row->code, 'version' => (int) $row->version,
            'name' => $row->name, 'effective_from' => $row->effective_from, 'effective_to' => $row->effective_to,
            'eligibility_and_calculation_rules' => json_decode((string) $row->eligibility_and_calculation_rules, true),
            'status' => $row->status, 'approved_by_user_id' => $row->approved_by_user_id === null ? null : (int) $row->approved_by_user_id,
            'updated_at_utc' => $row->updated_at,
        ];
    }
}
