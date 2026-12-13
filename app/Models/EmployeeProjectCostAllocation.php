<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['tcr_entry_id', 'employee_id', 'project_id', 'approved_minutes', 'hourly_cost_rate', 'allocated_cost', 'currency', 'calculation_version', 'calculated_at_utc', 'allocation_version', 'supersedes_allocation_id', 'salary_record_id', 'monthly_employer_cost', 'cost_basis_hours', 'tcr_report_id', 'tcr_report_version', 'adjustment_reason'])]
class EmployeeProjectCostAllocation extends Model
{
    protected function casts(): array
    {
        return ['hourly_cost_rate' => 'decimal:4', 'allocated_cost' => 'decimal:2', 'monthly_employer_cost' => 'decimal:2', 'calculated_at_utc' => 'immutable_datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
