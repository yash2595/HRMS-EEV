<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Backfill double-count fix (Dec 2026, spec-gaps §1 FLAG): persist,
     * at sync time, that an activity interval was reclassified from
     * system_active to system_idle by the desktop's retroactive-idle
     * reclassify (explicit `reclassifications` key). The server already
     * knows this at write time — it flips the row in place in
     * DesktopActivitySyncService — but until now it recorded nothing on
     * the row, so the work-mode summary could not tell a backdated idle
     * interval (starts at the last input) from a threshold-crossing one
     * (starts at the crossing) and projected the 300s no-input window
     * onto genuinely active time. Readers use the flag to skip the
     * retroactive-idle backfill for that interval; unflagged rows keep
     * the legacy behaviour (remote 9aad133/52e98d0).
     *
     * Default false, so every historical row is unflagged and keeps the
     * legacy summary. No backfill of the flag is attempted: a flipped
     * row cannot be identified reliably after the fact from interval
     * fields alone (see WorkModeSummaryCalculator).
     */
    public function up(): void
    {
        if (! Schema::hasColumn('desktop_activity_intervals', 'reclassified_from_active')) {
            Schema::table('desktop_activity_intervals', function (Blueprint $table): void {
                $table->boolean('reclassified_from_active')->default(false)->after('client_end_reason');
                $table->dateTime('reclassified_at_utc', 6)->nullable()->after('reclassified_from_active');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('desktop_activity_intervals', 'reclassified_from_active')) {
            return;
        }
        if (DB::table('desktop_activity_intervals')->where('reclassified_from_active', true)->exists()) {
            throw new RuntimeException('Reclassified activity intervals exist. Archive them before rolling back this migration.');
        }

        Schema::table('desktop_activity_intervals', function (Blueprint $table): void {
            $table->dropColumn(['reclassified_from_active', 'reclassified_at_utc']);
        });
    }
};
