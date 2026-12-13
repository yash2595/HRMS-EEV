<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\EmployeeShiftAssignment;
use App\Models\Shift;
use App\Models\User;
use App\Models\WeeklyWorkSchedule;
use App\Models\WeeklyWorkScheduleDay;
use App\Services\Shifts\WorkScheduleResolver;
use App\Services\Shifts\WorkScheduleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShiftScheduleController extends Controller
{
    public function indexShifts(Request $request, WorkScheduleService $schedules): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'in:draft,published,archived'],
            'code' => ['sometimes', 'string', 'max:32'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $page = $schedules->shifts($this->actor($request), $filters);

        return response()->json([
            'data' => array_map(fn (Shift $shift): array => $this->serializeShift($shift), $page->items()),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function storeShift(Request $request, WorkScheduleService $schedules): JsonResponse
    {
        $shift = $schedules->createShift($this->actor($request), $request->all());

        return response()->json(['data' => $this->serializeShift($shift)], 201);
    }

    public function showShift(Request $request, string $shift, WorkScheduleService $schedules): JsonResponse
    {
        return response()->json(['data' => $this->serializeShift($schedules->shift($this->actor($request), (int) $shift))]);
    }

    public function updateShift(Request $request, string $shift, WorkScheduleService $schedules): JsonResponse
    {
        $record = $schedules->updateDraftShift($this->actor($request), (int) $shift, $request->all());

        return response()->json(['data' => $this->serializeShift($record)]);
    }

    public function publishShift(Request $request, string $shift, WorkScheduleService $schedules): JsonResponse
    {
        return response()->json(['data' => $this->serializeShift($schedules->publishShift($this->actor($request), (int) $shift))]);
    }

    public function archiveShift(Request $request, string $shift, WorkScheduleService $schedules): JsonResponse
    {
        return response()->json(['data' => $this->serializeShift($schedules->archiveShift($this->actor($request), (int) $shift))]);
    }

    public function indexSchedules(Request $request, WorkScheduleService $schedules): JsonResponse
    {
        $filters = $request->validate([
            'department_id' => ['sometimes', 'integer', 'min:1'],
            'team_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'in:draft,published,archived'],
            'code' => ['sometimes', 'string', 'max:32'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $page = $schedules->schedules($this->actor($request), $filters);

        return response()->json([
            'data' => array_map(fn (WeeklyWorkSchedule $schedule): array => $this->serializeSchedule($schedule), $page->items()),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function storeSchedule(Request $request, WorkScheduleService $schedules): JsonResponse
    {
        $record = $schedules->createSchedule($this->actor($request), $request->all());

        return response()->json(['data' => $this->serializeSchedule($record)], 201);
    }

    public function showSchedule(Request $request, string $schedule, WorkScheduleService $schedules): JsonResponse
    {
        return response()->json(['data' => $this->serializeSchedule($schedules->schedule($this->actor($request), (int) $schedule))]);
    }

    public function updateSchedule(Request $request, string $schedule, WorkScheduleService $schedules): JsonResponse
    {
        $record = $schedules->updateDraftSchedule($this->actor($request), (int) $schedule, $request->all());

        return response()->json(['data' => $this->serializeSchedule($record)]);
    }

    public function setScheduleDay(Request $request, string $schedule, string $dayOfWeek, WorkScheduleService $schedules): JsonResponse
    {
        $data = $request->validate([
            'is_weekly_off' => ['required', 'boolean'],
            'shift_id' => ['nullable', 'integer', 'min:1'],
            'shift_ids' => ['sometimes', 'array'],
            'shift_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $shiftIds = array_key_exists('shift_ids', $data)
            ? array_map('intval', $data['shift_ids'])
            : (isset($data['shift_id']) ? [(int) $data['shift_id']] : []);
        $day = $schedules->setDayShifts(
            $this->actor($request),
            (int) $schedule,
            (int) $dayOfWeek,
            (bool) $data['is_weekly_off'],
            $shiftIds,
        );

        return response()->json(['data' => $this->serializeDay($day)]);
    }

    public function publishSchedule(Request $request, string $schedule, WorkScheduleService $schedules): JsonResponse
    {
        return response()->json(['data' => $this->serializeSchedule($schedules->publishSchedule($this->actor($request), (int) $schedule))]);
    }

    public function archiveSchedule(Request $request, string $schedule, WorkScheduleService $schedules): JsonResponse
    {
        return response()->json(['data' => $this->serializeSchedule($schedules->archiveSchedule($this->actor($request), (int) $schedule))]);
    }

    public function storeAssignment(Request $request, string $employee, WorkScheduleService $schedules): JsonResponse
    {
        $data = $request->validate([
            'weekly_work_schedule_id' => ['required', 'integer', 'min:1'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
        ]);
        $assignment = $schedules->assignEmployee(
            $this->actor($request),
            (int) $employee,
            (int) $data['weekly_work_schedule_id'],
            $data['effective_from'],
            $data['effective_to'] ?? null,
        );

        return response()->json(['data' => $this->serializeAssignment($assignment)], 201);
    }

    public function storeBulkAssignments(Request $request, WorkScheduleService $schedules): JsonResponse
    {
        $data = $request->validate([
            'employee_ids' => ['required', 'array', 'min:1', 'max:100'],
            'employee_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'weekly_work_schedule_id' => ['required', 'integer', 'min:1'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
        ]);
        $assignments = $schedules->assignEmployees(
            $this->actor($request),
            array_map('intval', $data['employee_ids']),
            (int) $data['weekly_work_schedule_id'],
            $data['effective_from'],
            $data['effective_to'] ?? null,
        );

        return response()->json(['data' => array_map(fn (EmployeeShiftAssignment $assignment): array => $this->serializeAssignment($assignment), $assignments)], 201);
    }

    public function assignmentHistory(Request $request, string $employee, WorkScheduleService $schedules): JsonResponse
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $schedules->assignmentsForEmployee($this->actor($request), (int) $employee, (int) ($data['per_page'] ?? 20));

        return response()->json([
            'data' => array_map(fn (EmployeeShiftAssignment $assignment): array => $this->serializeAssignment($assignment), $page->items()),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function resolveEmployeeSchedule(Request $request, string $employee, WorkScheduleService $schedules, WorkScheduleResolver $resolver): JsonResponse
    {
        $data = $request->validate(['work_date' => ['required', 'date_format:Y-m-d']]);
        $employeeRecord = $schedules->employeeForScheduleAccess($this->actor($request), (int) $employee);
        $assignment = $schedules->assignmentForWorkDate($this->actor($request), (int) $employee, $data['work_date']);

        return response()->json(['data' => $resolver->resolve(
            $employeeRecord,
            $data['work_date'],
            $assignment === null ? null : (int) $assignment->getKey(),
        )]);
    }

    public function cancelAssignment(Request $request, string $assignment, WorkScheduleService $schedules): JsonResponse
    {
        return response()->json(['data' => $this->serializeAssignment($schedules->cancelScheduledAssignment($this->actor($request), (int) $assignment))]);
    }

    public function replaceAssignment(Request $request, string $assignment, WorkScheduleService $schedules): JsonResponse
    {
        $data = $request->validate([
            'weekly_work_schedule_id' => ['required', 'integer', 'min:1'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
        ]);
        $record = $schedules->replaceAssignment(
            $this->actor($request),
            (int) $assignment,
            (int) $data['weekly_work_schedule_id'],
            $data['effective_from'],
            $data['effective_to'] ?? null,
        );

        return response()->json(['data' => $this->serializeAssignment($record)], 201);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }

    /** @return array<string, mixed> */
    private function serializeShift(Shift $shift): array
    {
        return $shift->only(['id', 'code', 'version', 'name', 'start_time', 'end_time', 'break_duration_minutes', 'arrival_grace_minutes', 'departure_grace_minutes', 'status', 'published_at', 'archived_at', 'created_at', 'updated_at'])
            + ['expected_working_minutes' => $shift->expectedWorkingMinutes()];
    }

    /** @return array<string, mixed> */
    private function serializeSchedule(WeeklyWorkSchedule $schedule): array
    {
        $schedule->loadMissing(['days.shift', 'days.additionalShifts']);

        return $schedule->only(['id', 'department_id', 'team_id', 'code', 'version', 'name', 'timezone', 'status', 'published_at', 'archived_at', 'created_at', 'updated_at'])
            + [
                'is_default' => (bool) ($schedule->is_default ?? false),
                'days' => $schedule->days->sortBy('day_of_week')->values()->map(fn (WeeklyWorkScheduleDay $day): array => $this->serializeDay($day))->all(),
            ];
    }

    /** @return array<string, mixed> */
    private function serializeDay(WeeklyWorkScheduleDay $day): array
    {
        return [
            'day_of_week' => (int) $day->day_of_week,
            'weekday_name' => ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'][(int) $day->day_of_week] ?? null,
            'is_weekly_off' => (bool) $day->is_weekly_off,
            'shift' => $day->shift === null ? null : [
                'id' => (int) $day->shift->id,
                'code' => $day->shift->code,
                'version' => (int) $day->shift->version,
                'name' => $day->shift->name,
                'status' => $day->shift->status,
                'expected_working_minutes' => $day->shift->expectedWorkingMinutes(),
            ],
            'shifts' => collect([$day->shift, ...$day->additionalShifts])->filter()->map(fn (Shift $shift): array => [
                'id' => (int) $shift->id,
                'code' => $shift->code,
                'version' => (int) $shift->version,
                'name' => $shift->name,
                'start_time' => substr($shift->start_time, 0, 5),
                'end_time' => substr($shift->end_time, 0, 5),
                'status' => $shift->status,
                'arrival_grace_minutes' => (int) $shift->arrival_grace_minutes,
                'departure_grace_minutes' => (int) $shift->departure_grace_minutes,
                'expected_working_minutes' => $shift->expectedWorkingMinutes(),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function serializeAssignment(EmployeeShiftAssignment $assignment): array
    {
        return [
            'id' => (int) $assignment->id,
            'employee_id' => (int) $assignment->employee_id,
            'weekly_work_schedule_id' => (int) $assignment->weekly_work_schedule_id,
            'assigned_by_user_id' => (int) $assignment->assigned_by_user_id,
            'effective_from' => $assignment->effective_from?->toDateString(),
            'effective_to' => $assignment->effective_to?->toDateString(),
            'status' => $assignment->status,
            'schedule' => $assignment->relationLoaded('schedule') && $assignment->schedule !== null
                ? ['code' => $assignment->schedule->code, 'version' => (int) $assignment->schedule->version, 'name' => $assignment->schedule->name, 'timezone' => $assignment->schedule->timezone]
                : null,
        ];
    }
}
