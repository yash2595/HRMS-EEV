<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Services\Drive\EmployeeDriveSyncService;
use Illuminate\Console\Command;

/**
 * Queue Drive folders/snapshots/documents/TCR/orientation for existing
 * employees after the feature is enabled. Idempotent: re-running does
 * not create duplicate folders or files.
 *
 *   php artisan drive-sync:backfill            all active employees
 *   php artisan drive-sync:backfill --employee=12
 */
class DriveSyncBackfillCommand extends Command
{
    protected $signature = 'drive-sync:backfill {--employee= : Only this employee id}';

    protected $description = 'Queue Google Drive folder sync for existing employees (idempotent)';

    public function handle(EmployeeDriveSyncService $sync): int
    {
        if (! $sync->enabled()) {
            $this->error('Drive sync is disabled. Set GOOGLE_DRIVE_SYNC_ENABLED=true and configure credentials first (see HOSTINGER-DEPLOY-NOTES.md).');

            return self::FAILURE;
        }
        if (! $sync->isConfigured()) {
            $this->error('Drive sync is not configured: GOOGLE_DRIVE_MASTER_FOLDER_ID and credentials are required.');

            return self::FAILURE;
        }
        $query = Employee::query()->with('user')->where('status', 'active')->whereNull('archived_at');
        if ($this->option('employee') !== null) {
            $query->whereKey((int) $this->option('employee'));
        }
        $count = 0;
        $query->orderBy('id')->each(function (Employee $employee) use ($sync, &$count): void {
            $sync->provisionEmployee($employee, null, includeExisting: true);
            $count++;
            $this->line('Queued: '.$sync->folderNameFor($employee));
        });
        $this->info('Queued Drive sync for '.$count.' employee(s). Ensure a queue worker is running.');

        return self::SUCCESS;
    }
}
