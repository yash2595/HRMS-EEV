<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

#[Fillable(['batch_id', 'device_id', 'row_number', 'source_record_id', 'external_employee_identifier', 'original_timestamp', 'source_timezone', 'occurred_at_utc', 'source_event_type', 'event_fingerprint', 'employee_id', 'mapping_id', 'result', 'duplicate_of_record_id', 'safe_error_code', 'created_at'])]
class BiometricIngestionRecord extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Biometric ingestion records are append-only.'));
        static::deleting(fn () => throw new LogicException('Biometric ingestion records are append-only.'));
    }

    protected function casts(): array
    {
        return [
            'row_number' => 'integer',
            'occurred_at_utc' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(BiometricIngestionBatch::class, 'batch_id');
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

    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'duplicate_of_record_id');
    }

    public function attendancePunch(): HasOne
    {
        return $this->hasOne(BiometricAttendancePunch::class, 'ingestion_record_id');
    }
}
