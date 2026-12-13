<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AttendanceDay;
use App\Models\User;
use App\Services\Attendance\AttendanceWorkSummaryService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceWorkSummaryController extends Controller
{
    public function own(Request $request, string $date, AttendanceWorkSummaryService $summaries): JsonResponse
    {
        $this->validateDate($date);

        try {
            return response()->json(['data' => $summaries->own($this->actor($request), $date)]);
        } catch (ModelNotFoundException $exception) {
            // No attendance day exists yet (employee has not clocked in):
            // return an empty not-started payload instead of a 404.
            if ($exception->getModel() !== AttendanceDay::class) {
                throw $exception;
            }

            return response()->json(['data' => $this->emptyPayload(null, $date)]);
        }
    }

    public function employee(Request $request, string $employee, string $date, AttendanceWorkSummaryService $summaries): JsonResponse
    {
        $this->validateDate($date);

        try {
            return response()->json(['data' => $summaries->forEmployee($this->actor($request), (int) $employee, $date)]);
        } catch (ModelNotFoundException $exception) {
            // Only a missing attendance day becomes an empty payload; a
            // missing employee must still 404.
            if ($exception->getModel() !== AttendanceDay::class) {
                throw $exception;
            }

            return response()->json(['data' => $this->emptyPayload((int) $employee, $date)]);
        }
    }

    /**
     * Empty not-started payload, shaped exactly like the service payload so
     * the work-summary page renders its empty state instead of erroring.
     *
     * @return array<string, mixed>
     */
    private function emptyPayload(?int $employeeId, string $date): array
    {
        return [
            'attendance_day_id' => null,
            'employee_id' => $employeeId,
            'work_date' => $date,
            'work_timezone' => (string) config('app.business_timezone', 'Asia/Kolkata'),
            'status' => 'not_started',
            'pending_summary_exception' => false,
            'regular_work_summary' => null,
            'regular_minutes' => 0,
            'after_hours_work_summary' => null,
            'after_hours_minutes' => 0,
            'remarks' => null,
            'submitted_at_utc' => null,
        ];
    }

    public function submit(Request $request, string $date, AttendanceWorkSummaryService $summaries): JsonResponse
    {
        $this->validateDate($date);
        $data = $request->validate([
            'regular_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'after_hours_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'regular_work_summary' => ['nullable', 'string', 'max:2000'],
            'after_hours_work_summary' => ['nullable', 'string', 'max:2000'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'employee_id' => ['prohibited'],
            'project_id' => ['prohibited'],
            'project_task_id' => ['prohibited'],
            'status' => ['prohibited'],
            'submitted_at_utc' => ['prohibited'],
        ]);

        return response()->json(['data' => $summaries->submitOwn($this->actor($request), $date, $data)]);
    }

    public function ownSession(Request $request, string $session, AttendanceWorkSummaryService $summaries): JsonResponse
    {
        return response()->json(['data' => $summaries->ownSession($this->actor($request), (int) $session)]);
    }

    public function saveSession(Request $request, string $session, AttendanceWorkSummaryService $summaries): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:0'],
            'completed_work' => ['nullable', 'string', 'max:2000'],
            'pending_work' => ['nullable', 'string', 'max:2000'],
            'progress_outcome' => ['nullable', 'string', 'max:2000'],
            'challenges' => ['nullable', 'string', 'max:2000'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'regular_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'after_hours_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'employee_id' => ['prohibited'],
            'attendance_day_id' => ['prohibited'],
            'status' => ['prohibited'],
            'submitted_at_utc' => ['prohibited'],
        ]);

        return response()->json(['data' => $summaries->saveOwnSession($this->actor($request), (int) $session, $data, false)]);
    }

    public function submitSession(Request $request, string $session, AttendanceWorkSummaryService $summaries): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:0'],
            'completed_work' => ['required', 'string', 'min:3', 'max:2000'],
            'pending_work' => ['nullable', 'string', 'max:2000'],
            'progress_outcome' => ['nullable', 'string', 'max:2000'],
            'challenges' => ['nullable', 'string', 'max:2000'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'regular_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'after_hours_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'employee_id' => ['prohibited'],
            'attendance_day_id' => ['prohibited'],
            'status' => ['prohibited'],
            'submitted_at_utc' => ['prohibited'],
        ]);

        return response()->json(['data' => $summaries->saveOwnSession($this->actor($request), (int) $session, $data, true)]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }

    private function validateDate(string $date): void
    {
        validator(['work_date' => $date], ['work_date' => ['required', 'date_format:Y-m-d']])->validate();
    }
}
