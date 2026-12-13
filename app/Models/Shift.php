<?php

namespace App\Models;

use App\Services\Shifts\ShiftTiming;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'version', 'name', 'start_time', 'end_time', 'break_duration_minutes', 'arrival_grace_minutes', 'departure_grace_minutes'])]
class Shift extends Model
{
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'break_duration_minutes' => 'integer',
            'arrival_grace_minutes' => 'integer',
            'departure_grace_minutes' => 'integer',
            'published_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
        ];
    }

    public function scheduleDays(): HasMany
    {
        return $this->hasMany(WeeklyWorkScheduleDay::class);
    }

    public function attendanceDays(): HasMany
    {
        return $this->hasMany(AttendanceDay::class);
    }

    public function expectedWorkingMinutes(): int
    {
        return ShiftTiming::paidMinutes($this->start_time, $this->end_time, (int) $this->break_duration_minutes);
    }
}
