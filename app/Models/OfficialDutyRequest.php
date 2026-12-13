<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class OfficialDutyRequest extends Model
{
    protected $fillable = [
        'employee_id', 'employee_user_id', 'requested_by_user_id', 'origin', 'period_type', 'duty_date',
        'work_timezone', 'purpose', 'work_description', 'supporting_document_id', 'status', 'field_access_approved',
        'requested_at_utc', 'decided_by_user_id', 'decided_at_utc', 'decision_reason',
        'cancelled_by_user_id', 'cancelled_at_utc', 'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'duty_date' => 'immutable_date',
            'field_access_approved' => 'boolean',
            'requested_at_utc' => 'immutable_datetime',
            'decided_at_utc' => 'immutable_datetime',
            'cancelled_at_utc' => 'immutable_datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function intervals(): HasMany
    {
        return $this->hasMany(OfficialDutyInterval::class)->orderBy('starts_at_utc');
    }

    public function approvalRecord(): HasOne
    {
        return $this->hasOne(ApprovalRecord::class, 'request_id')->where('request_type', 'official_duty');
    }
}
