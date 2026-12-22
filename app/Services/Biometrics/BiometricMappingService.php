<?php

namespace App\Services\Biometrics;

use App\Models\BiometricDevice;
use App\Models\BiometricDeviceEmployeeMapping;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeOfficeAssignmentResolver;
use App\Services\Employees\OrganizationAudit;
use App\Support\EasyTimeProId;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class BiometricMappingService
{
    public function __construct(
        private readonly BiometricAuthorizationService $authorization,
        private readonly OrganizationAudit $audit,
        private readonly EmployeeOfficeAssignmentResolver $officeAssignments,
    ) {}

    public function history(User $actor, int $deviceId, int $perPage = 20): LengthAwarePaginator
    {
        $currentActor = $this->authorization->activeActor($actor);
        $device = BiometricDevice::query()->whereKey($deviceId)->firstOrFail();
        $this->authorization->assertDeviceScope($currentActor, 'biometric.mappings.manage', $device);

        return BiometricDeviceEmployeeMapping::query()->with(['employee.designation', 'assignedBy'])
            ->where('device_id', $device->id)->orderByDesc('effective_from')->orderByDesc('id')
            ->paginate(max(1, min($perPage, 100)));
    }

    public function assign(User $actor, int $deviceId, int $employeeId, string $externalIdentifier, string $effectiveFrom, ?string $effectiveTo = null): BiometricDeviceEmployeeMapping
    {
        Validator::make([
            'external_identifier' => $externalIdentifier,
            'effective_from' => $effectiveFrom,
            'effective_to' => $effectiveTo,
        ], [
            'external_identifier' => ['required', 'string', 'max:128', 'regex:/\A[ -~]+\z/'],
            'effective_from' => ['required', 'date_format:Y-m-d H:i:s'],
            'effective_to' => ['nullable', 'date_format:Y-m-d H:i:s', 'after:effective_from'],
        ])->validate();

        $from = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $effectiveFrom, 'UTC');
        $to = $effectiveTo === null ? null : CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $effectiveTo, 'UTC');

        return DB::transaction(function () use ($actor, $deviceId, $employeeId, $externalIdentifier, $from, $to): BiometricDeviceEmployeeMapping {
            $device = BiometricDevice::query()->whereKey($deviceId)->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now('UTC');
            $this->refreshMappingStatusesForDevice($device->id, $now);
            $employee = Employee::query()->with('designation')->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            $currentActor = $this->authorization->activeActor($actor);
            $this->authorization->assertEmployeeScope($currentActor, 'biometric.mappings.manage', $device, $employee, $from);

            if ($device->status !== 'active' || $device->archived_at !== null) {
                throw ValidationException::withMessages(['device' => 'Mappings require an active device.']);
            }
            if ($this->officeAssignments->officeIdAt($employee, $from) !== (int) $device->office_id) {
                throw ValidationException::withMessages(['employee' => 'The employee must belong to the device office.']);
            }
            if ($from->lessThan(CarbonImmutable::parse($employee->employment_started_at, 'UTC')->startOfDay())) {
                throw ValidationException::withMessages(['effective_from' => 'A mapping cannot precede employment.']);
            }
            if ($employee->employment_ended_at !== null) {
                $employmentEnd = CarbonImmutable::parse($employee->employment_ended_at, 'UTC')->endOfDay();
                if ($from->greaterThan($employmentEnd) || ($to !== null && $to->greaterThan($employmentEnd->addMicrosecond()))) {
                    throw ValidationException::withMessages(['effective_to' => 'A mapping cannot extend beyond employment.']);
                }
            }

            $activeAtOrAfterNow = $to === null || $to->greaterThan($now);
            if ($activeAtOrAfterNow && ($employee->status !== 'active' || $employee->archived_at !== null || $employee->employment_ended_at !== null)) {
                throw ValidationException::withMessages(['employee' => 'Current or future mappings require an active employee.']);
            }

            $overlap = BiometricDeviceEmployeeMapping::query()
                ->where('device_id', $device->id)
                ->where('status', '!=', 'cancelled')
                ->where(function ($query) use ($externalIdentifier, $employee): void {
                    $query->where('external_employee_identifier', $externalIdentifier)
                        ->orWhere('employee_id', $employee->id);
                })
                ->when($to !== null, fn ($query) => $query->where('effective_from', '<', $to))
                ->where(function ($query) use ($from): void {
                    $query->whereNull('effective_to')->orWhere('effective_to', '>', $from);
                })
                ->exists();

            if ($overlap) {
                throw ValidationException::withMessages(['mapping' => 'This employee or device identifier has an overlapping mapping period.']);
            }

            $status = $to !== null && $to->lessThanOrEqualTo($now)
                ? 'ended'
                : ($from->greaterThan($now) ? 'scheduled' : 'active');

            try {
                $mapping = BiometricDeviceEmployeeMapping::query()->create([
                    'device_id' => $device->id,
                    'employee_id' => $employee->id,
                    'assigned_by_user_id' => $currentActor->id,
                    'external_employee_identifier' => $externalIdentifier,
                    'effective_from' => $from,
                    'effective_to' => $to,
                    'status' => $status,
                ]);
                $this->audit->record($currentActor, 'biometric.employee_mapping_assigned', 'biometric_employee_mapping', $mapping->id, null, $this->auditState($mapping));

                return $mapping;
            } catch (QueryException $exception) {
                if ($exception->getCode() !== '23000') {
                    throw $exception;
                }

                throw ValidationException::withMessages(['mapping' => 'The mapping conflicts with an existing identity or effective period.']);
            }
        }, 3);
    }


    /**
     * Auto-create the biometric mapping from the employee's ID itself
     * (easy TimePro ID = HRMS Employee ID, Yash 2026-12-17): every
     * active device in the employee's office gets a mapping whose
     * external identifier is exactly that ID. Idempotent — an existing
     * overlapping mapping for the employee/device is left untouched.
     * Runs inside the caller's transaction (provisioning / device
     * registration / Admin ID change).
     *
     * @return int mappings created
     */
    public function autoMapEmployee(User $actor, Employee $employee): int
    {
        if ($employee->office_id === null || trim((string) $employee->employee_number) === '') {
            return 0;
        }
        $created = 0;
        $devices = BiometricDevice::query()
            ->where('office_id', $employee->office_id)
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->lockForUpdate()->get();
        foreach ($devices as $device) {
            $created += $this->autoMapPair($actor, $device, $employee);
        }

        return $created;
    }

    /** Auto-map every active employee of the device office (new device). */
    public function autoMapDevice(User $actor, BiometricDevice $device): int
    {
        if ($device->status !== 'active' || $device->archived_at !== null) {
            return 0;
        }
        $created = 0;
        $employees = Employee::query()
            ->where('office_id', $device->office_id)
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->whereNull('employment_ended_at')
            ->lockForUpdate()->get();
        foreach ($employees as $employee) {
            if (trim((string) $employee->employee_number) !== '') {
                $created += $this->autoMapPair($actor, $device, $employee);
            }
        }

        return $created;
    }

    private function autoMapPair(User $actor, BiometricDevice $device, Employee $employee): int
    {
        // Effective from the start of the joining day (IST) so the
        // first punch/import row of day one already matches.
        $from = CarbonImmutable::parse($employee->employment_started_at->toDateString(), 'Asia/Kolkata')
            ->startOfDay()->setTimezone('UTC');
        $overlap = BiometricDeviceEmployeeMapping::query()
            ->where('device_id', $device->id)
            ->where('status', '!=', 'cancelled')
            ->where(function ($query) use ($employee): void {
                $query->where('employee_id', $employee->id)
                    ->orWhereRaw('LOWER(external_employee_identifier) = ?', [EasyTimeProId::identityKey((string) $employee->employee_number)]);
            })
            ->where(function ($query) use ($from): void {
                $query->whereNull('effective_to')->orWhere('effective_to', '>', $from);
            })
            ->exists();
        if ($overlap) {
            return 0;
        }
        $now = CarbonImmutable::now('UTC');
        $mapping = BiometricDeviceEmployeeMapping::query()->create([
            'device_id' => $device->id,
            'employee_id' => $employee->id,
            'assigned_by_user_id' => $actor->id,
            'external_employee_identifier' => (string) $employee->employee_number,
            'effective_from' => $from,
            'effective_to' => null,
            'status' => $from->greaterThan($now) ? 'scheduled' : 'active',
        ]);
        $this->audit->record($actor, 'biometric.employee_mapping_auto_created', 'biometric_employee_mapping', $mapping->id, null, $this->auditState($mapping));

        return 1;
    }

    /**
     * Admin changed the employee's ID: point every live mapping at the
     * new ID so future punches/import keep matching. Ended/cancelled
     * history stays as it was.
     */
    public function syncExternalIdentifier(User $actor, Employee $employee, string $oldId, string $newId): int
    {
        $updated = 0;
        $mappings = BiometricDeviceEmployeeMapping::query()
            ->where('employee_id', $employee->id)
            ->whereIn('status', ['active', 'scheduled'])
            ->lockForUpdate()->get();
        foreach ($mappings as $mapping) {
            if (EasyTimeProId::identityKey((string) $mapping->external_employee_identifier) !== EasyTimeProId::identityKey($oldId)) {
                continue;
            }
            $before = $this->auditState($mapping);
            $mapping->external_employee_identifier = $newId;
            $mapping->save();
            $this->audit->record($actor, 'biometric.employee_mapping_identifier_synced', 'biometric_employee_mapping', $mapping->id, $before, $this->auditState($mapping));
            $updated++;
        }

        return $updated;
    }

    private function refreshMappingStatusesForDevice(int $deviceId, CarbonImmutable $now): void
    {
        $base = BiometricDeviceEmployeeMapping::query()->where('device_id', $deviceId);

        (clone $base)->whereIn('status', ['active', 'scheduled'])
            ->whereNotNull('effective_to')
            ->where('effective_to', '<=', $now)
            ->update(['status' => 'ended', 'updated_at' => $now]);

        (clone $base)->where('status', 'scheduled')
            ->where('effective_from', '<=', $now)
            ->where(function ($query) use ($now): void {
                $query->whereNull('effective_to')->orWhere('effective_to', '>', $now);
            })
            ->update(['status' => 'active', 'updated_at' => $now]);
    }

    public function cancelScheduled(User $actor, int $mappingId): BiometricDeviceEmployeeMapping
    {
        $identity = BiometricDeviceEmployeeMapping::query()->whereKey($mappingId)->firstOrFail();

        return DB::transaction(function () use ($actor, $identity): BiometricDeviceEmployeeMapping {
            $device = BiometricDevice::query()->whereKey($identity->device_id)->lockForUpdate()->firstOrFail();
            $mapping = BiometricDeviceEmployeeMapping::query()->whereKey($identity->id)->lockForUpdate()->firstOrFail();
            $currentActor = $this->authorization->activeActor($actor);
            $employee = Employee::query()->with('designation')->whereKey($mapping->employee_id)->firstOrFail();
            $this->authorization->assertEmployeeScope($currentActor, 'biometric.mappings.manage', $device, $employee);

            if ($mapping->status !== 'scheduled' || ! $mapping->effective_from->isFuture()) {
                throw ValidationException::withMessages(['mapping' => 'Only a future scheduled mapping can be cancelled.']);
            }

            $before = $this->auditState($mapping);
            $mapping->status = 'cancelled';
            $mapping->save();
            $this->audit->record($currentActor, 'biometric.employee_mapping_cancelled', 'biometric_employee_mapping', $mapping->id, $before, $this->auditState($mapping));

            return $mapping->refresh();
        }, 3);
    }

    /** @return array<string, mixed> */
    private function auditState(BiometricDeviceEmployeeMapping $mapping): array
    {
        return $mapping->only(['id', 'device_id', 'employee_id', 'assigned_by_user_id', 'external_employee_identifier', 'effective_from', 'effective_to', 'status']);
    }
}
