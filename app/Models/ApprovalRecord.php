<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'request_type',
    'request_id',
    'step_number',
    'requested_by_user_id',
    'assigned_to_user_id',
    'decided_by_user_id',
    'decision',
    'reason',
    'decision_metadata',
    'requested_at_utc',
    'decided_at_utc',
])]
class ApprovalRecord extends Model
{
    protected function casts(): array
    {
        return [
            'decision_metadata' => 'array',
            'requested_at_utc' => 'immutable_datetime',
            'decided_at_utc' => 'immutable_datetime',
        ];
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(ApprovalRecordHistory::class)->orderBy('event_number');
    }
}
