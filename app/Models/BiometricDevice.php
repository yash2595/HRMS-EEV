<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['office_id', 'registered_by_user_id', 'code', 'name', 'manufacturer', 'model', 'serial_number', 'api_secret_encrypted', 'api_secret_rotated_at', 'source_timezone', 'status', 'last_seen_at', 'last_synced_at', 'archived_at'])]
class BiometricDevice extends Model
{
    use HasApiTokens;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'immutable_datetime',
            'last_synced_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
        ];
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by_user_id');
    }

    public function employeeMappings(): HasMany
    {
        return $this->hasMany(BiometricDeviceEmployeeMapping::class, 'device_id');
    }

    public function ingestionBatches(): HasMany
    {
        return $this->hasMany(BiometricIngestionBatch::class, 'device_id');
    }

    public function ingestionRecords(): HasMany
    {
        return $this->hasMany(BiometricIngestionRecord::class, 'device_id');
    }

    public function attendancePunches(): HasMany
    {
        return $this->hasMany(BiometricAttendancePunch::class, 'device_id');
    }
}
