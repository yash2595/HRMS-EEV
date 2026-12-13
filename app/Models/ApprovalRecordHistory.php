<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'approval_record_id',
    'event_number',
    'acted_by_user_id',
    'assigned_to_user_id',
    'event_type',
    'from_decision',
    'to_decision',
    'reason',
    'metadata',
    'occurred_at_utc',
])]
class ApprovalRecordHistory extends Model
{
    protected $table = 'approval_record_history';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'occurred_at_utc' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function approvalRecord(): BelongsTo
    {
        return $this->belongsTo(ApprovalRecord::class);
    }

    public function actedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acted_by_user_id');
    }
}
