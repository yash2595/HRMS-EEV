<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\RequestMemo;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use App\Services\Employees\PolicySettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class LoginGeofenceExemptionController extends Controller
{
    public function own(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $employee = $actor->employee;
        abort_unless($employee instanceof Employee, 403, 'An employee record is required to view exemption requests.');

        return response()->json(['data' => $this->rows($request, (int) $employee->getKey())]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->requireReviewer($request);

        return response()->json(['data' => $this->rows($request, $request->integer('employee_id') ?: null)]);
    }

    public function auditLog(Request $request): JsonResponse
    {
        $this->requireReviewer($request);
        $filters = Validator::make($request->query(), [
            'exemption_id' => ['sometimes', 'integer', 'min:1'],
            'actor_user_id' => ['sometimes', 'integer', 'min:1'],
            'action' => ['sometimes', 'string', 'max:64'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ])->validate();
        $query = DB::table('login_geofence_exemption_audit')
            ->when(isset($filters['exemption_id']), fn ($builder) => $builder->where('exemption_id', $filters['exemption_id']))
            ->when(isset($filters['actor_user_id']), fn ($builder) => $builder->where('actor_user_id', $filters['actor_user_id']))
            ->when(isset($filters['action']), fn ($builder) => $builder->where('action', $filters['action']))
            ->when(isset($filters['from']), fn ($builder) => $builder->where('occurred_at_utc', '>=', CarbonImmutable::parse($filters['from'])->utc()))
            ->when(isset($filters['to']), fn ($builder) => $builder->where('occurred_at_utc', '<=', CarbonImmutable::parse($filters['to'])->utc()->endOfDay()));

        return response()->json(['data' => $query->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 25))->toArray()]);
    }

    public function store(Request $request, OrganizationAudit $audit, NotificationPublisher $notifications): JsonResponse
    {
        $actor = $this->actor($request);
        $isReviewer = $actor->hasAnyRole(['Admin', 'HR'], 'web');
        $employee = $actor->employee;
        if ($isReviewer && $request->filled('employee_id')) {
            $employee = Employee::query()->find($request->integer('employee_id'));
        }
        abort_unless($employee instanceof Employee, 403, 'You may request an exemption only for an active employee account.');
        if (! $isReviewer && (int) $employee->user_id !== (int) $actor->getKey()) {
            abort(403);
        }

        $data = Validator::make($request->all(), [
            'employee_id' => [$isReviewer ? 'sometimes' : 'prohibited', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:'.app(PolicySettings::class)->loginGeofenceHrExemptionMinReasonLength(), 'max:2000'],
            'valid_from_utc' => ['required', 'date'],
            'valid_to_utc' => ['required', 'date', 'after:valid_from_utc'],
        ])->validate();
        $reason = trim($data['reason']);
        $minimumReasonLength = max(1, app(PolicySettings::class)->loginGeofenceHrExemptionMinReasonLength());
        if (mb_strlen($reason) < $minimumReasonLength) {
            throw ValidationException::withMessages(['reason' => 'Provide a clear reason for the exemption.']);
        }

        $startsAt = CarbonImmutable::parse($data['valid_from_utc'])->utc();
        $endsAt = CarbonImmutable::parse($data['valid_to_utc'])->utc();
        $maximumDays = max(1, app(PolicySettings::class)->loginGeofenceHrExemptionMaxDays());
        if ($endsAt->greaterThan($startsAt->addDays($maximumDays))) {
            throw ValidationException::withMessages(['valid_to_utc' => "The exemption period cannot exceed {$maximumDays} days."]);
        }

        $id = DB::transaction(function () use ($employee, $actor, $request, $audit, $notifications, $reason, $startsAt, $endsAt): int {
            $now = CarbonImmutable::now('UTC');
            $id = (int) DB::table('login_geofence_exemptions')->insertGetId([
                'employee_id' => $employee->getKey(),
                'requested_by_user_id' => $actor->getKey(),
                'reason' => $reason,
                'valid_from_utc' => $startsAt,
                'valid_to_utc' => $endsAt,
                'status' => 'pending',
                'decided_by_user_id' => null,
                'decision_reason' => null,
                'decided_at_utc' => null,
                'revoked_at_utc' => null,
                'revoked_by_user_id' => null,
                'revocation_reason' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $after = ['employee_id' => (int) $employee->getKey(), 'status' => 'pending', 'reason' => $reason,
                'valid_from_utc' => $startsAt->toIso8601String(), 'valid_to_utc' => $endsAt->toIso8601String()];
            $this->writeAudit($actor, $request, $audit, $id, 'requested', null, $after, $reason);
            $this->notifyReviewers($notifications, $id, $employee, $actor);

            return $id;
        }, 3);

        return response()->json(['data' => DB::table('login_geofence_exemptions')->where('id', $id)->first()], 201);
    }

    public function approve(Request $request, int $exemption, OrganizationAudit $audit, NotificationPublisher $notifications): JsonResponse
    {
        return $this->decide($request, $exemption, 'approved', $audit, $notifications);
    }

    public function reject(Request $request, int $exemption, OrganizationAudit $audit, NotificationPublisher $notifications): JsonResponse
    {
        return $this->decide($request, $exemption, 'rejected', $audit, $notifications);
    }

    public function revoke(Request $request, int $exemption, OrganizationAudit $audit, NotificationPublisher $notifications): JsonResponse
    {
        $actor = $this->requireReviewer($request);
        $reason = $this->requiredReason($request);
        $row = DB::transaction(function () use ($request, $actor, $exemption, $reason, $audit, $notifications): object {
            $before = DB::table('login_geofence_exemptions')->where('id', $exemption)->lockForUpdate()->first();
            abort_if($before === null, 404);
            if ($before->status !== 'approved' || $before->revoked_at_utc !== null) {
                $this->recordDeniedAttempt($actor, $request, 'invalid_transition', $exemption);
                abort(409, 'Only an active approved exemption can be revoked.');
            }
            $now = CarbonImmutable::now('UTC');
            DB::table('login_geofence_exemptions')->where('id', $exemption)->update([
                'status' => 'revoked', 'revoked_at_utc' => $now, 'revoked_by_user_id' => $actor->getKey(),
                'revocation_reason' => $reason, 'updated_at' => $now,
            ]);
            $after = ['status' => 'revoked', 'revoked_at_utc' => $now->toIso8601String(), 'reason' => $reason];
            $this->writeAudit($actor, $request, $audit, $exemption, 'revoked', $this->snapshot($before), $after, $reason);
            $this->notifyEmployee($notifications, $before, 'login_geofence_exemption.revoked', 'Location exemption revoked', $reason);

            return DB::table('login_geofence_exemptions')->where('id', $exemption)->first();
        }, 3);

        return response()->json(['data' => $row]);
    }

    private function decide(Request $request, int $exemption, string $decision, OrganizationAudit $audit, NotificationPublisher $notifications): JsonResponse
    {
        $actor = $this->requireReviewer($request);
        if ($decision === 'rejected') {
            $reason = $this->requiredReason($request);
        } else {
            $optionalReason = Validator::make($request->all(), ['reason' => ['sometimes', 'nullable', 'string', 'max:2000']])->validate();
            $reason = trim((string) ($optionalReason['reason'] ?? ''));
        }
        if ($decision === 'approved' && $reason !== '' && mb_strlen($reason) < max(1, app(PolicySettings::class)->loginGeofenceHrExemptionMinReasonLength())) {
            throw ValidationException::withMessages(['reason' => 'Leave the optional approval note blank or enter a complete reason.']);
        }

        // Denied attempts are audited AFTER the transaction rolls back:
        // writing the denied row inside it and then aborting rolled the
        // audit row back too, so denials left no trace.
        $deniedReason = null;
        try {
            $row = DB::transaction(function () use ($request, $actor, $exemption, $decision, $reason, $audit, $notifications, &$deniedReason): object {
                $before = DB::table('login_geofence_exemptions')->where('id', $exemption)->lockForUpdate()->first();
                abort_if($before === null, 404);
                if ($before->status !== 'pending') {
                    $deniedReason = 'invalid_transition';
                    abort(409, 'Only pending exemption requests can be decided.');
                }
                if ((int) $before->requested_by_user_id === (int) $actor->getKey()) {
                    $deniedReason = 'self_approval';
                    abort(403, 'A requester cannot approve or reject their own exemption.');
                }
                // Beneficiary self-approval: a reviewer may create a request
                // FOR another employee, so requested_by alone is not enough —
                // if the exemption benefits the deciding reviewer themselves
                // (someone else filed it for them), they must not decide it.
                $beneficiaryUserId = Employee::query()->whereKey($before->employee_id)->value('user_id');
                if ($beneficiaryUserId !== null && (int) $beneficiaryUserId === (int) $actor->getKey()) {
                    $deniedReason = 'beneficiary_self_approval';
                    abort(403, 'You cannot approve or reject an exemption that benefits yourself.');
                }
                $now = CarbonImmutable::now('UTC');
                DB::table('login_geofence_exemptions')->where('id', $exemption)->update([
                    'status' => $decision,
                    'decided_by_user_id' => $actor->getKey(),
                    'decision_reason' => $reason !== '' ? $reason : null,
                    'decided_at_utc' => $now,
                    'updated_at' => $now,
                ]);
                $after = ['status' => $decision, 'decided_at_utc' => $now->toIso8601String(), 'decision_reason' => $reason ?: null];
                $this->writeAudit($actor, $request, $audit, $exemption, $decision, $this->snapshot($before), $after, $reason ?: $before->reason);
                $title = $decision === 'approved' ? 'Location exemption approved' : 'Location exemption rejected';
                $body = $decision === 'approved'
                    ? 'Your approved location exemption is effective only during its configured validity period.'
                    : 'Your location exemption request was rejected. '.($reason !== '' ? 'Reason: '.$reason : '');
                $this->notifyEmployee($notifications, $before, 'login_geofence_exemption.'.$decision, $title, $body);

                return DB::table('login_geofence_exemptions')->where('id', $exemption)->first();
            }, 3);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            if ($deniedReason !== null) {
                $this->recordDeniedAttempt($actor, $request, $deniedReason, $exemption);
            }
            throw $exception;
        }

        return response()->json(['data' => $row]);
    }

    private function rows(Request $request, ?int $employeeId): array
    {
        $perPage = min(100, max(1, $request->integer('per_page', 25)));
        $query = DB::table('login_geofence_exemptions as exemptions')
            ->join('employees', 'employees.id', '=', 'exemptions.employee_id')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->whereNull('users.deleted_at')
            ->when($employeeId !== null, fn ($builder) => $builder->where('exemptions.employee_id', $employeeId))
            ->when($request->filled('status') && in_array($request->input('status'), ['pending', 'approved', 'rejected', 'revoked'], true),
                fn ($builder) => $builder->where('exemptions.status', $request->input('status')));

        return $query->orderByDesc('exemptions.id')->paginate($perPage, [
            'exemptions.id', 'exemptions.employee_id', 'users.name as employee_name', 'exemptions.requested_by_user_id',
            'exemptions.reason', 'exemptions.valid_from_utc', 'exemptions.valid_to_utc', 'exemptions.status',
            'exemptions.decided_by_user_id', 'exemptions.decision_reason', 'exemptions.decided_at_utc',
            'exemptions.revoked_at_utc', 'exemptions.revocation_reason', 'exemptions.created_at',
        ], 'page', $request->integer('page', 1))->toArray();
    }

    private function requiredReason(Request $request): string
    {
        $validator = Validator::make($request->all(), ['reason' => ['required', 'string', 'min:'.max(1, app(PolicySettings::class)->loginGeofenceHrExemptionMinReasonLength()), 'max:2000']]);
        if ($validator->fails()) {
            $actor = $request->user();
            if ($actor instanceof User) {
                $this->recordDeniedAttempt($actor, $request, 'invalid_reason');
            }
            throw new \Illuminate\Validation\ValidationException($validator);
        }
        $data = $validator->validated();
        $reason = trim($data['reason']);
        if (mb_strlen($reason) < max(1, app(PolicySettings::class)->loginGeofenceHrExemptionMinReasonLength())) {
            $actor = $request->user();
            if ($actor instanceof User) {
                $this->recordDeniedAttempt($actor, $request, 'invalid_reason');
            }
            throw ValidationException::withMessages(['reason' => 'A non-empty reason is required.']);
        }

        return $reason;
    }

    private function notifyReviewers(NotificationPublisher $notifications, int $id, Employee $employee, User $requester): void
    {
        $reviewerIds = User::query()->whereHas('roles', fn ($query) => $query->whereIn('name', ['Admin', 'HR'])->where('guard_name', 'web'))
            ->where('id', '!=', $requester->getKey())->pluck('id');
        foreach ($reviewerIds as $reviewerId) {
            $notifications->publish((int) $reviewerId, 'login_geofence_exemption.requested', 'security', 'login_geofence_exemption',
                $id, 'Location exemption needs review', 'An employee requested a time-limited location exemption.');
        }
    }

    private function notifyEmployee(NotificationPublisher $notifications, object $exemption, string $event, string $title, string $body): void
    {
        $employeeUserId = Employee::query()->whereKey($exemption->employee_id)->value('user_id');
        $recipientIds = array_unique(array_filter([(int) ($employeeUserId ?? 0), (int) $exemption->requested_by_user_id]));
        foreach ($recipientIds as $recipientId) {
            $notifications->publish($recipientId, $event, 'security', 'login_geofence_exemption', (int) $exemption->id, $title, $body);
        }
    }

    /** @param array<string, mixed>|null $old @param array<string, mixed>|null $new */
    private function writeAudit(User $actor, Request $request, OrganizationAudit $audit, int $id, string $action, ?array $old, ?array $new, ?string $reason): void
    {
        DB::table('login_geofence_exemption_audit')->insert([
            'exemption_id' => $id, 'actor_user_id' => $actor->getKey(), 'actor_role' => (string) ($actor->getRoleNames()->first() ?? ''),
            'action' => $action, 'old_value' => $old === null ? null : json_encode($old, JSON_THROW_ON_ERROR),
            'new_value' => $new === null ? null : json_encode($new, JSON_THROW_ON_ERROR), 'reason' => $reason,
            'ip_address' => $request->ip(), 'occurred_at_utc' => CarbonImmutable::now('UTC'),
        ]);
        $audit->record($actor, 'auth.login_geofence_exemption_'.$action, 'login_geofence_exemption', $id, $old, $new, $request->ip());
    }

    private function snapshot(object $row): array
    {
        return ['employee_id' => (int) $row->employee_id, 'status' => $row->status, 'reason' => $row->reason,
            'valid_from_utc' => $row->valid_from_utc, 'valid_to_utc' => $row->valid_to_utc];
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }

    private function requireReviewer(Request $request): User
    {
        $actor = $this->actor($request);
        if (! $actor->hasAnyRole(['Admin', 'HR'], 'web')) {
            $this->recordDeniedAttempt($actor, $request, 'insufficient_role');
            abort(403, 'Only HR or Admin can review location exemption requests.');
        }

        return $actor;
    }

    private function recordDeniedAttempt(User $actor, Request $request, string $reasonCode, ?int $exemptionId = null): void
    {
        if (! RequestMemo::hasTable('login_geofence_exemption_audit')) {
            return;
        }
        DB::table('login_geofence_exemption_audit')->insert([
            'exemption_id' => $exemptionId, 'actor_user_id' => $actor->getKey(), 'actor_role' => (string) ($actor->getRoleNames()->first() ?? ''),
            'action' => 'denied', 'old_value' => null, 'new_value' => json_encode(['path' => $request->path()], JSON_THROW_ON_ERROR),
            'reason' => $reasonCode, 'ip_address' => $request->ip(), 'occurred_at_utc' => CarbonImmutable::now('UTC'),
        ]);
    }
}
