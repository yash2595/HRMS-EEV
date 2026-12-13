<?php

namespace App\Models;

use App\Support\Attendance\AttendanceSessionIntegrity;
use App\Support\Attendance\AttendanceSessionWindow;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

#[Fillable(['attendance_day_id', 'employee_id', 'session_number', 'check_in_at_utc', 'check_in_source', 'check_in_punch_id', 'check_out_at_utc', 'check_out_source', 'check_out_punch_id', 'check_out_reason', 'work_mode', 'office_id', 'desktop_device_id', 'desktop_pairing_enforced'])]
class AttendanceSession extends Model
{
    protected $attributes = [
        'status' => 'active',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'session_number' => 'integer',
            'check_in_at_utc' => 'immutable_datetime',
            'check_out_at_utc' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $session): void {
            app(AttendanceSessionIntegrity::class)->assertCreationIsSafe($session);
        });

        static::updating(function (self $session): void {
            app(AttendanceSessionIntegrity::class)->assertUpdateIsSafe($session);
        });

        static::saving(function (self $session): void {
            $toUtcText = static function (mixed $value): DateTimeInterface|string|null {
                return $value instanceof DateTimeInterface
                    ? \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')
                    : $value;
            };

            try {
                AttendanceSessionWindow::fromUtc(
                    $toUtcText($session->check_in_at_utc),
                    $toUtcText($session->check_out_at_utc),
                );
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(['session' => 'A valid UTC time range with at least one boundary is required.']);
            }
        });
    }

    public function attendanceDay(): BelongsTo
    {
        return $this->belongsTo(AttendanceDay::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    public function checkInPunch(): BelongsTo
    {
        return $this->belongsTo(BiometricAttendancePunch::class, 'check_in_punch_id');
    }

    public function checkOutPunch(): BelongsTo
    {
        return $this->belongsTo(BiometricAttendancePunch::class, 'check_out_punch_id');
    }

    public function correctionRequests(): HasMany
    {
        return $this->hasMany(AttendanceCorrectionRequest::class);
    }

    public function breakSessions(): HasMany
    {
        return $this->hasMany(AttendanceBreakSession::class);
    }

    public function workModeIntervals(): HasMany
    {
        return $this->hasMany(AttendanceWorkModeInterval::class);
    }

    public function workSummary(): HasOne
    {
        return $this->hasOne(AttendanceSessionWorkSummary::class);
    }
}
