<?php

namespace App\Services\Attendance;

use App\Models\AttendanceBreakSession;
use App\Models\AttendanceDay;
use App\Models\DesktopActivityInterval;
use App\Models\Employee;
use App\Models\IdleException;
use App\Models\IdleSessionExclusion;
use App\Models\User;
use App\Services\Employees\NotificationPublisher;
use App\Support\RequestMemo;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Idle exceptions + approved idle exclusions (Dec 2026, PDF §8).
 *
 * Flow: an employee raises an idle exception for a window of recorded idle
 * time ("was in a meeting / on a call — this idle should not count"), with a
 * mandatory reason. A Team Leader (own team) or Admin/HR (organisation,
 * via AttendanceAuthorization::assertCanReviewEmployee — the same scoping
 * as attendance corrections) approves or rejects, also with a mandatory
 * reason. Approval writes a row in `idle_session_exclusions` — the
 * persisted approval record — and WorkModeService feeds those windows to
 * WorkModeSummaryCalculator, which removes them from counted idle and from
 * the productivity deduction (own bucket, never silently active). Rejection
 * leaves the idle counted. An approver can also create an exclusion
 * directly (no exception) and revoke one; revocation stops the exclusion
 * from applying. Every step writes a central audit_logs entry.
 *
 * Overlap guard: active (non-revoked) exclusions for one employee may not
 * overlap each other, and a pending exception may not overlap another
 * pending exception for the same employee — the calculator's per-window
 * breakdown assumes non-overlapping windows.
 *
 * Authorisation reuses existing permissions only: employees raise under
 * `attendance.corrections.manage-own`; approvers act under the
 * `attendance.corrections.review.*` scope. No new permission is invented.
 */
class IdleExceptionService
{
    public const MAX_WINDOW_SECONDS = 43200;

    public function __construct(
        private readonly AttendanceAuthorization $attendance,
        private readonly OrganizationAudit $audit,
    ) {}

    /**
     * @param  array{employee_id?: int|null, desktop_activity_interval_id?: int|null, started_at_utc?: string|null, ended_at_utc?: string|null, reason: string}  $data
     */
    public function raise(User $actor, array $data): IdleException
    {
        $reason = $this->requiredReason($data['reason'] ?? null, 'reason');
        $employeeId = $data['employee_id'] ?? null;
        if ($employeeId === null) {
            $employee = $this->attendance->ownEmployee($actor, 'attendance.corrections.manage-own');
        } else {
            $employee = Employee::query()->whereKey((int) $employeeId)->firstOrFail();
            $this->attendance->assertCanReviewEmployee($actor, $employee);
        }

        return DB::transaction(function () use ($actor, $employee, $data, $reason): IdleException {
            $window = $this->resolveWindow($employee, $data);
            $this->assertNoOverlappingPendingException($employee, $window);
            $this->assertNoOverlappingExclusion($employee, $window);

            $exception = new IdleException;
            $exception->forceFill([
                'employee_id' => $employee->getKey(),
                'attendance_day_id' => $window['day_id'],
                'attendance_session_id' => $window['session_id'],
                'desktop_activity_interval_id' => $window['interval_id'],
                'started_at_utc' => $window['start']->format('Y-m-d H:i:s.u'),
                'ended_at_utc' => $window['end']->format('Y-m-d H:i:s.u'),
                'reason' => $reason,
                'status' => 'pending',
                'requested_by_user_id' => $actor->getKey(),
            ])->save();
            $this->audit->record($actor, 'attendance.idle_exception.raised', 'idle_exception', (int) $exception->getKey(), null, [
                'employee_id' => (int) $employee->getKey(),
                'started_at_utc' => $window['start']->toIso8601String(),
                'ended_at_utc' => $window['end']->toIso8601String(),
                'reason' => $reason,
            ]);
            // Notify the reviewer (previously nobody was notified). Same
            // resolution as attendance corrections, which share the review
            // permission scope.
            $publisher = app(NotificationPublisher::class);
            $reviewer = RequestMemo::hasTable('notifications') && RequestMemo::hasTable('notification_rules')
                ? $publisher->assignedCorrectionReviewer((int) $employee->getKey())
                : null;
            if ($reviewer !== null && $reviewer['user_id'] !== (int) $actor->getKey()) {
                $publisher->publish($reviewer['user_id'], 'idle_exception.requested', 'idle_exception', 'idle_exception',
                    (int) $exception->getKey(), 'Idle exception pending',
                    'An idle exception in your reporting scope needs review.', requiredPermission: $reviewer['permission']);
            }

            return $exception->refresh();
        }, 3);
    }

