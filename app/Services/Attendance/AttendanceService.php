<?php

namespace App\Services\Attendance;

use App\Support\RequestMemo;

use App\Models\AttendanceBreakSession;
use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\User;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Employees\EmployeeOfficeAssignmentResolver;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\OrganizationAudit;
use App\Services\Employees\PolicySettings;
use App\Services\Projects\EmployeeTaskTimeTrackingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AttendanceService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $authorization,
        private readonly AttendanceScheduleContextResolver $scheduleContext,
        private readonly AttendanceLocationVerifier $locations,
        private readonly OrganizationAudit $audit,
        private readonly WorkModeService $workModes,
        private readonly AttendanceWorkSummaryService $workSummaries,
        private readonly EmployeeOfficeAssignmentResolver $officeAssignments,
        private readonly TcrDraftService $tcrDrafts,
    ) {}

    /**
     * Validate the mandatory task-wise logout summary.
     *
     * @param mixed $summary
     * @return list<array{project_id: int|null, project_task_id: int|null, work_task_id: int|null, minutes: int, work_done: string}>
     */
    private function validateLogoutWorkSummary(mixed $summary, AttendanceSession $session, CarbonImmutable $now): array
    {
        if (! is_array($summary) || $summary === []) {
            throw ValidationException::withMessages(['work_summary' => 'Add a task-wise summary of today\'s work before clocking out. Every entry needs the task, the minutes spent, and what you did.']);
        }
        if (count($summary) > 50) {
            throw ValidationException::withMessages(['work_summary' => 'A clock-out summary can have at most 50 entries.']);
        }

        $checkInAt = CarbonImmutable::parse($session->check_in_at_utc, 'UTC');
        $elapsedSeconds = max(0, $now->getTimestamp() - $checkInAt->getTimestamp());
        // C8: the cap is NET of breaks (ended breaks plus an open break
        // up to now, unioned and clipped to the session), matching the
        // TCR tracked-minutes cross-check — break time cannot be claimed
        // as work and then flagged as a mismatch.
        $breakSeconds = 0;
        if (RequestMemo::hasTable('attendance_break_sessions')) {
            $breakIntervals = [];
            foreach (DB::table('attendance_break_sessions')
                ->where('attendance_session_id', $session->getKey())
                ->whereIn('status', ['active', 'ended'])
                ->get(['started_at_utc', 'ended_at_utc']) as $break) {
                $breakStart = max($checkInAt->getTimestamp(),
                    CarbonImmutable::parse($break->started_at_utc, 'UTC')->getTimestamp());
                $breakEnd = min($now->getTimestamp(), $break->ended_at_utc === null
                    ? $now->getTimestamp()
                    : CarbonImmutable::parse($break->ended_at_utc, 'UTC')->getTimestamp());
                if ($breakEnd > $breakStart) {
                    $breakIntervals[] = [$breakStart, $breakEnd];
                }
            }
            usort($breakIntervals, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
            $mergedEnd = null;
            foreach ($breakIntervals as [$breakStart, $breakEnd]) {
                if ($mergedEnd === null || $breakStart > $mergedEnd) {
                    $breakSeconds += $breakEnd - $breakStart;
                    $mergedEnd = $breakEnd;
                } elseif ($breakEnd > $mergedEnd) {
                    $breakSeconds += $breakEnd - $mergedEnd;
                    $mergedEnd = $breakEnd;
                }
            }
        }
        $netSeconds = max(0, $elapsedSeconds - $breakSeconds);
        // Whole minutes, rounded up: a session a few seconds old can still
        // carry a 1-minute entry; anything longer is capped at net time.
        $allowedMinutes = max(1, (int) ceil($netSeconds / 60));

        $normalized = [];
        $total = 0;
        foreach (array_values($summary) as $index => $raw) {
            if (! is_array($raw)) {
                throw ValidationException::withMessages(["work_summary.$index" => 'Each work summary entry must list a task, minutes and the work done.']);
            }
            $minutes = $raw['minutes'] ?? null;
            if (! is_int($minutes) && ! (is_string($minutes) && ctype_digit((string) $minutes))) {
                throw ValidationException::withMessages(["work_summary.$index.minutes" => 'Minutes must be a whole number.']);
            }
            $minutes = (int) $minutes;
            if ($minutes < 1 || $minutes > 1440) {
                throw ValidationException::withMessages(["work_summary.$index.minutes" => 'Entry minutes must be between 1 and 1440.']);
            }
            $workDone = is_string($raw['work_done'] ?? null) ? trim((string) $raw['work_done']) : '';
            if (mb_strlen($workDone) < 3) {
                throw ValidationException::withMessages(["work_summary.$index.work_done" => 'Describe the work done (at least 3 characters).']);
            }
            if (mb_strlen($workDone) > 2000) {
                throw ValidationException::withMessages(["work_summary.$index.work_done" => 'The work description is too long (max 2000 characters).']);
            }
            $taskId = isset($raw['project_task_id']) && $raw['project_task_id'] !== '' && $raw['project_task_id'] !== null
                ? (int) $raw['project_task_id'] : null;
            $projectId = isset($raw['project_id']) && $raw['project_id'] !== '' && $raw['project_id'] !== null
                ? (int) $raw['project_id'] : null;
            if ($taskId !== null && $taskId < 1) {
                throw ValidationException::withMessages(["work_summary.$index.project_task_id" => 'Choose an existing task.']);
            }
            if ($projectId !== null && $projectId < 1) {
                throw ValidationException::withMessages(["work_summary.$index.project_id" => 'Choose an existing project.']);
            }
            if ($taskId !== null && $projectId === null) {
                $projectId = DB::table('project_tasks')->where('id', $taskId)->value('project_id');
                if ($projectId === null) {
                    throw ValidationException::withMessages(["work_summary.$index.project_task_id" => 'Choose an existing task.']);
                }
                $projectId = (int) $projectId;
            }
            // Anyone-to-anyone work task (gap-fix 2026-12-14): carry the
            // id through to the TCR draft entry instead of dropping it.
            // Invalid ids are REJECTED (422), never silently nulled —
            // same style as project_task_id above — so the employee
            // fixes the entry instead of losing the task link quietly.
            // When the work_tasks table exists the task must exist and
            // be assigned to this employee (the logout summary is the
            // employee's own work; the clock-out picker only offers
            // tasks assigned to them).
            $workTaskId = null;
            if (isset($raw['work_task_id']) && $raw['work_task_id'] !== '' && $raw['work_task_id'] !== null) {
                if (! is_int($raw['work_task_id'])
                    && ! (is_string($raw['work_task_id']) && ctype_digit($raw['work_task_id']))) {
                    throw ValidationException::withMessages(["work_summary.$index.work_task_id" => 'Choose a work task assigned to you.']);
                }
                $workTaskId = (int) $raw['work_task_id'];
                if ($workTaskId < 1) {
                    throw ValidationException::withMessages(["work_summary.$index.work_task_id" => 'Choose a work task assigned to you.']);
                }
                if (RequestMemo::hasTable('work_tasks')) {
                    $assignedToMe = DB::table('work_tasks')
                        ->where('id', $workTaskId)
                        ->where('assignee_employee_id', (int) $session->employee_id)
                        ->exists();
                    if (! $assignedToMe) {
                        throw ValidationException::withMessages(["work_summary.$index.work_task_id" => 'Choose a work task assigned to you.']);
                    }
                }
            }
            $total += $minutes;
            $normalized[] = ['project_id' => $projectId, 'project_task_id' => $taskId, 'work_task_id' => $workTaskId, 'minutes' => $minutes, 'work_done' => $workDone];
        }

        if ($total > 1440) {
            throw ValidationException::withMessages(['work_summary' => 'The summary claims more than 24 hours of work in one day. Adjust the minutes.']);
        }
        if ($total > $allowedMinutes) {
            throw ValidationException::withMessages(['work_summary' => "The summary claims {$total} minutes but this session has about {$allowedMinutes} net working minutes (excluding breaks). Adjust the minutes to match the work done."]);
        }

        return $normalized;
    }

    /**
     * Flow the validated logout summary into the day's TCR draft.
     * @param list<array{project_id: int|null, project_task_id: int|null, work_task_id: int|null, minutes: int, work_done: string}> $summary
     * @return array<string, mixed>
     */
    private function applyLogoutWorkSummary(User $actor, Employee $employee, AttendanceDay $day, AttendanceSession $session, array $summary): array
    {
        $workDate = $day->work_date->toDateString();
        $totalMinutes = array_sum(array_column($summary, 'minutes'));
        try {
            $draft = $this->tcrDrafts->appendLogoutSummary((int) $employee->getKey(), $workDate, $summary, $actor);

            return [
                'tcr_report_id' => $draft['report']['id'] ?? null,
                'tcr_status' => $draft['report']['status'] ?? 'draft',
                'tcr_total_minutes' => $draft['total_minutes'] ?? $totalMinutes,
                'entries_added' => count($summary),
                'total_minutes' => $totalMinutes,
                'note' => 'Added to today\'s TCR draft. Review and submit it from the TCR page.',
            ];
        } catch (ConflictHttpException) {
            // The day's TCR is already submitted: clock-out must not be
            // blocked. Keep the summary as a session work-summary draft so
            // it is not lost; the employee can add it via a controlled
            // TCR revision.
            $rendered = collect($summary)->map(function (array $entry): string {
                $task = ($entry['work_task_id'] ?? null) !== null ? "Work task #{$entry['work_task_id']}"
                    : ($entry['project_task_id'] !== null ? "Task #{$entry['project_task_id']}" : 'General work');

                return "{$task} — {$entry['minutes']} min: {$entry['work_done']}";
            })->implode("\n");
            DB::table('attendance_session_work_summaries')->updateOrInsert(
                ['attendance_session_id' => (int) $session->getKey()],
                [
                    'attendance_day_id' => (int) $day->getKey(),
                    'employee_id' => (int) $employee->getKey(),
                    'completed_work' => mb_substr($rendered, 0, 2000),
                    'regular_minutes' => $totalMinutes,
                    'after_hours_minutes' => 0,
                    'status' => 'draft',
                    // Resetting a previously submitted session summary to
                    // draft must clear the submission stamps: the table's
                    // state check requires draft rows to have both null
                    // (2026-12-14).
                    'submitted_at_utc' => null,
                    'submitted_by_user_id' => null,
                    'version' => 1,
                    'created_at' => CarbonImmutable::now('UTC'),
                    'updated_at' => CarbonImmutable::now('UTC'),
                ],
            );
            $this->audit->record($actor, 'attendance.session.work_summary.tcr_submitted_fallback', 'attendance_session', (int) $session->getKey(), null, [
                'attendance_day_id' => (int) $day->getKey(),
                'total_minutes' => $totalMinutes,
            ]);

            return [
                'tcr_report_id' => null,
                'tcr_status' => 'submitted',
                'tcr_total_minutes' => null,
                'entries_added' => 0,
                'total_minutes' => $totalMinutes,
                'note' => 'Today\'s TCR is already submitted, so this summary was saved with the session instead. Add it through a controlled TCR revision.',
            ];
        }
    }

    /** @param array<string, mixed> $data */
    public function start(User $actor, Request $request, array $data): AttendanceSession
    {
        $this->assertOwnSessionPermission($actor);
        $workMode = (string) ($data['work_mode'] ?? '');
        if (! in_array($workMode, ['office', 'remote', 'field'], true)) {
            throw ValidationException::withMessages(['work_mode' => 'A supported work mode is required.']);
        }
        $officeId = isset($data['office_id']) ? (int) $data['office_id'] : null;
        if (($workMode === 'office' && $officeId === null) || ($workMode !== 'office' && $officeId !== null)) {
            throw ValidationException::withMessages(['office_id' => 'An office is required only for office work sessions.']);
        }
        $activityMode = (string) ($data['activity_mode'] ?? 'SYSTEM_WORK');
        if (! in_array($activityMode, ['SYSTEM_WORK', 'NON_SYSTEM_WORK'], true)) {
            throw ValidationException::withMessages(['activity_mode' => 'A supported activity mode is required.']);
        }
        $desktopHandoffs = app(DesktopSessionHandoffService::class);
        // Fail before opening the attendance transaction so denied attempts remain audited.
        $desktopHandoffs->assertWorkStartAllowed($actor, $request, 'attendance_check_in:'.$activityMode);

        return $this->transactionOrConflict(function () use ($actor, $request, $data, $workMode, $officeId, $activityMode, $desktopHandoffs): AttendanceSession {
            $employee = $this->lockedActiveEmployee($actor);
            $desktopStatus = $desktopHandoffs->assertWorkStartAllowed($actor, $request, 'attendance_check_in:'.$activityMode);
            $now = CarbonImmutable::now('UTC');
            $context = $this->scheduleContext->forInstant($employee, $now);
            $timezone = (string) ($context['schedule']['timezone'] ?? config('app.business_timezone', 'Asia/Kolkata'));
            $location = $this->locations->validate($employee, $workMode, $officeId, $data['location'] ?? null, $timezone, $now);
            $policyInput = app(AttendancePolicyContextResolver::class)->forLogin(
                $employee,
                $now,
                (string) ($location['policy_location_status'] ?? 'UNVERIFIABLE'),
                isset($location['official_duty_id']) ? (int) $location['official_duty_id'] : null,
            );
            $policyInput['attendance_session_start'] = true;
            $policyInput['policy_config'] = app(PolicySettings::class)->policyConfig();
            $policyDecision = app(AttendancePolicyEngine::class)->evaluate($policyInput);
            if (! $policyDecision['allowed']) {
                $policyError = match ($policyDecision['count_reason']) {
                    'POLICY_CONFIGURATION_INVALID' => 'Attendance policy configuration is invalid. Ask an administrator to review it.',
                    'INVALID_SERVER_TIME' => 'The server time could not be verified. Retry shortly or contact support.',
                    'NO_SHIFT_ASSIGNED' => 'Your common shift could not be resolved for today. Contact HR, then retry.',
                    'PREVIOUS_OVERTIME_WINDOW_UNRESOLVED' => 'Your previous shift is still unresolved. Ask HR to review your schedule before clocking in.',
                    'OVERTIME_CUTOFF_REACHED' => 'The attendance window is closed for today. Contact HR to record any additional work.',
                    'LOCATION_UNVERIFIABLE' => 'Your location could not be verified. Allow location access and retry from your work area.',
                    default => 'The attendance policy could not verify this session. Check your location and shift, then retry.',
                };
                throw ValidationException::withMessages([
                    'attendance_policy' => $policyDecision['required_action'] === 'REQUEST_WFH'
                        ? 'You are outside the office during your shift. Request WFH approval before starting remote work.'
                        : $policyError,
                ]);
            }

            $conflictingSession = AttendanceSession::query()
                ->where('employee_id', $employee->getKey())
                ->where('status', 'active')
                ->where(function ($query) use ($now): void {
                    $query->whereNull('check_out_at_utc')->orWhere('check_out_at_utc', '>', $now);
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($conflictingSession !== null) {
                throw new ConflictHttpException('An active or overlapping work session already exists.');
            }

            $day = AttendanceDay::query()
                ->where('employee_id', $employee->getKey())
                ->whereDate('work_date', $context['work_date'])
                ->lockForUpdate()
                ->first();

            if ($day === null) {
                $day = AttendanceDay::query()->create([
                    'employee_id' => $employee->getKey(),
                    'shift_id' => $context['shift']['id'] ?? null,
                    'office_id' => $this->officeAssignments->officeIdAt($employee, $now),
                    'work_date' => $context['work_date'],
                    'work_timezone' => $timezone,
                ]);
            }

            if (in_array($day->status, ['finalized', 'void'], true)) {
                throw new ConflictHttpException('This attendance day is no longer open for work sessions.');
            }
            if (DB::table('attendance_work_summaries')->where('attendance_day_id', $day->getKey())->where('status', 'submitted')->exists()) {
                throw new ConflictHttpException('The submitted work summary closes this work date.');
            }

            $sessionNumber = (int) AttendanceSession::query()
                ->where('attendance_day_id', $day->getKey())
                ->max('session_number') + 1;
            if ($sessionNumber > 65535) {
                throw new ConflictHttpException('No additional work sessions can be recorded for this day.');
            }

            $sessionAttributes = [
                'attendance_day_id' => $day->getKey(),
                'employee_id' => $employee->getKey(),
                'session_number' => $sessionNumber,
                'check_in_at_utc' => $now,
                'check_in_source' => 'manual_entry',
                'work_mode' => $workMode,
                // Office mode always needs an office_id (DB check
                // constraint). The verifier supplies the measured /
                // effective office; fall back to the request's office_id,
                // which validation already requires for office mode, so
                // an after-hours no-location clock-in can never 500 here.
                'office_id' => $location['office_id'] ?? $officeId,
                'desktop_device_id' => $desktopStatus['device_id'] ?? null,
            ];
            if (RequestMemo::hasColumn('attendance_sessions', 'desktop_pairing_enforced')) {
                $sessionAttributes['desktop_pairing_enforced'] = $desktopStatus['exemption_id'] === null;
            }
            $session = AttendanceSession::query()->create($sessionAttributes);

            $this->workModes->switch($actor, (int) $session->getKey(), [
                'mode' => $activityMode,
                'non_system_category' => $data['non_system_category'] ?? null,
                'description' => $data['description'] ?? null,
            ], $request);

            $recordedPolicyDecision = app(AttendancePolicyDecisionService::class)->evaluateAndRecord(
                $policyInput,
                (int) $employee->getKey(),
                'session',
                (int) $session->getKey(),
            );

            $this->locations->record($session, $request, 'attendance_checkin', $location, $now);
            $this->audit->record($actor, 'attendance.session.started', 'attendance_session', (int) $session->getKey(), null, [
                'attendance_day_id' => (int) $day->getKey(),
                'work_mode' => $workMode,
                'source' => 'manual_entry',
                'location_verification_status' => $location['verification_status'],
                'geofence_test_bypassed' => (bool) ($location['geofence_test_bypassed'] ?? false),
                'location_distance_meters' => $location['distance_meters'] ?? null,
                'office_radius_meters' => $location['radius_meters'] ?? null,
                'policy_version' => $recordedPolicyDecision['policy_version'],
                'policy_window' => $recordedPolicyDecision['window_type'],
                'policy_countable' => $recordedPolicyDecision['countable'],
                'policy_count_reason' => $recordedPolicyDecision['count_reason'],
                // Clock-in gate pass evidence: which desktop device
                // satisfied the gate and how fresh its heartbeat was.
                'desktop_device_id' => $desktopStatus['device_id'] ?? null,
                'desktop_heartbeat_age_seconds' => $desktopStatus['heartbeat_age_seconds'] ?? null,
                'desktop_last_heartbeat_at_utc' => $desktopStatus['last_heartbeat_at_utc'] ?? null,
                'desktop_exemption_id' => $desktopStatus['exemption_id'] ?? null,
            ]);

            $result = $session->fresh(['attendanceDay', 'office']);
            $result->setAttribute('location_outcome', [
                'status' => $location['verification_status'],
                'office_id' => $location['office_id'] ?? null,
                'approved_work_location_id' => $location['approved_work_location_id'],
                'distance_meters' => $location['distance_meters'] ?? null,
                'radius_meters' => $location['radius_meters'] ?? null,
                'accuracy_meters' => $location['accuracy_meters'],
                'geofence_test_bypassed' => (bool) ($location['geofence_test_bypassed'] ?? false),
            ]);
            $result->setAttribute('attendance_policy_outcome', [
                'countable' => (bool) $recordedPolicyDecision['countable'],
                'count_reason' => $recordedPolicyDecision['count_reason'],
                'required_action' => $recordedPolicyDecision['required_action'],
                'flags' => $recordedPolicyDecision['flags'],
            ]);
            DB::afterCommit(fn () => app(AttendanceReconciliationService::class)->refreshFromSource(
                $actor, (int) $employee->getKey(), $day->work_date->toDateString()));

            return $result;
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function end(User $actor, Request $request, int $sessionId, array $data): AttendanceSession
    {
        $this->assertOwnSessionPermission($actor);

        return $this->transactionOrConflict(function () use ($actor, $request, $sessionId, $data): AttendanceSession {
            $employee = $this->lockedActiveEmployee($actor);
            $sessionIdentity = AttendanceSession::query()
                ->whereKey($sessionId)
                ->where('employee_id', $employee->getKey())
                ->first();
            abort_if($sessionIdentity === null, 404);

            $day = AttendanceDay::query()->whereKey($sessionIdentity->attendance_day_id)->lockForUpdate()->firstOrFail();
            $session = AttendanceSession::query()
                ->whereKey($sessionId)
                ->where('employee_id', $employee->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($session->status !== 'active' || $session->check_in_at_utc === null || $session->check_out_at_utc !== null) {
                throw new ConflictHttpException('This work session cannot be ended in its current state.');
            }
            if (in_array($day->status, ['finalized', 'void'], true)) {
                throw new ConflictHttpException('This attendance day is no longer open for changes.');
            }

            $activeBreak = AttendanceBreakSession::query()
                ->where('attendance_session_id', $session->getKey())
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            // C12: same-second clock-out must succeed (user-only
            // clock-out is never blocked). The boundary is normalized
            // to start + 1 microsecond when now does not follow the
            // session/break start, satisfying the strict DB ordering
            // checks without inventing a whole second.
            $now = self::boundaryAfter(CarbonImmutable::now('UTC'), $session->check_in_at_utc,
                $activeBreak?->started_at_utc);

            // Mandatory logout work summary (Yash's rule, 2026-12-13): no
            // clock-out without a task-wise summary of the day's work.
            // Validated before anything is closed, so a bad summary leaves
            // the session open.
            $logoutSummary = $this->validateLogoutWorkSummary($data['work_summary'] ?? null, $session, $now);

            $location = $this->locations->validate(
                $employee,
                $session->work_mode,
                $session->office_id === null ? null : (int) $session->office_id,
                $data['location'] ?? null,
                $day->work_timezone,
                $now,
                enforceSessionStartPolicy: false,
                isClockOut: true,
            );

            // Clock-out closes an open break at the exact same server boundary,
            // so the session and break timeline stay consistent in one transaction.
            if ($activeBreak !== null) {
                $activeBreak->ended_at_utc = $now;
                $activeBreak->ended_by_user_id = $actor->getKey();
                $activeBreak->status = 'ended';
                $activeBreak->save();
                $this->audit->record($actor, 'attendance.break.ended', 'attendance_break_session', (int) $activeBreak->getKey(), null, [
                    'attendance_session_id' => (int) $session->getKey(),
                    'closed_during_checkout' => true,
                ]);
            }

            $this->workModes->closeActiveForSession($session, $actor, 'session_ended', $now);
            app(EmployeeTaskTimeTrackingService::class)
                ->closeEmployeeWithinTransaction(
                    (int) $employee->getKey(), $now, 'attendance_session_ended', (int) $actor->getKey(),
                    attendanceSessionId: (int) $session->getKey(),
                );
            $session->check_out_at_utc = $now;
            $session->check_out_source = 'manual_entry';
            $session->save();
            $this->workSummaries->markPending($actor, $day);

            // The logout summary flows into the day's TCR draft (appended;
            // never auto-submitted). If the day's TCR is already submitted,
            // clock-out must still succeed: keep the summary as a session
            // work-summary draft so nothing is lost, and the employee can
            // add it through a controlled TCR revision.
            $workSummaryOutcome = $this->applyLogoutWorkSummary($actor, $employee, $day, $session, $logoutSummary);

            $this->locations->record($session, $request, 'attendance_checkout', $location, $now);
            $this->audit->record($actor, 'attendance.session.ended', 'attendance_session', (int) $session->getKey(), null, [
                'attendance_day_id' => (int) $day->getKey(),
                'source' => 'manual_entry',
                'location_verification_status' => $location['verification_status'],
                'geofence_test_bypassed' => (bool) ($location['geofence_test_bypassed'] ?? false),
                'location_distance_meters' => $location['distance_meters'] ?? null,
                'office_radius_meters' => $location['radius_meters'] ?? null,
                'closed_active_break' => $activeBreak !== null,
            ]);

            $result = $session->fresh(['attendanceDay', 'office']);
            $result->setAttribute('work_summary_outcome', $workSummaryOutcome);
            $result->setAttribute('location_outcome', [
                'status' => $location['verification_status'],
                'office_id' => $location['office_id'] ?? null,
                'approved_work_location_id' => $location['approved_work_location_id'],
                'distance_meters' => $location['distance_meters'] ?? null,
                'radius_meters' => $location['radius_meters'] ?? null,
                'accuracy_meters' => $location['accuracy_meters'],
                'geofence_test_bypassed' => (bool) ($location['geofence_test_bypassed'] ?? false),
            ]);
            DB::afterCommit(fn () => app(AttendanceReconciliationService::class)->refreshFromSource(
                $actor, (int) $employee->getKey(), $day->work_date->toDateString()));

            return $result;
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function startBreak(User $actor, int $sessionId, array $data, Request $request): AttendanceBreakSession
    {
        $this->assertOwnSessionPermission($actor);
        $breakType = (string) ($data['break_type'] ?? 'scheduled');
        if (! in_array($breakType, ['scheduled', 'unscheduled'], true)) {
            throw ValidationException::withMessages(['break_type' => 'A supported break type is required.']);
        }
        // Break START is not work start: the employee is already clocked
        // in, and a stale/disconnected companion must never trap them
        // out of recording a break (break time would land in
        // NSW-gap/unknown and the break bucket would be wrong,
        // 2026-12-21 audit). Clock-in and System Work return still gate.
        return DB::transaction(function () use ($actor, $sessionId, $breakType, $request): AttendanceBreakSession {
            $employee = $this->lockedActiveEmployee($actor);
            $identity = AttendanceSession::query()->whereKey($sessionId)->where('employee_id', $employee->getKey())->first();
            abort_if($identity === null, 404);
            $day = AttendanceDay::query()->whereKey($identity->attendance_day_id)->lockForUpdate()->firstOrFail();
            $session = AttendanceSession::query()->whereKey($sessionId)->where('employee_id', $employee->getKey())->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now('UTC');

            if ($session->status !== 'active' || $session->check_in_at_utc === null || $session->check_out_at_utc !== null
                || in_array($day->status, ['finalized', 'void'], true)) {
                throw new ConflictHttpException('A break can only start inside an open work session.');
            }
            // C12: break starting in the same instant as clock-in
            // normalizes to check-in + 1 microsecond.
            $now = self::boundaryAfter($now, $session->check_in_at_utc);

            $activeBreak = AttendanceBreakSession::query()
                ->where('attendance_session_id', $session->getKey())
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();
            if ($activeBreak !== null) {
                throw new ConflictHttpException('An active break already exists for this work session.');
            }

            $this->workModes->closeActiveForSession($session, $actor, 'break_started', $now);
            app(EmployeeTaskTimeTrackingService::class)
                ->closeEmployeeWithinTransaction(
                    (int) $employee->getKey(), $now, 'break_started', (int) $actor->getKey(),
                    attendanceSessionId: (int) $session->getKey(),
                );
            $break = AttendanceBreakSession::query()->create([
                'attendance_day_id' => $day->getKey(),
                'attendance_session_id' => $session->getKey(),
                'employee_id' => $employee->getKey(),
                'started_by_user_id' => $actor->getKey(),
                'break_type' => $breakType,
                'started_at_utc' => $now,
            ]);

            $this->audit->record($actor, 'attendance.break.started', 'attendance_break_session', (int) $break->getKey(), null, [
                'attendance_session_id' => (int) $session->getKey(),
                'break_type' => $breakType,
            ]);

            return $break;
        }, 3);
    }

    public function endBreak(User $actor, int $sessionId, int $breakId, Request $request): AttendanceBreakSession
    {
        $this->assertOwnSessionPermission($actor);

        return DB::transaction(function () use ($actor, $request, $sessionId, $breakId): AttendanceBreakSession {
            $employee = $this->lockedActiveEmployee($actor);
            $identity = AttendanceSession::query()->whereKey($sessionId)->where('employee_id', $employee->getKey())->first();
            abort_if($identity === null, 404);
            $day = AttendanceDay::query()->whereKey($identity->attendance_day_id)->lockForUpdate()->firstOrFail();
            $session = AttendanceSession::query()->whereKey($sessionId)->where('employee_id', $employee->getKey())->lockForUpdate()->firstOrFail();
            $break = AttendanceBreakSession::query()
                ->whereKey($breakId)
                ->where('attendance_session_id', $session->getKey())
                ->where('attendance_day_id', $day->getKey())
                ->where('employee_id', $employee->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($break->status !== 'active' || $session->status !== 'active' || $session->check_out_at_utc !== null
                || in_array($day->status, ['finalized', 'void'], true)) {
                throw new ConflictHttpException('This break cannot be ended in its current state.');
            }

            // C12: same-second break end normalizes to start + 1µs.
            $now = self::boundaryAfter(CarbonImmutable::now('UTC'), $break->started_at_utc, $session->check_in_at_utc);

            $break->ended_at_utc = $now;
            $break->ended_by_user_id = $actor->getKey();
            $break->status = 'ended';
            $break->save();

            $this->audit->record($actor, 'attendance.break.ended', 'attendance_break_session', (int) $break->getKey(), null, [
                'attendance_session_id' => (int) $session->getKey(),
            ]);

            $resumedMode = $this->workModes->resumeAfterBreak($actor, $request, $session, $now);
            $break->setAttribute('resumed_work_mode', $resumedMode?->mode);

            return $break;
        }, 3);
    }

    /**
     * Defense in depth for clock-in/out races (round-2 load sweep): the
     * employee-row lock serializes same-employee requests on MySQL, but
     * a writer that does not take that lock (or a future code path) can
     * still surface a unique-constraint violation — attendance day,
     * session number, TCR version. That is a client-visible conflict
     * (409, retry/refresh), never a 500.
     */
    private function transactionOrConflict(callable $callback, int $attempts = 3): mixed
    {
        try {
            return DB::transaction($callback, $attempts);
        } catch (\Illuminate\Database\QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? '');
            $driverCode = (int) ($exception->errorInfo[1] ?? 0);
            // MySQL 1062 duplicate entry; SQLite 19 constraint (extended
            // 2067 unique); SQLSTATE 23000 integrity constraint.
            if ($driverCode === 1062 || $driverCode === 2067
                || ($sqlState === '23000' && str_contains(strtolower($exception->getMessage()), 'unique'))) {
                throw new ConflictHttpException('A conflicting attendance record was created concurrently. Refresh and retry.');
            }
            throw $exception;
        }
    }

    /**
     * Boundary normalization (C12): return $now when it strictly
     * follows every start, else latest start + 1 microsecond. DB
     * checks require end > start; timestamps carry microseconds, so
     * this never fabricates a whole second of attendance.
     */
    private static function boundaryAfter(CarbonImmutable $now, mixed ...$starts): CarbonImmutable
    {
        foreach ($starts as $start) {
            if ($start === null) {
                continue;
            }
            $startAt = $start instanceof CarbonImmutable ? $start : CarbonImmutable::parse((string) $start, 'UTC');
            if ($now->lessThanOrEqualTo($startAt)) {
                $now = $startAt->addMicrosecond();
            }
        }

        return $now;
    }

    private function assertOwnSessionPermission(User $actor): void
    {
        abort_unless($this->authorization->hasPermission($actor, 'attendance.sessions.manage-own'), 403);
    }

    private function lockedActiveEmployee(User $actor): Employee
    {
        $employee = Employee::query()
            ->where('user_id', $actor->getKey())
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->whereNull('employment_ended_at')
            ->lockForUpdate()
            ->first();

        abort_if($employee === null || $actor->account_status !== 'active' || $actor->trashed(), 403);

        return $employee;
    }
}
