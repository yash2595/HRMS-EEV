<?php

namespace App\Console\Commands;

use App\Services\Employees\RecordRetentionService;
use Illuminate\Console\Command;

/**
 * Daily cleanup of expired/ephemeral rows (see config/retention.php
 * for the conservative windows and what is never pruned). Scheduled
 * in routes/console.php; --dry-run reports counts without deleting.
 */
class PruneExpiredRecordsCommand extends Command
{
    protected $signature = 'records:prune {--dry-run : Report what would be pruned without deleting}';

    protected $description = 'Prune expired sessions, reset tokens, old queue bookkeeping, old read notifications and orientation events';

    public function handle(RecordRetentionService $retention): int
    {
        $dryRun = (bool) $this->option('dry-run');
        foreach ($retention->prune($dryRun) as $table => $count) {
            $this->info($table.': '.$count.($dryRun ? ' would be pruned.' : ' pruned.'));
        }

        return self::SUCCESS;
    }
}
