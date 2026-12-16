<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

#[Fillable([
    'user_id',
    'designation_id',
    'office_id',
    'employee_number',
    'employment_started_at',
    'pre_onboarding_date',
    'employment_type',
])]
class Employee extends Model
{
    protected function casts(): array
    {
        return [
            'employment_started_at' => 'immutable_date',
            'pre_onboarding_date' => 'immutable_date',
            'employment_ended_at' => 'immutable_date',
            'archived_at' => 'immutable_datetime',
            'declared_experience_years' => 'integer',
            'declared_experience_months' => 'integer',
            'previous_employer_count' => 'integer',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('status'), 'active')
            ->whereNull($query->qualifyColumn('archived_at'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function designation(): BelongsTo
    {
        return $this->belongsTo(Designation::class);
    }

    public function department(): HasOneThrough
    {
        return $this->hasOneThrough(Department::class, Designation::class, 'id', 'id', 'designation_id', 'department_id');
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    public function driveFolder(): HasOne
    {
        return $this->hasOne(EmployeeDriveFolder::class);
    }

    public function driveSyncItems(): HasMany
    {
        return $this->hasMany(EmployeeDriveSyncItem::class);
    }

    public function payrollBankDetail(): HasOne
    {
        return $this->hasOne(EmployeePayrollBankDetail::class);
    }

    public function personalDetails(): HasOne
    {
        return $this->hasOne(EmployeePersonalDetail::class);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(EmployeeAddress::class);
    }

    public function emergencyContacts(): HasMany
    {
        return $this->hasMany(EmployeeEmergencyContact::class);
    }

    public function educationRecords(): HasMany
    {
        return $this->hasMany(EmployeeEducationRecord::class);
    }

    public function employmentHistory(): HasMany
    {
        return $this->hasMany(EmployeeEmploymentHistory::class);
    }

    public function teamMemberships(): HasMany
    {
        return $this->hasMany(TeamMember::class);
    }

    public function teamLeadAssignments(): HasMany
    {
        return $this->hasMany(TeamLeadAssignment::class);
    }

    public function teams(): BelongsToMany
    {
        $now = CarbonImmutable::now('UTC');

        return $this->belongsToMany(Team::class, 'team_members', 'employee_id', 'team_id')
            ->withPivot(['id', 'membership_type', 'status', 'effective_from', 'effective_to'])
            ->withTimestamps()
            ->wherePivot('status', '!=', 'cancelled')
            ->wherePivot('effective_from', '<=', $now)
            ->where(function (Builder $query) use ($now): void {
                $query->whereNull('team_members.effective_to')->orWhere('team_members.effective_to', '>', $now);
            });
    }

    public function reportingRelationships(): HasMany
    {
        return $this->hasMany(ReportingRelationship::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(EmployeeInvitation::class);
    }

    public function shiftAssignments(): HasMany
    {
        return $this->hasMany(EmployeeShiftAssignment::class);
    }

    public function biometricDeviceMappings(): HasMany
    {
        return $this->hasMany(BiometricDeviceEmployeeMapping::class);
    }

    public function biometricIngestionRecords(): HasMany
    {
        return $this->hasMany(BiometricIngestionRecord::class);
    }

    public function biometricAttendancePunches(): HasMany
    {
        return $this->hasMany(BiometricAttendancePunch::class);
    }

    public function taskTimeIntervals(): HasMany
    {
        return $this->hasMany(EmployeeTaskTimeInterval::class);
    }

    public function attendanceDays(): HasMany
    {
        return $this->hasMany(AttendanceDay::class);
    }

    public function attendanceSessions(): HasMany
    {
        return $this->hasMany(AttendanceSession::class);
    }

    public function attendanceCorrectionRequests(): HasMany
    {
        return $this->hasMany(AttendanceCorrectionRequest::class);
    }

    public function attendanceBreakSessions(): HasMany
    {
        return $this->hasMany(AttendanceBreakSession::class);
    }

    public function desktopDevices(): HasMany
    {
        return $this->hasMany(DesktopDevice::class);
    }

    public function desktopActivityIntervals(): HasMany
    {
        return $this->hasMany(DesktopActivityInterval::class);
    }

    public function wfhRequests(): HasMany
    {
        return $this->hasMany(EmployeeWfhRequest::class);
    }

    public function managerRelationships(): HasMany
    {
        return $this->hasMany(ReportingRelationship::class, 'reports_to_employee_id');
    }

    public function reportsToEmployees(): BelongsToMany
    {
        $now = CarbonImmutable::now('UTC');

        return $this->belongsToMany(Employee::class, 'reporting_relationships', 'employee_id', 'reports_to_employee_id')
            ->withPivot(['id', 'relationship_type', 'status', 'effective_from', 'effective_to'])
            ->withTimestamps()
            ->wherePivot('status', '!=', 'cancelled')
            ->wherePivot('effective_from', '<=', $now)
            ->where(function (Builder $query) use ($now): void {
                $query->whereNull('reporting_relationships.effective_to')->orWhere('reporting_relationships.effective_to', '>', $now);
            });
    }

    public function directReports(): BelongsToMany
    {
        $now = CarbonImmutable::now('UTC');

        return $this->belongsToMany(Employee::class, 'reporting_relationships', 'reports_to_employee_id', 'employee_id')
            ->withPivot(['id', 'relationship_type', 'status', 'effective_from', 'effective_to'])
            ->withTimestamps()
            ->wherePivot('status', '!=', 'cancelled')
            ->wherePivot('effective_from', '<=', $now)
            ->where(function (Builder $query) use ($now): void {
                $query->whereNull('reporting_relationships.effective_to')->orWhere('reporting_relationships.effective_to', '>', $now);
            });
    }
}
