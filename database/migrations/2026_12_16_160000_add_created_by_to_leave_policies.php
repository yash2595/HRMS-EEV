<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A-3 (2026-12-16 deep hardening): record who drafted a leave policy on
 * the policy row itself so activation can enforce draft/activate
 * separation (no single-actor create -> activate). Existing drafts are
 * backfilled from their leave.policy.draft_created audit entry when one
 * exists; seeded policies keep a null creator and may still be
 * activated (documented in LeaveBalanceService::activatePolicy).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('leave_policies') && ! Schema::hasColumn('leave_policies', 'created_by_user_id')) {
            Schema::table('leave_policies', function (Blueprint $table): void {
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            });
        }

        if (Schema::hasTable('leave_policies') && Schema::hasTable('audit_logs')
            && Schema::hasColumn('leave_policies', 'created_by_user_id')) {
            $creators = DB::table('audit_logs')
                ->where('entity_type', 'leave_policy')
                ->where('action', 'leave.policy.draft_created')
                ->whereNotNull('actor_user_id')
                ->orderBy('id')
                ->get(['entity_id', 'actor_user_id']);
            foreach ($creators as $creator) {
                DB::table('leave_policies')
                    ->where('id', $creator->entity_id)
                    ->whereNull('created_by_user_id')
                    ->update(['created_by_user_id' => $creator->actor_user_id]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('leave_policies') && Schema::hasColumn('leave_policies', 'created_by_user_id')) {
            Schema::table('leave_policies', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('created_by_user_id');
            });
        }
    }
};
