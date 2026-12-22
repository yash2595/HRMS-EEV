<?php

namespace App\Http\Resources;

use App\Services\Employees\EmployeeOfficeAssignmentResolver;
use App\Services\Employees\EmployeeOnboardingService;
use App\Services\Employees\InitialOrganizationSetupService;
use App\Services\Employees\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AuthenticatedUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $employee = $this->employee;
        $designation = $employee?->designation;
        $office = $employee === null ? null : app(EmployeeOfficeAssignmentResolver::class)
            ->officeAt($employee, CarbonImmutable::now('UTC'));
        $workspaceContext = app(WorkspaceContext::class);
        $workspaces = $workspaceContext->workspacesFor($this->resource);

        return [
            'id' => (int) $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'roles' => collect($workspaces)->pluck('name')->sort()->values(),
            'workspaces' => $workspaces,
            'active_workspace' => $workspaceContext->activeWorkspace($request, $this->resource, $workspaces),
            'initial_setup_required' => app(InitialOrganizationSetupService::class)->isPending($request, $this->resource),
            'onboarding_stage' => $request->attributes->get('onboarding.stage.'.$this->resource->getKey())
                ?? app(EmployeeOnboardingService::class)->stage($this->resource),
            'employee' => $employee === null ? null : [
                'id' => (int) $employee->id,
                'employee_number' => $employee->employee_number,
                'easy_timepro_id' => $employee->employee_number,
                'designation' => $designation?->name,
                'department' => $designation?->department?->name,
                'office_id' => $office?->getKey() === null ? null : (int) $office->getKey(),
                'office' => $office?->name,
            ],
        ];
    }
}
