<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class BiometricAttendancePunch extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Original biometric punches are append-only.'));
        static::deleting(fn () => throw new LogicException('Original biometric punches are append-only.'));
    }

    protected function casts(): array
    {
        return [
            'occurred_at_utc' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function ingestionRecord(): BelongsTo
    {
        return $this->belongsTo(BiometricIngestionRecord::class, 'ingestion_record_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(BiometricDevice::class, 'device_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function mapping(): BelongsTo
    {
        return $this->belongsTo(BiometricDeviceEmployeeMapping::class, 'mapping_id');
    }

    public function possibleDuplicateOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'possible_duplicate_of_punch_id');
    }

    public function checkInSessions(): HasMany
    {
        return $this->hasMany(AttendanceSession::class, 'check_in_punch_id');
    }

    public function checkOutSessions(): HasMany
    {
        return $this->hasMany(AttendanceSession::class, 'check_out_punch_id');
    }
}
