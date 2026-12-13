<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Http\Requests\Employees\StoreEmployeeEducationRecordRequest;
use App\Http\Requests\Employees\UpdateEmployeeEducationRecordRequest;
use App\Http\Resources\Employees\EmployeeEducationRecordResource;
use App\Models\Employee;
use App\Models\EmployeeEducationRecord;
use App\Services\Employees\EmployeeEducationRecordService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class EmployeeEducationRecordController extends Controller
{
    public function index(Employee $employee): AnonymousResourceCollection
    {
        Gate::authorize('viewEducationRecords', $employee);

        $records = $employee->educationRecords()
            ->orderByDesc('passing_year')
            ->orderByDesc('id')
            ->paginate(15);

        return EmployeeEducationRecordResource::collection($records);
    }

    public function store(
        StoreEmployeeEducationRecordRequest $request,
        Employee $employee,
        EmployeeEducationRecordService $service,
    ): EmployeeEducationRecordResource {
        try {
            $record = $service->create($employee, $request->validated());
        } catch (QueryException $exception) {
            $this->rethrowIdentityConflict($exception);
        }

        return new EmployeeEducationRecordResource($record);
    }

    public function update(
        UpdateEmployeeEducationRecordRequest $request,
        Employee $employee,
        EmployeeEducationRecord $record,
        EmployeeEducationRecordService $service,
    ): EmployeeEducationRecordResource {
        $record = $employee->educationRecords()->whereKey($record->getKey())->firstOrFail();
        Gate::authorize('updateEducationRecord', [$employee, $record]);

        try {
            $record = $service->update($employee, $record, $request->validated());
        } catch (QueryException $exception) {
            $this->rethrowIdentityConflict($exception);
        }

        return new EmployeeEducationRecordResource($record);
    }

    public function destroy(
        Employee $employee,
        EmployeeEducationRecord $record,
        EmployeeEducationRecordService $service,
    ): JsonResponse {
        $record = $employee->educationRecords()->whereKey($record->getKey())->firstOrFail();
        Gate::authorize('deleteEducationRecord', [$employee, $record]);
        $service->delete($employee, $record);

        return new JsonResponse(null, 204);
    }

    private function rethrowIdentityConflict(QueryException $exception): never
    {
        if (str_contains($exception->getMessage(), 'employee_education_identity_unique')) {
            throw new ConflictHttpException('This education record already exists for the employee.', $exception);
        }

        throw $exception;
    }
}
