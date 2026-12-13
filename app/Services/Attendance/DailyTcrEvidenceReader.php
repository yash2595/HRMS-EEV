<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class DailyTcrEvidenceReader
{
    public function __construct(
        private readonly AttendanceQueryService $attendance,
        private readonly AttendanceAuthorization $authorization,
        private readonly TcrAttendanceEvidenceReader $tcr,
        private readonly DailyTcrEvidenceCalculator $calculator,
    ) {}

    /** @return array<string, mixed> */
    public function forEmployeeOnWorkDate(User $actor, int $employeeId, string $workDate, CarbonImmutable $asOfUtc): array
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $workDate);
        if ($employeeId < 1 || $date === false || $date->format('Y-m-d') !== $workDate) {
            throw new InvalidArgumentException('A valid employee and local work date are required.');
        }

        return DB::transaction(function () use ($actor, $employeeId, $workDate, $asOfUtc): array {
            // The existing attendance reader enforces active workspace and employee scope.
            $authorized = $this->attendance->summary($actor, $employeeId, $workDate);
            $this->authorization->assertCanViewActivityEmployee($actor, Employee::query()->findOrFail($employeeId));
            $day = DB::table('attendance_days')->where('employee_id', $employeeId)
                ->where('work_date', $workDate)->first(['id', 'work_timezone', 'status']);
            $dayId = $day?->id;
            $sessions = $dayId === null || $day->status === 'void' ? [] : DB::table('attendance_sessions')
                ->where('attendance_day_id', $dayId)->where('employee_id', $employeeId)
                ->where('status', 'active')->orderBy('id')
                ->get(['id', 'check_in_at_utc', 'check_out_at_utc', 'check_in_punch_id', 'check_out_punch_id', 'work_mode'])
                ->map(static fn (object $row): array => (array) $row)->all();
            $sessionIds = array_column($sessions, 'id');
            $forSessions = static function (string $table, array $columns) use ($dayId, $employeeId, $sessionIds): array {
                if ($dayId === null || $sessionIds === []) {
                    return [];
                }

                return DB::table($table)->where('attendance_day_id', $dayId)
                    ->where('employee_id', $employeeId)->whereIn('attendance_session_id', $sessionIds)
                    ->orderBy('id')->get($columns)
                    ->map(static fn (object $row): array => (array) $row)->all();
            };
            $breaks = $forSessions('attendance_break_sessions', [
                'id', 'attendance_session_id', 'started_at_utc', 'ended_at_utc', 'status',
            ]);
            $breaks = array_values(array_filter($breaks, static fn (array $row): bool => $row['status'] !== 'void'));
            $modes = $forSessions('attendance_work_mode_intervals', [
                'id', 'attendance_session_id', 'mode', 'started_at_utc', 'ended_at_utc',
            ]);
            $desktop = $forSessions('desktop_activity_intervals', [
                'id', 'attendance_session_id', 'activity_state', 'connectivity_state', 'client_end_reason', 'reclassified_from_active', 'started_at_utc', 'ended_at_utc',
            ]);
            $desktopIds = array_column($desktop, 'id');
            $latestPolicy = $desktopIds === [] ? collect() : DB::table('attendance_policy_decisions')
                ->whereIn('desktop_activity_interval_id', $desktopIds)
                ->orderByDesc('evaluated_at_utc')->orderByDesc('id')
                ->get(['desktop_activity_interval_id', 'countable'])
                ->unique('desktop_activity_interval_id')->keyBy('desktop_activity_interval_id');
            $desktop = array_map(static function (array $row) use ($latestPolicy): array {
                $decision = $latestPolicy->get($row['id']);
                $row['policy_countable'] = $decision !== null && (bool) $decision->countable;

                return $row;
            }, $desktop);
            $summaries = $forSessions('attendance_session_work_summaries', [
                'id', 'attendance_session_id', 'status', 'completed_work', 'pending_work',
                'progress_outcome', 'challenges', 'remarks', 'regular_minutes', 'after_hours_minutes',
            ]);
            $dailySummary = $dayId === null ? null : DB::table('attendance_work_summaries')
                ->where('attendance_day_id', $dayId)->where('employee_id', $employeeId)
                ->first(['id', 'status', 'regular_work_summary', 'after_hours_work_summary',
                    'regular_minutes', 'after_hours_minutes', 'remarks']);
            $duty = DB::table('official_duty_requests as requests')
                ->join('official_duty_intervals as intervals', 'intervals.official_duty_request_id', '=', 'requests.id')
                ->where('requests.employee_id', $employeeId)->where('intervals.employee_id', $employeeId)
                ->where('requests.duty_date', $workDate)->whereIn('requests.status', ['approved', 'revoked'])
                ->orderBy('intervals.id')->get([
                    'intervals.id', 'requests.id as request_id', 'intervals.starts_at_utc',
                    'intervals.ends_at_utc', 'intervals.work_description', 'requests.status', 'requests.decided_at_utc',
                ])->map(static function (object $row): array {
                    $interval = (array) $row;
                    if ($row->status === 'revoked' && $row->decided_at_utc !== null
                        && $row->decided_at_utc < $row->ends_at_utc) {
                        $interval['ends_at_utc'] = $row->decided_at_utc;
                    }

                    return $interval;
                })->all();
            $dutyRequestIds = array_values(array_unique(array_map('intval', array_column($duty, 'request_id'))));
            $taskIntervals = DB::table('employee_task_time_intervals')
                ->where('employee_id', $employeeId)
                ->where(function ($query) use ($dayId, $dutyRequestIds): void {
                    if ($dayId === null && $dutyRequestIds === []) {
                        $query->whereRaw('1 = 0');

                        return;
                    }
                    if ($dayId !== null) {
                        $query->where('attendance_day_id', $dayId);
                    }
                    if ($dutyRequestIds !== []) {
                        $method = $dayId === null ? 'whereIn' : 'orWhereIn';
                        $query->{$method}('official_duty_request_id', $dutyRequestIds);
                    }
                })
                ->orderBy('started_at_utc')->orderBy('id')
                ->get(['id', 'project_id', 'project_task_id', 'started_at_utc', 'ended_at_utc', 'source', 'end_reason'])
                ->map(static fn (object $row): array => (array) $row)->all();
            $overtime = DB::table('overtime_requests')->where('employee_id', $employeeId)
                ->where('work_date', $workDate)->orderBy('id')
                ->get(['id', 'status', 'requested_minutes', 'approved_minutes'])
                ->map(static fn (object $row): array => (array) $row)->all();
            $exceptions = $dayId === null ? [] : DB::table('attendance_exceptions')
                ->where('attendance_day_id', $dayId)->where('employee_id', $employeeId)
                ->where('status', 'open')->orderBy('id')->get(['id', 'exception_code'])
                ->map(static fn (object $row): array => (array) $row)->all();
            $corrections = $dayId === null ? [] : DB::table('attendance_correction_requests')
                ->where('attendance_day_id', $dayId)->where('employee_id', $employeeId)
                ->orderBy('id')->get(['id', 'status'])
                ->map(static fn (object $row): array => (array) $row)->all();
            $schedule = $authorized['schedule'] ?? null;
            $timezone = new DateTimeZone($day?->work_timezone ?? $authorized['work_timezone']);
            $localStart = CarbonImmutable::parse($workDate, $timezone)->startOfDay();
            $rangeStarts = [$localStart->utc()->format('Y-m-d H:i:s.u')];
            $rangeEnds = [$localStart->addDay()->utc()->format('Y-m-d H:i:s.u')];
            foreach ($sessions as $session) {
                $rangeStarts[] = CarbonImmutable::parse($session['check_in_at_utc'], 'UTC')->utc()->format('Y-m-d H:i:s.u');
                $rangeEnds[] = $session['check_out_at_utc'] === null
                    ? $asOfUtc->utc()->format('Y-m-d H:i:s.u')
                    : CarbonImmutable::parse($session['check_out_at_utc'], 'UTC')->utc()->format('Y-m-d H:i:s.u');
            }
            if (($schedule['start_at_utc'] ?? null) !== null) {
                $rangeStarts[] = CarbonImmutable::parse($schedule['start_at_utc'])->utc()->format('Y-m-d H:i:s.u');
            }
            if (($schedule['end_at_utc'] ?? null) !== null) {
                $rangeEnds[] = CarbonImmutable::parse($schedule['end_at_utc'])->utc()->format('Y-m-d H:i:s.u');
            }
            $rangeStart = min($rangeStarts);
            $rangeEnd = max($rangeEnds);
            $punches = DB::table('biometric_attendance_punches')->where('employee_id', $employeeId)
                ->where('occurred_at_utc', '>=', $rangeStart)->where('occurred_at_utc', '<', $rangeEnd)
                ->orderBy('id')->get(['id', 'occurred_at_utc', 'classification'])
                ->map(static fn (object $row): array => (array) $row)->all();
            $wfh = DB::table('employee_wfh_requests')->where('employee_id', $employeeId)
                ->whereIn('status', ['approved', 'revoked'])
                ->where('starts_at_utc', '<', $rangeEnd)->where('ends_at_utc', '>', $rangeStart)
                ->orderBy('id')->get(['id', 'status', 'starts_at_utc', 'ends_at_utc', 'revoked_at_utc'])
                ->map(static fn (object $row): array => (array) $row)->all();
            $localDayEnd = $localStart->addDay()->utc();
            $meetingEvidence = DB::table('meeting_participants as participants')
                ->join('meetings', 'meetings.id', '=', 'participants.meeting_id')
                ->join('calendar_events as events', 'events.id', '=', 'meetings.calendar_event_id')
                ->where('participants.employee_id', $employeeId)
                ->where('participants.response_status', 'attended')
                ->where('events.event_type', 'meeting')
                ->where('events.starts_at_utc', '<', $localDayEnd)
                ->where('events.ends_at_utc', '>', $localStart->utc())
                ->orderBy('events.starts_at_utc')->orderBy('meetings.id')
                ->get(['participants.id as participant_id', 'meetings.id as meeting_id', 'meetings.meeting_type',
                    'participants.participant_role', 'participants.response_status', 'events.status as event_status',
                    'events.starts_at_utc', 'events.ends_at_utc'])
                ->map(static function (object $row): array {
                    return [
                        'participant_id' => (int) $row->participant_id,
                        'meeting_id' => (int) $row->meeting_id,
                        'meeting_type' => $row->meeting_type,
                        'participant_role' => $row->participant_role,
                        'response_status' => $row->response_status,
                        'event_status' => $row->event_status,
                        'scheduled_start_at_utc' => $row->starts_at_utc,
                        'scheduled_end_at_utc' => $row->ends_at_utc,
                        'recorded_duration_seconds' => null,
                        'counted_as_work' => false,
                    ];
                })->all();

            $result = $this->calculator->calculate([
                'employee_id' => $employeeId,
                'work_date' => $workDate,
                'work_timezone' => $timezone->getName(),
                'attendance_day_id' => $dayId,
                'attendance_day_status' => $day?->status,
                'schedule_start_at_utc' => $schedule['start_at_utc'] ?? null,
                'schedule_end_at_utc' => $schedule['end_at_utc'] ?? null,
                'idle_threshold_seconds' => (int) config('desktop.idle_threshold_seconds', 300),
                'sessions' => $sessions,
                'breaks' => $breaks,
                'modes' => $modes,
                'desktop' => $desktop,
                'official_duty' => $duty,
                'task_time_intervals' => $taskIntervals,
                'session_summaries' => $summaries,
                'daily_summary' => $dailySummary === null ? null : (array) $dailySummary,
                'overtime' => $overtime,
                'exceptions' => $exceptions,
                'corrections' => $corrections,
                'meeting_evidence' => $meetingEvidence,
                'biometric_punches' => $punches,
                'wfh_requests' => $wfh,
                'tcr' => $this->tcr->forEmployeeOnWorkDate($employeeId, $workDate),
            ], $asOfUtc);
            $result['meeting_evidence'] = $meetingEvidence;

            return $result;
        }, 1);
    }
}
