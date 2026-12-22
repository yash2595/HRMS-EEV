<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\User;
use App\Services\Biometrics\BiometricMappingService;
use App\Services\Employees\EmployeeArchiveService;
use App\Services\Employees\OrganizationAudit;
use App\Support\EasyTimeProId;
use Illuminate\Validation\ValidationException;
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


    /**
     * Admin-only audited change of an existing employee's ID to their
     * easy TimePro ID (one ID in both systems). Existing employees are
     * NOT auto-changed by the invitation rule; this is the deliberate,
     * reasoned, audited path. Live biometric mappings follow the ID.
     */
    public function updateEmployeeId(Request $request, int $employee, EmployeeArchiveService $lifecycle, OrganizationAudit $audit, BiometricMappingService $mappings): JsonResponse
    {
        $actor = $this->actor($request);
        $lifecycle->assertAdminAccess($actor);
        $data = $request->validate([
            'easy_timepro_id' => EasyTimeProId::rules(),
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ], [
            'easy_timepro_id.regex' => EasyTimeProId::FORMAT_MESSAGE,
            'easy_timepro_id.max' => EasyTimeProId::FORMAT_MESSAGE,
        ]);
        $newId = trim($data['easy_timepro_id']);

        $result = DB::transaction(function () use ($actor, $employee, $newId, $data, $audit, $mappings): array {
            $record = Employee::query()->whereKey($employee)->lockForUpdate()->firstOrFail();
            $oldId = (string) $record->employee_number;
            if (EasyTimeProId::identityKey($oldId) === EasyTimeProId::identityKey($newId)) {
                throw ValidationException::withMessages(['easy_timepro_id' => 'This is already the employee\'s ID.']);
            }
            $duplicate = Employee::query()->whereKeyNot($record->getKey())
                ->whereRaw('LOWER(employee_number) = ?', [EasyTimeProId::identityKey($newId)])
                ->lockForUpdate()->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['easy_timepro_id' => EasyTimeProId::DUPLICATE_MESSAGE]);
            }
            $record->employee_number = $newId;
            $record->save();
            $synced = $mappings->syncExternalIdentifier($actor, $record, $oldId, $newId);
            if ($synced === 0) {
                $synced = $mappings->autoMapEmployee($actor, $record->refresh());
            }
            $audit->record($actor, 'employee.employee_id_changed', 'employee', (int) $record->getKey(),
                ['employee_number' => $oldId],
                ['employee_number' => $newId, 'easy_timepro_id' => $newId, 'reason' => trim($data['reason']), 'biometric_mappings_synced' => $synced]);

            return ['employee_id' => (int) $record->getKey(), 'employee_number' => $newId, 'easy_timepro_id' => $newId, 'previous_employee_number' => $oldId, 'biometric_mappings_synced' => $synced];
        });
        VersionedCache::bump('dir_ver');
        VersionedCache::bump('chart_ver');

        return response()->json(['message' => 'Employee ID updated to the easy TimePro ID.', 'data' => $result]);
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