    /** @return LengthAwarePaginator<int, IdleException> */
    public function own(User $actor, int $perPage, ?string $status = null): LengthAwarePaginator
    {
        $employee = $this->attendance->ownEmployee($actor, 'attendance.corrections.manage-own');

        return IdleException::query()->where('employee_id', $employee->getKey())
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(min(max($perPage, 1), 100));
    }

    /** @return LengthAwarePaginator<int, IdleException> */
    public function reviewQueue(User $actor, int $perPage, ?string $status = null): LengthAwarePaginator
    {
        $employeeIds = $this->attendance->reviewableEmployees($actor)->pluck('employees.id');

        return IdleException::query()->whereIn('employee_id', $employeeIds)
            ->where('requested_by_user_id', '!=', $actor->getKey())
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(min(max($perPage, 1), 100));
    }

    public function decide(User $actor, int $id, string $decision, ?string $reason): IdleException
    {
        $decisionReason = $this->requiredReason($reason, 'decision_reason');
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw ValidationException::withMessages(['decision' => 'A decision of approved or rejected is required.']);
        }
        $identity = IdleException::query()->findOrFail($id);

        return DB::transaction(function () use ($actor, $id, $decision, $decisionReason, $identity): IdleException {
            $employee = Employee::query()->whereKey($identity->employee_id)->lockForUpdate()->firstOrFail();
            $this->attendance->assertCanReviewEmployee($actor, $employee);
            abort_if((int) $identity->requested_by_user_id === (int) $actor->getKey(), 403);
            $exception = IdleException::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($exception->status !== 'pending') {
                throw new ConflictHttpException('This idle exception has already been decided.');
            }
            $now = CarbonImmutable::now('UTC');
            $exception->forceFill([
                'status' => $decision,
                'decided_by_user_id' => $actor->getKey(),
                'decision_reason' => $decisionReason,
                'decided_at_utc' => $now->format('Y-m-d H:i:s.u'),
            ])->save();
            $this->audit->record($actor, 'attendance.idle_exception.'.$decision, 'idle_exception', $id,
                ['status' => 'pending'],
                ['status' => $decision, 'reason' => $decisionReason, 'employee_id' => (int) $employee->getKey()]);

            if ($decision === 'approved') {
                $this->createExclusionRow($actor, $employee, $exception, $decisionReason);
            }

            return $exception->refresh();
        }, 3);
    }

    /**
     * Direct approval of an idle window by a TL/Admin, without an exception
     * being raised first (PDF §8 item 1: an admin/TL-approved idle session).
     *
     * @param  array{employee_id: int, desktop_activity_interval_id?: int|null, started_at_utc?: string|null, ended_at_utc?: string|null, reason: string}  $data
     */
    public function createDirectExclusion(User $actor, array $data): IdleSessionExclusion
    {
        $reason = $this->requiredReason($data['reason'] ?? null, 'reason');
        $employee = Employee::query()->whereKey((int) $data['employee_id'])->firstOrFail();

        return DB::transaction(function () use ($actor, $employee, $data, $reason): IdleSessionExclusion {
            $this->attendance->assertCanReviewEmployee($actor, $employee);
            $window = $this->resolveWindow($employee, $data);
            $this->assertNoOverlappingExclusion($employee, $window);

            return $this->createExclusionRow($actor, $employee, null, $reason, $window);
        }, 3);
    }

    public function revokeExclusion(User $actor, int $id, ?string $reason): IdleSessionExclusion
    {
        $revokeReason = $this->requiredReason($reason, 'reason');
        $identity = IdleSessionExclusion::query()->findOrFail($id);

        return DB::transaction(function () use ($actor, $id, $revokeReason, $identity): IdleSessionExclusion {
            $employee = Employee::query()->whereKey($identity->employee_id)->lockForUpdate()->firstOrFail();
            $this->attendance->assertCanReviewEmployee($actor, $employee);
            $exclusion = IdleSessionExclusion::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($exclusion->revoked_at_utc !== null) {
                throw new ConflictHttpException('This idle exclusion has already been revoked.');
            }
            $now = CarbonImmutable::now('UTC');
            $exclusion->forceFill([
                'revoked_by_user_id' => $actor->getKey(),
                'revoke_reason' => $revokeReason,
                'revoked_at_utc' => $now->format('Y-m-d H:i:s.u'),
            ])->save();
            $this->audit->record($actor, 'attendance.idle_exclusion.revoked', 'idle_session_exclusion', $id,
                ['revoked_at_utc' => null],
                ['revoked_at_utc' => $now->toIso8601String(), 'reason' => $revokeReason, 'employee_id' => (int) $employee->getKey()]);

            return $exclusion->refresh();
        }, 3);
    }

    /**
     * Active (non-revoked) exclusion windows for one employee, as the
     * calculator consumes them. All windows are returned — the calculator
     * only counts overlap with the day's own idle segments, so a window
     * spanning days is harmless.
     *
     * @return list<array{id: int, started_at_utc: string, ended_at_utc: string}>
     */
    public function exclusionRangesForEmployee(int $employeeId): array
    {
        if (! RequestMemo::hasTable('idle_session_exclusions')) {
            return [];
        }

        return IdleSessionExclusion::query()->where('employee_id', $employeeId)
            ->whereNull('revoked_at_utc')
            ->orderBy('started_at_utc')->orderBy('id')
            ->get(['id', 'started_at_utc', 'ended_at_utc'])
            ->map(fn (IdleSessionExclusion $row): array => [
                'id' => (int) $row->getKey(),
                'started_at_utc' => $row->started_at_utc->utc()->toIso8601String(),
                'ended_at_utc' => $row->ended_at_utc->utc()->toIso8601String(),
            ])->all();
    }

    /** @return list<IdleSessionExclusion> */
    public function exclusionsForEmployee(int $employeeId): array
    {
        if (! RequestMemo::hasTable('idle_session_exclusions')) {
            return [];
        }

        return IdleSessionExclusion::query()->where('employee_id', $employeeId)
            ->whereNull('revoked_at_utc')
            ->orderBy('started_at_utc')->orderBy('id')->get()->all();
    }

    /**
     * Batch variant for analytics over many employees: one query, grouped
     * by employee id, same ordering as exclusionsForEmployee().
     *
     * @param  list<int>  $employeeIds
     * @return array<int, list<IdleSessionExclusion>>
     */
    public function exclusionsForEmployees(array $employeeIds): array
    {
        $grouped = array_fill_keys($employeeIds, []);
        if ($employeeIds === [] || ! RequestMemo::hasTable('idle_session_exclusions')) {
            return $grouped;
        }
        $rows = IdleSessionExclusion::query()->whereIn('employee_id', $employeeIds)
            ->whereNull('revoked_at_utc')
            ->orderBy('started_at_utc')->orderBy('id')->get();
        foreach ($rows as $row) {
            $grouped[(int) $row->employee_id][] = $row;
        }

        return $grouped;
    }

    /**
     * Resolve the exception/exclusion window: either from a recorded idle
     * interval (the window is the interval's bounds) or from explicit
     * start/end datetimes. The window must overlap at least one recorded
     * system_idle interval for the employee, otherwise there is no idle to
     * exclude.
     *
     * @param  array{desktop_activity_interval_id?: int|null, started_at_utc?: string|null, ended_at_utc?: string|null}  $data
     * @return array{start: CarbonImmutable, end: CarbonImmutable, day_id: int|null, session_id: int|null, interval_id: int|null}
     */
    private function resolveWindow(Employee $employee, array $data): array
    {
        $intervalId = $data['desktop_activity_interval_id'] ?? null;
        if ($intervalId !== null) {
            $interval = DesktopActivityInterval::query()->whereKey((int) $intervalId)
                ->where('employee_id', $employee->getKey())->firstOrFail();
            if ($interval->activity_state !== 'system_idle') {
                throw ValidationException::withMessages(['desktop_activity_interval_id' => 'Only a recorded idle interval can be excluded.']);
            }
            $start = CarbonImmutable::parse($interval->started_at_utc)->utc();
            $end = CarbonImmutable::parse($interval->ended_at_utc)->utc();

            return [
                'start' => $start, 'end' => $end,
                'day_id' => $interval->attendance_day_id === null ? null : (int) $interval->attendance_day_id,
                'session_id' => $interval->attendance_session_id === null ? null : (int) $interval->attendance_session_id,
                'interval_id' => (int) $interval->getKey(),
            ];
        }

        if (! is_string($data['started_at_utc'] ?? null) || ! is_string($data['ended_at_utc'] ?? null)) {
            throw ValidationException::withMessages(['started_at_utc' => 'An idle interval or an explicit start and end are required.']);
        }
        try {
            $start = CarbonImmutable::parse($data['started_at_utc'])->utc();
            $end = CarbonImmutable::parse($data['ended_at_utc'])->utc();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['started_at_utc' => 'The exclusion window datetimes are invalid.']);
        }
        if ($end->lessThanOrEqualTo($start) || $end->getTimestamp() - $start->getTimestamp() > self::MAX_WINDOW_SECONDS) {
            throw ValidationException::withMessages(['ended_at_utc' => 'The exclusion window must be between 1 second and 12 hours.']);
        }
        $overlapsIdle = DesktopActivityInterval::query()->where('employee_id', $employee->getKey())
            ->where('activity_state', 'system_idle')
            ->where('started_at_utc', '<', $end->format('Y-m-d H:i:s.u'))
            ->where('ended_at_utc', '>', $start->format('Y-m-d H:i:s.u'))
            ->exists();
        if (! $overlapsIdle) {
            throw ValidationException::withMessages(['started_at_utc' => 'The window does not overlap any recorded idle time for this employee.']);
        }
        // A window lying entirely inside a break has no COUNTED idle to
        // exclude (break segments win over idle in the summary), so an
        // exclusion would be created with applied_seconds=0. Reject it
        // instead of recording a no-op exclusion.
        $insideBreak = AttendanceBreakSession::query()->where('employee_id', $employee->getKey())
            ->whereIn('status', ['active', 'ended'])
            ->where('started_at_utc', '<=', $start->format('Y-m-d H:i:s.u'))
            ->where(function ($query) use ($end): void {
                $query->whereNull('ended_at_utc')
                    ->orWhere('ended_at_utc', '>=', $end->format('Y-m-d H:i:s.u'));
            })
            ->exists();
        if ($insideBreak) {
            throw ValidationException::withMessages(['started_at_utc' => 'The window lies entirely inside a break, so there is no counted idle time to exclude.']);
        }
        $day = AttendanceDay::query()->where('employee_id', $employee->getKey())
            ->whereDate('work_date', $start->toDateString())->first();

        return [
            'start' => $start, 'end' => $end,
            'day_id' => $day === null ? null : (int) $day->getKey(),
            'session_id' => null, 'interval_id' => null,
        ];
    }

    /** @param array{start: CarbonImmutable, end: CarbonImmutable} $window */
    private function assertNoOverlappingPendingException(Employee $employee, array $window): void
    {
        $overlap = IdleException::query()->where('employee_id', $employee->getKey())->where('status', 'pending')
            ->where('started_at_utc', '<', $window['end']->format('Y-m-d H:i:s.u'))
            ->where('ended_at_utc', '>', $window['start']->format('Y-m-d H:i:s.u'))
            ->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['started_at_utc' => 'A pending idle exception already covers part of this window.']);
        }
    }

    /** @param array{start: CarbonImmutable, end: CarbonImmutable} $window */
    private function assertNoOverlappingExclusion(Employee $employee, array $window): void
    {
        $overlap = IdleSessionExclusion::query()->where('employee_id', $employee->getKey())->whereNull('revoked_at_utc')
            ->where('started_at_utc', '<', $window['end']->format('Y-m-d H:i:s.u'))
            ->where('ended_at_utc', '>', $window['start']->format('Y-m-d H:i:s.u'))
            ->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['started_at_utc' => 'An approved idle exclusion already covers part of this window.']);
        }
    }

    /**
     * @param  array{start: CarbonImmutable, end: CarbonImmutable, day_id: int|null}|null  $window
     */
    private function createExclusionRow(User $actor, Employee $employee, ?IdleException $exception, string $reason, ?array $window = null): IdleSessionExclusion
    {
        $window ??= [
            'start' => CarbonImmutable::parse($exception->started_at_utc)->utc(),
            'end' => CarbonImmutable::parse($exception->ended_at_utc)->utc(),
            'day_id' => $exception->attendance_day_id === null ? null : (int) $exception->attendance_day_id,
        ];
        $exclusion = new IdleSessionExclusion;
        $exclusion->forceFill([
            'idle_exception_id' => $exception === null ? null : (int) $exception->getKey(),
            'employee_id' => $employee->getKey(),
            'attendance_day_id' => $window['day_id'],
            'started_at_utc' => $window['start']->format('Y-m-d H:i:s.u'),
            'ended_at_utc' => $window['end']->format('Y-m-d H:i:s.u'),
            'approved_by_user_id' => $actor->getKey(),
            'reason' => $reason,
        ])->save();
        $this->audit->record($actor, 'attendance.idle_exclusion.created', 'idle_session_exclusion', (int) $exclusion->getKey(), null, [
            'employee_id' => (int) $employee->getKey(),
            'idle_exception_id' => $exception === null ? null : (int) $exception->getKey(),
            'started_at_utc' => $window['start']->toIso8601String(),
            'ended_at_utc' => $window['end']->toIso8601String(),
            'reason' => $reason,
        ]);

        return $exclusion->refresh();
    }

    private function requiredReason(mixed $value, string $field): string
    {
        $reason = is_string($value) ? trim($value) : '';
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages([$field => 'An audit reason between 3 and 1000 characters is required.']);
        }

        return $reason;
    }
}
