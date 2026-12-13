<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class OvertimeRequest extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'work_date' => 'immutable_date',
            'planned_start_at_utc' => 'immutable_datetime',
            'planned_end_at_utc' => 'immutable_datetime',
            'evidence_calculated_at_utc' => 'immutable_datetime',
            'requested_minutes' => 'integer',
            'eligible_minutes' => 'integer',
            'approved_minutes' => 'integer',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function attendanceDay(): BelongsTo
    {
        return $this->belongsTo(AttendanceDay::class);
    }

    public function sessions(): BelongsToMany
    {
        return $this->belongsToMany(AttendanceSession::class, 'overtime_request_sessions')
            ->withPivot(['employee_id', 'attendance_day_id', 'observed_check_in_at_utc', 'observed_check_out_at_utc', 'recorded_minutes', 'eligible_minutes'])
            ->withTimestamps();
    }

    public function latestWorkReport(): HasOne
    {
        return $this->hasOne(OvertimeWorkReport::class)->ofMany('version', 'max');
    }
}
