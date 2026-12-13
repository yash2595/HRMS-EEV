<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Http\Requests\Employees\StoreEmployeeAddressRequest;
use App\Http\Requests\Employees\UpdateEmployeeAddressRequest;
use App\Http\Resources\Employees\EmployeeAddressResource;
use App\Models\Employee;
use App\Models\EmployeeAddress;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class EmployeeAddressController extends Controller
{
    public function index(Employee $employee): AnonymousResourceCollection
    {
        Gate::authorize('viewAddresses', $employee);

        $addresses = $employee->addresses()
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->paginate(15);

        return EmployeeAddressResource::collection($addresses);
    }

    public function store(StoreEmployeeAddressRequest $request, Employee $employee): EmployeeAddressResource
    {
        $attributes = $request->validated();
        $attributes += [
            'country_code' => 'IN',
            'effective_from' => now()->toDateString(),
        ];

        try {
            $address = $employee->addresses()->make($attributes);
            $address->verification_status = 'unverified';
            $address->save();
        } catch (QueryException $exception) {
            $this->rethrowAddressConflict($exception);
        }

        return new EmployeeAddressResource($address);
    }

    public function update(
        UpdateEmployeeAddressRequest $request,
        Employee $employee,
        EmployeeAddress $record,
    ): EmployeeAddressResource {
        $addresses = $employee->addresses();
        $address = $addresses->whereKey($record->getKey())->firstOrFail();
        Gate::authorize('updateAddress', [$employee, $address]);

        try {
            $attributes = $request->validated();
            $address->fill($attributes);
            if ($address->isDirty() && $address->getAttribute('proof_document_id') !== null) {
                $address->setAttribute('proof_document_id', null);
            }
            $updatedAt = now();
            $changes = $address->getDirty() + ['updated_at' => $updatedAt];
            $updated = $addresses->whereKey($address->getKey())
                ->where('verification_status', 'unverified')
                ->whereNull('effective_to')
                ->update($changes);

            if ($updated !== 1) {
                throw new ConflictHttpException('This address is no longer editable.');
            }

            $address->forceFill($attributes);
            $address->setAttribute('updated_at', $updatedAt);
        } catch (QueryException $exception) {
            $this->rethrowAddressConflict($exception);
        }

        return new EmployeeAddressResource($address);
    }

    public function destroy(Employee $employee, EmployeeAddress $record): JsonResponse
    {
        $addresses = $employee->addresses();
        $address = $addresses->whereKey($record->getKey())->firstOrFail();
        Gate::authorize('deleteAddress', [$employee, $address]);

        $endDate = now()->toDateString();
        $effectiveFrom = $address->effective_from?->toDateString();

        if ($effectiveFrom !== null && $endDate < $effectiveFrom) {
            $endDate = $effectiveFrom;
        }

        $updatedAt = now();
        $updated = $addresses->whereKey($address->getKey())
            ->where('verification_status', 'unverified')
            ->whereNull('effective_to')
            ->update([
                'effective_to' => $endDate,
                'updated_at' => $updatedAt,
            ]);

        if ($updated !== 1) {
            throw new ConflictHttpException('This address is no longer eligible for closure.');
        }

        $address->setAttribute('effective_to', $endDate);
        $address->setAttribute('updated_at', $updatedAt);

        return new JsonResponse(null, 204);
    }

    private function rethrowAddressConflict(QueryException $exception): never
    {
        $message = $exception->getMessage();

        if (
            str_contains($message, 'employee_active_address_type_unique')
            || str_contains($message, 'employee_address_period_unique')
        ) {
            throw new ConflictHttpException('An address of this type already exists for the effective period.', $exception);
        }

        throw $exception;
    }
}
