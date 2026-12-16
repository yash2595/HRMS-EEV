<?php

namespace App\Services\Attendance;

use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Services\Shifts\WorkScheduleResolver;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AttendanceScheduleContextResolver
{
    public function __construct(private readonly WorkScheduleResolver $schedules) {}

    /** @return array<string, mixed> */
    public function forInstant(Employee $employee, CarbonImmutable $instantUtc): array
    {
        $instantUtc = $instantUtc->utc();
        $utcDate = $instantUtc->toDateString();
        $candidateAssignments = EmployeeShiftAssignment::query()
            ->with('schedule')
            ->where('employee_id', $employee->getKey())
            ->where('status', '!=', 'cancelled')
            ->where('effective_from', '<=', CarbonImmutable::parse($utcDate, 'UTC')->addDay()->toDateString())
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', CarbonImmutable::parse($utcDate, 'UTC')->subDay()->toDateString()))
            ->orderByDesc('effective_from')
            ->limit(8)
            ->get();

        $timezones = $candidateAssignments
            ->pluck('schedule.timezone')
            ->filter(fn ($timezone): bool => is_string($timezone) && $timezone !== '')
            ->push((string) config('app.business_timezone', 'Asia/Kolkata'))
            ->unique()
            ->values();

        foreach ($timezones as $timezoneName) {
            if (! in_array($timezoneName, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
                throw new RuntimeException('An attendance timezone is not a supported IANA identifier.');
            }

            $timezone = new DateTimeZone($timezoneName);
            $localDate = $instantUtc->setTimezone($timezone)->toDateString();
            $today = $this->schedules->resolve($employee, $localDate);
            if ($today !== null && $today['schedule']['timezone'] !== $timezoneName) {
                $localDate = $instantUtc->setTimezone(new DateTimeZone($today['schedule']['timezone']))->toDateString();
                $today = $this->schedules->resolve($employee, $localDate);
            }

            $previous = $this->schedules->resolve($employee, CarbonImmutable::parse($localDate, $timezone)->subDay()->toDateString());
            if ($previous !== null
                && $previous['schedule']['timezone'] === $timezoneName
                && $previous['overnight']
                && $instantUtc->greaterThanOrEqualTo(CarbonImmutable::parse($previous['start_at_utc'])->utc())
                // C10: shift end is EXCLUSIVE — the exact end instant
                // belongs to the new day, not the previous overnight shift.
                && $instantUtc->lessThan(CarbonImmutable::parse($previous['end_at_utc'])->utc())) {
                $this->assertScheduleTimesAreUnambiguous($previous);

                return $previous;
            }

            if ($today !== null) {
                $this->assertScheduleTimesAreUnambiguous($today);

                return $today;
            }

        }

        $businessTimezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        if (! in_array($businessTimezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw ValidationException::withMessages(['work_date' => 'A valid business timezone is not configured.']);
        }
        $businessZone = new DateTimeZone($businessTimezone);
        $businessDate = $instantUtc->setTimezone($businessZone)->toDateString();

        return [
            'employee_id' => (int) $employee->getKey(),
            'work_date' => $businessDate,
            'work_timezone' => $businessTimezone,
            'day_of_week' => (int) CarbonImmutable::parse($businessDate, $businessZone)->dayOfWeek,
            'is_weekly_off' => false,
            'overnight' => false,
            'schedule' => null,
            'assignment' => null,
            'shift' => null,
            'start_at_utc' => null,
            'end_at_utc' => null,
        ];
    }

    /** @return array<string, mixed>|null */
    public function forDay(AttendanceDay $day): ?array
    {
        $employee = $day->employee;
        if (! $employee instanceof Employee) {
            return null;
        }

        $workDate = $day->work_date->toDateString();
        $timezoneName = (string) $day->work_timezone;
        if (! in_array($timezoneName, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new RuntimeException('The stored attendance timezone is invalid.');
        }

        $shift = $day->shift;
        if ($shift === null) {
            // C10: a stored day with no shift IS the weekly-off truth
            // for that date. Re-resolving against today's pattern
            // returned null (policy failure) after the pattern changed.
            $localDate = CarbonImmutable::parse($workDate, new DateTimeZone($timezoneName));

            return [
                'employee_id' => (int) $employee->getKey(),
                'work_date' => $workDate,
                'work_timezone' => $timezoneName,
                'day_of_week' => $localDate->dayOfWeek,
                'weekday_name' => $localDate->format('l'),
                'schedule' => [
                    'id' => null,
                    'code' => 'COMMON-WEEK',
                    'version' => 1,
                    'name' => 'Common shift (office hours)',
                    'timezone' => $timezoneName,
                ],
                'assignment' => null,
                'is_common_shift' => true,
                'is_weekly_off' => true,
                'overnight' => false,
                'shift' => null,
                'shift_intervals' => [],
                // Both bounds null: a weekly-off day has no shift
                // window (calculateActivity requires paired bounds).
                'start_at_utc' => null,
                'end_at_utc' => null,
            ];
        }

        $timezone = new DateTimeZone($timezoneName);
        $overnight = substr($shift->end_time, 0, 5) <= substr($shift->start_time, 0, 5);
        $endDate = $overnight ? CarbonImmutable::parse($workDate, $timezone)->addDay()->toDateString() : $workDate;
        $startWall = $workDate.' '.substr($shift->start_time, 0, 5).':00';
        $endWall = $endDate.' '.substr($shift->end_time, 0, 5).':00';
        if ($this->localTimeCandidateCount($startWall, $timezone) !== 1 || $this->localTimeCandidateCount($endWall, $timezone) !== 1) {
            throw new RuntimeException('The stored shift contains an ambiguous or nonexistent local boundary.');
        }

        $localStart = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $startWall, $timezone);
        $localEnd = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $endWall, $timezone);
        if ($localStart === false || $localEnd === false) {
            throw new RuntimeException('The stored shift boundaries are invalid.');
        }

        return [
            'employee_id' => (int) $employee->getKey(),
            'work_date' => $workDate,
            'work_timezone' => $timezoneName,
            'is_weekly_off' => false,
            'overnight' => $overnight,
            'schedule' => ['id' => null, 'version' => null, 'name' => null, 'timezone' => $timezoneName],
            'assignment' => null,
            'shift' => [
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
            ],
            'start_at_utc' => $localStart->utc()->toIso8601String(),
            'end_at_utc' => $localEnd->utc()->toIso8601String(),
        ];
    }

    /** @param array<string, mixed> $schedule */
    private function assertScheduleTimesAreUnambiguous(array $schedule): void
    {
        if (! is_array($schedule['shift'] ?? null)) {
            return;
        }

        $timezone = new DateTimeZone($schedule['schedule']['timezone']);
        $startDate = $schedule['work_date'];
        $endDate = $schedule['overnight']
            ? CarbonImmutable::parse($startDate, $timezone)->addDay()->toDateString()
            : $startDate;

        foreach ([
            $startDate.' '.$schedule['shift']['start_time'].':00',
            $endDate.' '.$schedule['shift']['end_time'].':00',
        ] as $wallTime) {
            if ($this->localTimeCandidateCount($wallTime, $timezone) !== 1) {
                throw ValidationException::withMessages(['work_date' => 'The common shift has an ambiguous or nonexistent local time.']);
            }
        }
    }

    private function localTimeCandidateCount(string $wallTime, DateTimeZone $timezone): int
    {
        $naive = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $wallTime, new DateTimeZone('UTC'));
        if ($naive === false) {
            return 0;
        }

        $timestamp = $naive->getTimestamp();
        $transitions = $timezone->getTransitions($timestamp - 172800, $timestamp + 172800);
        $offsets = $transitions === false
            ? [$timezone->getOffset($naive)]
            : array_unique(array_column($transitions, 'offset'));

        $candidates = [];
        foreach ($offsets as $offset) {
            $candidate = (new DateTimeImmutable('@'.($timestamp - $offset)))->setTimezone($timezone);
            if ($candidate->format('Y-m-d H:i:s') === $wallTime) {
                $candidates[$candidate->getTimestamp()] = true;
            }
        }

        return count($candidates);
    }
}
