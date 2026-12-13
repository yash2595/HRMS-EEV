<?php

namespace App\Services\Employees;

use App\Http\Requests\Employees\StoreEmployeeAddressRequest;
use App\Http\Resources\Employees\EmployeeAddressResource;
use App\Http\Resources\Employees\EmployeeEmergencyContactResource;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class OnboardingAddressService
{
    public function __construct(
        private readonly OnboardingPersonalInformation $onboarding,
        private readonly OrganizationAudit $audit,
    ) {}

    public function show(User $actor): array
    {
        $employee = $actor->employee()->firstOrFail();
        Gate::forUser($actor)->authorize('viewAddresses', $employee);
        Gate::forUser($actor)->authorize('viewEmergencyContacts', $employee);
        $addresses = $employee->addresses()->whereNull('effective_to')->get()->keyBy('address_type');

        return [
            'current_address' => isset($addresses['current']) ? (new EmployeeAddressResource($addresses['current']))->resolve() : null,
            'permanent_address' => isset($addresses['permanent']) ? (new EmployeeAddressResource($addresses['permanent']))->resolve() : null,
            'emergency_contacts' => EmployeeEmergencyContactResource::collection($employee->emergencyContacts()->whereNull('effective_to')->orderByDesc('is_primary')->orderBy('id')->get())->resolve(),
            // Employee-level proof inventory, not a claimed link to an address row.
            'address_proofs' => $employee->documents()->where('document_type', 'address_proof')
                ->orderByDesc('id')->get(['id', 'verification_status'])->toArray(),
        ];
    }

    public function save(User $actor, array $input): array
    {
        $addressRules = (new StoreEmployeeAddressRequest)->rules();
        unset($addressRules['address_type']);
        $addressRules['proof_document_id'] = ['sometimes', 'nullable', 'integer', 'min:1'];
        $addressRules['postal_code'] = ['required', 'string', 'max:24'];
        $addressRules['country_code'] = ['required', 'string', 'size:2', 'regex:/^[A-Z]{2}$/D'];
        $fields = array_keys($addressRules);
        $rules = [
            'same_as_current_address' => ['required', 'boolean'],
            'current_address' => ['required', 'array:'.implode(',', $fields)],
            'permanent_address' => ['exclude_if:same_as_current_address,true', 'required_unless:same_as_current_address,true', 'array:'.implode(',', $fields)],
        ];
        foreach ($addressRules as $field => $fieldRules) {
            $rules['current_address.'.$field] = $fieldRules;
            $rules['permanent_address.'.$field] = array_merge(['exclude_if:same_as_current_address,true'], $fieldRules);
        }
        $validator = Validator::make($input, $rules);
        $validator->after(function ($validator) use ($input): void {
            if (array_diff(array_keys($input), ['same_as_current_address', 'current_address', 'permanent_address']) !== []) {
                $validator->errors()->add('address', 'Only approved address fields are accepted.');
            }
            foreach (['current_address', 'permanent_address'] as $key) {
                $address = $input[$key] ?? null;
                if (is_array($address) && ($address['country_code'] ?? null) === 'IN'
                    && preg_match('/^[1-9][0-9]{5}$/D', (string) ($address['postal_code'] ?? '')) !== 1) {
                    $validator->errors()->add($key.'.postal_code', 'Provide a valid six-digit PIN code.');
                }
            }
            if (filter_var($input['same_as_current_address'] ?? false, FILTER_VALIDATE_BOOLEAN)
                && array_key_exists('permanent_address', $input)) {
                $validator->errors()->add('permanent_address', 'Omit the permanent address when copying the current address.');
            }
        });
        $data = $validator->validate();
        $same = filter_var($data['same_as_current_address'], FILTER_VALIDATE_BOOLEAN);
        try {
            return DB::transaction(function () use ($actor, $data, $same): array {
                $employee = Employee::query()->where('user_id', $actor->id)->lockForUpdate()->firstOrFail();
                $user = User::query()->lockForUpdate()->findOrFail($actor->id);
                $this->onboarding->assertEditable($user, $employee);
                foreach (['current', 'permanent'] as $type) {
                    $attributes = $data[$type === 'permanent' && $same ? 'current_address' : $type.'_address'];
                    $explicitProof = array_key_exists('proof_document_id', $attributes);
                    $proofId = $attributes['proof_document_id'] ?? null;
                    unset($attributes['proof_document_id']);
                    $attributes += ['line_2' => null, 'locality' => null, 'district' => null];
                    $address = $employee->addresses()->where('address_type', $type)->whereNull('effective_to')->lockForUpdate()->first();
                    if ($address) {
                        Gate::forUser($user)->authorize('updateAddress', [$employee, $address]);
                        $address->fill($attributes);
                        // A changed address cannot silently retain evidence for its old contents.
                        if ($address->isDirty()) {
                            $address->proof_document_id = null;
                        }
                    } else {
                        Gate::forUser($user)->authorize('createAddress', $employee);
                        $address = $employee->addresses()->make($attributes + [
                            'address_type' => $type, 'effective_from' => now()->toDateString(),
                        ]);
                    }
                    if ($explicitProof) {
                        if ($proofId !== null) {
                            $document = $employee->documents()->whereKey($proofId)->lockForUpdate()->first();
                            if (! $document || $document->document_type !== 'address_proof'
                                || ! in_array($document->verification_status, ['pending', 'verified'], true)) {
                                throw ValidationException::withMessages(['proof_document_id' => 'Choose an available address proof belonging to this employee.']);
                            }
                            app(EmployeeDocumentService::class)->assertAvailableForLink($user, $employee, $document);
                        }
                        $address->proof_document_id = $proofId;
                    }
                    $address->save();
                    $this->audit->record($user, 'onboarding.address_saved', 'employee_address', $address->id, null, [
                        'employee_id' => $employee->id, 'address_type' => $type, 'fields' => array_keys($attributes),
                        'copied_current' => $type === 'permanent' && $same, 'proof_document_id' => $address->proof_document_id,
                    ]);
                }

                return $this->show($user);
            }, 3);
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new ConflictHttpException('An address already exists for this effective period.');
            }
            throw $e;
        }
    }
}
