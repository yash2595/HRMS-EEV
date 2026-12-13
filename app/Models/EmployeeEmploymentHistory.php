<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'company_name',
    'company_address',
    'joined_on',
    'left_on',
    'designation',
    'department',
    'reporting_manager_name',
    'reporting_manager_email',
    'reporting_manager_phone',
    'last_drawn_annual_ctc',
    'last_drawn_monthly_ctc',
    'last_drawn_in_hand_salary',
    'currency',
    'experience_kind',
])]
class EmployeeEmploymentHistory extends Model
{
    protected $table = 'employment_history';

    protected function casts(): array
    {
        return [
            'joined_on' => 'immutable_date',
            'left_on' => 'immutable_date',
            'last_drawn_annual_ctc' => 'decimal:2',
            'last_drawn_monthly_ctc' => 'decimal:2',
            'last_drawn_in_hand_salary' => 'decimal:2',
            'onboarding_sort_order' => 'integer',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class, 'employment_history_id');
    }
}
