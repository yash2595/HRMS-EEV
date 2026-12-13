<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OfficialDutyInterval extends Model
{
    protected $fillable = [
        'official_duty_request_id', 'employee_id', 'starts_at_utc', 'ends_at_utc',
        'visit_location', 'work_description',
    ];

    protected function casts(): array
    {
        return [
            'starts_at_utc' => 'immutable_datetime',
            'ends_at_utc' => 'immutable_datetime',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(OfficialDutyRequest::class, 'official_duty_request_id');
    }
}
