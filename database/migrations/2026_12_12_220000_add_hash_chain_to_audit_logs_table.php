<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Audit hash-chain (M7 — Worker C; fixed Dec 2026, Worker J).
     * prev_hash/entry_hash make the audit trail tamper-evident: see
     * App\Services\Employees\AuditHashChain and the
     * `audit:verify-hash-chain` command. Existing rows keep NULL hashes
     * (reported as UNCHAINED, never as broken); run
     * `audit:verify-hash-chain --backfill` once after this migration.
     */
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table): void {
            if (! Schema::hasColumn('audit_logs', 'prev_hash')) {
                $table->string('prev_hash', 64)->nullable()->after('occurred_at_utc');
            }
            if (! Schema::hasColumn('audit_logs', 'entry_hash')) {
                $table->string('entry_hash', 64)->nullable()->after('prev_hash');
            }
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table): void {
            if (Schema::hasColumn('audit_logs', 'entry_hash')) {
                $table->dropColumn('entry_hash');
            }
            if (Schema::hasColumn('audit_logs', 'prev_hash')) {
                $table->dropColumn('prev_hash');
            }
        });
    }
};
