<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Sanctum\PersonalAccessToken;

#[Fillable(['employee_id', 'registered_by_user_id', 'client_device_uuid', 'device_name', 'platform', 'app_version'])]
#[Hidden([
    'enrollment_token_hash',
    'access_token_id',
    'offline_lease_id',
    'offline_lease_from_utc',
    'offline_lease_until_utc',
    'offline_attendance_session_id',
    'offline_attendance_day_id',
    'offline_work_mode_interval_id',
])]
class DesktopDevice extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'enrollment_expires_at_utc' => 'immutable_datetime',
            'enrolled_at_utc' => 'immutable_datetime',
            'credential_expires_at_utc' => 'immutable_datetime',
            'credential_rotated_at_utc' => 'immutable_datetime',
            'revoked_at_utc' => 'immutable_datetime',
            'last_heartbeat_at_utc' => 'immutable_datetime',
            'offline_lease_from_utc' => 'immutable_datetime',
            'offline_lease_until_utc' => 'immutable_datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by_user_id');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by_user_id');
    }

    public function accessToken(): BelongsTo
    {
        return $this->belongsTo(PersonalAccessToken::class, 'access_token_id');
    }

    public function activityIntervals(): HasMany
    {
        return $this->hasMany(DesktopActivityInterval::class);
    }
}
