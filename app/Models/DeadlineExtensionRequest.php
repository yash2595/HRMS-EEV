<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One deadline-extension request for any subject (work task, project
 * task, project). Statuses:
 *  - pending_tl_forward: Director case, waiting on the assignee's TL
 *    to forward with a recommendation; the decider cannot decide yet.
 *  - pending_decision: waiting on the assigner/decider.
 *  - approved / rejected: decided; row is immutable history.
 */
#[Fillable([
    'subject_type', 'subject_id', 'requested_by_employee_id',
    'decider_employee_id', 'forwarding_tl_employee_id', 'status',
    'original_due_date', 'proposed_due_date', 'progress_percent',
    'reason', 'tl_support', 'tl_note', 'tl_forwarded_at_utc',
    'decision_reason', 'decided_by_employee_id', 'decided_at_utc',
])]
class DeadlineExtensionRequest extends Model
{
    public const SUBJECT_WORK_TASK = 'work_task';

    public const SUBJECT_PROJECT_TASK = 'project_task';

    public const SUBJECT_PROJECT = 'project';

    public const STATUS_PENDING_TL_FORWARD = 'pending_tl_forward';

    public const STATUS_PENDING_DECISION = 'pending_decision';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected function casts(): array
    {
        return [
            'original_due_date' => 'immutable_date',
            'proposed_due_date' => 'immutable_date',
            'progress_percent' => 'integer',
            'tl_support' => 'boolean',
            'tl_forwarded_at_utc' => 'immutable_datetime',
            'decided_at_utc' => 'immutable_datetime',
        ];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'requested_by_employee_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'decider_employee_id');
    }

    public function forwardingTl(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'forwarding_tl_employee_id');
    }

    public function isPending(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING_TL_FORWARD, self::STATUS_PENDING_DECISION], true);
    }
}
