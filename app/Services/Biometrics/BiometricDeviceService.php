<?php

namespace App\Services\Biometrics;

use App\Models\BiometricDevice;
use App\Models\Office;
use App\Models\User;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class BiometricDeviceService
{
    public function __construct(
        private readonly BiometricAuthorizationService $authorization,
        private readonly OrganizationAudit $audit,
    ) {}

    public function devices(User $actor, int $perPage = 20): LengthAwarePaginator
    {
        $pageSize = max(1, min($perPage, 100));

        try {
            return $this->authorization->deviceQuery($actor, 'biometric.devices.manage')->paginate($pageSize);
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            // Team Leaders hold attendance.import.team but no device-manage
            // scope; they still need the device list to upload attendance.
            return $this->authorization->deviceQuery($actor, 'attendance.import')->paginate($pageSize);
        }
    }

    public function device(User $actor, int $deviceId): BiometricDevice
    {
        $currentActor = $this->authorization->activeActor($actor);
        $device = BiometricDevice::query()->with('office')->whereKey($deviceId)->firstOrFail();
        $this->authorization->assertDeviceScope($currentActor, 'biometric.devices.manage', $device);

        return $device;
    }

    public function history(User $actor, int $deviceId, int $perPage = 20): LengthAwarePaginator
    {
        $device = BiometricDevice::query()->whereKey($deviceId)->firstOrFail();
        $currentActor = $this->authorization->activeActor($actor);
        $this->authorization->assertDeviceScope($currentActor, 'biometric.devices.manage', $device);

        return DB::table('audit_logs')
            ->where('entity_type', 'biometric_device')
            ->where('entity_id', $device->id)
            ->orderByDesc('occurred_at_utc')->orderByDesc('id')
            ->paginate(max(1, min($perPage, 100)), [
                'id', 'actor_user_id', 'action', 'before_state', 'after_state', 'occurred_at_utc',
            ]);
    }

    public function register(User $actor, array $attributes): BiometricDevice
    {
        $data = Validator::make($attributes, [
            'office_id' => ['required', 'integer', 'min:1'],
            'code' => ['required', 'string', 'max:64', 'regex:/\A[A-Za-z0-9_-]+\z/'],
            'name' => ['required', 'string', 'max:120'],
            'manufacturer' => ['nullable', 'string', 'max:80'],
            'model' => ['nullable', 'string', 'max:80'],
            'serial_number' => ['nullable', 'string', 'max:120', 'regex:/\A[ -~]+\z/'],
            'source_timezone' => ['required', 'string', 'max:64'],
        ])->validate();

        if (! in_array($data['source_timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw ValidationException::withMessages(['source_timezone' => 'A valid IANA timezone is required.']);
        }

        return DB::transaction(function () use ($actor, $data): BiometricDevice {
            $office = Office::query()->whereKey($data['office_id'])->lockForUpdate()->first();
            if ($office === null || $office->status !== 'active' || $office->trashed()) {
                throw ValidationException::withMessages(['office_id' => 'An active office is required.']);
            }

            $currentActor = $this->authorization->activeActor($actor);
            $this->authorization->assertOfficeScope($currentActor, 'biometric.devices.manage', $office);

            try {
                $device = BiometricDevice::query()->create([
                    ...$data,
                    'registered_by_user_id' => $currentActor->id,
                    'status' => 'active',
                ]);
                $this->audit->record($currentActor, 'biometric.device_registered', 'biometric_device', $device->id, null, $this->auditState($device));
                // Auto-map office employees: external identifier = their
                // Employee ID (easy TimePro ID), no manual mapping step.
                app(BiometricMappingService::class)->autoMapDevice($currentActor, $device);


                return $device;
            } catch (QueryException $exception) {
                if ($exception->getCode() !== '23000') {
                    throw $exception;
                }

                throw ValidationException::withMessages(['device' => 'A device with this office code already exists.']);
            }
        }, 3);
    }

    public function archive(User $actor, int $deviceId): BiometricDevice
    {
        return DB::transaction(function () use ($actor, $deviceId): BiometricDevice {
            $device = BiometricDevice::query()->whereKey($deviceId)->lockForUpdate()->firstOrFail();
            $currentActor = $this->authorization->activeActor($actor);
            $this->authorization->assertDeviceScope($currentActor, 'biometric.devices.manage', $device);

            if ($device->status !== 'archived') {
                $before = $this->auditState($device);
                $device->status = 'archived';
                $device->archived_at = CarbonImmutable::now('UTC');
                $device->save();
                $device->tokens()->delete();
                $this->audit->record($currentActor, 'biometric.device_archived', 'biometric_device', $device->id, $before, $this->auditState($device));
            }

            return $device->refresh();
        }, 3);
    }

    public function updateConfiguration(User $actor, int $deviceId, array $attributes): BiometricDevice
    {
        return DB::transaction(function () use ($actor, $deviceId, $attributes): BiometricDevice {
            $device = BiometricDevice::query()->whereKey($deviceId)->lockForUpdate()->firstOrFail();
            $currentActor = $this->authorization->activeActor($actor);
            $this->authorization->assertDeviceScope($currentActor, 'biometric.devices.manage', $device);
            if ($device->status === 'archived') {
                throw ValidationException::withMessages(['device' => 'An archived device cannot be changed.']);
            }

            $data = Validator::make($attributes, [
                'name' => ['sometimes', 'required', 'string', 'max:120'],
                'manufacturer' => ['sometimes', 'nullable', 'string', 'max:80'],
                'model' => ['sometimes', 'nullable', 'string', 'max:80'],
                'serial_number' => ['sometimes', 'nullable', 'string', 'max:120', 'regex:/\A[ -~]+\z/'],
                'source_timezone' => ['sometimes', 'required', 'string', 'max:64'],
                'status' => ['sometimes', 'required', 'in:active,inactive,maintenance'],
            ])->validate();
            if ($data === []) {
                throw ValidationException::withMessages(['device' => 'At least one configuration field must be supplied.']);
            }
            if (isset($data['source_timezone']) && ! in_array($data['source_timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
                throw ValidationException::withMessages(['source_timezone' => 'A valid IANA timezone is required.']);
            }

            $before = $this->auditState($device);
            $device->fill($data);
            $device->save();
            if ($device->status !== 'active') {
                $device->tokens()->delete();
            }
            $this->audit->record($currentActor, 'biometric.device_configuration_updated', 'biometric_device', $device->id, $before, $this->auditState($device));

            return $device->refresh();
        }, 3);
    }

    /** @return array<string, mixed> */
    private function auditState(BiometricDevice $device): array
    {
        return $device->only(['id', 'office_id', 'code', 'name', 'manufacturer', 'model', 'serial_number', 'source_timezone', 'status', 'archived_at']);
    }
}
