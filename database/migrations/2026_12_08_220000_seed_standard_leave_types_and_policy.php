<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $now = now('UTC');
        $types = [
            [
                'code' => 'CL',
                'name' => 'Casual Leave (CL)',
                'description' => '6 days annual casual leave entitlement.',
                'is_paid' => true,
                'annual_entitlement_days' => 6,
                'monthly_accrual_days' => 0.5,
                'maximum_carry_forward_days' => 0,
            ],
            [
                'code' => 'SL',
                'name' => 'Sick Leave (SL)',
                'description' => '6 days annual sick leave entitlement.',
                'is_paid' => true,
                'annual_entitlement_days' => 6,
                'monthly_accrual_days' => 0.5,
                'maximum_carry_forward_days' => 0,
            ],
            [
                'code' => 'EL',
                'name' => 'Earned/Privilege Leave (EL/PL)',
                'description' => '18 days annual earned/privilege leave entitlement (1.5 days per month, PRD §7.2).',
                'is_paid' => true,
                'annual_entitlement_days' => 18,
                'monthly_accrual_days' => 1.5,
                'maximum_carry_forward_days' => 15,
            ],
            [
                'code' => 'ML',
                'name' => 'Maternity Leave',
                'description' => 'Maternity leave as per statutory Maternity Benefit entitlement.',
                'is_paid' => true,
                'annual_entitlement_days' => 182,
                'monthly_accrual_days' => 0,
                'maximum_carry_forward_days' => 0,
            ],
            [
                'code' => 'PL',
                'name' => 'Paternity Leave',
                'description' => '10 days paternity leave entitlement.',
                'is_paid' => true,
                'annual_entitlement_days' => 10,
                'monthly_accrual_days' => 0,
                'maximum_carry_forward_days' => 0,
            ],
            [
                'code' => 'BL',
                'name' => 'Bereavement Leave',
                'description' => '3 days bereavement leave entitlement.',
                'is_paid' => true,
                'annual_entitlement_days' => 3,
                'monthly_accrual_days' => 0,
                'maximum_carry_forward_days' => 0,
            ],
            [
                'code' => 'LWP',
                'name' => 'Leave Without Pay (LWP)',
                'description' => 'Unpaid leave subject to management approval.',
                'is_paid' => false,
                'annual_entitlement_days' => 0,
                'monthly_accrual_days' => 0,
                'maximum_carry_forward_days' => 0,
            ],
        ];

        $policyId = DB::table('leave_policies')
            ->where('status', 'active')
            ->orderByDesc('effective_from')
            ->value('id');

        if ($policyId === null) {
            $policyId = DB::table('leave_policies')->insertGetId([
                'code' => 'STANDARD-LEAVE',
                'version' => 1,
                'name' => 'Standard Company Leave Policy',
                'effective_from' => '2026-01-01',
                'effective_to' => null,
                'status' => 'active',
                'approved_at_utc' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach ($types as $item) {
            $typeId = DB::table('leave_types')
                ->where('code', $item['code'])
                ->orWhere('name', $item['name'])
                ->value('id');

            if ($typeId === null) {
                $typeId = DB::table('leave_types')->insertGetId([
                    'code' => $item['code'],
                    'name' => $item['name'],
                    'description' => $item['description'],
                    'is_paid' => $item['is_paid'],
                    'requires_supporting_document' => false,
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $exists = DB::table('leave_policy_leave_types')
                ->where('leave_policy_id', $policyId)
                ->where('leave_type_id', $typeId)
                ->exists();

            if (! $exists) {
                DB::table('leave_policy_leave_types')->insert([
                    'leave_policy_id' => $policyId,
                    'leave_type_id' => $typeId,
                    'minimum_service_months' => 0,
                    'annual_entitlement_days' => $item['annual_entitlement_days'],
                    'monthly_accrual_days' => $item['monthly_accrual_days'],
                    'maximum_carry_forward_days' => $item['maximum_carry_forward_days'],
                    'allow_half_day' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void {}
};
