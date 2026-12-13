<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProjectTask extends Model
{
    protected $guarded = ['*'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function milestone(): BelongsTo
    {
        return $this->belongsTo(ProjectMilestone::class, 'milestone_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(ProjectTaskAssignment::class);
    }

    public function timeIntervals(): HasMany
    {
        return $this->hasMany(EmployeeTaskTimeInterval::class, 'project_task_id');
    }
}
