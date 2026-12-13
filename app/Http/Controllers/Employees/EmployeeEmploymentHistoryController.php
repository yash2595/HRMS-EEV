<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Http\Requests\Employees\StoreEmployeeEmploymentHistoryRequest;
use App\Http\Requests\Employees\UpdateEmployeeEmploymentHistoryRequest;
use App\Http\Resources\Employees\EmployeeEmploymentHistoryResource;
use App\Models\Employee;
use App\Models\EmployeeEmploymentHistory;
use App\Services\Employees\EmployeeEmploymentHistoryService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class EmployeeEmploymentHistoryController extends Controller
{
    public function index(Employee $employee): AnonymousResourceCollection
    {
        Gate::authorize('viewEmploymentHistory', $employee);

        $records = $employee->employmentHistory()
            ->orderByDesc('joined_on')
            ->orderByDesc('id')
            ->paginate(15);

        return EmployeeEmploymentHistoryResource::collection($records);
    }

    public function store(
        StoreEmployeeEmploymentHistoryRequest $request,
        Employee $employee,
        EmployeeEmploymentHistoryService $service,
    ): EmployeeEmploymentHistoryResource {
        $record = $service->create($employee, $request->validated());

        return new EmployeeEmploymentHistoryResource($record);
    }

    public function update(
        UpdateEmployeeEmploymentHistoryRequest $request,
        Employee $employee,
        EmployeeEmploymentHistory $record,
        EmployeeEmploymentHistoryService $service,
    ): EmployeeEmploymentHistoryResource {
        $record = $employee->employmentHistory()->whereKey($record->getKey())->firstOrFail();
        Gate::authorize('updateEmploymentHistory', [$employee, $record]);
        $record = $service->update($employee, $record, $request->validated());

        return new EmployeeEmploymentHistoryResource($record);
    }
}
