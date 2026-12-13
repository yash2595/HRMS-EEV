<?php

namespace App\Console\Commands;

use App\Services\Attendance\WorkModeLifecycleService;
use Illuminate\Console\Command;

class ReconcileExpiredWorkModeIntervals extends Command
{
    protected $signature = 'attendance:reconcile-expired-work-modes';

    protected $description = 'Close remote work-mode intervals when the authorizing WFH period expires.';

    public function handle(WorkModeLifecycleService $lifecycle): int
    {
        $closed = $lifecycle->reconcileExpiredWfh();
        $this->info("Closed {$closed} expired work-mode interval(s).");

        return self::SUCCESS;
    }
}
