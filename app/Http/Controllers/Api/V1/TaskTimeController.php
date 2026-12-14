<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DesktopDevice;
use App\Models\EmployeeTaskTimeInterval;
use App\Models\User;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Employees\SystemAccessSessionService;
use App\Services\Projects\EmployeeTaskTimeTrackingService;
use App\Services\Projects\ProjectAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaskTimeController extends Controller
{
    public function current(Request $request, EmployeeTaskTimeTrackingService $timers): JsonResponse
    {
        return response()->json(['data' => $this->serialize($timers->current($this->actor($request)))]);
    }

    public function day(Request $request, string $date, EmployeeTaskTimeTrackingService $timers): JsonResponse
    {
        $validated = validator(
            ['work_date' => $date, 'attendance_session_id' => $request->query('attendance_session_id')],
            [
                'work_date' => ['required', 'date_format:Y-m-d'],
                // Optional session scope for the clock-out pre-fill: a second
                // same-day session must only see its own tracked intervals,
                // not the morning session's (2026-12-14).
                'attendance_session_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            ],
        )->validate();

        $sessionId = isset($validated['attendance_session_id']) && $validated['attendance_session_id'] !== null
            ? (int) $validated['attendance_session_id'] : null;

        return response()->json(['data' => $timers->daily($this->actor($request), $date, $sessionId)]);
    }

    public function start(Request $request, string $project, string $task, EmployeeTaskTimeTrackingService $timers, DesktopSessionHandoffService $handoffs): JsonResponse
    {
        $actor = $this->actor($request);
        $this->preflightSpoofedDesktopFields($request, $actor, $handoffs);
        $data = $this->validatedEvent($request);
        $this->assertDesktopPresentForBrowserStart($request, $actor, $handoffs);
        $interval = $timers->start(
            $actor, (int) $project, (int) $task, $data['event_id'], $this->context($request),
        );

        return response()->json(['data' => $this->serialize($interval)], 201);
    }

    public function resume(Request $request, string $project, string $task, EmployeeTaskTimeTrackingService $timers, DesktopSessionHandoffService $handoffs): JsonResponse
    {
        $actor = $this->actor($request);
        $this->preflightSpoofedDesktopFields($request, $actor, $handoffs);
        $data = $this->validatedEvent($request);
        $this->assertDesktopPresentForBrowserStart($request, $actor, $handoffs);
        $interval = $timers->resume(
            $actor, (int) $project, (int) $task, $data['event_id'], $this->context($request),
        );

        return response()->json(['data' => $this->serialize($interval)], 201);
    }

    public function pause(Request $request, string $project, string $task, EmployeeTaskTimeTrackingService $timers): JsonResponse
    {
        $data = $this->validatedEvent($request);
        $interval = $timers->pause(
            $this->actor($request), (int) $project, (int) $task, $data['event_id'], $this->context($request),
        );

        return response()->json(['data' => $this->serialize($interval)]);
    }

    public function pauseOnTabClose(Request $request, EmployeeTaskTimeTrackingService $timers): JsonResponse
    {
        $data = $this->validatedEvent($request);
        $interval = $timers->pauseCurrent($this->actor($request), $data['event_id'], $this->context($request));

        return response()->json(['data' => $this->serialize($interval)])->header('Cache-Control', 'no-store, private');
    }

    public function stop(Request $request, string $project, string $task, EmployeeTaskTimeTrackingService $timers): JsonResponse
    {
        $data = $this->validatedEvent($request);
        $interval = $timers->stop(
            $this->actor($request), (int) $project, (int) $task, $data['event_id'], $this->context($request),
        );

        return response()->json(['data' => $this->serialize($interval)]);
    }

    public function switch(Request $request, string $project, string $task, EmployeeTaskTimeTrackingService $timers, DesktopSessionHandoffService $handoffs): JsonResponse
    {
        $actor = $this->actor($request);
        $this->preflightSpoofedDesktopFields($request, $actor, $handoffs);
        $data = $this->validatedEvent($request, true);
        $this->assertDesktopPresentForBrowserStart($request, $actor, $handoffs);
        $result = $timers->switch(
            $actor, (int) $project, (int) $task,
            (int) $data['next_project_id'], (int) $data['next_task_id'],
            $data['event_id'], $this->context($request),
        );

        return response()->json([
            'data' => [
                'ended' => $this->serialize($result['ended']),
                'started' => $this->serialize($result['started']),
            ],
        ]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }

    private function assertDesktopPresentForBrowserStart(Request $request, User $actor, DesktopSessionHandoffService $handoffs): void
    {
        $handoffs->assertWorkStartAllowed($actor, $request, 'task_timer_start');
    }

    private function preflightSpoofedDesktopFields(Request $request, User $actor, DesktopSessionHandoffService $handoffs): void
    {
        foreach (['desktop_connected', 'desktop_device_id', 'system_access_session_id', 'source', 'status'] as $field) {
            if ($request->exists($field)) {
                $handoffs->assertWorkStartAllowed($actor, $request, 'task_timer_start:spoofed_client_fields');
                return;
            }
        }
    }

    /** @return array{event_id: string, next_project_id?: int, next_task_id?: int} */
    private function validatedEvent(Request $request, bool $switch = false): array
    {
        return $request->validate([
            'event_id' => ['required', 'uuid'],
            'next_project_id' => $switch ? ['required', 'integer', 'min:1'] : ['prohibited'],
            'next_task_id' => $switch ? ['required', 'integer', 'min:1'] : ['prohibited'],
            'employee_id' => ['prohibited'],
            'project_id' => ['prohibited'],
            'project_task_id' => ['prohibited'],
            'project_task_assignment_id' => ['prohibited'],
            'attendance_day_id' => ['prohibited'],
            'attendance_session_id' => ['prohibited'],
            'official_duty_request_id' => ['prohibited'],
            'system_access_session_id' => ['prohibited'],
            'desktop_device_id' => ['prohibited'],
            'source' => ['prohibited'],
            'started_at_utc' => ['prohibited'],
            'ended_at_utc' => ['prohibited'],
            'started_event_hash' => ['prohibited'],
            'ended_event_hash' => ['prohibited'],
        ]);
    }

    /** @return array{source: string, system_access_session_id: int, desktop_device_id: ?int} */
    private function context(Request $request): array
    {
        $actor = $this->actor($request);
        $now = CarbonImmutable::now('UTC');
        $device = $request->attributes->get('desktop.device');
        if ($device instanceof DesktopDevice) {
            $accessSessionId = app(DesktopSessionHandoffService::class)
                ->activeSystemAccessSessionId($device, $actor, $now, $request);
            abort_if($accessSessionId === null, 401, 'The desktop authorization session is no longer active.');

            return [
                'source' => 'desktop',
                'system_access_session_id' => $accessSessionId,
                'desktop_device_id' => (int) $device->getKey(),
            ];
        }

        $employeeId = (int) app(ProjectAccess::class)->employeeId($actor);
        abort_if($employeeId < 1, 403);
        $accessSessionId = app(SystemAccessSessionService::class)->activeSessionIdForEmployee($employeeId, $request);
        abort_if($accessSessionId === null, 409, 'An active authenticated browser session is required.');

        return [
            'source' => 'browser',
            'system_access_session_id' => $accessSessionId,
            'desktop_device_id' => null,
        ];
    }

    private function serialize(?EmployeeTaskTimeInterval $interval): ?array
    {
        if ($interval === null) {
            return null;
        }

        return $interval->only([
            'id', 'employee_id', 'project_id', 'project_task_id', 'project_task_assignment_id',
            'attendance_day_id', 'attendance_session_id', 'official_duty_request_id',
            'system_access_session_id', 'desktop_device_id', 'started_by_user_id',
            'ended_by_user_id', 'source', 'started_at_utc', 'ended_at_utc', 'end_reason',
            'created_at', 'updated_at',
        ]);
    }
}
