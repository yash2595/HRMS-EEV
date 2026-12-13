<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OvertimeWorkReport extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'reported_minutes' => 'integer',
            'actual_start_at_utc' => 'immutable_datetime',
            'actual_end_at_utc' => 'immutable_datetime',
            'submitted_at_utc' => 'immutable_datetime',
        ];
    }

    public function overtimeRequest(): BelongsTo
    {
        return $this->belongsTo(OvertimeRequest::class);
    }
}
