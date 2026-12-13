<?php

namespace App\Services\Employees;

use App\Models\Employee;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class OfficialDutyEligibilityResolver
{
    public function approvedFieldAccessId(Employee $employee, CarbonInterface $at): ?int
    {
        $employee = Employee::query()->with('user')->whereKey($employee->getKey())->first();
        if ($employee === null) {
            return null;
        }
        if ($employee->status !== 'active' || $employee->archived_at !== null || $employee->employment_ended_at !== null) {
            return null;
        }
        $user = $employee->user;
        if ($user === null || ! $user->canCompleteAuthentication()) {
            return null;
        }
        $instant = CarbonImmutable::instance($at)->utc()->format('Y-m-d H:i:s.u');
        $id = DB::table('official_duty_requests as requests')
            ->join('official_duty_intervals as intervals', 'intervals.official_duty_request_id', '=', 'requests.id')
            ->where('requests.employee_id', $employee->id)
            ->where('requests.status', 'approved')->where('requests.field_access_approved', true)
            ->where('intervals.starts_at_utc', '<=', $instant)->where('intervals.ends_at_utc', '>', $instant)
            ->orderBy('requests.id')->value('requests.id');

        return $id === null ? null : (int) $id;
    }

    public function isApprovedRequestEffective(Employee $employee, int $requestId, CarbonInterface $at): bool
    {
        return $this->approvedFieldAccessId($employee, $at) === $requestId;
    }
}
