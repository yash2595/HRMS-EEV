<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cross-machine desktop binding fix (2026-12-14): a paired companion
 * on machine A must never satisfy the clock-in gate / Connected
 * banner for a portal login on machine B. Heartbeat self-heal bound
 * device A to whichever portal session was active (single-session
 * replacement made that machine B's login) with no locality proof.
 *
 * - system_access_sessions.browser_fingerprint_hash: hash of the
 *   stable per-browser identity cookie for that login.
 * - desktop_devices.last_confirmed_browser_fingerprint_hash: hash
 *   confirmed when the device consumed a deep-link handoff/pairing
 *   issued by that browser (locality proof). Hash only, never raw.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('system_access_sessions')
            && ! Schema::hasColumn('system_access_sessions', 'browser_fingerprint_hash')) {
            Schema::table('system_access_sessions', function (Blueprint $table): void {
                $table->char('browser_fingerprint_hash', 64)->nullable();
            });
        }
        if (Schema::hasTable('desktop_devices')
            && ! Schema::hasColumn('desktop_devices', 'last_confirmed_browser_fingerprint_hash')) {
            Schema::table('desktop_devices', function (Blueprint $table): void {
                $table->char('last_confirmed_browser_fingerprint_hash', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('system_access_sessions')
            && Schema::hasColumn('system_access_sessions', 'browser_fingerprint_hash')) {
            Schema::table('system_access_sessions', function (Blueprint $table): void {
                $table->dropColumn('browser_fingerprint_hash');
            });
        }
        if (Schema::hasTable('desktop_devices')
            && Schema::hasColumn('desktop_devices', 'last_confirmed_browser_fingerprint_hash')) {
            Schema::table('desktop_devices', function (Blueprint $table): void {
                $table->dropColumn('last_confirmed_browser_fingerprint_hash');
            });
        }
    }
};
