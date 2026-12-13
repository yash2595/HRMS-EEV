<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Hidden(['payload_hash', 'offline_lease_id'])]
class DesktopActivityInterval extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'started_at_utc' => 'immutable_datetime',
            'ended_at_utc' => 'immutable_datetime',
            'received_at_utc' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Accepted desktop activity evidence is immutable.');
        });
        static::deleting(static function (): never {
            throw new LogicException('Accepted desktop activity evidence is retained as history.');
        });
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(DesktopDevice::class, 'desktop_device_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function attendanceSession(): BelongsTo
    {
        return $this->belongsTo(AttendanceSession::class);
    }

    public function workModeInterval(): BelongsTo
    {
        return $this->belongsTo(AttendanceWorkModeInterval::class);
    }
}
