<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['project_id', 'expense_category_id', 'vendor_id', 'requested_by_user_id', 'approved_by_user_id', 'description', 'vendor_invoice_number', 'expense_date', 'paid_on', 'amount', 'currency', 'approval_status', 'payment_status', 'storage_key'])]
class ProjectExpense extends Model
{
    protected function casts(): array
    {
        return ['expense_date' => 'immutable_date', 'paid_on' => 'immutable_date', 'amount' => 'decimal:2'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(ProjectExpenseAllocation::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ProjectExpenseDocument::class);
    }
}
