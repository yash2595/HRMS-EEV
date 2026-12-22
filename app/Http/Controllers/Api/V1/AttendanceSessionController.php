<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Attendance\AttendanceService;
use App\Services\Employees\WorkspaceDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceSessionController extends Controller
{
    public function start(Request $request, AttendanceService $attendance): JsonResponse
    {
        $actor = $this->actor($request);
        if ($request->exists('desktop_connected') || $request->exists('desktop_device_id')
            || $request->exists('system_access_session_id') || $request->exists('status')) {
            app(\App\Services\Desktop\DesktopSessionHandoffService::class)
                ->assertWorkStartAllowed($actor, $request, 'attendance_check_in:spoofed_client_fields');
        }
        $data = $request->validate([
            'work_mode' => ['required', 'in:office,remote,field'],
            'activity_mode' => ['sometimes', 'in:SYSTEM_WORK,NON_SYSTEM_WORK'],
            'non_system_category' => ['sometimes', 'nullable', 'string', 'max:64'],
            'description' => ['sometimes', 'nullable', 'string', 'min:3', 'max:500'],
            'office_id' => ['required_if:work_mode,office', 'prohibited_unless:work_mode,office', 'integer', 'min:1'],
            'location' => ['sometimes', 'array:latitude,longitude,accuracy_meters,captured_at'],
            'location.latitude' => ['required_with:location', 'numeric', 'between:-90,90'],
            'location.longitude' => ['required_with:location', 'numeric', 'between:-180,180'],
            'location.accuracy_meters' => ['required_with:location', 'numeric', 'gt:0'],
            'location.captured_at' => ['required_with:location', 'string', 'max:40'],
            'desktop_connected' => ['prohibited'],
            'desktop_device_id' => ['prohibited'],
            'system_access_session_id' => ['prohibited'],
            'status' => ['prohibited'],
            'employee_id' => ['prohibited'],
            'check_in_at_utc' => ['prohibited'],
            'check_in_source' => ['prohibited'],
            'check_out_at_utc' => ['prohibited'],
            'check_out_source' => ['prohibited'],
        ]);
        $data['activity_mode'] = $data['activity_mode'] ?? 'SYSTEM_WORK';
        $session = $attendance->start($actor, $request, $data);
        WorkspaceDashboardService::forgetCachedFor($actor);

        return response()->json(['data' => $this->sessionPayload($session)], 201);
    }

    public function end(Request $request, string $session, AttendanceService $attendance): JsonResponse
    {
        $data = $request->validate([
            'location' => ['sometimes', 'array:latitude,longitude,accuracy_meters,captured_at'],
            'location.latitude' => ['required_with:location', 'numeric', 'between:-90,90'],
            'location.longitude' => ['required_with:location', 'numeric', 'between:-180,180'],
            'location.accuracy_meters' => ['required_with:location', 'numeric', 'gt:0'],
            'location.captured_at' => ['required_with:location', 'string', 'max:40'],
            'work_summary' => ['sometimes', 'array'],
        ]);

        // Mandatory logout work summary (Yash's rule, 2026-12-13): clock-out
        // is blocked until the employee files the day's work task-wise.
        // The deeper per-entry validation lives in AttendanceService::end.
        if (! is_array($data['work_summary'] ?? null) || $data['work_summary'] === []) {
            $message = 'Add a task-wise summary of today\'s work before clocking out. Every entry needs the task, the minutes spent, and what you did.';

            return response()->json([
                'message' => $message,
                'code' => 'WORK_SUMMARY_REQUIRED',
                'errors' => ['work_summary' => [$message]],
            ], 422);
        }

        $actor = $this->actor($request);
        $ended = $attendance->end($actor, $request, (int) $session, $data);
        WorkspaceDashboardService::forgetCachedFor($actor);

        return response()->json([
            'data' => $this->sessionPayload($ended),
        ]);
    }

    public function startBreak(Request $request, string $session, AttendanceService $attendance): JsonResponse
    {
        $data = $request->validate(['break_type' => ['sometimes', 'in:scheduled,unscheduled']]);
        $actor = $this->actor($request);
        $break = $attendance->startBreak($actor, (int) $session, $data, $request);
        WorkspaceDashboardService::forgetCachedFor($actor);

        return response()->json(['data' => $this->breakPayload($break)], 201);
    }

    public function endBreak(Request $request, string $session, string $break, AttendanceService $attendance): JsonResponse
    {
        $actor = $this->actor($request);
        $record = $attendance->endBreak($actor, (int) $session, (int) $break, $request);
        WorkspaceDashboardService::forgetCachedFor($actor);

        return response()->json(['data' => $this->breakPayload($record)]);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    /** @return array<string, mixed> */
    private function sessionPayload(object $session): array
    {
        return [
            'id' => (int) $session->getKey(),
            'attendance_day_id' => (int) $session->attendance_day_id,
            'employee_id' => (int) $session->employee_id,
            'check_in_at_utc' => $session->check_in_at_utc?->utc()->toIso8601String(),
            'check_out_at_utc' => $session->check_out_at_utc?->utc()->toIso8601String(),
            'check_in_source' => $session->check_in_source,
            'check_out_source' => $session->check_out_source,
            'work_mode' => $session->work_mode,
            'office_id' => $session->office_id === null ? null : (int) $session->office_id,
            'location_outcome' => $session->getAttribute('location_outcome'),
            'status' => $session->status,
            'policy_outcome' => $session->getAttribute('attendance_policy_outcome'),
            'work_summary_outcome' => $session->getAttribute('work_summary_outcome'),
        ];
    }

    /** @return array<string, mixed> */
    private function breakPayload(object $break): array
    {
        return [
            'id' => (int) $break->getKey(),
            'attendance_session_id' => (int) $break->attendance_session_id,
            'break_type' => $break->break_type,
            'started_at_utc' => $break->started_at_utc?->utc()->toIso8601String(),
            'ended_at_utc' => $break->ended_at_utc?->utc()->toIso8601String(),
            'status' => $break->status,
            'resumed_work_mode' => $break->getAttribute('resumed_work_mode'),
        ];
    }
}
