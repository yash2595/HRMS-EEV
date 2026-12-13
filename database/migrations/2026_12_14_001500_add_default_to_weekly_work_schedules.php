<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Mark one published weekly schedule as the common shift. Employees
     * without an explicit assignment resolve this schedule instead of
     * hitting NO_SHIFT_ASSIGNED; Admin can move the flag to another
     * published schedule later.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('weekly_work_schedules', 'is_default')) {
            Schema::table('weekly_work_schedules', function (Blueprint $table): void {
                $table->boolean('is_default')->default(false)->after('status');
                $table->index(['is_default', 'status'], 'weekly_schedules_default_status_index');
            });
        }

        $hasDefault = DB::table('weekly_work_schedules')
            ->where('is_default', true)
            ->exists();

        if (! $hasDefault) {
            $commonScheduleId = DB::table('weekly_work_schedules')
                ->where('status', 'published')
                ->orderBy('created_at')
                ->orderBy('id')
                ->value('id');

            if ($commonScheduleId !== null) {
                DB::table('weekly_work_schedules')
                    ->where('id', $commonScheduleId)
                    ->update(['is_default' => true]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('weekly_work_schedules', 'is_default')) {
            Schema::table('weekly_work_schedules', function (Blueprint $table): void {
                $table->dropIndex('weekly_schedules_default_status_index');
                $table->dropColumn('is_default');
            });
        }
    }
};
