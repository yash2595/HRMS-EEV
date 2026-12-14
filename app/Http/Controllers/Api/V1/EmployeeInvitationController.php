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
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
            // Mail-failure visibility: Admin/HR can list exactly the
            // invitations whose email failed or was never sent.
            'delivery_status' => ['sometimes', Rule::in(['sent', 'failed', 'not_configured'])],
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
        // Pre-migration databases have no delivery columns yet; the
        // list must keep working there (fields simply absent).
        $hasDeliveryTracking = \App\Support\RequestMemo::hasColumn('employee_invitations', 'delivery_status');

        $query = EmployeeInvitation::query()
            ->join('employees', 'employees.id', '=', 'employee_invitations.employee_id')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->whereIn('employee_invitations.employee_id', $employeeQuery->select('employees.id'))
            ->where('employee_invitations.user_id', '!=', $actor->getKey())
            ->where('employee_invitations.status', $status)
            ->orderByDesc('employee_invitations.id');
        if ($hasDeliveryTracking && isset($data['delivery_status'])) {
            $query->where('employee_invitations.delivery_status', $data['delivery_status']);
        }

        $columns = [
            'employee_invitations.id',
            'employee_invitations.employee_id',
            'employee_invitations.recipient_email',
            'employee_invitations.status',
            'employee_invitations.expires_at',
            'employee_invitations.created_at',
            'employees.employee_number',
            'users.name as employee_name',
        ];
        if ($hasDeliveryTracking) {
            array_push($columns,
                'employee_invitations.delivery_status',
                'employee_invitations.delivery_error_code',
                'employee_invitations.delivery_attempt_count',
                'employee_invitations.delivery_attempted_at_utc',
                'employee_invitations.delivered_at_utc',
            );
        }

        $page = FastPagination::paginate($query, $perPage, $columns);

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
            return $invitations->issue($issuer, (int) $data['employee_id'], $expiry);
        }, 3);
        $manual = $this->deliverAndIssueOtp($issued, $issuer, $delivery);

        return response()->json([
            'message' => 'Invitation created.',
            'data' => [
                'id' => $issued['invitation']->id,
                'status' => $issued['invitation']->status,
                'expires_at' => $issued['invitation']->expires_at,
                'activation_code' => $issued['token'],
                'delivery_status' => $manual['delivery_status'],
                'invitation_delivery_status' => $manual['delivery_status'],
                'otp_code' => $manual['otp_code'],
                'otp_expires_at_utc' => $manual['otp_expires_at_utc'],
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
            return $invitations->reissue($issuer, $invitation, $expiry);
        }, 3);
        $manual = $this->deliverAndIssueOtp($issued, $issuer, $delivery);

        return response()->json([
            'message' => 'Invitation reissued.',
            'data' => [
                'id' => $issued['invitation']->id,
                'status' => $issued['invitation']->status,
                'expires_at' => $issued['invitation']->expires_at,
                'activation_code' => $issued['token'],
                'delivery_status' => $manual['delivery_status'],
                'invitation_delivery_status' => $manual['delivery_status'],
                'otp_code' => $manual['otp_code'],
                'otp_expires_at_utc' => $manual['otp_expires_at_utc'],
            ],
        ], 201)->header('Cache-Control', 'no-store, private')->header('Pragma', 'no-cache');
    }

    /**
     * After the invitation row is committed: try email delivery when
     * configured, and always issue a manual OTP for the authorized
     * issuer. Mail unconfigured/failed never hides the activation
     * code — delivery_status says exactly what happened.
     *
     * @param array{invitation: EmployeeInvitation, token: string} $issued
     * @return array{delivery_status: string, otp_code: ?string, otp_expires_at_utc: ?string}
     */
    private function deliverAndIssueOtp(array $issued, User $issuer, EmployeeInvitationDelivery $delivery): array
    {
        $deliveryStatus = 'not_configured';
        if ($delivery->isConfigured()) {
            try {
                event(new EmployeeInvitationIssued($issued['invitation'], $issued['token']));
                $deliveryStatus = 'sent';
            } catch (HttpResponseException) {
                $deliveryStatus = 'failed';
            } catch (\Throwable $exception) {
                Log::warning('employee_invitation.delivery_failed', [
                    'invitation_id' => (int) $issued['invitation']->getKey(),
                    'exception_class' => $exception::class,
                ]);
                $deliveryStatus = 'failed';
            }
        } else {
            // Persist not_configured on the invitation row too, so the
            // pending-invitations list shows it later — not only this
            // immediate response.
            $delivery->recordOutcome($issued['invitation'], 'not_configured', 'mail_not_configured');
        }
        $otp = app(\App\Services\Auth\FirstLoginOtpService::class)
            ->issueForManualSharing($issued['invitation'], (int) $issuer->getKey());

        return [
            'delivery_status' => $deliveryStatus,
            'otp_code' => $otp['code'] ?? null,
            'otp_expires_at_utc' => $otp['expires_at_utc'] ?? null,
        ];
    }
}
