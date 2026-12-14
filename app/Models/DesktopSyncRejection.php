<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One rejected desktop activity interval (see migration
 * 2026_12_14_160100). Read-only evidence for Admin/HR; no requeue.
 */
class DesktopSyncRejection extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.u';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'interval_started_at_utc' => 'immutable_datetime',
            'interval_ended_at_utc' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function desktopDevice(): BelongsTo
    {
        return $this->belongsTo(DesktopDevice::class);
    }
}
