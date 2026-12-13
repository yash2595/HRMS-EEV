<?php

namespace App\Services\Projects;

use App\Models\User;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FinanceSettingsService
{
    private const COST_BASIS_KEY = 'finance.monthly_cost_basis_hours';

    public function __construct(private readonly ProjectFinanceAuthorization $authorization) {}

    public function monthlyCostBasisHours(): int
    {
        $encoded = DB::table('system_settings')->where('setting_key', self::COST_BASIS_KEY)->value('setting_value');
        $value = is_string($encoded) ? json_decode($encoded, true) : null;
        if (! is_int($value) || $value < 1 || $value > 744) {
            throw ValidationException::withMessages(['monthly_cost_basis_hours' => 'An Admin must configure the monthly cost-basis hours before allocating employee cost.']);
        }

        return $value;
    }

    public function configureMonthlyCostBasis(User $actor, int $hours, string $reason, OrganizationAudit $audit): array
    {
        abort_unless($this->authorization->has($actor, 'finance.policy.manage'), 403);
        abort_unless($hours >= 1 && $hours <= 744, 422);
        abort_unless(mb_strlen(trim($reason)) >= 3 && mb_strlen(trim($reason)) <= 1000, 422);

        return DB::transaction(function () use ($actor, $hours, $reason, $audit): array {
            $row = DB::table('system_settings')->where('setting_key', self::COST_BASIS_KEY)->lockForUpdate()->first();
            $before = $row?->setting_value === null ? null : json_decode($row->setting_value, true);
            $now = CarbonImmutable::now('UTC');
            $values = ['category' => 'finance', 'setting_value' => json_encode($hours, JSON_THROW_ON_ERROR),
                'external_secret_reference' => null, 'description' => 'Configured monthly hours used for employee project-cost calculation.',
                'updated_by_user_id' => $actor->getKey(), 'updated_at' => $now];
            if ($row === null) {
                DB::table('system_settings')->insert($values + ['setting_key' => self::COST_BASIS_KEY, 'created_at' => $now]);
            } else {
                DB::table('system_settings')->where('id', $row->id)->update($values);
            }
            $audit->record($actor, 'finance.cost_basis.configured', 'system_setting', $row?->id,
                ['monthly_cost_basis_hours' => $before, 'reason' => trim($reason)], ['monthly_cost_basis_hours' => $hours]);

            return ['monthly_cost_basis_hours' => $hours];
        }, 3);
    }

    /** @return list<array<string, mixed>> */
    public function expenseCategories(): array
    {
        $configured = config('project_finance.fixed_expense_categories', []);
        if (is_array($configured) && $configured !== []) {
            $now = CarbonImmutable::now('UTC');
            foreach ($configured as $fixed) {
                DB::table('expense_categories')->insertOrIgnore([
                    'code' => $fixed['code'],
                    'name' => $fixed['name'],
                    'cost_class' => 'fixed',
                    'allocation_method' => $fixed['allocation_method'],
                    'approval_required' => true,
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        return DB::table('expense_categories')->where('status', 'active')->orderBy('cost_class')->orderBy('name')
            ->get(['id', 'code', 'name', 'cost_class', 'allocation_method', 'approval_required'])->map(fn (object $row): array => [
                'id' => (int) $row->id, 'code' => $row->code, 'name' => $row->name, 'cost_class' => $row->cost_class,
                'allocation_method' => $row->allocation_method, 'approval_required' => (bool) $row->approval_required,
            ])->all();
    }

    public function updateAllocationMethod(User $actor, int $categoryId, string $method, string $reason, OrganizationAudit $audit): array
    {
        abort_unless($this->authorization->has($actor, 'finance.policy.manage'), 403);
        $allowed = config('project_finance.allocation_methods', ['direct', 'equal', 'by_project_hours', 'by_headcount', 'by_revenue_share', 'manual']);
        abort_unless(in_array($method, $allowed, true), 422);
        abort_if(mb_strlen(trim($reason)) < 3 || mb_strlen(trim($reason)) > 1000, 422);

        return DB::transaction(function () use ($actor, $categoryId, $method, $reason, $audit): array {
            $category = DB::table('expense_categories')->where('id', $categoryId)->lockForUpdate()->firstOrFail();
            if ($category->cost_class === 'employee' && $method !== 'direct') {
                throw ValidationException::withMessages(['allocation_method' => 'Employee project costs are allocated from approved TCR entries.']);
            }
            DB::table('expense_categories')->where('id', $categoryId)->update(['allocation_method' => $method, 'updated_at' => CarbonImmutable::now('UTC')]);
            $audit->record($actor, 'finance.expense_category.allocation_method_updated', 'expense_category', $categoryId,
                ['allocation_method' => $category->allocation_method, 'reason' => trim($reason)], ['allocation_method' => $method]);

            return ['id' => $categoryId, 'allocation_method' => $method];
        }, 3);
    }
}
