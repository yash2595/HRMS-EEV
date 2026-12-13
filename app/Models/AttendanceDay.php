<?php

namespace App\Models;

use DateTimeZone;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

#[Fillable(['employee_id', 'shift_id', 'office_id', 'work_date', 'work_timezone'])]
class AttendanceDay extends Model
{
    protected $attributes = [
        'status' => 'open',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'work_date' => 'immutable_date',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $attendanceDay): void {
            if (! in_array((string) $attendanceDay->work_timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
                throw ValidationException::withMessages(['work_timezone' => 'A valid IANA timezone is required.']);
            }
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(AttendanceSession::class);
    }

    public function sessionWorkSummaries(): HasMany
    {
        return $this->hasMany(AttendanceSessionWorkSummary::class);
    }

    public function breakSessions(): HasMany
    {
        return $this->hasMany(AttendanceBreakSession::class);
    }

    public function correctionRequests(): HasMany
    {
        return $this->hasMany(AttendanceCorrectionRequest::class);
    }
}
