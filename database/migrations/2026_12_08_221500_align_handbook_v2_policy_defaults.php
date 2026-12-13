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

        // Chapter 2: Official Office Timing 9:00 AM - 6:00 PM, 10-min grace period, 45-min lunch break.
        $shiftExists = DB::table('shifts')
            ->where('code', 'GENERAL-09-18')
            ->where('version', 1)
            ->exists();

        if (! $shiftExists) {
            DB::table('shifts')->insert([
                'code' => 'GENERAL-09-18',
                'version' => 1,
                'name' => 'Standard Office Shift (9:00 AM - 6:00 PM)',
                'start_time' => '09:00:00',
                'end_time' => '18:00:00',
                'break_duration_minutes' => 45,
                'arrival_grace_minutes' => 10,
                'departure_grace_minutes' => 0,
                'status' => 'published',
                'published_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Active Attendance Rule Set reflecting Handbook Version 2.0 (effective 4 Dec 2026).
        $ruleSetExists = DB::table('attendance_rule_sets')
            ->where('status', 'active')
            ->exists();

        if (! $ruleSetExists) {
            DB::table('attendance_rule_sets')->insert([
                'code' => 'THE-WAY-WE-WORK-V2',
                'version' => 1,
                'name' => 'The Way We Work v2.0 Attendance Policy',
                'effective_from' => '2026-12-04',
                'effective_to' => null,
                'minimum_work_minutes' => 495,
                'grace_period_minutes' => 10,
                'maximum_location_accuracy_meters' => 500,
                'location_policy' => 'office_only',
                'require_location' => true,
                'rule_parameters' => json_encode([
                    'office_start' => '09:00',
                    'office_end' => '18:00',
                    'working_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'],
                    'grace_period_minutes' => 10,
                    'lunch_break_minutes' => 45,
                    'lunch_window' => '13:00-14:30',
                    'missing_punch_correction_hours' => 48,
                    'regularisation_working_days' => 3,
                    'probation_notice_working_days' => 7,
                    'confirmed_notice_calendar_days' => 30,
                ], JSON_THROW_ON_ERROR),
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Chapter 4: Leave application rules for the active STANDARD-LEAVE policy.
        $policyId = DB::table('leave_policies')
            ->where('status', 'active')
            ->orderByDesc('effective_from')
            ->value('id');

        if ($policyId !== null) {
            $settingKey = 'leave.policy.'.$policyId.'.application_rules';
            $hasSetting = DB::table('system_settings')->where('setting_key', $settingKey)->exists();

            if (! $hasSetting) {
                DB::table('system_settings')->insert([
                    'category' => 'leave',
                    'setting_key' => $settingKey,
                    'setting_value' => json_encode([
                        'advance_notice_days' => 0,
                        'advance_exempt_type_codes' => ['SL', 'BL'],
                        'exclude_weekly_offs' => true,
                        'exclude_holidays' => true,
                        'allow_unpaid' => true,
                        'sandwich_review' => true,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void {}
};
