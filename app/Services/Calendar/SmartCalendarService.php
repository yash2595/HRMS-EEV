<?php

namespace App\Services\Calendar;

use App\Models\User;
use App\Services\Employees\AuditHashChain;
use App\Services\Employees\EmployeeScopedAuthorization;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SmartCalendarService
{
    private const MAX_RANGE_DAYS = 93;

    private const MAX_ITEMS_PER_SOURCE = 250;

    public function __construct(private readonly EmployeeScopedAuthorization $scope) {}

    /** @param list<string> $sources
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function events(User $actor, string $from, string $to, string $timezone, string $visibility, array $sources): array
    {
        abort_unless($actor->canCompleteAuthentication(), 403);
        [$start, $end] = $this->dateRange($from, $to, $timezone);
        $employeeId = $this->scope->activeEmployeeId($actor);
        $teamIds = [];

        if ($visibility === 'personal') {
            abort_unless($employeeId !== null && $this->scope->hasPermission($actor, 'calendar.view.own'), 403);
        } elseif ($visibility === 'team') {
            abort_unless($employeeId !== null && $this->scope->hasPermission($actor, 'calendar.view.team'), 403);
            $teamIds = DB::table('team_members')->where('employee_id', $employeeId)->where('status', 'active')
                ->where('effective_from', '<=', now('UTC'))
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', now('UTC')))
                ->orderBy('team_id')->limit(101)->pluck('team_id')->map(fn ($id): int => (int) $id)->all();
            abort_if(count($teamIds) > 100, 422, 'Team calendar scope is too large.');
            abort_if($teamIds === [], 403);
        } elseif ($visibility === 'organization') {
            abort_unless($this->scope->hasPermission($actor, 'calendar.view.organization'), 403);
        } else {
            throw ValidationException::withMessages(['visibility' => 'Choose personal, team, or organization.']);
        }

        $teamEmployeeIds = $visibility === 'team' ? DB::table('team_members')->whereIn('team_id', $teamIds)
            ->where('status', 'active')->where('effective_from', '<=', now('UTC'))
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', now('UTC')))
            ->orderBy('employee_id')->limit(5001)->pluck('employee_id')->map(fn ($id): int => (int) $id)->unique()->values()->all() : [];
        abort_if(count($teamEmployeeIds) > 5000, 422, 'Team calendar scope is too large.');

        $events = [];
        $truncated = [];
        foreach ($sources as $source) {
            $items = match ($source) {
                'meeting' => $this->meetings($actor, $employeeId, $teamIds, $visibility, $start, $end),
                'custom' => $this->customEvents($actor, $employeeId, $teamIds, $teamEmployeeIds, $visibility, $start, $end),
                'leave' => $this->leaveEvents($employeeId, $teamEmployeeIds, $visibility, $from, $to),
                'holiday' => $this->holidayEvents($employeeId, $teamEmployeeIds, $visibility, $from, $to),
                'task' => $this->taskEvents($employeeId, $teamIds, $teamEmployeeIds, $visibility, $from, $to),
                'attendance' => $this->attendanceEvents($actor, $employeeId, $teamEmployeeIds, $visibility, $from, $to),
                'overtime' => $this->overtimeEvents($actor, $employeeId, $teamEmployeeIds, $visibility, $from, $to),
                default => throw ValidationException::withMessages(['sources' => 'The calendar source is unsupported.']),
            };
            if (count($items) >= self::MAX_ITEMS_PER_SOURCE) {
                $truncated[] = $source;
            }
            array_push($events, ...$items);
        }

        usort($events, fn (array $left, array $right): int => [$left['starts_at_utc'], $left['source'], $left['id']]
            <=> [$right['starts_at_utc'], $right['source'], $right['id']]);

        return ['data' => $events, 'meta' => [
            'from' => $from, 'to' => $to, 'timezone' => $timezone, 'visibility' => $visibility,
            'total' => count($events), 'truncated_sources' => $truncated,
        ]];
    }

    /** @param list<array{type: string, id: int}> $audiences
     * @return array<string, mixed>
     */
    public function createCustomEvent(User $actor, array $data, array $audiences): array
    {
        abort_unless($actor->canCompleteAuthentication() && $this->scope->hasPermission($actor, 'calendar.events.manage'), 403);
        $isPrivate = (bool) ($data['is_private'] ?? false);
        if ($isPrivate && (count($audiences) !== 1 || $audiences[0]['type'] !== 'employee')) {
            throw ValidationException::withMessages(['audiences' => 'A private custom event must target one employee.']);
        }
        [$startsAt, $endsAt] = $this->eventRange($data, (bool) ($data['all_day'] ?? false));
        $validatedAudiences = [];
        foreach ($audiences as $audience) {
            $type = $audience['type'];
            $id = (int) $audience['id'];
            $valid = match ($type) {
                'employee' => DB::table('employees')->where('id', $id)->where('status', 'active')
                    ->whereNull('archived_at')->whereNull('employment_ended_at')->exists(),
                'team' => DB::table('teams')->where('id', $id)->where('status', 'active')->whereNull('deleted_at')->exists(),
                'department' => DB::table('departments')->where('id', $id)->whereNull('deleted_at')->exists(),
                'office' => DB::table('offices')->where('id', $id)->whereNull('deleted_at')->exists(),
                default => false,
            };
            if (! $valid) {
                throw ValidationException::withMessages(['audiences' => 'Every event audience must reference an active record.']);
            }
            $validatedAudiences[$type.':'.$id] = [$type.'_id' => $id];
        }
        $validatedAudiences = array_values($validatedAudiences);

        return DB::transaction(function () use ($actor, $data, $validatedAudiences, $startsAt, $endsAt, $isPrivate): array {
            $now = CarbonImmutable::now('UTC');
            $id = DB::table('calendar_events')->insertGetId([
                'created_by_user_id' => $actor->getKey(), 'event_type' => 'custom', 'title' => $data['title'],
                'description' => $data['description'] ?? null, 'starts_at_utc' => $startsAt, 'ends_at_utc' => $endsAt,
                'timezone' => $data['timezone'], 'all_day' => (bool) ($data['all_day'] ?? false),
                'is_private' => $isPrivate, 'status' => 'scheduled', 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($validatedAudiences as $audience) {
                DB::table('calendar_event_audiences')->insert([
                    'calendar_event_id' => $id, ...$audience, 'created_at' => $now,
                ]);
            }
            // M7: chained insert (tamper-evident audit trail).
            AuditHashChain::insertChained([
                'actor_user_id' => $actor->getKey(), 'action' => 'calendar.custom_event.created',
                'entity_type' => 'calendar_event', 'entity_id' => $id,
                'after_state' => json_encode(['event_type' => 'custom', 'audience_count' => count($validatedAudiences),
                    'all_day' => (bool) ($data['all_day'] ?? false), 'private' => $isPrivate], JSON_THROW_ON_ERROR),
                'occurred_at_utc' => $now,
            ]);

            return ['id' => $id, 'title' => $data['title'], 'starts_at_utc' => $startsAt->toIso8601String(),
                'ends_at_utc' => $endsAt->toIso8601String(), 'timezone' => $data['timezone'],
                'all_day' => (bool) ($data['all_day'] ?? false), 'private' => $isPrivate,
                'status' => 'scheduled', 'audience_count' => count($validatedAudiences)];
        }, 3);
    }

    /** @return list<array<string, mixed>> */
    private function meetings(User $actor, ?int $employeeId, array $teamIds, string $visibility, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $canManageAll = $this->scope->hasPermission($actor, 'meetings.manage.all');
        $canViewTeam = $this->scope->hasPermission($actor, 'calendar.view.team');
        $query = DB::table('calendar_events as events')->join('meetings', 'meetings.calendar_event_id', '=', 'events.id')
            ->where('events.event_type', 'meeting')->whereIn('events.status', ['scheduled', 'completed'])
            ->where('events.starts_at_utc', '<', $end)->where('events.ends_at_utc', '>', $start);
        $query->where(function ($visible) use ($actor, $employeeId, $teamIds, $visibility, $canManageAll, $canViewTeam): void {
            if ($canManageAll && $visibility === 'organization') {
                $visible->whereRaw('1 = 1');

                return;
            }
            $visible->where('meetings.organizer_user_id', $actor->getKey());
            if ($employeeId !== null) {
                $visible->orWhereExists(fn ($participant) => $participant->selectRaw('1')->from('meeting_participants')
                    ->whereColumn('meeting_participants.meeting_id', 'meetings.id')->where('meeting_participants.employee_id', $employeeId));
            }
            if ($visibility === 'team' && $canViewTeam && $teamIds !== []) {
                $visible->orWhere(fn ($teamMeeting) => $teamMeeting->where('events.is_private', false)
                    ->whereExists(fn ($audience) => $audience->selectRaw('1')->from('calendar_event_audiences')
                        ->whereColumn('calendar_event_audiences.calendar_event_id', 'events.id')
                        ->whereIn('calendar_event_audiences.team_id', $teamIds)));
            }
        });

        return $query->orderBy('events.starts_at_utc')->orderBy('events.id')->limit(self::MAX_ITEMS_PER_SOURCE)
            ->get(['events.id', 'events.title', 'events.description', 'events.starts_at_utc', 'events.ends_at_utc',
                'events.timezone', 'events.is_private', 'events.status', 'meetings.meeting_type'])
            ->map(fn (object $event): array => $this->timedEvent('meeting', (string) $event->id, $event->title,
                $event->starts_at_utc, $event->ends_at_utc, $event->timezone, false, $event->status, [
                    'description' => $event->description, 'meeting_type' => $event->meeting_type,
                ]))->all();
    }

    /** @return list<array<string, mixed>> */
    private function customEvents(User $actor, ?int $employeeId, array $teamIds, array $teamEmployeeIds,
        string $visibility, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $query = DB::table('calendar_events as events')->where('events.event_type', 'custom')
            ->whereIn('events.status', ['scheduled', 'completed'])
            ->where('events.starts_at_utc', '<', $end)->where('events.ends_at_utc', '>', $start);
        if ($visibility === 'personal') {
            $identity = DB::table('employees as employees')->leftJoin('designations', 'designations.id', '=', 'employees.designation_id')
                ->where('employees.id', $employeeId)->first(['employees.office_id', 'designations.department_id']);
            $query->where(function ($visible) use ($actor, $employeeId, $teamIds, $identity): void {
                $visible->where('events.created_by_user_id', $actor->getKey())
                    ->orWhereExists(fn ($audience) => $audience->selectRaw('1')->from('calendar_event_audiences')
                        ->whereColumn('calendar_event_audiences.calendar_event_id', 'events.id')
                        ->where('calendar_event_audiences.employee_id', $employeeId));
                if ($teamIds !== [] || $identity?->department_id !== null || $identity?->office_id !== null) {
                    $visible->orWhereExists(fn ($audience) => $audience->selectRaw('1')->from('calendar_event_audiences')
                        ->whereColumn('calendar_event_audiences.calendar_event_id', 'events.id')
                        ->where(fn ($scope) => $scope
                            ->when($teamIds !== [], fn ($query) => $query->whereIn('calendar_event_audiences.team_id', $teamIds))
                            ->when($identity?->department_id !== null, fn ($query) => $query->orWhere('calendar_event_audiences.department_id', $identity->department_id))
                            ->when($identity?->office_id !== null, fn ($query) => $query->orWhere('calendar_event_audiences.office_id', $identity->office_id))));
                }
            });
        } elseif ($visibility === 'team') {
            $query->where('events.is_private', false)->whereExists(fn ($audience) => $audience->selectRaw('1')
                ->from('calendar_event_audiences')->whereColumn('calendar_event_audiences.calendar_event_id', 'events.id')
                ->where(function ($scope) use ($teamIds, $teamEmployeeIds): void {
                    if ($teamIds !== []) {
                        $scope->whereIn('calendar_event_audiences.team_id', $teamIds);
                    }
                    if ($teamEmployeeIds !== []) {
                        $method = $teamIds === [] ? 'whereIn' : 'orWhereIn';
                        $scope->{$method}('calendar_event_audiences.employee_id', $teamEmployeeIds);
                    }
                }));
        } else {
            $query->where(fn ($visible) => $visible->where('events.is_private', false)
                ->orWhere('events.created_by_user_id', $actor->getKey()));
        }

        return $query->orderBy('events.starts_at_utc')->orderBy('events.id')->limit(self::MAX_ITEMS_PER_SOURCE)
            ->get(['events.id', 'events.title', 'events.description', 'events.starts_at_utc', 'events.ends_at_utc',
                'events.timezone', 'events.all_day', 'events.status'])
            ->map(fn (object $event): array => $this->timedEvent('custom', (string) $event->id, $event->title,
                $event->starts_at_utc, $event->ends_at_utc, $event->timezone, (bool) $event->all_day,
                $event->status, ['description' => $event->description]))->all();
    }

    /** @return list<array<string, mixed>> */
    private function leaveEvents(?int $employeeId, array $teamEmployeeIds, string $visibility, string $from, string $to): array
    {
        $employees = match ($visibility) {
            'personal' => $employeeId === null ? [] : [$employeeId],
            'team' => $teamEmployeeIds,
            default => null,
        };
        if ($employees === []) {
            return [];
        }
        $query = DB::table('leave_applications as applications')->join('leave_types as types', 'types.id', '=', 'applications.leave_type_id')
            ->whereIn('applications.status', $visibility === 'personal' ? ['pending', 'approved', 'clarification_required'] : ['approved'])
            ->where('applications.starts_on', '<=', $to)->where('applications.ends_on', '>=', $from);
        if ($employees !== null) {
            $query->whereIn('applications.employee_id', $employees);
        }

        return $query->orderBy('applications.starts_on')->orderBy('applications.id')->limit(self::MAX_ITEMS_PER_SOURCE)
            ->get(['applications.id', 'applications.employee_id', 'applications.starts_on', 'applications.ends_on',
                'applications.status', 'types.name as leave_type_name'])
            ->map(fn (object $leave): array => [
                'id' => 'leave:'.(int) $leave->id, 'source' => 'leave', 'title' => $leave->leave_type_name.' leave',
                'starts_at_utc' => $leave->starts_on.'T00:00:00', 'ends_at_utc' => CarbonImmutable::parse($leave->ends_on)->addDay()->toDateString().'T00:00:00',
                'timezone' => null, 'all_day' => true, 'status' => $leave->status,
                'details' => ['employee_id' => (int) $leave->employee_id],
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    private function holidayEvents(?int $employeeId, array $teamEmployeeIds, string $visibility, string $from, string $to): array
    {
        if ($visibility === 'personal') {
            $officeIds = DB::table('employees')->where('id', $employeeId)->pluck('office_id')->filter()->all();
        } elseif ($visibility === 'team') {
            $officeIds = DB::table('employees')->whereIn('id', $teamEmployeeIds)->pluck('office_id')->filter()->unique()->all();
        } else {
            $officeIds = [];
        }
        $query = DB::table('holidays')->where('status', 'active')->whereBetween('holiday_date', [$from, $to]);
        if ($visibility !== 'organization') {
            $query->where(fn ($scope) => $scope->whereNull('office_id')->orWhereIn('office_id', $officeIds));
        }

        return $query->orderBy('holiday_date')->orderBy('id')->limit(self::MAX_ITEMS_PER_SOURCE)
            ->get(['id', 'name', 'holiday_date', 'holiday_type', 'office_id'])
            ->map(fn (object $holiday): array => [
                'id' => 'holiday:'.(int) $holiday->id, 'source' => 'holiday', 'title' => $holiday->name,
                'starts_at_utc' => $holiday->holiday_date.'T00:00:00',
                'ends_at_utc' => CarbonImmutable::parse($holiday->holiday_date)->addDay()->toDateString().'T00:00:00',
                'timezone' => null, 'all_day' => true, 'status' => 'scheduled',
                'details' => ['holiday_type' => $holiday->holiday_type],
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    private function taskEvents(?int $employeeId, array $teamIds, array $teamEmployeeIds, string $visibility, string $from, string $to): array
    {
        $query = DB::table('project_tasks as tasks')->join('projects', 'projects.id', '=', 'tasks.project_id')
            ->whereNotNull('tasks.due_on')->whereBetween('tasks.due_on', [$from, $to])
            ->whereNotIn('tasks.status', ['completed', 'cancelled'])->whereIn('projects.status', ['active', 'on_hold']);
        if ($visibility === 'personal') {
            $query->where(fn ($scope) => $scope->where('tasks.assigned_employee_id', $employeeId)
                ->orWhereExists(fn ($assignment) => $assignment->selectRaw('1')->from('project_task_assignments')
                    ->whereColumn('project_task_assignments.project_task_id', 'tasks.id')
                    ->where('project_task_assignments.employee_id', $employeeId)->where('project_task_assignments.status', 'active')));
        } elseif ($visibility === 'team') {
            $query->where(fn ($scope) => $scope->whereIn('tasks.assigned_team_id', $teamIds)
                ->orWhereIn('tasks.assigned_employee_id', $teamEmployeeIds)
                ->orWhereExists(fn ($assignment) => $assignment->selectRaw('1')->from('project_task_assignments')
                    ->whereColumn('project_task_assignments.project_task_id', 'tasks.id')->where('project_task_assignments.status', 'active')
                    ->where(fn ($target) => $target->whereIn('project_task_assignments.team_id', $teamIds)
                        ->orWhereIn('project_task_assignments.employee_id', $teamEmployeeIds))));
        }

        return $query->orderBy('tasks.due_on')->orderBy('tasks.id')->limit(self::MAX_ITEMS_PER_SOURCE)
            ->get(['tasks.id', 'tasks.title', 'tasks.due_on', 'tasks.priority', 'tasks.status', 'tasks.assigned_employee_id'])
            ->map(fn (object $task): array => [
                'id' => 'task:'.(int) $task->id, 'source' => 'task', 'title' => $task->title,
                'starts_at_utc' => $task->due_on.'T00:00:00', 'ends_at_utc' => CarbonImmutable::parse($task->due_on)->addDay()->toDateString().'T00:00:00',
                'timezone' => null, 'all_day' => true, 'status' => $task->status,
                'details' => ['priority' => $task->priority,
                    'employee_id' => $task->assigned_employee_id === null ? null : (int) $task->assigned_employee_id],
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    private function attendanceEvents(User $actor, ?int $employeeId, array $teamEmployeeIds, string $visibility, string $from, string $to): array
    {
        $employees = $this->scopedDataEmployeeIds($actor, $employeeId, $teamEmployeeIds, $visibility,
            'attendance.history.view.', 'all', 'department', 'team');
        if ($employees === []) {
            return [];
        }
        $query = DB::table('attendance_days')->whereIn('employee_id', $employees)->whereBetween('work_date', [$from, $to]);

        return $query->orderBy('work_date')->orderBy('id')->limit(self::MAX_ITEMS_PER_SOURCE)
            ->get(['id', 'employee_id', 'work_date', 'status'])
            ->map(fn (object $day): array => [
                'id' => 'attendance:'.(int) $day->id, 'source' => 'attendance', 'title' => 'Attendance record',
                'starts_at_utc' => $day->work_date.'T00:00:00',
                'ends_at_utc' => CarbonImmutable::parse($day->work_date)->addDay()->toDateString().'T00:00:00',
                'timezone' => null, 'all_day' => true, 'status' => $day->status,
                'details' => ['employee_id' => (int) $day->employee_id],
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    private function overtimeEvents(User $actor, ?int $employeeId, array $teamEmployeeIds, string $visibility, string $from, string $to): array
    {
        $employees = $this->scopedDataEmployeeIds($actor, $employeeId, $teamEmployeeIds, $visibility,
            'overtime.requests.review.', 'all', 'direct', 'team');
        if ($visibility === 'personal') {
            $employees = $employeeId === null ? [] : [$employeeId];
        }
        if ($employees === []) {
            return [];
        }
        $query = DB::table('overtime_requests')->whereIn('employee_id', $employees)->whereBetween('work_date', [$from, $to])
            ->whereIn('status', ['submitted', 'approved']);

        return $query->orderBy('work_date')->orderBy('id')->limit(self::MAX_ITEMS_PER_SOURCE)
            ->get(['id', 'employee_id', 'work_date', 'status', 'approved_minutes'])
            ->map(fn (object $request): array => [
                'id' => 'overtime:'.(int) $request->id, 'source' => 'overtime', 'title' => 'Overtime',
                'starts_at_utc' => $request->work_date.'T00:00:00',
                'ends_at_utc' => CarbonImmutable::parse($request->work_date)->addDay()->toDateString().'T00:00:00',
                'timezone' => null, 'all_day' => true, 'status' => $request->status,
                'details' => ['employee_id' => (int) $request->employee_id,
                    'approved_minutes' => $request->approved_minutes === null ? null : (int) $request->approved_minutes],
            ])->all();
    }

    /** @return list<int> */
    private function scopedDataEmployeeIds(User $actor, ?int $employeeId, array $teamEmployeeIds,
        string $visibility, string $permissionPrefix, string ...$scopes): array
    {
        if ($visibility === 'personal') {
            return $employeeId === null ? [] : [$employeeId];
        }
        $employeeIds = [];
        foreach ($scopes as $scope) {
            $permission = $permissionPrefix.$scope;
            if ($this->scope->hasPermission($actor, $permission)) {
                if ($scope === 'all') {
                    return DB::table('employees')->where('status', 'active')->whereNull('archived_at')->limit(5001)
                        ->pluck('id')->map(fn ($id): int => (int) $id)->all();
                }
                if ($scope === 'team') {
                    array_push($employeeIds, ...$teamEmployeeIds);

                    continue;
                }
                $employeeIds = array_merge($employeeIds, $this->scope->employees($actor, $permission,
                    [$scope === 'direct' ? 'direct_reports' : ($scope === 'department' ? 'shared_teams' : $scope)])->limit(5001)
                    ->pluck('employees.id')->map(fn ($id): int => (int) $id)->all());
            }
        }

        return array_values(array_unique($employeeIds));
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function dateRange(string $from, string $to, string $timezone): array
    {
        if (! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw ValidationException::withMessages(['timezone' => 'Choose a valid IANA timezone.']);
        }
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $from, $timezone);
        $lastDay = CarbonImmutable::createFromFormat('!Y-m-d', $to, $timezone);
        if ($start === false || $lastDay === false || $lastDay->lessThan($start)
            || $start->diffInDays($lastDay, absolute: true) + 1 > self::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages(['to' => 'Choose a valid calendar range up to 93 days.']);
        }

        return [$start->utc(), $lastDay->addDay()->utc()];
    }

    /** @param array<string, mixed> $data
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function eventRange(array $data, bool $allDay): array
    {
        $timezone = $data['timezone'];
        if (! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw ValidationException::withMessages(['timezone' => 'Choose a valid IANA timezone.']);
        }
        if ($allDay) {
            $start = CarbonImmutable::createFromFormat('!Y-m-d', $data['starts_on'], $timezone);
            $lastDay = CarbonImmutable::createFromFormat('!Y-m-d', $data['ends_on'], $timezone);
            if ($start === false || $lastDay === false || $lastDay->lessThan($start)
                || $start->diffInDays($lastDay, absolute: true) >= self::MAX_RANGE_DAYS) {
                throw ValidationException::withMessages(['ends_on' => 'The all-day event period is invalid.']);
            }

            return [$start->utc(), $lastDay->addDay()->utc()];
        }
        if (! preg_match('/(?:Z|[+-][0-9]{2}:[0-9]{2})$/', $data['starts_at'])
            || ! preg_match('/(?:Z|[+-][0-9]{2}:[0-9]{2})$/', $data['ends_at'])) {
            throw ValidationException::withMessages(['starts_at' => 'Timed events require ISO-8601 times with offsets.']);
        }
        try {
            $startInput = new \DateTimeImmutable($data['starts_at']);
            $endInput = new \DateTimeImmutable($data['ends_at']);
            $zone = new DateTimeZone($timezone);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['starts_at' => 'Event times are invalid.']);
        }
        if ($startInput->setTimezone($zone)->getOffset() !== $startInput->getOffset()
            || $endInput->setTimezone($zone)->getOffset() !== $endInput->getOffset()) {
            throw ValidationException::withMessages(['timezone' => 'The ISO-8601 offset must match the selected timezone.']);
        }
        $start = CarbonImmutable::instance($startInput)->utc();
        $end = CarbonImmutable::instance($endInput)->utc();
        if (! $end->greaterThan($start) || $end->diffInDays($start, absolute: true) > self::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages(['ends_at' => 'The event date range is invalid.']);
        }

        return [$start, $end];
    }

    /** @param array<string, mixed> $details
     * @return array<string, mixed>
     */
    private function timedEvent(string $source, string $id, string $title, mixed $startsAt, mixed $endsAt,
        string $timezone, bool $allDay, string $status, array $details): array
    {
        return ['id' => $source.':'.$id, 'source' => $source, 'title' => $title,
            'starts_at_utc' => CarbonImmutable::parse($startsAt, 'UTC')->toIso8601String(),
            'ends_at_utc' => CarbonImmutable::parse($endsAt, 'UTC')->toIso8601String(),
            'timezone' => $timezone, 'all_day' => $allDay, 'status' => $status, 'details' => $details];
    }
}
