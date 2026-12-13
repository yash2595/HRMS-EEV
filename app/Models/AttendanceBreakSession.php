<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

#[Fillable(['attendance_day_id', 'attendance_session_id', 'employee_id', 'started_by_user_id', 'break_type', 'started_at_utc'])]
class AttendanceBreakSession extends Model
{
    protected $attributes = [
        'status' => 'active',
    ];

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
        static::saving(function (self $break): void {
            if ($break->status === 'active' && ($break->ended_at_utc !== null || $break->ended_by_user_id !== null)) {
                throw ValidationException::withMessages(['break' => 'An active break cannot have an end boundary.']);
            }

            if (in_array($break->status, ['ended', 'void'], true)
                && ($break->ended_at_utc === null || $break->ended_by_user_id === null
                    || $break->ended_at_utc <= $break->started_at_utc)) {
                throw ValidationException::withMessages(['break' => 'A completed break requires a later end boundary and an authorized actor.']);
            }
        });
    }

    public function attendanceDay(): BelongsTo
    {
        return $this->belongsTo(AttendanceDay::class);
    }

    public function attendanceSession(): BelongsTo
    {
        return $this->belongsTo(AttendanceSession::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by_user_id');
    }

    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by_user_id');
    }
}
