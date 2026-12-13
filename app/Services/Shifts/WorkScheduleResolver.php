<?php

namespace App\Services\Shifts;

use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\Shift;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class WorkScheduleResolver
{
    /**
     * Resolve an employee's explicit assignment for a local work date.
     * Team and department scopes restrict assignment eligibility; they are not
     * implicit fallback schedules. A missing assignment therefore resolves to null.
     * Existing assignment dates are inclusive and use the schedule's local calendar.
     *
     * @return array<string, mixed>|null
     */
    public function resolve(Employee $employee, string $workDate, ?int $assignmentId = null): ?array
    {
        Validator::make(['work_date' => $workDate], [
            'work_date' => ['required', 'date_format:Y-m-d'],
        ])->validate();
        $employee = $employee->fresh(['designation']) ?? Employee::query()->with('designation')->findOrFail($employee->getKey());

        $assignments = EmployeeShiftAssignment::query()
            ->with(['schedule.days.shift', 'schedule.days.additionalShifts'])
            ->where('employee_id', $employee->getKey())
            ->where('status', '!=', 'cancelled')
            ->where('effective_from', '<=', $workDate)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $workDate))
            ->orderByDesc('effective_from')
            ->limit(2)
            ->when($assignmentId !== null, fn ($query) => $query->whereKey($assignmentId))
            ->get();

        if ($assignments->count() > 1) {
            throw new RuntimeException('Overlapping employee shift assignments require administrative correction.');
        }

        $assignment = $assignments->first();
        if ($assignment === null || $assignment->schedule === null) {
            return null;
        }

        $schedule = $assignment->schedule;
        if (! in_array($schedule->timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new RuntimeException('The assigned schedule contains an invalid timezone.');
        }

        $timezone = new DateTimeZone($schedule->timezone);
        $localDate = CarbonImmutable::createFromFormat('!Y-m-d', $workDate, $timezone);
        if ($localDate === false) {
            throw ValidationException::withMessages(['work_date' => 'Work date must be a valid local calendar date.']);
        }

        $today = CarbonImmutable::now($timezone)->startOfDay();
        $isCurrentOrFutureDate = $localDate->greaterThanOrEqualTo($today);
        if ($isCurrentOrFutureDate && ($employee->status !== 'active' || $employee->archived_at !== null)) {
            return null;
        }
        if ($employee->employment_started_at !== null && $localDate->toDateString() < $employee->employment_started_at->toDateString()) {
            return null;
        }
        if ($employee->employment_ended_at !== null && $localDate->toDateString() > $employee->employment_ended_at->toDateString()) {
            return null;
        }

        // The existing schema convention is Carbon's weekday numbering: Sunday=0 through Saturday=6.
        $day = $schedule->days->firstWhere('day_of_week', $localDate->dayOfWeek);
        if ($day === null) {
            throw new RuntimeException('A published weekly schedule is missing a weekday entry.');
        }

        $shifts = collect([$day->shift, ...$day->additionalShifts])->filter()->values();
        if ($day->is_weekly_off !== $shifts->isEmpty()) {
            throw new RuntimeException('A weekly schedule day has inconsistent shift and weekly-off data.');
        }

        $shiftIntervals = $shifts->map(function (Shift $shift) use ($localDate, $timezone): array {
            $overnight = substr($shift->end_time, 0, 5) <= substr($shift->start_time, 0, 5);
            $localStart = $this->localDateTime($localDate->toDateString(), $shift->start_time, $timezone);
            $endDate = $overnight ? $localDate->addDay()->toDateString() : $localDate->toDateString();
            $localEnd = $this->localDateTime($endDate, $shift->end_time, $timezone);

            return [
                'shift' => $this->serializeShift($shift),
                'overnight' => $overnight,
                'start_at_utc' => $localStart->utc()->toIso8601String(),
                'end_at_utc' => $localEnd->utc()->toIso8601String(),
            ];
        })->all();
        $primaryInterval = $shiftIntervals[0] ?? null;
        $localStart = $primaryInterval === null
            ? $localDate
            : CarbonImmutable::parse($primaryInterval['start_at_utc'])->setTimezone($timezone);

        if ($isCurrentOrFutureDate && $schedule->team_id !== null
            && ! $this->employeeBelongsToTeamAt($employee->getKey(), $schedule->team_id, $localStart->utc())) {
            return null;
        }

        return [
            'employee_id' => (int) $employee->getKey(),
            'work_date' => $localDate->toDateString(),
            'day_of_week' => $localDate->dayOfWeek,
            'weekday_name' => $localDate->format('l'),
            'schedule' => [
                'id' => (int) $schedule->getKey(),
                'code' => $schedule->code,
                'version' => (int) $schedule->version,
                'name' => $schedule->name,
                'timezone' => $schedule->timezone,
            ],
            'assignment' => [
                'id' => (int) $assignment->getKey(),
                'effective_from' => $assignment->effective_from->toDateString(),
                'effective_to' => $assignment->effective_to?->toDateString(),
            ],
            'is_weekly_off' => (bool) $day->is_weekly_off,
            'overnight' => (bool) ($primaryInterval['overnight'] ?? false),
            'shift' => $primaryInterval['shift'] ?? null,
            'shift_intervals' => $shiftIntervals,
            'start_at_utc' => $localStart->utc()->toIso8601String(),
            'end_at_utc' => $primaryInterval['end_at_utc'] ?? null,
        ];
    }

    /** @return array<string, int|string> */
    private function serializeShift(Shift $shift): array
    {
        return [
            'id' => (int) $shift->getKey(),
            'code' => $shift->code,
            'version' => (int) $shift->version,
            'name' => $shift->name,
            'start_time' => substr($shift->start_time, 0, 5),
            'end_time' => substr($shift->end_time, 0, 5),
            'break_duration_minutes' => (int) $shift->break_duration_minutes,
            'arrival_grace_minutes' => (int) $shift->arrival_grace_minutes,
            'departure_grace_minutes' => (int) $shift->departure_grace_minutes,
            'expected_working_minutes' => $shift->expectedWorkingMinutes(),
        ];
    }

    private function localDateTime(string $date, string $time, DateTimeZone $timezone): CarbonImmutable
    {
        $localValue = $date.' '.substr($time, 0, 5);
        $dateTime = CarbonImmutable::createFromFormat('!Y-m-d H:i', $localValue, $timezone);

        if ($dateTime === false || $dateTime->format('Y-m-d H:i') !== $localValue) {
            throw new RuntimeException('A scheduled local time does not exist in its timezone.');
        }

        return $dateTime;
    }

    private function employeeBelongsToTeamAt(int $employeeId, int $teamId, CarbonImmutable $instantUtc): bool
    {
        return DB::table('team_members')
            ->join('teams', 'teams.id', '=', 'team_members.team_id')
            ->where('team_members.employee_id', $employeeId)
            ->where('team_members.team_id', $teamId)
            ->whereIn('team_members.status', ['active', 'scheduled'])
            ->where('team_members.effective_from', '<=', $instantUtc)
            ->where(fn ($query) => $query->whereNull('team_members.effective_to')->orWhere('team_members.effective_to', '>', $instantUtc))
            ->where('teams.status', 'active')
            ->whereNull('teams.deleted_at')
            ->exists();
    }
}
