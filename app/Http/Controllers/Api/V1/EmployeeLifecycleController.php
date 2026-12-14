<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeArchiveService;
use App\Support\VersionedCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmployeeLifecycleController extends Controller
{
    public function index(Request $request, EmployeeArchiveService $lifecycle): JsonResponse
    {
        $lifecycle->assertAdminAccess($this->actor($request));
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = Employee::query()->select(['id', 'user_id', 'employee_number', 'status', 'archived_at'])
            ->with('user:id,name,email,account_status')
            ->where('status', 'archived')->orderByDesc('archived_at')->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20));

        return response()->json(['data' => $page]);
    }

    public function show(Request $request, int $employee, EmployeeArchiveService $lifecycle): JsonResponse
    {
        $lifecycle->assertAdminAccess($this->actor($request));
        $record = Employee::query()->select(['id', 'user_id', 'employee_number', 'status', 'archived_at'])
            ->with('user:id,name,email,account_status')
            ->where('status', 'archived')->findOrFail($employee);
        $archive = DB::table('audit_logs')->where('entity_type', 'employee')->where('entity_id', $employee)
            ->where('action', 'employee.archived')->orderByDesc('id')
            ->first(['actor_user_id', 'reason', 'occurred_at_utc']);

        return response()->json(['data' => [
            'employee' => $record,
            'archive' => $archive,
        ]]);
    }

    public function archive(Request $request, int $employee, EmployeeArchiveService $lifecycle): JsonResponse
    {
        $archived = $lifecycle->archiveForAdmin($this->actor($request), $employee, $this->proof($request));
        VersionedCache::bump('dir_ver');
        VersionedCache::bump('chart_ver');

        return response()->json(['data' => $this->state($archived)]);
    }

    public function restore(Request $request, int $employee, EmployeeArchiveService $lifecycle): JsonResponse
    {
        $restored = $lifecycle->restoreForAdmin($this->actor($request), $employee, $this->proof($request));
        VersionedCache::bump('dir_ver');
        VersionedCache::bump('chart_ver');

        return response()->json(['data' => $this->state($restored)]);
    }

    public function reactivate(Request $request, int $employee, EmployeeArchiveService $lifecycle): JsonResponse
    {
        $reactivated = $lifecycle->reactivateForAdmin($this->actor($request), $employee, $this->proof($request));
        VersionedCache::bump('dir_ver');
        VersionedCache::bump('chart_ver');

        // Carries the manual activation code + OTP for the authorized
        // Admin when mail is unconfigured/failed — never cacheable.
        return response()->json(['data' => $this->state($reactivated)])
            ->header('Cache-Control', 'no-store, private')->header('Pragma', 'no-cache');
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private function proof(Request $request): array
    {
        return $request->validate([
            'current_password' => ['required', 'string', 'max:1024'],
            'mfa_code' => ['sometimes', 'digits:6'],
            'reason' => ['required', 'string', 'min:10', 'max:500', 'not_regex:/\A\s*\z/u'],
            'confirmation' => ['required', 'string', 'max:32'],
        ]);
    }

    private function state(Employee $employee): array
    {
        $employee->load('user:id,account_status');

        $state = [
            'employee_id' => (int) $employee->getKey(),
            'status' => $employee->status,
            'archived_at_utc' => $employee->archived_at?->utc()->toIso8601String(),
            'account_status' => $employee->user?->account_status,
        ];
        // Reactivation issues a fresh invitation: surface its mail
        // delivery outcome + manual codes (present only on that path).
        if ($employee->getAttribute('invitation_id') !== null) {
            $state['invitation_id'] = $employee->getAttribute('invitation_id');
            $state['invitation_delivery_status'] = $employee->getAttribute('invitation_delivery_status');
            $state['delivery_status'] = $employee->getAttribute('invitation_delivery_status');
            $state['activation_code'] = $employee->getAttribute('activation_code');
            $state['otp_code'] = $employee->getAttribute('otp_code');
            $state['otp_expires_at_utc'] = $employee->getAttribute('otp_expires_at_utc');
        }

        return $state;
    }
}
