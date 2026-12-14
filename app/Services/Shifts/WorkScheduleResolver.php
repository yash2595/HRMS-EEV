<?php

namespace App\Services\Shifts;

use App\Support\RequestMemo;

use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\Shift;
use App\Models\WeeklyWorkSchedule;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class WorkScheduleResolver
{
    /**
     * Resolve an employee's schedule for a local work date.
     *
     * An explicit assignment always wins. When the employee has no
     * assignment for the date (and no specific assignment was requested),
     * the published schedule Admin marked as the common/default shift
     * applies to everyone, so employees do not each need an assignment.
     * Team and department scopes restrict explicit assignment eligibility;
     * they do not restrict the common shift. Employment-window and
     * current/future active-employee guards still apply. If no common
     * schedule is configured, a missing assignment resolves to null.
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
        $isCommonShift = false;
        if ($assignment !== null) {
            $schedule = $assignment->schedule;
            if ($schedule === null) {
                return null;
            }
        } elseif ($assignmentId !== null) {
            return null;
        } else {
            $schedule = $this->commonSchedule();
            if ($schedule === null) {
                return null;
            }
            $isCommonShift = true;
        }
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

        if (! $isCommonShift && $isCurrentOrFutureDate && $schedule->team_id !== null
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
            'assignment' => $assignment === null ? null : [
                'id' => (int) $assignment->getKey(),
                'effective_from' => $assignment->effective_from->toDateString(),
                'effective_to' => $assignment->effective_to?->toDateString(),
            ],
            'is_common_shift' => $isCommonShift,
            'is_weekly_off' => (bool) $day->is_weekly_off,
            'overnight' => (bool) ($primaryInterval['overnight'] ?? false),
            'shift' => $primaryInterval['shift'] ?? null,
            'shift_intervals' => $shiftIntervals,
            'start_at_utc' => $localStart->utc()->toIso8601String(),
            'end_at_utc' => $primaryInterval['end_at_utc'] ?? null,
        ];
    }

    /** The published common/default schedule, if Admin configured one. */
    public function commonSchedule(): ?WeeklyWorkSchedule
    {
        // Partial test schemas and pre-migration installs may not have the
        // flag yet; in that state there is simply no common shift.
        if (! RequestMemo::hasColumn('weekly_work_schedules', 'is_default')) {
            return null;
        }

        return WeeklyWorkSchedule::query()
            ->with(['days.shift', 'days.additionalShifts'])
            ->where('is_default', true)
            ->where('status', 'published')
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();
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
