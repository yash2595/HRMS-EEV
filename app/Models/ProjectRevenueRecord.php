<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['project_id', 'recorded_by_user_id', 'revenue_type', 'amount', 'currency', 'recognized_on', 'reference', 'description', 'status', 'financial_bucket', 'amount_direction', 'reverses_revenue_record_id'])]
class ProjectRevenueRecord extends Model
{
    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'recognized_on' => 'immutable_date'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_revenue_record_id');
    }
}
