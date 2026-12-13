<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class AttendanceWorkModeInterval extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'started_at_utc' => 'immutable_datetime',
            'ended_at_utc' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $interval): void {
            if ($interval->getOriginal('ended_at_utc') !== null) {
                throw new LogicException('Closed work-mode intervals are immutable.');
            }
        });
    }

    public function attendanceSession(): BelongsTo
    {
        return $this->belongsTo(AttendanceSession::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
