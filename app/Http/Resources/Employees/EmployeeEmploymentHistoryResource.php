<?php

namespace App\Http\Resources\Employees;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeEmploymentHistoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_name' => $this->company_name,
            'company_address' => $this->company_address,
            'joined_on' => $this->joined_on?->toDateString(),
            'left_on' => $this->left_on?->toDateString(),
            'designation' => $this->designation,
            'department' => $this->department,
            'reporting_manager_name' => $this->reporting_manager_name,
            'reporting_manager_email' => $this->reporting_manager_email,
            'reporting_manager_phone' => $this->reporting_manager_phone,
            'last_drawn_annual_ctc' => $this->last_drawn_annual_ctc,
            'last_drawn_monthly_ctc' => $this->last_drawn_monthly_ctc,
            'last_drawn_in_hand_salary' => $this->last_drawn_in_hand_salary,
            'currency' => $this->currency,
        ];
    }
}
