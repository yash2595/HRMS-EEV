<?php

namespace App\Http\Controllers\Api\V1;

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

class DesktopClockInExemptionController extends Controller
{
    public function own(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $employee = Employee::query()->where('user_id', $actor->getKey())->firstOrFail();

        return response()->json(['data' => $this->rows($request, (int) $employee->getKey())]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->reviewer($request);

        return response()->json(['data' => $this->rows($request, $request->integer('employee_id') ?: null)]);
    }

    public function auditLog(Request $request): JsonResponse
    {
        $this->reviewer($request);
        $filters = Validator::make($request->query(), [
            'exemption_id' => ['sometimes', 'integer', 'min:1'],
            'action' => ['sometimes', 'string', 'max:32'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ])->validate();
        $query = DB::table('desktop_clock_in_exemption_audit')
            ->when(isset($filters['exemption_id']), fn ($builder) => $builder->where('exemption_id', $filters['exemption_id']))
            ->when(isset($filters['action']), fn ($builder) => $builder->where('action', $filters['action']))
            ->when(isset($filters['from']), fn ($builder) => $builder->where('occurred_at_utc', '>=', CarbonImmutable::parse($filters['from'])->utc()))
            ->when(isset($filters['to']), fn ($builder) => $builder->where('occurred_at_utc', '<=', CarbonImmutable::parse($filters['to'])->utc()->endOfDay()));

        return response()->json(['data' => $query->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 25))->toArray()]);
    }

