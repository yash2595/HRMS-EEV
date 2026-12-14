<?php

use App\Services\Shifts\CommonShiftSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Common-shift rule (2026-12-14): nobody assigns shifts — every
     * employee has ONE common shift equal to the Admin office hours
     * (default 09:00-18:00 Asia/Kolkata when unset).
     *
     * Backfill only: materialize the published Shift row matching office
     * hours and point the published is_default weekly schedule's working
     * days at it (creating that schedule with a Sunday-off pattern when
     * none exists), so future attendance days store the true common
     * timings. Weekly-off entries, legacy individual assignments and all
     * historical attendance records are left untouched; resolution
     * supersedes assignments going forward. Idempotent.
     */
    public function up(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }
        if (! Schema::hasTable('shifts')
            || ! Schema::hasTable('weekly_work_schedules')
            || ! Schema::hasTable('weekly_work_schedule_days')) {
            return;
        }

        $officeHours = ['start' => '09:00', 'end' => '18:00', 'timezone' => 'Asia/Kolkata'];
        if (Schema::hasTable('system_settings')) {
            $raw = DB::table('system_settings')->where('setting_key', 'office.hours')->value('setting_value');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded)
                && is_string($decoded['start'] ?? null) && is_string($decoded['end'] ?? null)
                && preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $decoded['start']) === 1
                && preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $decoded['end']) === 1
                && $decoded['start'] < $decoded['end']) {
                $officeHours['start'] = $decoded['start'];
                $officeHours['end'] = $decoded['end'];
                if (is_string($decoded['timezone'] ?? null)
                    && in_array($decoded['timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
                    $officeHours['timezone'] = $decoded['timezone'];
                }
            }
        }

        app(CommonShiftSync::class)->sync($officeHours);
    }

    public function down(): void
    {
        // Data alignment only; historical records were not rewritten, so
        // there is nothing safe to reverse.
    }
};
