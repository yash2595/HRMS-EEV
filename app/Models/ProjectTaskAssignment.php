<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProjectTaskAssignment extends Model
{
    protected $guarded = ['*'];

    public function task(): BelongsTo
    {
        return $this->belongsTo(ProjectTask::class, 'project_task_id');
    }

    public function timeIntervals(): HasMany
    {
        return $this->hasMany(EmployeeTaskTimeInterval::class, 'project_task_assignment_id');
    }
}
