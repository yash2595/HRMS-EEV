<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TcrMonthlySubmission extends Model
{
    protected $table = 'tcr_monthly_submissions';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'submitted_at_utc' => 'immutable_datetime',
            'deadline_date' => 'immutable_date',
            'mismatch' => 'boolean',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function correctionRequests(): HasMany
    {
        return $this->hasMany(TcrCorrectionRequest::class, 'tcr_monthly_submission_id');
    }
}
