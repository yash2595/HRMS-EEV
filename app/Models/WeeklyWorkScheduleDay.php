<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['weekly_work_schedule_id', 'day_of_week', 'shift_id', 'is_weekly_off'])]
class WeeklyWorkScheduleDay extends Model
{
    protected function casts(): array
    {
        return [
            'day_of_week' => 'integer',
            'is_weekly_off' => 'boolean',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(WeeklyWorkSchedule::class, 'weekly_work_schedule_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function additionalShifts(): BelongsToMany
    {
        return $this->belongsToMany(
            Shift::class,
            'weekly_work_schedule_day_shifts',
            'weekly_work_schedule_day_id',
            'shift_id',
        )->withTimestamps();
    }
}
