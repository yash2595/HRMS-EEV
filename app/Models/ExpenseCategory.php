<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'name', 'cost_class', 'allocation_method', 'approval_required', 'status'])]
class ExpenseCategory extends Model
{
    protected function casts(): array
    {
        return ['approval_required' => 'boolean'];
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(ProjectExpense::class);
    }
}
