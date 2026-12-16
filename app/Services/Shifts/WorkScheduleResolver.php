<?php

namespace App\Services\Shifts;

use App\Support\RequestMemo;

use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\Shift;
use App\Models\WeeklyWorkSchedule;
use App\Services\Employees\OfficeHoursSetting;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class WorkScheduleResolver
{
    /**
     * Resolve an employee's schedule for a local work date.
     *
     * Common-shift rule (Yash, 2026-12-14): Admin, TL or Manager — nobody
     * assigns shifts. Every employee has ONE common shift and that shift
     * equals the Admin office hours (default 09:00–18:00 Asia/Kolkata when
     * unset). For today and future dates the common shift therefore wins
     * over any legacy individual assignment, and its start/end/timezone are
     * derived from office hours, so changing office hours changes everyone's
     * shift for future resolution. The weekly-off day pattern still comes
     * from the published is_default schedule when one exists (Sunday off,
     * Monday–Saturday working otherwise); office hours define shift times,
     * not which days are off.
     *
     * Past dates keep the legacy resolution (explicit assignment, else the
     * common schedule as stored) so historical attendance/leave records are
     * never reinterpreted. An explicitly requested assignment id also keeps
     * exact legacy resolution for history/audit lookups.
     *
     * @return array<string, mixed>|null
     */
    public function resolve(Employee $employee, string $workDate, ?int $assignmentId = null): ?array
    {
        Validator::make(['work_date' => $workDate], [
            'work_date' => ['required', 'date_format:Y-m-d'],
        ])->validate();
        $employee = $employee->fresh(['designation']) ?? Employee::query()->with('designation')->findOrFail($employee->getKey());

        if ($assignmentId === null) {
            $officeHours = app(OfficeHoursSetting::class)->effective();
            $today = CarbonImmutable::now($officeHours['timezone'])->toDateString();
            if ($workDate >= $today) {
                return $this->resolveCommonShift($employee, $workDate, $officeHours);
            }
        }

        return $this->resolveLegacy($employee, $workDate, $assignmentId);
    }

    /**
     * Batch resolution for dashboard-style loops (round-2 load sweep).
     *
     * The admin live dashboard resolved the schedule once per employee;
     * each resolve() re-fetched the employee, the office hours, the
     * common schedule (+days/shifts) — ~7 queries × headcount on a 15s
     * poll (1,423 queries at 200 employees). For today/future dates the
     * common shift is identical for everyone except the per-employee
     * employment-window checks, so compute the shared parts once and
     * apply those checks in memory: zero queries per employee. Past
     * dates keep exact per-employee legacy resolution.
     *
     * Employees must already be loaded with their current status /
     * employment dates (the dashboard eager-loads them); unlike
     * resolve() this does not fresh() each row.
     *
     * @param  iterable<Employee>  $employees
     * @return array<int, array<string, mixed>|null> keyed by employee id
     */
    public function resolveMany(iterable $employees, string $workDate): array
    {
        Validator::make(['work_date' => $workDate], [
            'work_date' => ['required', 'date_format:Y-m-d'],
        ])->validate();

        $officeHours = app(OfficeHoursSetting::class)->effective();
        $today = CarbonImmutable::now($officeHours['timezone'])->toDateString();

        $results = [];
        if ($workDate < $today) {
            foreach ($employees as $employee) {
                $results[(int) $employee->getKey()] = $this->resolve($employee, $workDate);
            }

            return $results;
        }

        // Shared template: resolve once against a synthetic always-eligible
        // employee, then stamp each real employee id / window check.
        $templateEmployee = new Employee;
        $templateEmployee->forceFill([
            'id' => 0,
            'status' => 'active',
            'archived_at' => null,
            'employment_started_at' => null,
            'employment_ended_at' => null,
        ]);
        $template = $this->resolveCommonShift($templateEmployee, $workDate, $officeHours);

        foreach ($employees as $employee) {
            $id = (int) $employee->getKey();
            if ($template === null
                || $employee->status !== 'active'
                || $employee->archived_at !== null
                || ($employee->employment_started_at !== null && $workDate < $employee->employment_started_at->toDateString())
                || ($employee->employment_ended_at !== null && $workDate > $employee->employment_ended_at->toDateString())) {
                $results[$id] = null;
                continue;
            }
            $resolved = $template;
            $resolved['employee_id'] = $id;
            $results[$id] = $resolved;
        }

        return $results;
    }

    /**
     * The one common shift (= office hours) for today/future dates. Never
     * returns null for an active employee inside their employment window,
     * so login/clock-in never hit NO_SHIFT_ASSIGNED for want of an
     * assignment — even when no schedule was ever configured.
     *
     * @param  array{start: string, end: string, timezone: string}  $officeHours
     * @return array<string, mixed>|null
     */
    private function resolveCommonShift(Employee $employee, string $workDate, array $officeHours): ?array
    {
        $timezone = new DateTimeZone($officeHours['timezone']);
        $localDate = CarbonImmutable::createFromFormat('!Y-m-d', $workDate, $timezone);
        if ($localDate === false) {
            throw ValidationException::withMessages(['work_date' => 'Work date must be a valid local calendar date.']);
        }

        if ($employee->status !== 'active' || $employee->archived_at !== null) {
            return null;
        }
        if ($employee->employment_started_at !== null && $localDate->toDateString() < $employee->employment_started_at->toDateString()) {
            return null;
        }
        if ($employee->employment_ended_at !== null && $localDate->toDateString() > $employee->employment_ended_at->toDateString()) {
            return null;
        }

        $commonSchedule = $this->commonSchedule();
        // Carbon weekday numbering: Sunday=0 through Saturday=6.
        $day = $commonSchedule?->days->firstWhere('day_of_week', $localDate->dayOfWeek);
        $isWeeklyOff = $day !== null ? (bool) $day->is_weekly_off : $localDate->dayOfWeek === 0;

        $shift = null;
        $shiftIntervals = [];
        // Weekly-off: both bounds null (paired-bounds contract of
        // calculateActivity); previously start=midnight, end=null
        // made Sunday summaries throw "inputs are invalid".
        $startAtUtc = null;
        $endAtUtc = null;
        if (! $isWeeklyOff) {
            $shift = $this->commonShiftIdentity($day?->shift, $officeHours);
            $localStart = $this->localDateTime($localDate->toDateString(), $officeHours['start'], $timezone);
            $localEnd = $this->localDateTime($localDate->toDateString(), $officeHours['end'], $timezone);
            $startAtUtc = $localStart->utc()->toIso8601String();
            $endAtUtc = $localEnd->utc()->toIso8601String();
            $shiftIntervals = [[
                'shift' => $shift,
                'overnight' => false,
                'start_at_utc' => $startAtUtc,
                'end_at_utc' => $endAtUtc,
            ]];
        }

        return [
            'employee_id' => (int) $employee->getKey(),
            'work_date' => $localDate->toDateString(),
            'day_of_week' => $localDate->dayOfWeek,
            'weekday_name' => $localDate->format('l'),
            'schedule' => $commonSchedule !== null ? [
                'id' => (int) $commonSchedule->getKey(),
                'code' => $commonSchedule->code,
                'version' => (int) $commonSchedule->version,
                'name' => $commonSchedule->name,
                'timezone' => $officeHours['timezone'],
            ] : [
                'id' => null,
                'code' => 'COMMON-WEEK',
                'version' => 1,
                'name' => 'Common shift (office hours)',
                'timezone' => $officeHours['timezone'],
            ],
            'assignment' => null,
            'is_common_shift' => true,
            'office_hours' => $officeHours,
            'is_weekly_off' => $isWeeklyOff,
            'overnight' => false,
            'shift' => $shift,
            'shift_intervals' => $shiftIntervals,
            'start_at_utc' => $startAtUtc,
            'end_at_utc' => $endAtUtc,
        ];
    }

    /**
     * Shift identity for the common shift: the stored published Shift row
     * whose timings equal office hours (materialized by CommonShiftSync on
     * every office-hours change and by the backfill migration), so future
     * attendance_days.shift_id carries the true timings. Falls back to the
     * common schedule's day shift with office-hours timings applied, then to
     * a synthetic identity when no shift records exist at all.
     *
     * @param  array{start: string, end: string, timezone: string}  $officeHours
     * @return array<string, int|string|null>
     */
    private function commonShiftIdentity(?Shift $dayShift, array $officeHours): array
    {
        if ($dayShift !== null
            && substr($dayShift->start_time, 0, 5) === $officeHours['start']
            && substr($dayShift->end_time, 0, 5) === $officeHours['end']) {
            return $this->serializeShift($dayShift);
        }

        if (RequestMemo::hasTable('shifts')
            && RequestMemo::hasColumn('shifts', 'code')
            && RequestMemo::hasColumn('shifts', 'status')
            && RequestMemo::hasColumn('shifts', 'start_time')
            && RequestMemo::hasColumn('shifts', 'end_time')) {
            // Per-request memo: the materialized common shift is the same
            // row for every employee resolved in this request.
            $materialized = RequestMemo::remember(
                'shifts.common_shift_identity.'.$officeHours['start'].'-'.$officeHours['end'],
                static fn (): ?Shift => Shift::query()
                    ->where('status', 'published')
                    ->whereIn('start_time', [$officeHours['start'], $officeHours['start'].':00'])
                    ->whereIn('end_time', [$officeHours['end'], $officeHours['end'].':00'])
                    ->orderByRaw("CASE WHEN code LIKE 'COMMON-%' THEN 0 ELSE 1 END")
                    ->orderBy('id')
                    ->first(),
            );
            if ($materialized !== null) {
                return $this->serializeShift($materialized);
            }
        }

        $duration = $this->minutes($officeHours['end']) - $this->minutes($officeHours['start']);
        $break = min($dayShift !== null ? (int) $dayShift->break_duration_minutes : 45, max(0, $duration - 1));

        return [
            'id' => $dayShift !== null ? (int) $dayShift->getKey() : null,
            'code' => $dayShift?->code ?? 'COMMON',
            'version' => $dayShift !== null ? (int) $dayShift->version : 1,
            'name' => $dayShift?->name ?? 'Common shift (office hours)',
            'start_time' => $officeHours['start'],
            'end_time' => $officeHours['end'],
            'break_duration_minutes' => $break,
            'arrival_grace_minutes' => $dayShift !== null ? (int) $dayShift->arrival_grace_minutes : 10,
            'departure_grace_minutes' => $dayShift !== null ? (int) $dayShift->departure_grace_minutes : 0,
            'expected_working_minutes' => max(0, $duration - $break),
        ];
    }

    /** @return array<string, mixed>|null */
    private function resolveLegacy(Employee $employee, string $workDate, ?int $assignmentId): ?array
    {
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
            // C10: past dates resolve against the common-schedule
            // VERSION in force on that date, not today's mutated one.
            $schedule = $this->commonScheduleForDate($workDate);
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

    /** The published common/default schedule, if one is configured. */
    public function commonSchedule(): ?WeeklyWorkSchedule
    {
        // Partial test schemas and pre-migration installs may not have the
        // tables/flag yet; the common shift still resolves from office
        // hours, just without a stored day pattern.
        if (! RequestMemo::hasTable('weekly_work_schedules')
            || ! RequestMemo::hasColumn('weekly_work_schedules', 'is_default')) {
            return null;
        }

        // Per-request memo (round-2 load sweep): one common schedule per
        // request, not one 4-query eager load per employee resolved.
        // Office-hours configure forgets this key after CommonShiftSync.
        return RequestMemo::remember('shifts.common_schedule', static fn (): ?WeeklyWorkSchedule => WeeklyWorkSchedule::query()
            ->with(['days.shift', 'days.additionalShifts'])
            ->where('is_default', true)
            ->where('status', 'published')
            ->orderBy('created_at')
            ->orderBy('id')
            ->first());
    }

    /**
     * The common-schedule version in force on $workDate: the latest
     * published version (same code as the current default, or
     * COMMON-WEEK) created on/before that date; the oldest version
     * when the date predates all of them; today's default otherwise.
     */
    public function commonScheduleForDate(string $workDate): ?WeeklyWorkSchedule
    {
        $current = $this->commonSchedule();
        if (! RequestMemo::hasTable('weekly_work_schedules')
            || ! RequestMemo::hasColumn('weekly_work_schedules', 'code')) {
            return $current;
        }
        $codes = array_values(array_unique(array_filter([
            $current?->code,
            'COMMON-WEEK',
        ])));
        $versions = WeeklyWorkSchedule::query()
            ->with(['days.shift', 'days.additionalShifts'])
            ->where('status', 'published')
            ->whereIn('code', $codes)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        if ($versions->isEmpty()) {
            return $current;
        }
        $inForce = $versions->filter(
            static fn (WeeklyWorkSchedule $version): bool => $version->created_at === null
                || $version->created_at->toDateString() <= $workDate,
        );

        return $inForce->last() ?? $versions->first();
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

    private function minutes(string $time): int
    {
        [$hours, $mins] = explode(':', $time);

        return ((int) $hours) * 60 + (int) $mins;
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
