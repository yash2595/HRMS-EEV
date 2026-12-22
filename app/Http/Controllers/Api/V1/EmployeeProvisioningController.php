<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Employees\StoreProvisionedEmployeeRequest;
use App\Services\Employees\EmployeeProvisioningService;
use App\Support\VersionedCache;
use Illuminate\Http\JsonResponse;

class EmployeeProvisioningController extends Controller
{
    public function store(
        StoreProvisionedEmployeeRequest $request,
        EmployeeProvisioningService $provisioning,
    ): JsonResponse {
        $result = $provisioning->provision($request->user(), $request->validated());
        VersionedCache::bump('dir_ver');
        VersionedCache::bump('chart_ver');
        $employee = $result['employee'];
        $user = $result['user'];
        $invitation = $result['invitation'];

        return response()->json([
            'message' => 'Employee provisioned.',
            'data' => [
                'employee_id' => (int) $employee->getKey(),
                'employee_number' => $employee->employee_number,
                'easy_timepro_id' => $employee->employee_number,
                'full_name' => $user->name,
                'official_email' => $user->email,
                'account_status' => $user->account_status,
                'role' => $request->validated('role') ?? 'Employee',
                'department_id' => (int) $request->validated('department_id'),
                'designation_id' => (int) $employee->designation_id,
                'office_id' => $employee->office_id === null ? null : (int) $employee->office_id,
                'reporting_manager_employee_id' => $request->validated('reporting_manager_employee_id') === null ? null : (int) $request->validated('reporting_manager_employee_id'),
                'team_id' => $request->validated('team_id') === null ? null : (int) $request->validated('team_id'),
                'joining_date' => $employee->employment_started_at?->toDateString(),
                'pre_onboarding_date' => $employee->pre_onboarding_date?->toDateString(),
                'employment_type' => $employee->employment_type,
                'invitation_id' => (int) $invitation->getKey(),
                'invitation_status' => $invitation->status,
                'invitation_delivery_status' => $result['delivery_status'] ?? 'sent',
                'delivery_status' => $result['delivery_status'] ?? 'sent',
                'invitation_expires_at' => $invitation->expires_at,
                'activation_code' => $result['activation_code'],
                'otp_code' => $result['otp_code'] ?? null,
                'otp_expires_at_utc' => $result['otp_expires_at_utc'] ?? null,
            ],
        ], 201)->header('Cache-Control', 'no-store, private')->header('Pragma', 'no-cache');
    }
}
