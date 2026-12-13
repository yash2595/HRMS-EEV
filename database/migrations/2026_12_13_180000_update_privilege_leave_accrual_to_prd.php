<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * PRD §7.2: Privilege Leave accrues at 1.5 days per month (18 days per
     * year). The standard seed previously granted 1.25 days per month
     * (15 per year). Update the seeded policy rows so future accruals use
     * the PRD rate. Balances already accrued at the old rate are left
     * untouched — no retroactive restatement without an HR decision.
     */
    public function up(): void
    {
        $typeId = DB::table('leave_types')->where('code', 'EL')->value('id');

        if ($typeId === null) {
            return;
        }

        DB::table('leave_policy_leave_types')
            ->where('leave_type_id', $typeId)
            ->update([
                'annual_entitlement_days' => 18,
                'monthly_accrual_days' => 1.5,
                'updated_at' => now('UTC'),
            ]);

        DB::table('leave_types')
            ->where('id', $typeId)
            ->update([
                'description' => '18 days annual earned/privilege leave entitlement (1.5 days per month, PRD §7.2).',
                'updated_at' => now('UTC'),
            ]);
    }

    public function down(): void
    {
        $typeId = DB::table('leave_types')->where('code', 'EL')->value('id');

        if ($typeId === null) {
            return;
        }

        DB::table('leave_policy_leave_types')
            ->where('leave_type_id', $typeId)
            ->update([
                'annual_entitlement_days' => 15,
                'monthly_accrual_days' => 1.25,
                'updated_at' => now('UTC'),
            ]);

        DB::table('leave_types')
            ->where('id', $typeId)
            ->update([
                'description' => '15 days annual earned/privilege leave entitlement.',
                'updated_at' => now('UTC'),
            ]);
    }
};
