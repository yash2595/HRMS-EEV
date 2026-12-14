<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Presence/dashboard read indexes (2026-12-14 production sweep):
 * - desktop_activity_intervals(attendance_day_id, activity_state):
 *   today active/idle aggregation joins attendance_days by work_date
 *   and groups by activity_state.
 * - attendance_policy_decisions(desktop_activity_interval_id,
 *   evaluated_at_utc, id): the "latest decision per interval"
 *   correlated subquery orders by evaluated_at_utc DESC, id DESC.
 *
 * Duplicate-index drops are intentionally NOT done here: which of a
 * duplicate pair is safe to drop depends on the live schema state, so
 * that stays a reviewed manual step rather than a blind migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('desktop_activity_intervals')
            && ! Schema::hasIndex('desktop_activity_intervals', 'desktop_activity_day_state_index')) {
            Schema::table('desktop_activity_intervals', function (Blueprint $table): void {
                $table->index(['attendance_day_id', 'activity_state'], 'desktop_activity_day_state_index');
            });
        }

        if (Schema::hasTable('attendance_policy_decisions')
            && Schema::hasColumn('attendance_policy_decisions', 'desktop_activity_interval_id')
            && ! Schema::hasIndex('attendance_policy_decisions', 'attendance_policy_interval_latest_index')) {
            Schema::table('attendance_policy_decisions', function (Blueprint $table): void {
                $table->index(
                    ['desktop_activity_interval_id', 'evaluated_at_utc', 'id'],
                    'attendance_policy_interval_latest_index',
                );
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('desktop_activity_intervals')
            && Schema::hasIndex('desktop_activity_intervals', 'desktop_activity_day_state_index')) {
            Schema::table('desktop_activity_intervals', function (Blueprint $table): void {
                $table->dropIndex('desktop_activity_day_state_index');
            });
        }

        if (Schema::hasTable('attendance_policy_decisions')
            && Schema::hasIndex('attendance_policy_decisions', 'attendance_policy_interval_latest_index')) {
            Schema::table('attendance_policy_decisions', function (Blueprint $table): void {
                $table->dropIndex('attendance_policy_interval_latest_index');
            });
        }
    }
};
