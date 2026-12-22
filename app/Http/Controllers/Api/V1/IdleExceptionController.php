<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\IdleException;
use App\Models\IdleSessionExclusion;
use App\Models\User;
use App\Services\Attendance\IdleExceptionService;
use App\Services\Attendance\WorkModeService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IdleExceptionController extends Controller
{
    public function store(Request $request, IdleExceptionService $idle): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'desktop_activity_interval_id' => ['sometimes', 'integer', 'min:1'],
            'started_at_utc' => ['sometimes', 'date'],
            'ended_at_utc' => ['sometimes', 'date'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        return response()->json(['data' => $this->exceptionPayload($idle->raise($this->actor($request), $data))], 201);
    }

    public function own(Request $request, IdleExceptionService $idle): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'in:pending,approved,rejected'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->page($idle->own($this->actor($request), (int) ($data['per_page'] ?? 20), $data['status'] ?? null));
    }

    public function reviewQueue(Request $request, IdleExceptionService $idle): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'in:pending,approved,rejected'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->page($idle->reviewQueue($this->actor($request), (int) ($data['per_page'] ?? 20), $data['status'] ?? null));
    }

    public function decide(Request $request, string $exception, IdleExceptionService $idle): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'decision_reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        return response()->json(['data' => $this->exceptionPayload($idle->decide(
            $this->actor($request), (int) $exception, $data['decision'], $data['decision_reason'],
        ))]);
    }

    public function storeExclusion(Request $request, IdleExceptionService $idle): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'],
            'desktop_activity_interval_id' => ['sometimes', 'integer', 'min:1'],
            'started_at_utc' => ['sometimes', 'date'],
            'ended_at_utc' => ['sometimes', 'date'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        return response()->json(['data' => $this->exclusionPayload($idle->createDirectExclusion($this->actor($request), $data))], 201);
    }

    public function revokeExclusion(Request $request, string $exclusion, IdleExceptionService $idle): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        return response()->json(['data' => $this->exclusionPayload($idle->revokeExclusion(
            $this->actor($request), (int) $exclusion, $data['reason'],
        ))]);
    }

    /**
     * Admin idle report for one employee-day (PDF §8 item 3): the day's
     * idle totals with excluded idle shown separately, so
     * gross idle = counted idle + excluded idle reconciles, plus the
     * exclusion rows with their applied seconds.
     */
    public function dayExclusions(Request $request, string $employee, string $date, WorkModeService $modes): JsonResponse
    {
        validator(['work_date' => $date], ['work_date' => ['required', 'date_format:Y-m-d']])->validate();
        $summary = $modes->dailySummary($this->actor($request), (int) $employee, $date);
        $activity = $summary['activity'];

        return response()->json(['data' => [
            'employee_id' => (int) $employee,
            'work_date' => $date,
            'gross_recorded_seconds' => $activity['gross_recorded_seconds'],
            'system_active_seconds' => $activity['system_active_seconds'],
            'system_idle_seconds' => $activity['system_idle_seconds'],
            'system_idle_seconds_before_adjustment' => $activity['system_idle_seconds_before_adjustment'],
            'idle_adjustment_seconds' => $activity['idle_adjustment_seconds'],
            'approved_excluded_idle_seconds' => $activity['approved_excluded_idle_seconds'],
            'gross_idle_seconds' => $activity['gross_idle_seconds'],
            'productive_hours_seconds' => $activity['productive_hours_seconds'],
            'verified_productive_seconds' => $activity['verified_productive_seconds'],
            'productivity_percent' => $activity['productivity_percent'],
            'idle_exclusions' => $summary['idle_exclusions'],
        ]]);
    }

    /** @return array<string, mixed> */
    private function exceptionPayload(IdleException $exception): array
    {
        return [
            'id' => (int) $exception->getKey(),
            'employee_id' => (int) $exception->employee_id,
            'employee_name' => $exception->employee?->user?->name,
            'employee_number' => $exception->employee?->employee_number,
            'attendance_day_id' => $exception->attendance_day_id === null ? null : (int) $exception->attendance_day_id,
            'attendance_session_id' => $exception->attendance_session_id === null ? null : (int) $exception->attendance_session_id,
            'desktop_activity_interval_id' => $exception->desktop_activity_interval_id === null ? null : (int) $exception->desktop_activity_interval_id,
            'started_at_utc' => $exception->started_at_utc->utc()->toIso8601String(),
            'ended_at_utc' => $exception->ended_at_utc->utc()->toIso8601String(),
            'reason' => $exception->reason,
            'status' => $exception->status,
            'requested_by_user_id' => (int) $exception->requested_by_user_id,
            'decided_by_user_id' => $exception->decided_by_user_id === null ? null : (int) $exception->decided_by_user_id,
            'decision_reason' => $exception->decision_reason,
            'decided_at_utc' => $exception->decided_at_utc?->utc()->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function exclusionPayload(IdleSessionExclusion $exclusion): array
    {
        return [
            'id' => (int) $exclusion->getKey(),
            'idle_exception_id' => $exclusion->idle_exception_id === null ? null : (int) $exclusion->idle_exception_id,
            'employee_id' => (int) $exclusion->employee_id,
            'attendance_day_id' => $exclusion->attendance_day_id === null ? null : (int) $exclusion->attendance_day_id,
            'started_at_utc' => $exclusion->started_at_utc->utc()->toIso8601String(),
            'ended_at_utc' => $exclusion->ended_at_utc->utc()->toIso8601String(),
            'approved_by_user_id' => (int) $exclusion->approved_by_user_id,
            'reason' => $exclusion->reason,
            'revoked_by_user_id' => $exclusion->revoked_by_user_id === null ? null : (int) $exclusion->revoked_by_user_id,
            'revoke_reason' => $exclusion->revoke_reason,
            'revoked_at_utc' => $exclusion->revoked_at_utc?->utc()->toIso8601String(),
        ];
    }

    /** @param LengthAwarePaginator<int, IdleException> $page */
    private function page(LengthAwarePaginator $page): JsonResponse
    {
        $page->getCollection()->load('employee.user');

        return response()->json([
            'data' => $page->getCollection()->map(fn (IdleException $exception): array => $this->exceptionPayload($exception))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
