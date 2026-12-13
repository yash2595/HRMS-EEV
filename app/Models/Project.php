<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['project_code', 'name', 'client_or_partner', 'description', 'project_manager_employee_id', 'created_by_user_id', 'starts_on', 'ends_on', 'contract_value', 'approved_budget', 'expected_revenue', 'currency', 'status', 'completion_percent'])]
class Project extends Model
{
    protected function casts(): array
    {
        return ['starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'contract_value' => 'decimal:2', 'approved_budget' => 'decimal:2', 'expected_revenue' => 'decimal:2'];
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'project_manager_employee_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(ProjectMember::class);
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(ProjectMilestone::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(ProjectTask::class);
    }

    public function taskTimeIntervals(): HasMany
    {
        return $this->hasMany(EmployeeTaskTimeInterval::class);
    }

    public function revenueRecords(): HasMany
    {
        return $this->hasMany(ProjectRevenueRecord::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(ProjectInvoice::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(ProjectExpense::class);
    }

    public function employeeCostAllocations(): HasMany
    {
        return $this->hasMany(EmployeeProjectCostAllocation::class);
    }
}
