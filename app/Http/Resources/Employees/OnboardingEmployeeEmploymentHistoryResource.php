<?php

namespace App\Http\Resources\Employees;

use Illuminate\Http\Request;

class OnboardingEmployeeEmploymentHistoryResource extends EmployeeEmploymentHistoryResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return parent::toArray($request) + [
            'onboarding_sort_order' => $this->onboarding_sort_order,
            'experience_kind' => $this->experience_kind,
        ];
    }
}
