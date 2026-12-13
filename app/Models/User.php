<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Services\Employees\WorkspaceContext;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable
{
    protected $guard_name = 'web';

    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable, SoftDeletes, TwoFactorAuthenticatable {
        hasPermissionTo as protected hasPermissionToAcrossAssignedRoles;
        assignRole as protected assignExplicitRoles;
    }

    public function assignRole(...$roles)
    {
        $this->assignExplicitRoles(...$roles);
        if ($this->hasRole('Manager', 'web')) {
            $this->assignExplicitRoles('Team Leader', 'Employee');
        }
        if ($this->exists) {
            app(WorkspaceContext::class)->forgetAssignedRolesCache((int) $this->getKey());
        }

        return $this;
    }

    public function hasPermissionTo($permission, ?string $guardName = null): bool
    {
        $request = app('request');

        if ($request->is('api/*')) {
            return app(WorkspaceContext::class)->allowsPermission($this, $permission, $guardName);
        }

        return $this->hasPermissionToAcrossAssignedRoles($permission, $guardName);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'account_status' => 'string',
            'email_verified_at' => 'datetime',
            'must_change_password' => 'boolean',
            'temporary_password_expires_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function canAuthenticate(): bool
    {
        return $this->canCompleteAuthentication() && $this->two_factor_confirmed_at === null;
    }

    public function canCompleteAuthentication(): bool
    {
        if (
            $this->trashed()
            || $this->account_status !== 'active'
            || $this->email_verified_at === null
            || $this->must_change_password
            || ($this->temporary_password_expires_at !== null && $this->temporary_password_expires_at->isPast())
        ) {
            return false;
        }

        $employee = $this->relationLoaded('employee')
            ? $this->getRelation('employee')
            : $this->employee()->first();

        return $employee instanceof Employee
            && $employee->status === 'active'
            && $employee->archived_at === null
            && $employee->employment_ended_at === null;
    }

    public function canRecoverPassword(): bool
    {
        if (
            $this->trashed()
            || $this->account_status !== 'active'
            || $this->email_verified_at === null
            || $this->must_change_password
            || ($this->temporary_password_expires_at !== null && $this->temporary_password_expires_at->isPast())
        ) {
            return false;
        }

        $employee = $this->relationLoaded('employee')
            ? $this->getRelation('employee')
            : $this->employee()->first();

        return $employee instanceof Employee
            && $employee->status === 'active'
            && $employee->archived_at === null
            && $employee->employment_ended_at === null;
    }

    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    public function employeeInvitations(): HasMany
    {
        return $this->hasMany(EmployeeInvitation::class);
    }

    public function issuedEmployeeInvitations(): HasMany
    {
        return $this->hasMany(EmployeeInvitation::class, 'issued_by_user_id');
    }

    public function issuedShiftAssignments(): HasMany
    {
        return $this->hasMany(EmployeeShiftAssignment::class, 'assigned_by_user_id');
    }

    public function assignedTeamLeadAssignments(): HasMany
    {
        return $this->hasMany(TeamLeadAssignment::class, 'assigned_by_user_id');
    }

    public function submittedWfhRequests(): HasMany
    {
        return $this->hasMany(EmployeeWfhRequest::class, 'requested_by_user_id');
    }

    public function registeredDesktopDevices(): HasMany
    {
        return $this->hasMany(DesktopDevice::class, 'registered_by_user_id');
    }

    public function revokedDesktopDevices(): HasMany
    {
        return $this->hasMany(DesktopDevice::class, 'revoked_by_user_id');
    }
}
