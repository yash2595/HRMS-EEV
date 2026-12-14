<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invitation mail-failure visibility (2026-12-14 production sweep
 * round 2): the delivery outcome used to exist only in the immediate
 * provision/reissue response, so an Admin listing pending invitations
 * later could not see which invitation emails failed or were never
 * sent because mail was unconfigured (Hostinger token pending).
 * Persist the outcome on the invitation row itself:
 *
 * - delivery_status: sent | failed | not_configured (null = issued
 *   before this tracking existed / not attempted yet)
 * - delivery_error_code: machine-readable reason, never a raw
 *   transport message (may contain addresses/credentials)
 * - delivery_attempt_count / delivery_attempted_at_utc /
 *   delivered_at_utc: when Admin should reissue vs wait.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('employee_invitations')) {
            return;
        }
        Schema::table('employee_invitations', function (Blueprint $table): void {
            if (! Schema::hasColumn('employee_invitations', 'delivery_status')) {
                $table->string('delivery_status', 32)->nullable();
            }
            if (! Schema::hasColumn('employee_invitations', 'delivery_error_code')) {
                $table->string('delivery_error_code', 64)->nullable();
            }
            if (! Schema::hasColumn('employee_invitations', 'delivery_attempt_count')) {
                $table->unsignedSmallInteger('delivery_attempt_count')->default(0);
            }
            if (! Schema::hasColumn('employee_invitations', 'delivery_attempted_at_utc')) {
                $table->dateTime('delivery_attempted_at_utc', 6)->nullable();
            }
            if (! Schema::hasColumn('employee_invitations', 'delivered_at_utc')) {
                $table->dateTime('delivered_at_utc', 6)->nullable();
            }
        });
        // Admin "show me failed invitations" filter.
        try {
            Schema::table('employee_invitations', function (Blueprint $table): void {
                $table->index(['status', 'delivery_status'], 'employee_invitations_delivery_status_index');
            });
        } catch (Throwable) {
            // Index already exists (partial earlier run) — columns are
            // what matter; do not fail the deploy for the index.
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('employee_invitations')) {
            return;
        }
        Schema::table('employee_invitations', function (Blueprint $table): void {
            foreach (['delivery_status', 'delivery_error_code', 'delivery_attempt_count', 'delivery_attempted_at_utc', 'delivered_at_utc'] as $column) {
                if (Schema::hasColumn('employee_invitations', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
