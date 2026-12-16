<?php

namespace App\Services\Shifts;

use App\Support\RequestMemo;

use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\Shift;
use App\Models\User;
use App\Models\WeeklyWorkSchedule;
use App\Models\WeeklyWorkScheduleDay;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class WorkScheduleService
{
    public function __construct(private readonly OrganizationAudit $audit) {}

    public function shifts(User $actor, array $filters = []): LengthAwarePaginator
    {
        $this->assertCanManageSchedules($this->lockedActor($actor));

        $query = Shift::query()->orderBy('code')->orderByDesc('version')->orderBy('id');
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['code'])) {
            $query->where('code', $filters['code']);
        }

        return $query->paginate(max(1, min((int) ($filters['per_page'] ?? 20), 100)));
    }

    public function shift(User $actor, int $shiftId): Shift
    {
        $this->assertCanManageSchedules($this->lockedActor($actor));

        return Shift::query()->whereKey($shiftId)->firstOrFail();
    }

    public function schedules(User $actor, array $filters = []): LengthAwarePaginator
    {
        $currentActor = $this->lockedActor($actor);
        $this->assertCanManageSchedules($currentActor);
        $query = WeeklyWorkSchedule::query()->with(['days.shift'])->orderBy('code')->orderByDesc('version')->orderBy('id');

        if (! $this->hasActivePermission($currentActor, 'schedules.manage.all')) {
            $query->where(fn (Builder $scope) => $this->applyScheduleVisibilityScope($scope, $currentActor));
        }

        foreach (['department_id', 'team_id', 'status', 'code'] as $filter) {
            if (isset($filters[$filter])) {
                $query->where($filter, $filters[$filter]);
            }
        }

        return $query->paginate(max(1, min((int) ($filters['per_page'] ?? 20), 100)));
    }

    public function schedule(User $actor, int $scheduleId): WeeklyWorkSchedule
    {
        $currentActor = $this->lockedActor($actor);
        $schedule = WeeklyWorkSchedule::query()->with(['days.shift'])->whereKey($scheduleId)->firstOrFail();
        $this->assertScheduleScope($currentActor, $schedule->department_id, $schedule->team_id);

        return $schedule;
    }

    public function employeeForScheduleAccess(User $actor, int $employeeId): Employee
    {
        $currentActor = $this->lockedActor($actor);
        $employee = Employee::query()->with('designation')->whereKey($employeeId)->firstOrFail();
        // Read path: an employee may view their own resolved schedule.
        $this->assertEmployeeScope($currentActor, $employee, allowSelf: true);

        return $employee;
    }

    public function createShift(User $actor, array $attributes): Shift
    {
        return DB::transaction(function () use ($actor, $attributes): Shift {
            $currentActor = $this->lockedActor($actor);
            $this->assertGlobalSchedulePermission($currentActor);

            $data = Validator::make($attributes, [
                'code' => ['required', 'string', 'max:32', 'regex:/\A[A-Za-z0-9_-]+\z/'],
                'version' => ['required', 'integer', 'min:1', 'max:65535'],
                'name' => ['required', 'string', 'max:120'],
                'start_time' => ['required', 'date_format:H:i'],
                'end_time' => ['required', 'date_format:H:i'],
                'break_duration_minutes' => ['required', 'integer', 'min:0', 'max:1439'],
                'arrival_grace_minutes' => ['required', 'integer', 'min:0', 'max:240'],
                'departure_grace_minutes' => ['required', 'integer', 'min:0', 'max:240'],
            ])->validate();

            try {
                ShiftTiming::paidMinutes($data['start_time'], $data['end_time'], (int) $data['break_duration_minutes']);
            } catch (\InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['timing' => $exception->getMessage()]);
            }

            try {
                $shift = Shift::query()->create($data);
                $this->audit->record($currentActor, 'schedule.shift_created', 'shift', $shift->id, null, $this->shiftAuditState($shift));

                return $shift;
            } catch (QueryException $exception) {
                if ($exception->getCode() !== '23000') {
                    throw $exception;
                }

                throw ValidationException::withMessages(['shift' => 'Shift code and version must be unique and timing values valid.']);
            }
        }, 3);
    }

    public function updateDraftShift(User $actor, int $shiftId, array $attributes): Shift
    {
        return DB::transaction(function () use ($actor, $shiftId, $attributes): Shift {
            $currentActor = $this->lockedActor($actor);
            $this->assertGlobalSchedulePermission($currentActor);
            $shift = Shift::query()->whereKey($shiftId)->lockForUpdate()->firstOrFail();

            if ($shift->status !== 'draft') {
                throw ValidationException::withMessages(['shift' => 'Published shift versions are immutable; create a new version for changes.']);
            }

            $data = Validator::make($attributes, [
                'name' => ['sometimes', 'required', 'string', 'max:120'],
                'start_time' => ['sometimes', 'required', 'date_format:H:i'],
                'end_time' => ['sometimes', 'required', 'date_format:H:i'],
                'break_duration_minutes' => ['sometimes', 'required', 'integer', 'min:0', 'max:1439'],
                'arrival_grace_minutes' => ['sometimes', 'required', 'integer', 'min:0', 'max:240'],
                'departure_grace_minutes' => ['sometimes', 'required', 'integer', 'min:0', 'max:240'],
            ])->validate();
            if ($data === []) {
                throw ValidationException::withMessages(['shift' => 'At least one draft shift field must be supplied.']);
            }

            $before = $this->shiftAuditState($shift);
            $timing = array_merge($shift->only(['start_time', 'end_time', 'break_duration_minutes']), $data);
            try {
                ShiftTiming::paidMinutes($timing['start_time'], $timing['end_time'], (int) $timing['break_duration_minutes']);
            } catch (\InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['timing' => $exception->getMessage()]);
            }
            if (isset($data['arrival_grace_minutes']) && (int) $data['arrival_grace_minutes'] > 240
                || isset($data['departure_grace_minutes']) && (int) $data['departure_grace_minutes'] > 240) {
                throw ValidationException::withMessages(['grace_period' => 'Grace periods cannot exceed 240 minutes.']);
            }

            $shift->fill($data);
            $shift->save();
            $this->audit->record($currentActor, 'schedule.shift_updated', 'shift', $shift->id, $before, $this->shiftAuditState($shift));

            return $shift->refresh();
        }, 3);
    }

    public function publishShift(User $actor, int $shiftId): Shift
    {
        return DB::transaction(function () use ($actor, $shiftId): Shift {
            $currentActor = $this->lockedActor($actor);
            $this->assertGlobalSchedulePermission($currentActor);
            $shift = Shift::query()->whereKey($shiftId)->lockForUpdate()->firstOrFail();

            if ($shift->status !== 'draft') {
                throw ValidationException::withMessages(['shift' => 'Only draft shifts can be published.']);
            }

            try {
                ShiftTiming::paidMinutes($shift->start_time, $shift->end_time, $shift->break_duration_minutes);
            } catch (\InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['timing' => $exception->getMessage()]);
            }

            $shift->status = 'published';
            $shift->published_at = CarbonImmutable::now('UTC');
            $shift->save();
            $this->audit->record($currentActor, 'schedule.shift_published', 'shift', $shift->id, ['status' => 'draft'], ['status' => 'published', 'published_at_utc' => $shift->published_at->toISOString()]);

            return $shift->refresh();
        }, 3);
    }

    public function archiveShift(User $actor, int $shiftId): Shift
    {
        return DB::transaction(function () use ($actor, $shiftId): Shift {
            $currentActor = $this->lockedActor($actor);
            $this->assertGlobalSchedulePermission($currentActor);
            $shift = Shift::query()->whereKey($shiftId)->lockForUpdate()->firstOrFail();
            if ($shift->status === 'archived') {
                return $shift;
            }

            $before = $this->shiftAuditState($shift);
            $shift->status = 'archived';
            $shift->archived_at = CarbonImmutable::now('UTC');
            $shift->save();
            $this->audit->record($currentActor, 'schedule.shift_archived', 'shift', $shift->id, $before, $this->shiftAuditState($shift));

            return $shift->refresh();
        }, 3);
    }

    public function createSchedule(User $actor, array $attributes): WeeklyWorkSchedule
    {
        $data = Validator::make($attributes, [
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'team_id' => ['nullable', 'integer', 'exists:teams,id'],
            'code' => ['required', 'string', 'max:32', 'regex:/\A[A-Za-z0-9_-]+\z/'],
            'version' => ['required', 'integer', 'min:1', 'max:65535'],
            'name' => ['required', 'string', 'max:120'],
            'timezone' => ['required', 'string', 'max:64'],
            'is_default' => ['sometimes', 'boolean'],
        ])->validate();
        $data['is_default'] = (bool) ($data['is_default'] ?? false);
        if (! RequestMemo::hasColumn('weekly_work_schedules', 'is_default')) {
            if ($data['is_default']) {
                throw ValidationException::withMessages(['is_default' => 'The common shift is unavailable until the schedule migration has run.']);
            }
            unset($data['is_default']);
        }

        if (! in_array($data['timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw ValidationException::withMessages(['timezone' => 'Timezone must be a recognized IANA timezone.']);
        }

        return DB::transaction(function () use ($actor, $data): WeeklyWorkSchedule {
            $currentActor = $this->lockedActor($actor);
            if (isset($data['department_id']) && ! DB::table('departments')->where('id', $data['department_id'])->where('status', 'active')->whereNull('deleted_at')->exists()) {
                throw ValidationException::withMessages(['department_id' => 'An active department is required.']);
            }
            if (isset($data['team_id'])) {
                $team = DB::table('teams')->where('id', $data['team_id'])->where('status', 'active')->whereNull('deleted_at')->first();
                if ($team === null || (int) ($data['department_id'] ?? 0) !== (int) $team->department_id) {
                    throw ValidationException::withMessages(['team_id' => 'Team and department scope must match an active team.']);
                }
            }
            $this->assertScheduleScope($currentActor, isset($data['department_id']) ? (int) $data['department_id'] : null, isset($data['team_id']) ? (int) $data['team_id'] : null);
            if (! empty($data['is_default'])) {
                // The common shift applies to everyone, so only a global
                // schedule manager may move it.
                $this->assertGlobalSchedulePermission($currentActor);
            }
            try {
                $schedule = WeeklyWorkSchedule::query()->create($data);
                if ($schedule->is_default) {
                    $this->makeOnlyDefaultSchedule($currentActor, $schedule);
                }
                $this->audit->record($currentActor, 'schedule.week_created', 'weekly_work_schedule', $schedule->id, null, $this->scheduleAuditState($schedule));

                return $schedule;
            } catch (QueryException $exception) {
                if ($exception->getCode() !== '23000') {
                    throw $exception;
                }

                throw ValidationException::withMessages(['schedule' => 'Schedule code and version must be unique.']);
            }
        }, 3);
    }

    public function updateDraftSchedule(User $actor, int $scheduleId, array $attributes): WeeklyWorkSchedule
    {
        return DB::transaction(function () use ($actor, $scheduleId, $attributes): WeeklyWorkSchedule {
            $currentActor = $this->lockedActor($actor);
            $schedule = WeeklyWorkSchedule::query()->whereKey($scheduleId)->lockForUpdate()->firstOrFail();
            $this->assertScheduleScope($currentActor, $schedule->department_id, $schedule->team_id);

            $data = Validator::make($attributes, [
                'name' => ['sometimes', 'required', 'string', 'max:120'],
                'timezone' => ['sometimes', 'required', 'string', 'max:64'],
                'is_default' => ['sometimes', 'boolean'],
            ])->validate();
            if ($data === []) {
                throw ValidationException::withMessages(['schedule' => 'At least one draft schedule field must be supplied.']);
            }
            if (array_key_exists('is_default', $data)) {
                if (! RequestMemo::hasColumn('weekly_work_schedules', 'is_default')) {
                    throw ValidationException::withMessages(['is_default' => 'The common shift is unavailable until the schedule migration has run.']);
                }
                $data['is_default'] = (bool) $data['is_default'];
                // The common shift applies to everyone, so only a global
                // schedule manager may move it. It can never be cleared:
                // every employee always has the common shift (= office
                // hours); move it by marking another schedule instead.
                $this->assertGlobalSchedulePermission($currentActor);
                if ($data['is_default'] === false && $schedule->is_default) {
                    throw ValidationException::withMessages(['is_default' => 'The common shift cannot be cleared. It equals the office hours for every employee; change office hours in Settings instead.']);
                }
            }
            $onlyCommonShiftChange = array_keys($data) === ['is_default'];
            if ($schedule->status !== 'draft' && ! $onlyCommonShiftChange) {
                throw ValidationException::withMessages(['schedule' => 'Published schedule versions are immutable; create a new version for changes.']);
            }
            if (isset($data['timezone']) && ! in_array($data['timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
                throw ValidationException::withMessages(['timezone' => 'Timezone must be a recognized IANA timezone.']);
            }

            $before = $this->scheduleAuditState($schedule);
            $schedule->fill($data);
            $schedule->save();
            if (($data['is_default'] ?? false) === true) {
                $this->makeOnlyDefaultSchedule($currentActor, $schedule);
            }
            $this->audit->record($currentActor, 'schedule.week_updated', 'weekly_work_schedule', $schedule->id, $before, $this->scheduleAuditState($schedule));

            return $schedule->refresh();
        }, 3);
    }

    public function setDay(User $actor, int $scheduleId, int $dayOfWeek, bool $isWeeklyOff, ?int $shiftId): WeeklyWorkScheduleDay
    {
        return $this->setDayShifts($actor, $scheduleId, $dayOfWeek, $isWeeklyOff,
            $isWeeklyOff || $shiftId === null ? [] : [$shiftId]);
    }

    /** @param list<int> $shiftIds */
    public function setDayShifts(User $actor, int $scheduleId, int $dayOfWeek, bool $isWeeklyOff, array $shiftIds): WeeklyWorkScheduleDay
    {
        $shiftIds = array_values(array_unique(array_map('intval', $shiftIds)));
        sort($shiftIds);
        if ($dayOfWeek < 0 || $dayOfWeek > 6 || ($isWeeklyOff && $shiftIds !== []) || (! $isWeeklyOff && $shiftIds === [])) {
            throw ValidationException::withMessages(['schedule_day' => 'Choose a valid weekday and either a weekly off or one or more shifts.']);
        }

        return DB::transaction(function () use ($actor, $scheduleId, $dayOfWeek, $isWeeklyOff, $shiftIds): WeeklyWorkScheduleDay {
            $currentActor = $this->lockedActor($actor);
            $schedule = WeeklyWorkSchedule::query()->whereKey($scheduleId)->lockForUpdate()->firstOrFail();
            $this->assertScheduleScope($currentActor, $schedule->department_id, $schedule->team_id);

            if ($schedule->status !== 'draft') {
                throw ValidationException::withMessages(['schedule' => 'Published schedule versions are immutable. Create a new version to change the week.']);
            }

            $publishedShiftIds = Shift::query()->whereIn('id', $shiftIds)->where('status', 'published')
                ->orderBy('id')->sharedLock()->pluck('id')->map(fn ($id): int => (int) $id)->all();
            if ($publishedShiftIds !== $shiftIds) {
                throw ValidationException::withMessages(['shift' => 'A workday must reference a published shift.']);
            }

            $day = WeeklyWorkScheduleDay::query()->where('weekly_work_schedule_id', $schedule->id)
                ->with('additionalShifts')->where('day_of_week', $dayOfWeek)->lockForUpdate()->first();
            $before = $day === null ? null : $this->scheduleDayAuditState($day);
            $day ??= new WeeklyWorkScheduleDay(['weekly_work_schedule_id' => $schedule->id, 'day_of_week' => $dayOfWeek]);
            $day->fill(['is_weekly_off' => $isWeeklyOff, 'shift_id' => $shiftIds[0] ?? null]);
            $day->save();
            $day->additionalShifts()->sync(array_slice($shiftIds, 1));
            $this->assertScheduleShiftIntervalsDoNotOverlap($schedule->refresh());
            $day->load(['shift', 'additionalShifts']);
            $this->audit->record($currentActor, 'schedule.weekday_updated', 'weekly_work_schedule', $schedule->id,
                $before, $this->scheduleDayAuditState($day));

            return $day;
        }, 3);
    }

    public function publishSchedule(User $actor, int $scheduleId): WeeklyWorkSchedule
    {
        return DB::transaction(function () use ($actor, $scheduleId): WeeklyWorkSchedule {
            $currentActor = $this->lockedActor($actor);
            $schedule = WeeklyWorkSchedule::query()->whereKey($scheduleId)->lockForUpdate()->firstOrFail();
            $this->assertScheduleScope($currentActor, $schedule->department_id, $schedule->team_id);
            $days = $schedule->days()->with(['shift', 'additionalShifts'])->orderBy('day_of_week')->get();

            if ($schedule->status !== 'draft' || $days->count() !== 7 || $days->pluck('day_of_week')->all() !== range(0, 6)) {
                throw ValidationException::withMessages(['schedule' => 'A draft schedule needs exactly one entry for each weekday before publishing.']);
            }

            $shiftIds = $days->flatMap(fn (WeeklyWorkScheduleDay $day): array => $this->scheduleDayShiftIds($day))
                ->unique()->sort()->values();
            $lockedShifts = Shift::query()->whereIn('id', $shiftIds)->orderBy('id')->sharedLock()->get()->keyBy('id');
            foreach ($days as $day) {
                $dayShiftIds = $this->scheduleDayShiftIds($day);
                if ($day->is_weekly_off !== ($dayShiftIds === [])
                    || collect($dayShiftIds)->contains(fn (int $shiftId): bool => $lockedShifts->get($shiftId)?->status !== 'published')) {
                    throw ValidationException::withMessages(['schedule' => 'Schedule days must use weekly offs or published shifts.']);
                }
            }

            $this->assertScheduleShiftIntervalsDoNotOverlap($schedule);

            $before = $this->scheduleAuditState($schedule);
            $schedule->status = 'published';
            $schedule->published_at = CarbonImmutable::now('UTC');
            $schedule->save();
            if ($schedule->is_default) {
                $this->makeOnlyDefaultSchedule($currentActor, $schedule);
            }
            $this->audit->record($currentActor, 'schedule.week_published', 'weekly_work_schedule', $schedule->id, $before, $this->scheduleAuditState($schedule));

            return $schedule->refresh();
        }, 3);
    }

    public function archiveSchedule(User $actor, int $scheduleId): WeeklyWorkSchedule
    {
        return DB::transaction(function () use ($actor, $scheduleId): WeeklyWorkSchedule {
            $currentActor = $this->lockedActor($actor);
            $schedule = WeeklyWorkSchedule::query()->whereKey($scheduleId)->lockForUpdate()->firstOrFail();
            $this->assertScheduleScope($currentActor, $schedule->department_id, $schedule->team_id);
            if ($schedule->status === 'archived') {
                return $schedule;
            }

            $today = CarbonImmutable::now($schedule->timezone)->toDateString();
            if ($schedule->assignments()->where('status', '!=', 'cancelled')
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $today))->exists()) {
                throw ValidationException::withMessages(['schedule' => 'A schedule with current or future employee assignments cannot be archived.']);
            }

            $before = $this->scheduleAuditState($schedule);
            $schedule->status = 'archived';
            if (RequestMemo::hasColumn('weekly_work_schedules', 'is_default')) {
                $schedule->is_default = false;
            }
            $schedule->archived_at = CarbonImmutable::now('UTC');
            $schedule->save();
            $this->audit->record($currentActor, 'schedule.week_archived', 'weekly_work_schedule', $schedule->id, $before, $this->scheduleAuditState($schedule));

            return $schedule->refresh();
        }, 3);
    }

    public function assignEmployee(User $actor, int $employeeId, int $scheduleId, string $effectiveFrom, ?string $effectiveTo = null): EmployeeShiftAssignment
    {
        Validator::make(['from' => $effectiveFrom, 'to' => $effectiveTo], [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ])->validate();

        return DB::transaction(function () use ($actor, $employeeId, $scheduleId, $effectiveFrom, $effectiveTo): EmployeeShiftAssignment {
            $currentActor = $this->lockedActor($actor);
            $employee = Employee::query()->with('designation')->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            $schedule = WeeklyWorkSchedule::query()->whereKey($scheduleId)->sharedLock()->firstOrFail();
            $this->assertEmployeeScope($currentActor, $employee, $schedule->team_id);

            if ($employee->status !== 'active' || $employee->archived_at !== null || $employee->employment_ended_at !== null) {
                throw ValidationException::withMessages(['employee' => 'Shift assignments require an active, unarchived employee.']);
            }
            if ($schedule->status !== 'published' || ($schedule->department_id !== null && $schedule->department_id !== $employee->designation?->department_id)) {
                throw ValidationException::withMessages(['schedule' => 'The published schedule is not available to this employee.']);
            }
            if ($schedule->department_id !== null && ! DB::table('departments')->where('id', $schedule->department_id)->where('status', 'active')->whereNull('deleted_at')->exists()) {
                throw ValidationException::withMessages(['schedule' => 'The schedule department is not active.']);
            }

            $start = CarbonImmutable::createFromFormat('!Y-m-d', $effectiveFrom, $schedule->timezone);
            $end = $effectiveTo === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', $effectiveTo, $schedule->timezone);
            if ($start->lessThan($employee->employment_started_at)) {
                throw ValidationException::withMessages(['effective_from' => 'Assignment cannot precede employment.']);
            }
            if ($schedule->team_id !== null && ! $this->isTeamMemberForPeriod($employee->id, $schedule->team_id, $start, $end)) {
                throw new AuthorizationException('Employee is outside this team schedule scope for the assignment dates.');
            }

            $this->assertScheduleShiftsAssignable($schedule);

            $overlap = EmployeeShiftAssignment::query()->where('employee_id', $employee->id)
                ->where('status', '!=', 'cancelled')
                ->where(function ($query) use ($effectiveTo): void {
                    if ($effectiveTo !== null) {
                        $query->where('effective_from', '<=', $effectiveTo);
                    }
                })
                ->where(function ($query) use ($effectiveFrom): void {
                    $query->whereNull('effective_to')->orWhere('effective_to', '>=', $effectiveFrom);
                })->exists();

            if ($overlap) {
                throw ValidationException::withMessages(['assignment' => 'The employee already has an overlapping shift schedule assignment.']);
            }

            $localToday = CarbonImmutable::now($schedule->timezone)->toDateString();
            $status = $effectiveFrom > $localToday ? 'scheduled' : (($effectiveTo !== null && $effectiveTo < $localToday) ? 'ended' : 'active');

            try {
                $assignment = new EmployeeShiftAssignment([
                    'employee_id' => $employee->id,
                    'weekly_work_schedule_id' => $schedule->id,
                    'assigned_by_user_id' => $currentActor->id,
                    'effective_from' => $effectiveFrom,
                    'effective_to' => $effectiveTo,
                ]);
                $assignment->status = $status;
                $assignment->save();
                $this->audit->record($currentActor, 'schedule.employee_assignment_created', 'employee_shift_assignment', $assignment->id, null, $this->assignmentAuditState($assignment));

                return $assignment;
            } catch (QueryException $exception) {
                if ($exception->getCode() !== '23000') {
                    throw $exception;
                }

                throw ValidationException::withMessages(['assignment' => 'The shift assignment conflicts with an existing record.']);
            }
        }, 3);
    }

    /** @param list<int> $employeeIds
     * @return list<EmployeeShiftAssignment>
     */
    public function assignEmployees(User $actor, array $employeeIds, int $scheduleId, string $effectiveFrom, ?string $effectiveTo = null): array
    {
        $data = Validator::make([
            'employee_ids' => $employeeIds,
            'effective_from' => $effectiveFrom,
            'effective_to' => $effectiveTo,
        ], [
            'employee_ids' => ['required', 'array', 'min:1', 'max:100'],
            'employee_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
        ])->validate();
        $sortedEmployeeIds = array_map('intval', $data['employee_ids']);
        sort($sortedEmployeeIds, SORT_NUMERIC);

        return DB::transaction(function () use ($actor, $sortedEmployeeIds, $scheduleId, $effectiveFrom, $effectiveTo): array {
            $assignments = [];
            foreach ($sortedEmployeeIds as $employeeId) {
                $assignments[] = $this->assignEmployee($actor, $employeeId, $scheduleId, $effectiveFrom, $effectiveTo);
            }

            return $assignments;
        }, 3);
    }

    public function replaceAssignment(User $actor, int $assignmentId, int $newScheduleId, string $effectiveFrom, ?string $effectiveTo = null): EmployeeShiftAssignment
    {
        Validator::make(['from' => $effectiveFrom, 'to' => $effectiveTo], [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ])->validate();

        return DB::transaction(function () use ($actor, $assignmentId, $newScheduleId, $effectiveFrom, $effectiveTo): EmployeeShiftAssignment {
            $currentActor = $this->lockedActor($actor);
            $identity = EmployeeShiftAssignment::query()->whereKey($assignmentId)->firstOrFail();
            $employee = Employee::query()->with('designation')->whereKey($identity->employee_id)->lockForUpdate()->firstOrFail();
            $assignment = EmployeeShiftAssignment::query()->whereKey($assignmentId)->lockForUpdate()->firstOrFail();
            $oldSchedule = WeeklyWorkSchedule::query()->whereKey($assignment->weekly_work_schedule_id)->firstOrFail();
            $newSchedule = WeeklyWorkSchedule::query()->whereKey($newScheduleId)->sharedLock()->firstOrFail();
            $this->assertScheduleScope($currentActor, $oldSchedule->department_id, $oldSchedule->team_id);
            $this->assertEmployeeScope($currentActor, $employee, $newSchedule->team_id);

            if (! in_array($assignment->status, ['active', 'scheduled'], true)) {
                throw ValidationException::withMessages(['assignment' => 'Only active or scheduled assignments can be replaced.']);
            }
            if ($assignment->effective_to !== null && $effectiveFrom > $assignment->effective_to->toDateString()) {
                throw ValidationException::withMessages(['effective_from' => 'Replacement must begin before the existing assignment ends.']);
            }

            $before = $this->assignmentAuditState($assignment);
            if ($effectiveFrom === $assignment->effective_from->toDateString()) {
                // Same start date: (employee_id, effective_from) is unique, so a
                // fresh row can never be inserted for the same start date — the
                // old cancel + re-insert path always 422s here. Update the
                // existing assignment in place instead; the audit record below
                // preserves the before state. Validations mirror assignEmployee.
                $this->assertScheduleScope($currentActor, $newSchedule->department_id, $newSchedule->team_id);
                if ($employee->status !== 'active' || $employee->archived_at !== null || $employee->employment_ended_at !== null) {
                    throw ValidationException::withMessages(['employee' => 'Shift assignments require an active, unarchived employee.']);
                }
                if ($newSchedule->status !== 'published' || ($newSchedule->department_id !== null && $newSchedule->department_id !== $employee->designation?->department_id)) {
                    throw ValidationException::withMessages(['schedule' => 'The published schedule is not available to this employee.']);
                }
                if ($newSchedule->department_id !== null && ! DB::table('departments')->where('id', $newSchedule->department_id)->where('status', 'active')->whereNull('deleted_at')->exists()) {
                    throw ValidationException::withMessages(['schedule' => 'The schedule department is not active.']);
                }
                $start = CarbonImmutable::createFromFormat('!Y-m-d', $effectiveFrom, $newSchedule->timezone);
                if ($start->lessThan($employee->employment_started_at)) {
                    throw ValidationException::withMessages(['effective_from' => 'Assignment cannot precede employment.']);
                }
                if ($newSchedule->team_id !== null && ! $this->isTeamMemberForPeriod($employee->id, $newSchedule->team_id, $start, $effectiveTo === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', $effectiveTo, $newSchedule->timezone))) {
                    throw new AuthorizationException('Employee is outside this team schedule scope for the assignment dates.');
                }
                $this->assertScheduleShiftsAssignable($newSchedule);
                $localToday = CarbonImmutable::now($newSchedule->timezone)->toDateString();
                $assignment->weekly_work_schedule_id = $newSchedule->id;
                $assignment->assigned_by_user_id = $currentActor->id;
                $assignment->effective_to = $effectiveTo;
                $assignment->status = $effectiveFrom > $localToday ? 'scheduled' : (($effectiveTo !== null && $effectiveTo < $localToday) ? 'ended' : 'active');
                $assignment->save();
                $this->audit->record($currentActor, 'schedule.employee_assignment_replaced', 'employee_shift_assignment', $assignment->id, $before, $this->assignmentAuditState($assignment));

                return $assignment;
            }
            if ($assignment->status === 'scheduled' || $effectiveFrom <= $assignment->effective_from->toDateString()) {
                $assignment->status = 'cancelled';
            } else {
                $assignment->effective_to = CarbonImmutable::parse($effectiveFrom, 'UTC')->subDay()->toDateString();
                $assignment->status = 'ended';
            }
            $assignment->save();
            $this->audit->record($currentActor, 'schedule.employee_assignment_replaced', 'employee_shift_assignment', $assignment->id, $before, $this->assignmentAuditState($assignment));

            return $this->assignEmployee($currentActor, $employee->id, $newSchedule->id, $effectiveFrom, $effectiveTo);
        }, 3);
    }

    public function assignmentsForEmployee(User $actor, int $employeeId, int $perPage = 20): LengthAwarePaginator
    {
        $currentActor = $this->lockedActor($actor);
        $employee = Employee::query()->with('designation')->whereKey($employeeId)->firstOrFail();
        $this->assertEmployeeScope($currentActor, $employee, allowSelf: true);
        $isSelf = (int) $employee->user_id === (int) $currentActor->id;

        return EmployeeShiftAssignment::query()->with(['schedule.days.shift'])->where('employee_id', $employee->id)
            ->when(! $isSelf, fn (Builder $query) => $query
                ->whereHas('schedule', fn (Builder $scope) => $this->applyScheduleVisibilityScope($scope, $currentActor)))
            ->orderByDesc('effective_from')->orderByDesc('id')
            ->paginate(max(1, min($perPage, 100)));
    }

    public function assignmentForWorkDate(User $actor, int $employeeId, string $workDate): ?EmployeeShiftAssignment
    {
        Validator::make(['work_date' => $workDate], ['work_date' => ['required', 'date_format:Y-m-d']])->validate();
        $currentActor = $this->lockedActor($actor);
        $employee = Employee::query()->with('designation')->whereKey($employeeId)->firstOrFail();
        $this->assertEmployeeScope($currentActor, $employee, allowSelf: true);
        $isSelf = (int) $employee->user_id === (int) $currentActor->id;
        $assignments = EmployeeShiftAssignment::query()->with(['schedule.days.shift'])
            ->where('employee_id', $employee->id)->where('status', '!=', 'cancelled')
            ->where('effective_from', '<=', $workDate)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $workDate))
            ->when(! $isSelf, fn (Builder $query) => $query
                ->whereHas('schedule', fn (Builder $scope) => $this->applyScheduleVisibilityScope($scope, $currentActor)))
            ->orderByDesc('effective_from')->limit(2)->get();

        if ($assignments->count() > 1) {
            throw new \RuntimeException('Overlapping employee shift assignments require administrative correction.');
        }

        return $assignments->first();
    }

    public function cancelScheduledAssignment(User $actor, int $assignmentId): EmployeeShiftAssignment
    {
        return DB::transaction(function () use ($actor, $assignmentId): EmployeeShiftAssignment {
            $currentActor = $this->lockedActor($actor);
            $identity = EmployeeShiftAssignment::query()->whereKey($assignmentId)->firstOrFail();
            $employee = Employee::query()->with('designation')->whereKey($identity->employee_id)->lockForUpdate()->firstOrFail();
            $assignment = EmployeeShiftAssignment::query()->whereKey($assignmentId)->lockForUpdate()->firstOrFail();
            $schedule = WeeklyWorkSchedule::query()->whereKey($assignment->weekly_work_schedule_id)->firstOrFail();
            $this->assertScheduleScope($currentActor, $schedule->department_id, $schedule->team_id);
            $this->assertEmployeeScope($currentActor, $employee, $schedule->team_id);
            if ($assignment->status !== 'scheduled') {
                throw ValidationException::withMessages(['assignment' => 'Only a scheduled assignment can be cancelled.']);
            }

            $before = $this->assignmentAuditState($assignment);
            $assignment->status = 'cancelled';
            $assignment->save();
            $this->audit->record($currentActor, 'schedule.employee_assignment_cancelled', 'employee_shift_assignment', $assignment->id, $before, $this->assignmentAuditState($assignment));

            return $assignment->refresh();
        }, 3);
    }

    private function lockedActor(User $actor): User
    {
        $current = User::query()->whereKey($actor->id)->sharedLock()->first();
        $this->assertActiveActor($current);

        return $current;
    }

    private function assertActiveActor(?User $actor): void
    {
        if ($actor === null || $actor->account_status !== 'active' || $actor->trashed()) {
            throw new AuthorizationException('An active account is required.');
        }
    }

    private function assertGlobalSchedulePermission(User $actor): void
    {
        $this->assertActiveActor($actor);
        if (! $this->hasActivePermission($actor, 'schedules.manage.all')) {
            throw new AuthorizationException('Global schedule permission is required.');
        }
    }

    private function assertCanManageSchedules(User $actor): void
    {
        $this->assertActiveActor($actor);
        foreach (['schedules.manage.all', 'schedules.manage.department', 'schedules.manage.team'] as $permission) {
            if ($this->hasActivePermission($actor, $permission)) {
                return;
            }
        }

        throw new AuthorizationException('Schedule management permission is required.');
    }

    /** @return list<int> */
    private function activeTeamIds(int $employeeId): array
    {
        $now = CarbonImmutable::now('UTC');

        return DB::table('team_members')->join('teams', 'teams.id', '=', 'team_members.team_id')
            ->where('team_members.employee_id', $employeeId)->where('team_members.status', 'active')
            ->where('team_members.effective_from', '<=', $now)
            ->where(fn ($query) => $query->whereNull('team_members.effective_to')->orWhere('team_members.effective_to', '>', $now))
            ->where('teams.status', 'active')->whereNull('teams.deleted_at')
            ->orderBy('team_members.team_id')->pluck('team_members.team_id')->map(static fn ($id): int => (int) $id)->all();
    }

    private function applyScheduleVisibilityScope(Builder $query, User $actor): void
    {
        if ($this->hasActivePermission($actor, 'schedules.manage.all')) {
            return;
        }

        $actorEmployee = Employee::query()->with('designation')->where('user_id', $actor->id)
            ->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at')->first();
        $departmentId = $actorEmployee?->designation?->department_id;
        $teamIds = $actorEmployee === null ? [] : $this->activeTeamIds($actorEmployee->id);
        $canManageDepartment = $departmentId !== null && $this->hasActivePermission($actor, 'schedules.manage.department');
        $canManageTeams = $teamIds !== [] && $this->hasActivePermission($actor, 'schedules.manage.team');

        $query->where(function (Builder $scope) use ($departmentId, $teamIds, $canManageDepartment, $canManageTeams): void {
            if ($canManageDepartment) {
                $scope->where('department_id', $departmentId);
            }
            if ($canManageTeams) {
                $method = $canManageDepartment ? 'orWhereIn' : 'whereIn';
                $scope->{$method}('team_id', $teamIds);
            }
            if (! $canManageDepartment && ! $canManageTeams) {
                $scope->whereRaw('1 = 0');
            }
        });
    }

    private function assertScheduleShiftsAssignable(WeeklyWorkSchedule $schedule): void
    {
        $days = $schedule->days()->with(['shift', 'additionalShifts'])->orderBy('day_of_week')->get();
        if ($days->count() !== 7 || $days->pluck('day_of_week')->all() !== range(0, 6)) {
            throw ValidationException::withMessages(['schedule' => 'Only a complete published schedule can be assigned.']);
        }

        $shiftIds = $days->flatMap(fn (WeeklyWorkScheduleDay $day): array => $this->scheduleDayShiftIds($day))
            ->unique()->sort()->values();
        $shifts = Shift::query()->whereIn('id', $shiftIds)->orderBy('id')->sharedLock()->get()->keyBy('id');
        foreach ($days as $day) {
            $dayShiftIds = $this->scheduleDayShiftIds($day);
            if ($day->is_weekly_off !== ($dayShiftIds === [])
                || collect($dayShiftIds)->contains(fn (int $shiftId): bool => $shifts->get($shiftId)?->status !== 'published')) {
                throw ValidationException::withMessages(['schedule' => 'A schedule containing an archived or invalid shift cannot receive new assignments.']);
            }
        }

        $this->assertScheduleShiftIntervalsDoNotOverlap($schedule);
    }

    /** @return list<int> */
    private function scheduleDayShiftIds(WeeklyWorkScheduleDay $day): array
    {
        return collect([$day->shift_id, ...$day->additionalShifts->pluck('id')->all()])
            ->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();
    }

    /** @return array<string, mixed> */
    private function scheduleDayAuditState(WeeklyWorkScheduleDay $day): array
    {
        return [
            'day_of_week' => (int) $day->day_of_week,
            'is_weekly_off' => (bool) $day->is_weekly_off,
            'shift_ids' => $this->scheduleDayShiftIds($day),
        ];
    }

    private function assertScheduleShiftIntervalsDoNotOverlap(WeeklyWorkSchedule $schedule): void
    {
        $days = $schedule->days()->with(['shift', 'additionalShifts'])->orderBy('day_of_week')->get();
        $intervals = [];
        foreach ($days as $day) {
            foreach (collect([$day->shift, ...$day->additionalShifts])->filter() as $shift) {
                $startText = substr((string) $shift->start_time, 0, 5);
                $endText = substr((string) $shift->end_time, 0, 5);
                $start = ((int) substr($startText, 0, 2) * 60) + (int) substr($startText, 3, 2);
                $end = ((int) substr($endText, 0, 2) * 60) + (int) substr($endText, 3, 2);
                if ($end <= $start) {
                    $end += 1440;
                }
                $intervals[] = [((int) $day->day_of_week * 1440) + $start, ((int) $day->day_of_week * 1440) + $end];
            }
        }

        $weekMinutes = 7 * 1440;
        foreach ($intervals as $index => [$start, $end]) {
            foreach (array_slice($intervals, $index + 1) as [$otherStart, $otherEnd]) {
                foreach ([-$weekMinutes, 0, $weekMinutes] as $weekOffset) {
                    if (max($start, $otherStart + $weekOffset) < min($end, $otherEnd + $weekOffset)) {
                        throw ValidationException::withMessages(['schedule_day' => 'Shift intervals in one weekly schedule cannot overlap.']);
                    }
                }
            }
        }
    }

    /** @return array<string, mixed> */
    private function shiftAuditState(Shift $shift): array
    {
        return $shift->only(['code', 'version', 'name', 'start_time', 'end_time', 'break_duration_minutes', 'arrival_grace_minutes', 'departure_grace_minutes', 'status']);
    }

    /** @return array<string, mixed> */
    private function scheduleAuditState(WeeklyWorkSchedule $schedule): array
    {
        $state = $schedule->only(['department_id', 'team_id', 'code', 'version', 'name', 'timezone', 'status']);
        $state['is_default'] = (bool) ($schedule->is_default ?? false);

        return $state;
    }

    private function makeOnlyDefaultSchedule(User $actor, WeeklyWorkSchedule $schedule): void
    {
        if (! RequestMemo::hasColumn('weekly_work_schedules', 'is_default')) {
            return;
        }

        $others = WeeklyWorkSchedule::query()
            ->where('is_default', true)
            ->whereKeyNot($schedule->getKey())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($others as $other) {
            $before = $this->scheduleAuditState($other);
            $other->is_default = false;
            $other->save();
            $this->audit->record($actor, 'schedule.week_updated', 'weekly_work_schedule', $other->id, $before, $this->scheduleAuditState($other));
        }
    }

    /** @return array<string, mixed> */
    private function assignmentAuditState(EmployeeShiftAssignment $assignment): array
    {
        return [
            'employee_id' => $assignment->employee_id,
            'weekly_work_schedule_id' => $assignment->weekly_work_schedule_id,
            'effective_from' => $assignment->effective_from?->toDateString(),
            'effective_to' => $assignment->effective_to?->toDateString(),
            'status' => $assignment->status,
        ];
    }

    private function assertScheduleScope(User $actor, ?int $departmentId, ?int $teamId): void
    {
        $this->assertActiveActor($actor);
        if ($this->hasActivePermission($actor, 'schedules.manage.all')) {
            return;
        }
        $actorEmployee = Employee::query()->with('designation')->where('user_id', $actor->id)
            ->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at')->first();
        if ($actorEmployee === null || $departmentId === null) {
            throw new AuthorizationException('Schedule configuration is outside the account scope.');
        }

        if ($this->hasActivePermission($actor, 'schedules.manage.department') && $actorEmployee->designation?->department_id !== null && (int) $actorEmployee->designation->department_id === $departmentId) {
            return;
        }
        if ($this->hasActivePermission($actor, 'schedules.manage.team') && $teamId !== null && $this->isActiveTeamMember((int) $actorEmployee->id, $teamId)) {
            return;
        }

        throw new AuthorizationException('Schedule configuration is outside the account scope.');
    }

    private function assertEmployeeScope(User $actor, Employee $employee, ?int $requiredTeamId = null, bool $allowSelf = false): void
    {
        $this->assertActiveActor($actor);
        if ($this->hasActivePermission($actor, 'schedules.manage.all')) {
            return;
        }
        if ($allowSelf && $employee->user_id !== null && (int) $employee->user_id === (int) $actor->id) {
            return;
        }


        $actorEmployee = Employee::query()->with('designation')->where('user_id', $actor->id)
            ->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at')->first();
        if ($actorEmployee === null) {
            throw new AuthorizationException('The acting account is not linked to an active employee.');
        }

        if ($this->hasActivePermission($actor, 'schedules.manage.department')
            && $actorEmployee->designation?->department_id !== null
            && $actorEmployee->designation->department_id === $employee->designation?->department_id) {
            return;
        }
        if ($this->hasActivePermission($actor, 'schedules.manage.team') && ($requiredTeamId === null
            ? $this->shareActiveTeam($actorEmployee->id, $employee->id)
            : $this->isActiveTeamMember($actorEmployee->id, $requiredTeamId))) {
            return;
        }

        throw new AuthorizationException('The employee is outside the acting account scope.');
    }

    private function isActiveTeamMember(int $employeeId, int $teamId): bool
    {
        $now = CarbonImmutable::now('UTC');

        return DB::table('team_members')->join('teams', 'teams.id', '=', 'team_members.team_id')
            ->where('team_members.employee_id', $employeeId)->where('team_members.team_id', $teamId)
            ->where('team_members.status', 'active')->where('team_members.effective_from', '<=', $now)
            ->where(fn ($query) => $query->whereNull('team_members.effective_to')->orWhere('team_members.effective_to', '>', $now))
            ->where('teams.status', 'active')->whereNull('teams.deleted_at')->exists();
    }

    private function isTeamMemberForPeriod(int $employeeId, int $teamId, CarbonImmutable $from, ?CarbonImmutable $to): bool
    {
        $fromUtc = $from->utc();
        $query = DB::table('team_members')->join('teams', 'teams.id', '=', 'team_members.team_id')
            ->where('team_members.employee_id', $employeeId)->where('team_members.team_id', $teamId)
            ->whereIn('team_members.status', ['active', 'scheduled'])
            ->where('team_members.effective_from', '<=', $fromUtc)
            ->where('teams.status', 'active')->whereNull('teams.deleted_at');

        if ($to === null) {
            $query->whereNull('team_members.effective_to');
        } else {
            $exclusiveEnd = $to->addDay()->startOfDay()->utc();
            $query->where(fn ($condition) => $condition->whereNull('team_members.effective_to')->orWhere('team_members.effective_to', '>=', $exclusiveEnd));
        }

        return $query->exists();
    }

    private function shareActiveTeam(int $firstEmployeeId, int $secondEmployeeId): bool
    {
        return DB::table('team_members as actor_memberships')
            ->join('team_members as target_memberships', 'target_memberships.team_id', '=', 'actor_memberships.team_id')
            ->join('teams', 'teams.id', '=', 'actor_memberships.team_id')
            ->where('actor_memberships.employee_id', $firstEmployeeId)
            ->where('target_memberships.employee_id', $secondEmployeeId)
            ->where('actor_memberships.status', 'active')->where('target_memberships.status', 'active')
            ->where('actor_memberships.effective_from', '<=', CarbonImmutable::now('UTC'))
            ->where('target_memberships.effective_from', '<=', CarbonImmutable::now('UTC'))
            ->where(function ($query): void {
                $now = CarbonImmutable::now('UTC');
                $query->whereNull('actor_memberships.effective_to')->orWhere('actor_memberships.effective_to', '>', $now);
            })
            ->where(function ($query): void {
                $now = CarbonImmutable::now('UTC');
                $query->whereNull('target_memberships.effective_to')->orWhere('target_memberships.effective_to', '>', $now);
            })
            ->where('teams.status', 'active')->whereNull('teams.deleted_at')
            ->exists();
    }

    private function hasActivePermission(User $actor, string $permission): bool
    {
        return app(EmployeeScopedAuthorization::class)->hasPermission($actor, $permission);
    }
}
