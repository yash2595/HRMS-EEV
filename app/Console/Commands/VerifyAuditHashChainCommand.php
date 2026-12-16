<?php

namespace App\Console\Commands;

use App\Services\Employees\AuditHashChain;
use Illuminate\Console\Command;

/**
 * Verify the tamper-evident audit hash-chain (M7 — Worker C; fixed
 * Dec 2026, Worker J).
 *
 * Exit 0: every chained row verifies (unchained legacy rows are
 * reported, not failures). Exit 1: any chained row is broken
 * (edited, deleted or reordered) or the table/columns are missing
 * when --strict is passed.
 *
 * --backfill chains every row, oldest first (one-time migration aid
 * right after the hash-chain migration; it rewrites prev/entry hashes
 * for the whole table, so run it once, then rely on verification).
 */
class VerifyAuditHashChainCommand extends Command
{
    protected $signature = 'audit:verify-hash-chain
        {--limit= : Verify only the first N rows (id order)}
        {--backfill : (Re)chain every row, oldest first, then verify}
        {--strict : Fail when the hash columns are missing instead of reporting UNCHAINED}';

    protected $description = 'Verify the tamper-evident hash-chain on audit_logs (M7).';

    public function handle(): int
    {
        if ($this->option('backfill')) {
            $count = AuditHashChain::backfill();
            if ($count === 0 && ! AuditHashChain::columnsExist()) {
                $this->warn('No rows chained: the hash columns do not exist yet — run the migrations first.');

                return self::FAILURE;
            }
            // Fresh install: columns exist but audit_logs is still empty.
            // Nothing to chain is success, not a migration failure
            // (found in the 2026-12-16 Hostinger fresh-install proof).
            $this->info($count === 0
                ? 'Chained 0 audit row(s): audit_logs is empty (fresh database), nothing to backfill.'
                : "Chained {$count} audit row(s).");
        }

        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;
        $result = AuditHashChain::verify($limit > 0 ? $limit : null);

        $this->info("Checked {$result['checked']} audit row(s): {$result['chained']} chained OK, {$result['unchained']} unchained (legacy, pre-chain).");

        if ($result['missing_columns']) {
            $this->warn('Hash columns (prev_hash/entry_hash) are missing — rows are UNCHAINED, not verified.');
            if ($this->option('strict')) {
                return self::FAILURE;
            }

            return self::SUCCESS;
        }

        if ($result['broken'] !== []) {
            $this->error('BROKEN chain at audit_logs id(s): '.implode(', ', $result['broken']).'. The audit trail was edited, deleted from, or reordered — investigate before trusting it.');

            return self::FAILURE;
        }

        if ($result['unchained'] > 0) {
            $this->warn("{$result['unchained']} legacy row(s) have no chain hash. Run `audit:verify-hash-chain --backfill` once to chain them.");
        }

        $this->info('Audit hash-chain OK.');

        return self::SUCCESS;
    }
}
