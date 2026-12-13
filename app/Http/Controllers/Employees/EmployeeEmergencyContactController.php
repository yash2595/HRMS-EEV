<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Http\Requests\Employees\StoreEmployeeEmergencyContactRequest;
use App\Http\Requests\Employees\UpdateEmployeeEmergencyContactRequest;
use App\Http\Resources\Employees\EmployeeEmergencyContactResource;
use App\Models\Employee;
use App\Models\EmployeeEmergencyContact;
use App\Services\Employees\EmployeeEmergencyContactService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class EmployeeEmergencyContactController extends Controller
{
    public function index(Employee $employee): AnonymousResourceCollection
    {
        Gate::authorize('viewEmergencyContacts', $employee);

        $contacts = $employee->emergencyContacts()
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->paginate(15);

        return EmployeeEmergencyContactResource::collection($contacts);
    }

    public function store(
        StoreEmployeeEmergencyContactRequest $request,
        Employee $employee,
        EmployeeEmergencyContactService $service,
    ): EmployeeEmergencyContactResource {
        try {
            $contact = $service->create($employee, $request->validated());
        } catch (QueryException $exception) {
            $this->rethrowContactConflict($exception);
        }

        return new EmployeeEmergencyContactResource($contact);
    }

    public function update(
        UpdateEmployeeEmergencyContactRequest $request,
        Employee $employee,
        EmployeeEmergencyContact $record,
        EmployeeEmergencyContactService $service,
    ): EmployeeEmergencyContactResource {
        $contact = $employee->emergencyContacts()->whereKey($record->getKey())->firstOrFail();
        Gate::authorize('updateEmergencyContact', [$employee, $contact]);

        try {
            $contact = $service->update($employee, $contact, $request->validated());
        } catch (QueryException $exception) {
            $this->rethrowContactConflict($exception);
        }

        return new EmployeeEmergencyContactResource($contact);
    }

    public function destroy(
        Employee $employee,
        EmployeeEmergencyContact $record,
        EmployeeEmergencyContactService $service,
    ): JsonResponse {
        $contact = $employee->emergencyContacts()->whereKey($record->getKey())->firstOrFail();
        Gate::authorize('deleteEmergencyContact', [$employee, $contact]);

        $service->close($employee, $contact);

        return new JsonResponse(null, 204);
    }

    private function rethrowContactConflict(QueryException $exception): never
    {
        $message = $exception->getMessage();

        if (
            str_contains($message, 'employee_active_primary_emergency_unique')
            || str_contains($message, 'employee_emergency_identity_unique')
        ) {
            throw new ConflictHttpException('The emergency contact conflicts with an active primary or existing record.', $exception);
        }

        throw $exception;
    }
}
