<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['project_expense_id', 'project_id', 'allocated_amount', 'currency', 'allocation_method', 'allocated_by_user_id', 'allocated_at_utc'])]
class ProjectExpenseAllocation extends Model
{
    protected function casts(): array
    {
        return ['allocated_amount' => 'decimal:2', 'allocated_at_utc' => 'immutable_datetime'];
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(ProjectExpense::class, 'project_expense_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
