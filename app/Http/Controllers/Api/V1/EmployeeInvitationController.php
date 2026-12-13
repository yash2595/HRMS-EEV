<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\EmployeeInvitationIssued;
use App\Http\Controllers\Controller;
use App\Models\EmployeeInvitation;
use App\Models\User;
use App\Services\Employees\EmployeeInvitationDelivery;
use App\Services\Employees\EmployeeInvitationService;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\WorkspaceContext;
use App\Support\FastPagination;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EmployeeInvitationController extends Controller
{
    public function index(
        Request $request,
        EmployeeScopedAuthorization $scope,
        WorkspaceContext $workspace,
    ): JsonResponse {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['pending', 'accepted', 'cancelled', 'expired'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $roleName = $workspace->activeRoleName($actor);
        $employeeQuery = match ($roleName) {
            'Admin' => $scope->hasPermission($actor, 'employees.invite')
                ? $scope->employees($actor, 'employees.invite', ['organization'])
                : $scope->employees($actor, 'employees.provision', ['organization']),
            'HR' => $scope->employees($actor, 'employees.provision', ['organization']),
            'Manager' => $scope->employees($actor, 'employees.invite', ['direct_reports']),
            default => null,
        };

        abort_if(
            $employeeQuery === null
            || (! $scope->hasPermission($actor, 'employees.invite') && ! $scope->hasPermission($actor, 'employees.provision')),
            403
        );

        $status = $data['status'] ?? 'pending';
        $perPage = (int) ($data['per_page'] ?? 50);

        $page = FastPagination::paginate(
            EmployeeInvitation::query()
                ->join('employees', 'employees.id', '=', 'employee_invitations.employee_id')
                ->join('users', 'users.id', '=', 'employees.user_id')
                ->whereIn('employee_invitations.employee_id', $employeeQuery->select('employees.id'))
                ->where('employee_invitations.user_id', '!=', $actor->getKey())
                ->where('employee_invitations.status', $status)
                ->orderByDesc('employee_invitations.id'),
            $perPage,
            [
                'employee_invitations.id',
                'employee_invitations.employee_id',
                'employee_invitations.recipient_email',
                'employee_invitations.status',
                'employee_invitations.expires_at',
                'employee_invitations.created_at',
                'employees.employee_number',
                'users.name as employee_name',
            ],
        );

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function store(Request $request, EmployeeInvitationService $invitations, EmployeeInvitationDelivery $delivery): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],
        ]);
        $issuer = $request->user();

        abort_unless($issuer instanceof User, 401);

        $issued = DB::transaction(function () use ($invitations, $delivery, $issuer, $data): array {
            $configuredExpiry = (int) config('auth.employee_invitation_expire_minutes', 1440);
            $expiry = isset($data['expires_at'])
                ? CarbonImmutable::parse($data['expires_at'])->utc()
                : CarbonImmutable::now('UTC')->addMinutes($configuredExpiry > 0 ? min(1440, $configuredExpiry) : 1440);
            $issued = $invitations->issue($issuer, (int) $data['employee_id'], $expiry);
            $delivery->assertAvailable();
            event(new EmployeeInvitationIssued($issued['invitation'], $issued['token']));

            return $issued;
        }, 3);

        return response()->json([
            'message' => 'Invitation created.',
            'data' => [
                'id' => $issued['invitation']->id,
                'status' => $issued['invitation']->status,
                'expires_at' => $issued['invitation']->expires_at,
                'activation_code' => $issued['token'],
            ],
        ], 201)->header('Cache-Control', 'no-store, private')->header('Pragma', 'no-cache');
    }

    public function cancel(Request $request, int $invitation, EmployeeInvitationService $invitations): JsonResponse
    {
        $issuer = $request->user();
        abort_unless($issuer instanceof User, 401);
        $cancelled = $invitations->cancel($issuer, $invitation);

        return response()->json(['message' => 'Invitation cancelled.', 'data' => ['id' => $cancelled->id, 'status' => $cancelled->status]]);
    }

    public function reissue(Request $request, int $invitation, EmployeeInvitationService $invitations, EmployeeInvitationDelivery $delivery): JsonResponse
    {
        $data = $request->validate(['expires_at' => ['sometimes', 'nullable', 'date', 'after:now']]);
        $issuer = $request->user();
        abort_unless($issuer instanceof User, 401);

        $issued = DB::transaction(function () use ($invitations, $delivery, $issuer, $invitation, $data): array {
            $configuredExpiry = (int) config('auth.employee_invitation_expire_minutes', 1440);
            $expiry = isset($data['expires_at'])
                ? CarbonImmutable::parse($data['expires_at'])->utc()
                : CarbonImmutable::now('UTC')->addMinutes($configuredExpiry > 0 ? min(1440, $configuredExpiry) : 1440);
            $issued = $invitations->reissue($issuer, $invitation, $expiry);
            $delivery->assertAvailable();
            event(new EmployeeInvitationIssued($issued['invitation'], $issued['token']));

            return $issued;
        }, 3);

        return response()->json([
            'message' => 'Invitation reissued.',
            'data' => ['id' => $issued['invitation']->id, 'status' => $issued['invitation']->status, 'expires_at' => $issued['invitation']->expires_at, 'activation_code' => $issued['token']],
        ], 201)->header('Cache-Control', 'no-store, private')->header('Pragma', 'no-cache');
    }
}
