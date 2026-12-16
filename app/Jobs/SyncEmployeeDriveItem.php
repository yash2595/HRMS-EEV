<?php

namespace App\Jobs;

use App\Models\EmployeeDriveSyncItem;
use App\Services\Drive\EmployeeDriveSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Copies one employee file/folder to Google Drive. Retried with backoff;
 * the sync item row carries status/attempts/exact error throughout, so
 * Admin/HR and the employee profile can show pending/synced/failed.
 * A Drive failure never blocks the originating HRMS action.
 */
class SyncEmployeeDriveItem implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public function __construct(public readonly int $itemId)
    {
        $this->tries = max(1, (int) config('google-drive.max_attempts', 5));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900, 1800];
    }

    public function handle(EmployeeDriveSyncService $sync): void
    {
        $sync->processItem($this->itemId);
    }

    public function failed(Throwable $exception): void
    {
        $item = EmployeeDriveSyncItem::query()->find($this->itemId);
        // Only the final attempt is 'failed'; earlier failures stay
        // 'pending' with the exact error while the queue retries.
        if ($item !== null && $item->status !== 'synced'
            && (int) $item->attempts >= $this->tries) {
            $item->forceFill([
                'status' => 'failed',
                'last_error' => mb_substr($item->last_error ?: $exception->getMessage(), 0, 2000),
            ])->save();
        }
    }
}
