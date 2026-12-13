<?php

namespace App\Console\Commands;

use App\Services\Projects\EmployeeTaskTimeTrackingService;
use Illuminate\Console\Command;

class ReconcileExpiredEmployeeTaskTimeIntervals extends Command
{
    protected $signature = 'task-time:reconcile-expired {--limit=200}';

    protected $description = 'Close task-time intervals at expired authorization boundaries.';

    public function handle(EmployeeTaskTimeTrackingService $tracking): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 1000) {
            $this->error('The reconciliation limit must be between 1 and 1000.');

            return self::INVALID;
        }
        $closed = $tracking->reconcileExpired($limit);
        $this->info("Closed {$closed} expired task-time interval(s).");

        return self::SUCCESS;
    }
}
