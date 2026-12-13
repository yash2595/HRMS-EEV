<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DailyTcrReport extends Model
{
    protected $table = 'daily_tcr_reports';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'work_date' => 'immutable_date',
            'submitted_at_utc' => 'immutable_datetime',
            'approved_at_utc' => 'immutable_datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(TcrEntry::class, 'daily_tcr_report_id');
    }
}
