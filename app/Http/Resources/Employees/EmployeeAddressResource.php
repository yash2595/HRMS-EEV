<?php

namespace App\Http\Resources\Employees;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeAddressResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'proof_document_id' => $this->proof_document_id,
            'address_type' => $this->address_type,
            'line_1' => $this->line_1,
            'line_2' => $this->line_2,
            'locality' => $this->locality,
            'city' => $this->city,
            'district' => $this->district,
            'state' => $this->state,
            'postal_code' => $this->postal_code,
            'country_code' => $this->country_code,
            'effective_from' => $this->effective_from?->toDateString(),
            'effective_to' => $this->effective_to?->toDateString(),
            'verification_status' => $this->verification_status,
        ];
    }
}
