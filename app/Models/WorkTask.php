<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'title', 'description', 'assigner_employee_id', 'assignee_employee_id',
    'project_id', 'due_date', 'original_due_date', 'priority', 'status',
    'progress_percent', 'can_decline', 'decline_reason', 'declined_at_utc',
    'completed_at_utc',
])]
class WorkTask extends Model
{
    protected function casts(): array
    {
        return [
            'due_date' => 'immutable_date',
            'original_due_date' => 'immutable_date',
            'progress_percent' => 'integer',
            'can_decline' => 'boolean',
            'declined_at_utc' => 'immutable_datetime',
            'completed_at_utc' => 'immutable_datetime',
        ];
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assigner_employee_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assignee_employee_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(WorkTaskComment::class);
    }

    public function extensionRequests(): HasMany
    {
        return $this->hasMany(DeadlineExtensionRequest::class, 'subject_id')
            ->where('subject_type', DeadlineExtensionRequest::SUBJECT_WORK_TASK);
    }
}
