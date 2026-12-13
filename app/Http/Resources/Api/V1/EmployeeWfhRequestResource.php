<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeWfhRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee' => $this->whenLoaded('employee', fn (): array => [
                'id' => $this->employee->id,
                'employee_number' => $this->employee->employee_number,
            ]),
            'period_type' => $this->period_type,
            'reason' => $this->reason,
            'work_timezone' => $this->work_timezone,
            'starts_at_utc' => $this->starts_at_utc?->toISOString(),
            'ends_at_utc' => $this->ends_at_utc?->toISOString(),
            'status' => $this->status,
            'requested_at_utc' => $this->requested_at_utc?->toISOString(),
            'decision' => $this->when($this->decided_at_utc !== null, fn (): array => [
                'by' => $this->decidedBy?->name,
                'at_utc' => $this->decided_at_utc?->toISOString(),
                'reason' => $this->decision_reason,
            ]),
            'cancellation' => $this->when($this->cancelled_at_utc !== null, fn (): array => [
                'by' => $this->cancelledBy?->name,
                'at_utc' => $this->cancelled_at_utc?->toISOString(),
                'reason' => $this->cancellation_reason,
            ]),
            'revocation' => $this->when($this->revoked_at_utc !== null, fn (): array => [
                'by' => $this->revokedBy?->name,
                'at_utc' => $this->revoked_at_utc?->toISOString(),
                'reason' => $this->revocation_reason,
            ]),
        ];
    }
}
