<?php

namespace App\Services\Calendar;

use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class MeetingManagementService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly OrganizationAudit $audit,
        private readonly NotificationPublisher $notifications,
    ) {}

    /** @return array<string, mixed> */
    public function create(User $actor, array $data): array
    {
        $this->requireActiveActor($actor);
        $all = $this->scope->hasPermission($actor, 'meetings.manage.all');
        abort_unless($all || $this->scope->hasPermission($actor, 'meetings.manage.team'), 403);
        [$startsAt, $endsAt] = $this->utcRange($data['starts_at'], $data['ends_at'], $data['timezone']);
        $employees = $this->eligibleParticipants($actor, $data['participants'], $startsAt, $all, $data['team_id'] ?? null);
        $this->validateLocation($data['location'] ?? null);
        $organizerEmployeeId = $this->scope->activeEmployeeId($actor);

        return DB::transaction(function () use ($actor, $data, $startsAt, $endsAt, $employees, $organizerEmployeeId): array {
            if ($organizerEmployeeId !== null) {
                Employee::query()->whereKey($organizerEmployeeId)->active()->lockForUpdate()->firstOrFail();
            }
            $conflicts = $this->conflicts(array_keys($employees), $startsAt, $endsAt);
            $now = CarbonImmutable::now('UTC');
            $eventId = DB::table('calendar_events')->insertGetId([
                'created_by_user_id' => $actor->getKey(), 'event_type' => 'meeting', 'title' => $data['subject'],
                'description' => $data['description'] ?? null, 'starts_at_utc' => $startsAt,
                'ends_at_utc' => $endsAt, 'timezone' => $data['timezone'], 'all_day' => false,
                'is_private' => $data['is_private'] ?? true, 'status' => 'scheduled',
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $meetingId = DB::table('meetings')->insertGetId([
                'calendar_event_id' => $eventId, 'organizer_user_id' => $actor->getKey(),
                'meeting_type' => $data['meeting_type'] ?? 'other', 'agenda' => $data['agenda'] ?? null,
                'location' => $data['location'] ?? null, 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($employees as $employeeId => $participant) {
                DB::table('meeting_participants')->insert([
                    'meeting_id' => $meetingId, 'employee_id' => $employeeId,
                    'participant_role' => $participant['role'] ?? 'required', 'response_status' => 'invited',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('calendar_event_audiences')->insert([
                    'calendar_event_id' => $eventId, 'employee_id' => $employeeId, 'created_at' => $now,
                ]);
            }
            foreach ($data['participants'] as $participant) {
                if (isset($participant['external_name'])) {
                    DB::table('meeting_participants')->insert([
                        'meeting_id' => $meetingId, 'external_name' => $participant['external_name'],
                        'external_email' => $participant['external_email'] ?? null,
                        'participant_role' => $participant['role'] ?? 'required', 'response_status' => 'invited',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
            if (isset($data['team_id'])) {
                DB::table('calendar_event_audiences')->insert([
                    'calendar_event_id' => $eventId, 'team_id' => (int) $data['team_id'], 'created_at' => $now,
                ]);
            }
            $this->audit->record($actor, 'meeting.created', 'calendar_event', $eventId, null, [
                'meeting_id' => $meetingId, 'participant_count' => count($data['participants']),
                'starts_at_utc' => $startsAt->toIso8601String(), 'ends_at_utc' => $endsAt->toIso8601String(),
                'private' => (bool) ($data['is_private'] ?? true),
            ]);
            $this->notifyParticipants($eventId, array_keys($employees), 'Meeting invitation', 'A meeting invitation is available in your calendar.');

            return ['meeting' => $this->detail($actor, $eventId), 'conflict_warnings' => $conflicts,
                'reminders' => ['configured' => false, 'reason' => 'No per-meeting reminder fields exist in the approved schema.']];
        }, 3);
    }

    /** @return array<string, mixed> */
    public function update(User $actor, int $eventId, array $data): array
    {
        $this->requireActiveActor($actor);
        [$startsAt, $endsAt] = $this->utcRange($data['starts_at'], $data['ends_at'], $data['timezone']);
        $this->validateLocation($data['location'] ?? null);

        return DB::transaction(function () use ($actor, $eventId, $data, $startsAt, $endsAt): array {
            $event = DB::table('calendar_events')->where('id', $eventId)->where('event_type', 'meeting')
                ->lockForUpdate()->first();
            abort_if($event === null, 404);
            $meeting = DB::table('meetings')->where('calendar_event_id', $eventId)->lockForUpdate()->first();
            abort_if($meeting === null, 404);
            $this->authorizeManage($actor, $meeting, $eventId);
            if ($event->status !== 'scheduled') {
                throw new ConflictHttpException('Only a scheduled meeting can be changed.');
            }

            $oldEmployeeIds = DB::table('meeting_participants')->where('meeting_id', $meeting->id)
                ->whereNotNull('employee_id')->pluck('employee_id')->map(fn ($id): int => (int) $id)->all();
            $oldParticipants = DB::table('meeting_participants')->where('meeting_id', $meeting->id)->get();
            $oldEmployees = $oldParticipants->whereNotNull('employee_id')->keyBy('employee_id');
            $oldExternal = $oldParticipants->whereNull('employee_id')->keyBy(fn (object $participant): string => strtolower((string) ($participant->external_email ?? $participant->external_name)));
            $all = $this->scope->hasPermission($actor, 'meetings.manage.all');
            $employees = $this->eligibleParticipants($actor, $data['participants'], $startsAt, $all, $data['team_id'] ?? null);
            $conflicts = $this->conflicts(array_keys($employees), $startsAt, $endsAt, $eventId);
            $now = CarbonImmutable::now('UTC');
            DB::table('calendar_events')->where('id', $eventId)->update([
                'title' => $data['subject'], 'description' => $data['description'] ?? null,
                'starts_at_utc' => $startsAt, 'ends_at_utc' => $endsAt, 'timezone' => $data['timezone'],
                'is_private' => $data['is_private'] ?? true, 'updated_at' => $now,
            ]);
            DB::table('meetings')->where('id', $meeting->id)->update([
                'meeting_type' => $data['meeting_type'] ?? $meeting->meeting_type,
                'agenda' => $data['agenda'] ?? null, 'location' => $data['location'] ?? null, 'updated_at' => $now,
            ]);
            DB::table('meeting_participants')->where('meeting_id', $meeting->id)->delete();
            DB::table('calendar_event_audiences')->where('calendar_event_id', $eventId)->delete();
            foreach ($employees as $employeeId => $participant) {
                $previous = $oldEmployees->get($employeeId);
                DB::table('meeting_participants')->insert([
                    'meeting_id' => $meeting->id, 'employee_id' => $employeeId,
                    'participant_role' => $participant['role'] ?? 'required', 'response_status' => $previous?->response_status ?? 'invited',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('calendar_event_audiences')->insert([
                    'calendar_event_id' => $eventId, 'employee_id' => $employeeId, 'created_at' => $now,
                ]);
            }
            foreach ($data['participants'] as $participant) {
                if (isset($participant['external_name'])) {
                    $externalKey = strtolower((string) ($participant['external_email'] ?? $participant['external_name']));
                    $previous = $oldExternal->get($externalKey);
                    DB::table('meeting_participants')->insert([
                        'meeting_id' => $meeting->id, 'external_name' => $participant['external_name'],
                        'external_email' => $participant['external_email'] ?? null,
                        'participant_role' => $participant['role'] ?? 'required', 'response_status' => $previous?->response_status ?? 'invited',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
            if (isset($data['team_id'])) {
                DB::table('calendar_event_audiences')->insert([
                    'calendar_event_id' => $eventId, 'team_id' => (int) $data['team_id'], 'created_at' => $now,
                ]);
            }
            $this->audit->record($actor, 'meeting.updated', 'calendar_event', $eventId,
                ['participant_employee_ids' => $oldEmployeeIds], [
                    'participant_employee_ids' => array_keys($employees), 'starts_at_utc' => $startsAt->toIso8601String(),
                    'ends_at_utc' => $endsAt->toIso8601String(),
                ]);
            $this->notifyParticipants($eventId, array_values(array_unique([...$oldEmployeeIds, ...array_keys($employees)])),
                'Meeting updated', 'A meeting you are connected to has changed.');

            return ['meeting' => $this->detail($actor, $eventId), 'conflict_warnings' => $conflicts];
        }, 3);
    }

    /** @return array<string, mixed> */
    public function cancel(User $actor, int $eventId, string $reason): array
    {
        $this->requireActiveActor($actor);

        return DB::transaction(function () use ($actor, $eventId, $reason): array {
            $event = DB::table('calendar_events')->where('id', $eventId)->where('event_type', 'meeting')
                ->lockForUpdate()->first();
            abort_if($event === null, 404);
            $meeting = DB::table('meetings')->where('calendar_event_id', $eventId)->first();
            abort_if($meeting === null, 404);
            $this->authorizeManage($actor, $meeting, $eventId);
            if ($event->status !== 'scheduled') {
                throw new ConflictHttpException('This meeting has already been cancelled or completed.');
            }
            $participants = DB::table('meeting_participants')->where('meeting_id', $meeting->id)
                ->whereNotNull('employee_id')->pluck('employee_id')->map(fn ($id): int => (int) $id)->all();
            DB::table('calendar_events')->where('id', $eventId)->update([
                'status' => 'cancelled', 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'meeting.cancelled', 'calendar_event', $eventId,
                ['status' => 'scheduled'], ['status' => 'cancelled', 'reason' => $reason]);
            $this->notifyParticipants($eventId, $participants, 'Meeting cancelled', 'A meeting in your calendar was cancelled.');

            return $this->detail($actor, $eventId);
        }, 3);
    }

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    public function index(User $actor, string $from, string $to, int $perPage): array
    {
        $employeeId = $this->scope->activeEmployeeId($actor);
        $teamIds = $employeeId === null ? [] : DB::table('team_members')
            ->where('employee_id', $employeeId)->where('status', 'active')->where('effective_from', '<=', now('UTC'))
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', now('UTC')))
            ->pluck('team_id')->map(fn ($id): int => (int) $id)->all();
        $canManageAll = $this->scope->hasPermission($actor, 'meetings.manage.all');
        $canViewTeam = $this->scope->hasPermission($actor, 'calendar.view.team');
        $query = DB::table('calendar_events as events')->join('meetings', 'meetings.calendar_event_id', '=', 'events.id')
            ->where('events.event_type', 'meeting')->where('events.starts_at_utc', '<', $to)
            ->where('events.ends_at_utc', '>', $from)->whereIn('events.status', ['scheduled', 'completed']);
        $query->where(function ($visible) use ($actor, $employeeId, $teamIds, $canManageAll, $canViewTeam): void {
            if ($canManageAll) {
                $visible->whereRaw('1 = 1');

                return;
            }
            $visible->where('meetings.organizer_user_id', $actor->getKey());
            if ($employeeId !== null) {
                $visible->orWhereExists(fn ($participant) => $participant->selectRaw('1')->from('meeting_participants')
                    ->whereColumn('meeting_participants.meeting_id', 'meetings.id')->where('meeting_participants.employee_id', $employeeId));
                if ($canViewTeam && $teamIds !== []) {
                    $visible->orWhere(fn ($teamVisible) => $teamVisible->where('events.is_private', false)
                        ->whereExists(fn ($audience) => $audience->selectRaw('1')->from('calendar_event_audiences')
                            ->whereColumn('calendar_event_audiences.calendar_event_id', 'events.id')
                            ->whereIn('calendar_event_audiences.team_id', $teamIds)));
                }
            }
        });
        if (! $canManageAll) {
            abort_unless($this->scope->hasPermission($actor, 'meetings.view.own'), 403);
        }
        $page = $query->orderBy('events.starts_at_utc')->orderBy('events.id')->paginate($perPage, [
            'events.id', 'events.title', 'events.description', 'events.starts_at_utc', 'events.ends_at_utc',
            'events.timezone', 'events.is_private', 'events.status', 'meetings.meeting_type', 'meetings.organizer_user_id',
            'meetings.id as meeting_id', 'meetings.agenda', 'meetings.location',
        ]);

        return ['data' => collect($page->items())->map(fn (object $row): array => $this->present($actor, $row))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]];
    }

    /** @return array<string, mixed> */
    public function detail(User $actor, int $eventId): array
    {
        $row = DB::table('calendar_events as events')->join('meetings', 'meetings.calendar_event_id', '=', 'events.id')
            ->where('events.id', $eventId)->where('events.event_type', 'meeting')->first([
                'events.id', 'events.title', 'events.description', 'events.starts_at_utc', 'events.ends_at_utc',
                'events.timezone', 'events.is_private', 'events.status', 'meetings.id as meeting_id',
                'meetings.meeting_type', 'meetings.organizer_user_id', 'meetings.agenda', 'meetings.location',
            ]);
        abort_if($row === null, 404);
        $this->authorizeView($actor, $row);
        $data = $this->present($actor, $row);
        $data['meeting_id'] = (int) $row->meeting_id;
        $data['participants'] = DB::table('meeting_participants')->where('meeting_id', $row->meeting_id)
            ->orderBy('id')->get(['employee_id', 'external_name', 'participant_role', 'response_status'])
            ->map(fn (object $participant): array => [
                'employee_id' => $participant->employee_id === null ? null : (int) $participant->employee_id,
                'external_name' => $participant->external_name, 'participant_role' => $participant->participant_role,
                'response_status' => $participant->response_status,
            ])->all();
        $data['history'] = DB::table('audit_logs')->where('entity_type', 'calendar_event')->where('entity_id', $eventId)
            ->where('action', 'like', 'meeting.%')->orderBy('occurred_at_utc')->limit(50)
            ->get(['action', 'before_state', 'after_state', 'occurred_at_utc'])->all();

        return $data;
    }

    /** @param list<array<string, mixed>> $participants
     * @return array<int, array<string, mixed>>
     */
    private function eligibleParticipants(User $actor, array $participants, CarbonImmutable $startsAt, bool $all, ?int $teamId): array
    {
        if ($teamId !== null) {
            $team = DB::table('teams')->where('id', $teamId)->where('status', 'active')->whereNull('deleted_at')->first();
            abort_if($team === null, 404);
            if (! $all) {
                $actorEmployeeId = $this->scope->activeEmployeeId($actor);
                abort_unless($actorEmployeeId !== null && DB::table('team_members')->where('team_id', $teamId)
                    ->where('employee_id', $actorEmployeeId)->where('status', 'active')->where('effective_from', '<=', $startsAt)
                    ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $startsAt))->exists(), 403);
            }
        }
        $result = [];
        foreach ($participants as $participant) {
            if (! isset($participant['employee_id'])) {
                continue;
            }
            $employeeId = (int) $participant['employee_id'];
            $employee = Employee::query()->whereKey($employeeId)->active()->whereNull('employment_ended_at')
                ->whereHas('user', fn ($query) => $query->where('account_status', 'active')->whereNull('deleted_at'))->first();
            if ($employee === null) {
                throw ValidationException::withMessages(['participants' => 'Every internal participant must be an active employee with an eligible account.']);
            }
            if (! $all) {
                abort_unless($this->scope->containsEmployee($actor, 'meetings.manage.team', $employeeId,
                    ['direct_reports', 'shared_teams']), 403);
            }
            if ($teamId !== null && ! DB::table('team_members')->where('team_id', $teamId)->where('employee_id', $employeeId)
                ->where('status', 'active')->where('effective_from', '<=', $startsAt)
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $startsAt))->exists()) {
                throw ValidationException::withMessages(['participants' => 'A participant is not assigned to the selected team for the meeting date.']);
            }
            if (isset($result[$employeeId])) {
                throw ValidationException::withMessages(['participants' => 'A participant can only be listed once.']);
            }
            $result[$employeeId] = ['role' => $participant['role'] ?? 'required'];
        }
        if (count($result) + count(array_filter($participants, fn ($participant): bool => isset($participant['external_name']))) === 0) {
            throw ValidationException::withMessages(['participants' => 'Add at least one participant.']);
        }

        return $result;
    }

    /** @param list<int> $employeeIds
     * @return list<array<string, int>>
     */
    private function conflicts(array $employeeIds, CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?int $exceptEventId = null): array
    {
        if ($employeeIds === []) {
            return [];
        }
        $rows = DB::table('meeting_participants as participants')->join('meetings', 'meetings.id', '=', 'participants.meeting_id')
            ->join('calendar_events as events', 'events.id', '=', 'meetings.calendar_event_id')
            ->whereIn('participants.employee_id', $employeeIds)->where('events.event_type', 'meeting')
            ->where('events.status', 'scheduled')->where('events.starts_at_utc', '<', $endsAt)->where('events.ends_at_utc', '>', $startsAt)
            ->when($exceptEventId !== null, fn ($query) => $query->where('events.id', '<>', $exceptEventId))
            ->orderBy('participants.employee_id')->orderBy('events.starts_at_utc')->limit(50)
            ->get(['participants.employee_id', 'events.id as conflicting_event_id']);

        return $rows->map(fn (object $row): array => ['employee_id' => (int) $row->employee_id,
            'conflicting_event_id' => (int) $row->conflicting_event_id])->all();
    }

    private function authorizeManage(User $actor, object $meeting, int $eventId): void
    {
        if ((int) $meeting->organizer_user_id === (int) $actor->getKey()
            || $this->scope->hasPermission($actor, 'meetings.manage.all')) {
            return;
        }
        abort_unless($this->scope->hasPermission($actor, 'meetings.manage.team'), 403);
        $event = DB::table('calendar_event_audiences')->where('calendar_event_id', $eventId)->whereNotNull('team_id')->first();
        abort_unless($event !== null && $this->eligibleTeamManager($actor, (int) $event->team_id), 403);
    }

    private function eligibleTeamManager(User $actor, int $teamId): bool
    {
        $employeeId = $this->scope->activeEmployeeId($actor);

        return $employeeId !== null && DB::table('team_members')->where('team_id', $teamId)->where('employee_id', $employeeId)
            ->where('status', 'active')->where('effective_from', '<=', now('UTC'))
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', now('UTC')))->exists();
    }

    private function authorizeView(User $actor, object $event): void
    {
        if ($this->scope->hasPermission($actor, 'meetings.manage.all') || (int) $event->organizer_user_id === (int) $actor->getKey()) {
            return;
        }
        $employeeId = $this->scope->activeEmployeeId($actor);
        if ($employeeId === null || ! DB::table('meeting_participants')->where('meeting_id', $event->meeting_id)
            ->where('employee_id', $employeeId)->exists()) {
            if ($employeeId === null || (bool) $event->is_private
                || ! $this->scope->hasPermission($actor, 'calendar.view.team')) {
                abort(404);
            }
            $teamIds = DB::table('team_members')->where('employee_id', $employeeId)->where('status', 'active')
                ->where('effective_from', '<=', now('UTC'))
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', now('UTC')))
                ->pluck('team_id');
            abort_unless($teamIds->isNotEmpty() && DB::table('calendar_event_audiences')->where('calendar_event_id', $event->id)
                ->whereIn('team_id', $teamIds)->exists(), 404);
        }
    }

    private function notifyParticipants(int $eventId, array $employeeIds, string $title, string $body): void
    {
        foreach (array_unique($employeeIds) as $employeeId) {
            $userId = Employee::query()->whereKey($employeeId)->value('user_id');
            if ($userId !== null) {
                $this->notifications->publish((int) $userId, 'meeting.invitation', 'meeting', 'calendar_event',
                    $eventId, $title, $body, 'meeting:'.$eventId.':'.$title, 'meetings.view.own');
            }
        }
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function utcRange(string $startsAt, string $endsAt, string $timezone): array
    {
        if (! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            || ! preg_match('/(?:Z|[+-][0-9]{2}:[0-9]{2})$/', $startsAt)
            || ! preg_match('/(?:Z|[+-][0-9]{2}:[0-9]{2})$/', $endsAt)) {
            throw ValidationException::withMessages(['timezone' => 'Use an IANA timezone and ISO-8601 times with an explicit offset.']);
        }
        try {
            $startInput = new DateTimeImmutable($startsAt);
            $endInput = new DateTimeImmutable($endsAt);
            $zone = new DateTimeZone($timezone);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['starts_at' => 'Meeting times are invalid.']);
        }
        if ($startInput->setTimezone($zone)->getOffset() !== $startInput->getOffset()
            || $endInput->setTimezone($zone)->getOffset() !== $endInput->getOffset()) {
            throw ValidationException::withMessages(['timezone' => 'The ISO-8601 offsets must match the selected timezone on each date.']);
        }
        $start = CarbonImmutable::instance($startInput)->utc();
        $end = CarbonImmutable::instance($endInput)->utc();
        if (! $end->greaterThan($start) || $end->diffInMinutes($start, absolute: true) > 1440) {
            throw ValidationException::withMessages(['ends_at' => 'The meeting must end after it starts and cannot exceed 24 hours.']);
        }

        return [$start, $end];
    }

    private function validateLocation(?string $location): void
    {
        if ($location !== null && parse_url($location, PHP_URL_SCHEME) !== null
            && strtolower((string) parse_url($location, PHP_URL_SCHEME)) !== 'https') {
            throw ValidationException::withMessages(['location' => 'Meeting links must use HTTPS.']);
        }
    }

    /** @return array<string, mixed> */
    private function present(User $actor, object $event): array
    {
        $this->authorizeView($actor, $event);
        $private = (bool) $event->is_private;

        return [
            'id' => (int) $event->id, 'subject' => $event->title,
            'description' => $event->description,
            'agenda' => $event->agenda,
            'start_at_utc' => CarbonImmutable::parse($event->starts_at_utc, 'UTC')->toIso8601String(),
            'end_at_utc' => CarbonImmutable::parse($event->ends_at_utc, 'UTC')->toIso8601String(),
            'timezone' => $event->timezone, 'private' => $private, 'status' => $event->status,
            'meeting_type' => $event->meeting_type, 'organizer_user_id' => (int) $event->organizer_user_id,
            'location' => $event->location,
        ];
    }

    private function requireActiveActor(User $actor): void
    {
        abort_unless($actor->canCompleteAuthentication(), 403);
    }
}
