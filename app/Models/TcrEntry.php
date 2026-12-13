<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TcrEntry extends Model
{
    protected $table = 'tcr_entries';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['started_at_utc' => 'immutable_datetime'];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(DailyTcrReport::class, 'daily_tcr_report_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(ProjectTask::class, 'project_task_id');
    }

    public function allocator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'allocated_by_user_id');
    }
}
