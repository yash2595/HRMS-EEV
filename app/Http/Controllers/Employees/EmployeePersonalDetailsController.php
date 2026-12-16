<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Http\Requests\Employees\UpdateEmployeePersonalDetailsRequest;
use App\Http\Resources\Employees\EmployeePersonalDetailResource;
use App\Models\Employee;
use App\Models\EmployeePersonalDetail;
use Illuminate\Support\Facades\Gate;

class EmployeePersonalDetailsController extends Controller
{
    public function show(Employee $employee): EmployeePersonalDetailResource
    {
        Gate::authorize('viewProfile', $employee);

        return new EmployeePersonalDetailResource(
            $employee->personalDetails ?? new EmployeePersonalDetail,
        );
    }

    public function update(
        UpdateEmployeePersonalDetailsRequest $request,
        Employee $employee,
    ): EmployeePersonalDetailResource {
        $personalDetails = $employee->personalDetails()->updateOrCreate([], $request->validated());

        // Master Drive details snapshot, new versioned file (Admin-only,
        // append-only, queued). No-op while disabled/unchanged.
        app(\App\Services\Drive\EmployeeDriveSyncService::class)
            ->queueSnapshot($employee, $request->user());

        return new EmployeePersonalDetailResource($personalDetails);
    }
}