    public function store(Request $request, OrganizationAudit $audit, NotificationPublisher $notifications): JsonResponse
    {
        $actor = $this->actor($request);
        $isReviewer = $actor->hasAnyRole(['Admin', 'HR'], 'web');
        $employee = $isReviewer && $request->filled('employee_id')
            ? Employee::query()->find($request->integer('employee_id'))
            : $actor->employee;
        abort_unless($employee instanceof Employee && $employee->status === 'active'
            && $employee->archived_at === null && $employee->employment_ended_at === null, 403,
            'An active employee account is required to request a desktop exemption.');
        abort_unless($isReviewer || (int) $employee->user_id === (int) $actor->getKey(), 403);

        $data = Validator::make($request->all(), [
            'employee_id' => [$isReviewer ? 'sometimes' : 'prohibited', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:2000'],
            'valid_from_utc' => ['required', 'date'],
            'valid_to_utc' => ['required', 'date', 'after:valid_from_utc'],
        ])->validate();
        $reason = trim($data['reason']);
        $minimumLength = max(1, (int) config('desktop.clock_in_exemption_min_reason_length', 10));
        if (mb_strlen($reason) < $minimumLength) {
            throw ValidationException::withMessages(['reason' => 'Provide a clear reason for the exemption.']);
        }
        $from = CarbonImmutable::parse($data['valid_from_utc'])->utc();
        $to = CarbonImmutable::parse($data['valid_to_utc'])->utc();
        $maximumDays = max(1, app(PolicySettings::class)->desktopClockInExemptionMaxDays());
        if ($to->greaterThan($from->addDays($maximumDays))) {
            throw ValidationException::withMessages(['valid_to_utc' => "The exemption cannot exceed {$maximumDays} days."]);
        }

        $id = DB::transaction(function () use ($actor, $employee, $request, $audit, $notifications, $reason, $from, $to): int {
            $now = CarbonImmutable::now('UTC');
            $id = (int) DB::table('desktop_clock_in_exemptions')->insertGetId([
                'employee_id' => $employee->getKey(), 'requested_by_user_id' => $actor->getKey(),
                'reason' => $reason, 'valid_from_utc' => $from, 'valid_to_utc' => $to,
                'status' => 'pending', 'approved_by_user_id' => null, 'decision_reason' => null,
                'decided_at_utc' => null, 'revoked_at_utc' => null, 'revoked_by_user_id' => null,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->writeAudit($actor, $request, $audit, $id, 'requested', null,
                ['employee_id' => (int) $employee->getKey(), 'status' => 'pending', 'reason' => $reason,
                    'valid_from_utc' => $from->toIso8601String(), 'valid_to_utc' => $to->toIso8601String()], $reason);
            $reviewers = User::query()->whereHas('roles', fn ($query) => $query->whereIn('name', ['Admin', 'HR'])->where('guard_name', 'web'))
                ->where('id', '!=', $actor->getKey())->pluck('id');
            foreach ($reviewers as $reviewerId) {
                $notifications->publish((int) $reviewerId, 'desktop_clock_in_exemption.requested', 'security',
                    'desktop_clock_in_exemption', $id, 'Desktop exemption needs review', 'An employee requested a time-limited desktop pairing exemption.');
            }

            return $id;
        }, 3);

        return response()->json(['data' => DB::table('desktop_clock_in_exemptions')->where('id', $id)->first()], 201);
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
        $actor = $this->reviewer($request);
        $reason = $this->requiredReason($request);
        $row = DB::transaction(function () use ($actor, $request, $exemption, $reason, $audit, $notifications): object {
            $before = DB::table('desktop_clock_in_exemptions')->where('id', $exemption)->lockForUpdate()->first();
            abort_if($before === null, 404);
            if ($before->status !== 'approved' || $before->revoked_at_utc !== null) {
                $this->writeDenied($actor, $request, $exemption, 'invalid_transition');
                abort(409, 'Only an active approved exemption can be revoked.');
            }
            $now = CarbonImmutable::now('UTC');
            DB::table('desktop_clock_in_exemptions')->where('id', $exemption)->update([
                'status' => 'revoked', 'revoked_at_utc' => $now, 'revoked_by_user_id' => $actor->getKey(),
                'decision_reason' => $reason, 'updated_at' => $now,
            ]);
            $after = ['status' => 'revoked', 'revoked_at_utc' => $now->toIso8601String(), 'reason' => $reason];
            $this->writeAudit($actor, $request, $audit, $exemption, 'revoked', $this->snapshot($before), $after, $reason);
            $this->notifyEmployee($notifications, $before, 'revoked', 'Desktop exemption revoked', $reason);

            return DB::table('desktop_clock_in_exemptions')->where('id', $exemption)->first();
        }, 3);

        return response()->json(['data' => $row]);
    }

    private function decide(Request $request, int $id, string $decision, OrganizationAudit $audit, NotificationPublisher $notifications): JsonResponse
    {
        $actor = $this->reviewer($request);
        if ($decision === 'rejected') {
            $reason = $this->requiredReason($request);
        } else {
            $optional = Validator::make($request->all(), ['reason' => ['sometimes', 'nullable', 'string', 'max:2000']])->validate();
            $reason = trim((string) ($optional['reason'] ?? ''));
        }
        // Denied attempts are audited AFTER the transaction rolls back:
        // writing the denied row inside it and then aborting rolled the
        // audit row back too, so denials left no trace.
        $deniedReason = null;
        try {
            $row = DB::transaction(function () use ($actor, $request, $id, $decision, $reason, $audit, $notifications, &$deniedReason): object {
                $before = DB::table('desktop_clock_in_exemptions')->where('id', $id)->lockForUpdate()->first();
                abort_if($before === null, 404);
                if ($before->status !== 'pending') {
                    $deniedReason = 'invalid_transition';
                    abort(409, 'Only pending exemption requests can be decided.');
                }
                if ((int) $before->requested_by_user_id === (int) $actor->getKey()) {
                    $deniedReason = 'self_approval';
                    abort(403, 'The requester cannot approve their own exemption.');
                }
                // Beneficiary self-approval: a reviewer may create a request
                // FOR another employee, so requested_by alone is not enough —
                // if the exemption benefits the deciding reviewer themselves
                // (someone else filed it for them), they must not decide it.
                $beneficiaryUserId = Employee::query()->whereKey($before->employee_id)->value('user_id');
                if ($beneficiaryUserId !== null && (int) $beneficiaryUserId === (int) $actor->getKey()) {
                    $deniedReason = 'beneficiary_self_approval';
                    abort(403, 'You cannot approve an exemption that benefits yourself.');
                }
                $now = CarbonImmutable::now('UTC');
                DB::table('desktop_clock_in_exemptions')->where('id', $id)->update([
                    'status' => $decision,
                    'approved_by_user_id' => $decision === 'approved' ? $actor->getKey() : null,
                    'decision_reason' => $reason ?: null, 'decided_at_utc' => $now, 'updated_at' => $now,
                ]);
                $after = ['status' => $decision, 'approved_by_user_id' => $decision === 'approved' ? (int) $actor->getKey() : null,
                    'decided_at_utc' => $now->toIso8601String(), 'decision_reason' => $reason ?: null];
                $this->writeAudit($actor, $request, $audit, $id, $decision, $this->snapshot($before), $after, $reason ?: $before->reason);
                $this->notifyEmployee($notifications, $before, $decision, 'Desktop exemption '.$decision,
                    $decision === 'approved' ? 'Your exemption is effective only during its approved validity period.' : 'Your exemption request was rejected. '.$reason);

                return DB::table('desktop_clock_in_exemptions')->where('id', $id)->first();
            }, 3);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            if ($deniedReason !== null) {
                $this->writeDenied($actor, $request, $id, $deniedReason);
            }
            throw $exception;
        }

        return response()->json(['data' => $row]);
    }

    private function rows(Request $request, ?int $employeeId): array
    {
        return DB::table('desktop_clock_in_exemptions as exemptions')
            ->join('employees', 'employees.id', '=', 'exemptions.employee_id')
            ->join('users', 'users.id', '=', 'employees.user_id')->whereNull('users.deleted_at')
            ->when($employeeId !== null, fn ($query) => $query->where('employee_id', $employeeId))
            ->when($request->filled('status') && in_array($request->input('status'), ['pending', 'approved', 'rejected', 'revoked'], true),
                fn ($query) => $query->where('status', $request->input('status')))
            ->orderByDesc('exemptions.id')->paginate(min(100, max(1, $request->integer('per_page', 25))), [
                'exemptions.id', 'exemptions.employee_id', 'users.name as employee_name', 'exemptions.requested_by_user_id',
                'exemptions.reason', 'exemptions.valid_from_utc', 'exemptions.valid_to_utc', 'exemptions.status',
                'exemptions.approved_by_user_id', 'exemptions.decision_reason', 'exemptions.decided_at_utc',
                'exemptions.revoked_at_utc', 'exemptions.revoked_by_user_id', 'exemptions.created_at',
            ])->toArray();
    }

    private function requiredReason(Request $request): string
    {
        $data = Validator::make($request->all(), ['reason' => ['required', 'string', 'max:2000']])->validate();
        $reason = trim($data['reason']);
        if (mb_strlen($reason) < max(1, (int) config('desktop.clock_in_exemption_min_reason_length', 10))) {
            throw ValidationException::withMessages(['reason' => 'Provide a clear reason.']);
        }

        return $reason;
    }

    private function notifyEmployee(NotificationPublisher $notifications, object $row, string $event, string $title, string $body): void
    {
        $userId = Employee::query()->whereKey($row->employee_id)->value('user_id');
        foreach (array_unique(array_filter([(int) $userId, (int) $row->requested_by_user_id])) as $recipientId) {
            $notifications->publish($recipientId, 'desktop_clock_in_exemption.'.$event, 'security',
                'desktop_clock_in_exemption', (int) $row->id, $title, $body);
        }
    }

    private function writeAudit(User $actor, Request $request, OrganizationAudit $audit, int $id, string $action, ?array $old, ?array $new, string $reason): void
    {
        DB::table('desktop_clock_in_exemption_audit')->insert([
            'exemption_id' => $id, 'actor_user_id' => $actor->getKey(), 'actor_role' => (string) ($actor->getRoleNames()->first() ?? ''),
            'action' => $action, 'old_value' => $old === null ? null : json_encode($old, JSON_THROW_ON_ERROR),
            'new_value' => $new === null ? null : json_encode($new, JSON_THROW_ON_ERROR), 'reason' => $reason,
            'ip_address' => $request->ip(), 'occurred_at_utc' => CarbonImmutable::now('UTC'),
        ]);
        $audit->record($actor, 'attendance.desktop_exemption.'.$action, 'desktop_clock_in_exemption', $id, $old, $new, $request->ip());
    }

    private function writeDenied(User $actor, Request $request, int $id, string $reason): void
    {
        DB::table('desktop_clock_in_exemption_audit')->insert([
            'exemption_id' => $id, 'actor_user_id' => $actor->getKey(), 'actor_role' => (string) ($actor->getRoleNames()->first() ?? ''),
            'action' => 'denied', 'old_value' => null, 'new_value' => json_encode(['path' => $request->path()], JSON_THROW_ON_ERROR),
            'reason' => $reason, 'ip_address' => $request->ip(), 'occurred_at_utc' => CarbonImmutable::now('UTC'),
        ]);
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

    private function reviewer(Request $request): User
    {
        $actor = $this->actor($request);
        abort_unless($actor->hasAnyRole(['Admin', 'HR'], 'web'), 403, 'Only HR or Admin can review desktop exemptions.');

        return $actor;
    }
}
