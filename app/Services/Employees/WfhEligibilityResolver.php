<?php

namespace App\Services\Employees;

use App\Models\Employee;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class WfhEligibilityResolver
{
    public function isEligible(Employee $employee, CarbonInterface $at): bool
    {
        if ($employee->status !== 'active' || $employee->archived_at !== null || $employee->employment_ended_at !== null) {
            return false;
        }

        $user = $employee->user()->first();
        if ($user === null || $user->account_status !== 'active' || $user->trashed()) {
            return false;
        }

        $instant = CarbonImmutable::instance($at)->utc()->format('Y-m-d H:i:s.u');

        return $employee->wfhRequests()
            ->where('status', 'approved')
            ->where('starts_at_utc', '<=', $instant)
            ->where('ends_at_utc', '>', $instant)
            ->whereNull('revoked_at_utc')
            ->exists();
    }

    public function isEligibleForUpdate(Employee $employee, CarbonInterface $at): bool
    {
        if ($employee->status !== 'active' || $employee->archived_at !== null || $employee->employment_ended_at !== null) {
            return false;
        }

        $user = $employee->user()->first();
        if ($user === null || $user->account_status !== 'active' || $user->trashed()) {
            return false;
        }

        $instant = CarbonImmutable::instance($at)->utc()->format('Y-m-d H:i:s.u');

        return $employee->wfhRequests()
            ->where('status', 'approved')
            ->where('starts_at_utc', '<=', $instant)
            ->where('ends_at_utc', '>', $instant)
            ->whereNull('revoked_at_utc')
            ->lockForUpdate()
            ->get()
            ->isNotEmpty();
    }
}
