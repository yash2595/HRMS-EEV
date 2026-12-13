<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'employee_id',
    'requested_by_user_id',
    'period_type',
    'reason',
    'work_timezone',
    'starts_at_utc',
    'ends_at_utc',
    'status',
    'requested_at_utc',
    'decided_by_user_id',
    'decided_at_utc',
    'decision_reason',
    'cancelled_by_user_id',
    'cancelled_at_utc',
    'cancellation_reason',
    'revoked_by_user_id',
    'revoked_at_utc',
    'revocation_reason',
])]
class EmployeeWfhRequest extends Model
{
    protected $table = 'employee_wfh_requests';

    protected function casts(): array
    {
        return [
            'starts_at_utc' => 'immutable_datetime',
            'ends_at_utc' => 'immutable_datetime',
            'requested_at_utc' => 'immutable_datetime',
            'decided_at_utc' => 'immutable_datetime',
            'cancelled_at_utc' => 'immutable_datetime',
            'revoked_at_utc' => 'immutable_datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by_user_id');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by_user_id');
    }

    public function approvalRecord(): HasOne
    {
        return $this->hasOne(ApprovalRecord::class, 'request_id')->where('request_type', 'employee_wfh');
    }

    public function allowsTransitionTo(string $status): bool
    {
        return match ($this->status) {
            'pending' => in_array($status, ['approved', 'rejected', 'cancelled'], true),
            'approved' => $status === 'revoked',
            default => false,
        };
    }
}
