<?php

namespace App\Services\Attendance;

use App\Models\DailyTcrReport;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\OrganizationAudit;
use App\Services\Shifts\WorkScheduleResolver;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class TcrDraftService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly WorkScheduleResolver $schedules,
        private readonly OrganizationAudit $audit,
        private readonly WorkModeService $workModes,
        private readonly DailyTcrEvidenceReader $dailyEvidence,
    ) {}

    /** @return array<string, mixed> */
    public function show(User $actor, string $workDate): array
    {
        $employeeId = $this->requireEmployee($actor, 'tcr.view.own');
        $timezone = $this->timezoneFor($employeeId, $workDate);
        $report = DailyTcrReport::query()->where('employee_id', $employeeId)
            ->whereDate('work_date', $workDate)->orderByDesc('version')->orderByDesc('id')->first();

        $response = $this->present($report, $timezone);
        $response['work_evidence'] = $this->workEvidence($actor, $employeeId, $workDate, $response['total_minutes'], $report);

        return $response;
    }

    /** @param list<array<string, mixed>> $entries
     * @return array<string, mixed>
     */
    public function save(User $actor, string $workDate, array $entries): array
    {
        $employeeId = $this->requireEmployee($actor, 'tcr.manage.own');
        // Monthly flow (2026-12-14): a submitted month is locked — daily
        // edits are blocked with 422 TCR_MONTH_LOCKED; corrections go
        // through a TL-approved correction request.
        app(TcrMonthlyService::class)->assertDayEditable($employeeId, $workDate);
        $timezone = $this->timezoneFor($employeeId, $workDate);
        $this->assertWorkDateIsNotFuture($workDate, $timezone);
        $normalized = $this->normalizeEntries($employeeId, $workDate, $timezone, $entries);

        $response = $this->storeEntries($actor, $employeeId, $workDate, $timezone, $normalized, false);

        $response['work_evidence'] = $this->workEvidence($actor, $employeeId, $workDate, $response['total_minutes'],
            isset($response['report']['id']) ? DailyTcrReport::query()->find((int) $response['report']['id']) : null);

        return $response;
    }

    /**
     * Append a mandatory clock-out work summary to the day's TCR draft
     * (Yash's rule, 2026-12-13). Entries are logout-shaped:
     * {project_id?, project_task_id?, minutes, work_done}. Existing draft
     * entries are kept — each clock-out adds its own session's work — and
     * the draft stays a draft: the employee reviews and submits it from
     * the TCR page as before. No TCR permission is required here because
     * clock-out itself already authorized the employee; the caller
     * (AttendanceService::end) established the active employee.
     *
     * @param list<array<string, mixed>> $entries
     * @return array<string, mixed>
     */
    public function appendLogoutSummary(int $employeeId, string $workDate, array $entries, User $actor): array
    {
        $timezone = $this->timezoneFor($employeeId, $workDate);
        $this->assertWorkDateIsNotFuture($workDate, $timezone);

        try {
            return DB::transaction(function () use ($employeeId, $workDate, $entries, $actor, $timezone): array {
                // Submitted-TCR check BEFORE entry validation (2026-12-14):
                // an already-submitted day must always take the caller's
                // session-summary fallback so clock-out succeeds, even when
                // an entry would fail membership/task validation. The row
                // lock (inside the clock-out transaction) keeps the status
                // stable until the append/fallback decision is made. The
                // employee row is locked first to match storeEntries' lock
                // order (employee, then report).
                DB::table('employees')->where('id', $employeeId)->lockForUpdate()->first(['id']);
                $latest = DailyTcrReport::query()->where('employee_id', $employeeId)
                    ->whereDate('work_date', $workDate)->orderByDesc('version')->orderByDesc('id')
                    ->lockForUpdate()->first();
                if ($latest !== null && $latest->status !== 'draft') {
                    throw new ConflictHttpException('This day is already submitted. A controlled revision is required.');
                }
                // Submitted monthly TCR locks the whole month: take the
                // caller's session-summary fallback so clock-out still
                // succeeds without mutating the locked month.
                if (app(TcrMonthlyService::class)->isMonthLocked($employeeId, substr($workDate, 0, 7))) {
                    throw new ConflictHttpException('This month is already submitted and locked. A correction request is required.');
                }

                $converted = array_map(static fn (array $entry): array => [
                    'project_id' => $entry['project_id'] ?? null,
                    'project_task_id' => $entry['project_task_id'] ?? null,
                    'work_task_id' => $entry['work_task_id'] ?? null,
                    // tcr_entries.work_description is varchar(1000) while a
                    // logout note may be 2000 chars: truncate the short
                    // field (mirroring prepareFromEvidence) and keep the
                    // full text in work_completed, so strict-mode MySQL
                    // cannot 500 the clock-out (2026-12-14).
                    'work_description' => mb_substr(trim((string) ($entry['work_done'] ?? '')), 0, 1000),
                    'work_completed' => (string) ($entry['work_done'] ?? ''),
                    'hours' => intdiv((int) ($entry['minutes'] ?? 0), 60),
                    'minutes' => (int) ($entry['minutes'] ?? 0) % 60,
                ], $entries);
                $normalized = $this->normalizeEntries($employeeId, $workDate, $timezone, $converted, logoutAppend: true);

                return $this->storeEntries($actor, $employeeId, $workDate, $timezone, $normalized, true);
            }, 3);
        } catch (ValidationException $exception) {
            // The clock-out form posts work_summary.*, so surface append
            // validation under those keys (the TCR editor keeps entries.*).
            $mapped = [];
            foreach ($exception->errors() as $key => $messages) {
                $mappedKey = $key === 'entries' ? 'work_summary'
                    : (str_starts_with($key, 'entries.') ? 'work_summary.'.substr($key, strlen('entries.')) : $key);
                $mapped[$mappedKey] = array_merge($mapped[$mappedKey] ?? [], $messages);
            }

            throw ValidationException::withMessages($mapped);
        }
    }

    /** @param list<array<string, mixed>> $normalized
     * @return array<string, mixed>
     */
    private function storeEntries(User $actor, int $employeeId, string $workDate, string $timezone, array $normalized, bool $append): array
    {
        return DB::transaction(function () use ($actor, $employeeId, $workDate, $timezone, $normalized, $append): array {
            $employee = Employee::query()->whereKey($employeeId)->active()
                ->whereNull('employment_ended_at')->lockForUpdate()->first();
            if ($employee === null) {
                abort(403);
            }
            // Month-lock re-check under the employee lock (the save()
            // pre-check races a concurrent submitMonth). The logout
            // append path already checked with a ConflictHttpException
            // inside this same transaction, so clock-out keeps its
            // session-summary fallback instead of a 422 here.
            if (! $append) {
                app(TcrMonthlyService::class)->assertDayEditable($employeeId, $workDate);
            }

            $report = DailyTcrReport::query()->where('employee_id', $employeeId)
                ->whereDate('work_date', $workDate)->orderByDesc('version')->orderByDesc('id')
                ->lockForUpdate()->first();
            if ($report !== null && $report->status !== 'draft') {
                throw new ConflictHttpException('This day is already submitted. A controlled revision is required.');
            }

            $now = CarbonImmutable::now('UTC');
            if ($report === null) {
                $report = DailyTcrReport::query()->forceCreate([
                    'employee_id' => $employeeId,
                    'work_date' => $workDate,
                    'work_timezone' => $timezone,
                    'version' => 1,
                    'status' => 'draft',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $report->forceFill(['work_timezone' => $timezone, 'updated_at' => $now])->save();
            }

            // Every edit is audit-recorded with before/after entry
            // snapshots (monthly flow spec 2026-12-14).
            $beforeEntries = DB::table('tcr_entries')->where('daily_tcr_report_id', $report->getKey())
                ->orderBy('entry_number')->get(['work_description', 'duration_minutes'])
                ->map(static fn (object $e): array => ['work_description' => $e->work_description,
                    'duration_minutes' => (int) $e->duration_minutes])->all();
            $previousCount = count($beforeEntries);
            $baseNumber = $previousCount;
            if (! $append) {
                DB::table('tcr_entries')->where('daily_tcr_report_id', $report->getKey())->delete();
                $baseNumber = 0;
            } elseif ($previousCount > 0) {
                $existingTotal = (int) DB::table('tcr_entries')->where('daily_tcr_report_id', $report->getKey())->sum('duration_minutes');
                if ($existingTotal + array_sum(array_column($normalized, 'duration_minutes')) > 1440) {
                    throw ValidationException::withMessages(['entries' => 'Daily TCR total cannot exceed 24 hours.']);
                }
            }
            $hasWorkTask = \App\Support\RequestMemo::hasColumn('tcr_entries', 'work_task_id');
            foreach ($normalized as $index => $entry) {
                $row = [
                    'daily_tcr_report_id' => $report->getKey(),
                    'employee_id' => $employeeId,
                    'project_id' => $entry['project_id'],
                    'project_task_id' => $entry['project_task_id'],
                    'allocated_by_user_id' => $entry['allocated_by_user_id'],
                    'entry_number' => $baseNumber + $index + 1,
                    'work_description' => $entry['work_description'],
                    'work_completed' => $entry['work_completed'],
                    'started_at_utc' => $entry['started_at_utc'],
                    'duration_minutes' => $entry['duration_minutes'],
                    'additional_allocation' => $entry['additional_allocation'],
                    'remarks' => $entry['remarks'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if ($hasWorkTask) {
                    $row['work_task_id'] = $entry['work_task_id'] ?? null;
                }
                DB::table('tcr_entries')->insert($row);
            }

            $total = array_sum(array_column($normalized, 'duration_minutes'));
            $afterEntries = DB::table('tcr_entries')->where('daily_tcr_report_id', $report->getKey())
                ->orderBy('entry_number')->get(['work_description', 'duration_minutes'])
                ->map(static fn (object $e): array => ['work_description' => $e->work_description,
                    'duration_minutes' => (int) $e->duration_minutes])->all();
            $this->audit->record($actor, $append ? 'tcr.draft.logout_summary_appended' : 'tcr.draft.saved', 'daily_tcr_report', (int) $report->getKey(),
                ['entry_count' => $previousCount, 'work_date' => $workDate, 'entries' => $beforeEntries],
                ['entry_count' => $baseNumber + count($normalized), 'total_minutes' => $total,
                    'work_date' => $workDate, 'entries' => $afterEntries]);
            DB::afterCommit(fn () => app(AttendanceReconciliationService::class)->refreshFromSource(
                $actor, $employeeId, $workDate));

            return $this->present($report->fresh(), $timezone);
        }, 3);
    }

    /** Create an employee-editable draft only from submitted work summaries. */
    public function prepareFromEvidence(User $actor, string $workDate): array
    {
        $employeeId = $this->requireEmployee($actor, 'tcr.manage.own');
        $timezone = $this->timezoneFor($employeeId, $workDate);
        $this->assertWorkDateIsNotFuture($workDate, $timezone);

        $prepared = DB::transaction(function () use ($actor, $employeeId, $workDate, $timezone): bool {
            $employee = Employee::query()->whereKey($employeeId)->active()
                ->whereNull('employment_ended_at')->lockForUpdate()->first();
            abort_if($employee === null, 403);
            // A submitted month is locked: preparing a fresh daily draft
            // inside it would mutate the locked month (422
            // TCR_MONTH_LOCKED; corrections go through the TL-approved
            // correction request). Checked under the employee lock so a
            // concurrent submitMonth cannot slip past.
            app(TcrMonthlyService::class)->assertDayEditable($employeeId, $workDate);

            $existing = DailyTcrReport::query()->where('employee_id', $employeeId)
                ->whereDate('work_date', $workDate)->lockForUpdate()->first();
            if ($existing !== null) {
                return false;
            }

            $summaries = DB::table('attendance_session_work_summaries as summaries')
                ->join('attendance_days as days', 'days.id', '=', 'summaries.attendance_day_id')
                ->where('summaries.employee_id', $employeeId)->where('days.work_date', $workDate)
                ->where('summaries.status', 'submitted')->orderBy('summaries.id')
                ->get(['summaries.id', 'summaries.completed_work', 'summaries.regular_minutes',
                    'summaries.after_hours_minutes']);
            $entries = [];
            foreach ($summaries as $summary) {
                $description = trim((string) $summary->completed_work);
                if ($description === '') {
                    continue;
                }
                foreach ([
                    ['minutes' => (int) $summary->regular_minutes, 'period' => 'regular'],
                    ['minutes' => (int) $summary->after_hours_minutes, 'period' => 'after_hours'],
                ] as $allocation) {
                    if ($allocation['minutes'] < 1) {
                        continue;
                    }
                    $entries[] = [
                        'daily_tcr_report_id' => null, 'employee_id' => $employeeId,
                        'project_id' => null, 'project_task_id' => null, 'allocated_by_user_id' => null,
                        'entry_number' => count($entries) + 1,
                        'work_description' => mb_substr($description, 0, 1000),
                        'work_completed' => $description, 'started_at_utc' => null,
                        'duration_minutes' => $allocation['minutes'], 'additional_allocation' => null,
                        'remarks' => 'Draft prepared from submitted session summary #'.$summary->id
                            .' ('.$allocation['period'].'). Review and edit before submission.',
                    ];
                }
            }
            if ($entries === []) {
                return false;
            }

            $now = CarbonImmutable::now('UTC');
            $report = DailyTcrReport::query()->forceCreate([
                'employee_id' => $employeeId, 'work_date' => $workDate, 'work_timezone' => $timezone,
                'version' => 1, 'status' => 'draft', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $summaryIds = $summaries->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            foreach ($entries as $entry) {
                $entry['daily_tcr_report_id'] = $report->getKey();
                $entry['created_at'] = $now;
                $entry['updated_at'] = $now;
                DB::table('tcr_entries')->insert($entry);
            }
            $this->audit->record($actor, 'tcr.draft.prepared_from_evidence', 'daily_tcr_report',
                (int) $report->getKey(), null, ['session_summary_ids' => $summaryIds,
                    'entry_count' => count($entries),
                    'duration_minutes' => array_sum(array_column($entries, 'duration_minutes'))]);
            DB::afterCommit(fn () => app(AttendanceReconciliationService::class)->refreshFromSource(
                $actor, $employeeId, $workDate));

            return true;
        }, 3);

        $report = DailyTcrReport::query()->where('employee_id', $employeeId)->whereDate('work_date', $workDate)
            ->orderByDesc('version')->first();
        $response = $this->present($report, $timezone);
        $response['preparation'] = ['created' => $prepared,
            'reason' => $prepared ? null : ($report !== null ? 'existing_report_preserved' : 'no_submitted_work_summary_with_completed_description')];
        $response['work_evidence'] = $this->workEvidence($actor, $employeeId, $workDate,
            $response['total_minutes'], $report);

        return $response;
    }

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    public function history(User $actor, string $from, string $to, int $perPage): array
    {
        $employeeId = $this->requireEmployee($actor, 'tcr.view.own');
        $page = DailyTcrReport::query()->where('employee_id', $employeeId)
            ->whereBetween('work_date', [$from, $to])->orderByDesc('work_date')->orderByDesc('version')
            ->withSum('entries as total_minutes', 'duration_minutes')
            ->withCount('entries')->paginate($perPage);

        return [
            'data' => $page->getCollection()->map(fn (DailyTcrReport $report): array => [
                'id' => (int) $report->getKey(),
                'work_date' => $report->work_date->toDateString(),
                'work_timezone' => $report->work_timezone,
                'version' => (int) $report->version,
                'status' => $report->status,
                'supersedes_report_id' => $report->supersedes_report_id === null ? null : (int) $report->supersedes_report_id,
                'revision_reason' => $report->revision_reason,
                'entry_count' => (int) $report->entries_count,
                'total_minutes' => (int) ($report->total_minutes ?? 0),
                'submitted_at_utc' => $report->submitted_at_utc?->toIso8601String(),
            ])->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ];
    }

    private function requireEmployee(User $actor, string $permission): int
    {
        abort_unless($this->scope->hasPermission($actor, $permission), 403);
        $employeeId = $this->scope->activeEmployeeId($actor);
        abort_if($employeeId === null, 403);

        return $employeeId;
    }

    private function timezoneFor(int $employeeId, string $workDate): string
    {
        $employee = Employee::query()->findOrFail($employeeId);
        $schedule = $this->schedules->resolve($employee, $workDate);
        $timezone = $schedule['schedule']['timezone'] ?? (string) config('app.business_timezone', 'Asia/Kolkata');
        if (! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw ValidationException::withMessages(['work_date' => 'A valid work timezone is unavailable.']);
        }

        return $timezone;
    }

    private function assertWorkDateIsNotFuture(string $workDate, string $timezone): void
    {
        $localDate = CarbonImmutable::createFromFormat('!Y-m-d', $workDate, $timezone);
        if ($localDate === false || $localDate->toDateString() !== $workDate) {
            throw ValidationException::withMessages(['work_date' => 'Enter a valid local work date.']);
        }
        if ($localDate->greaterThan(CarbonImmutable::now($timezone)->startOfDay())) {
            throw ValidationException::withMessages(['work_date' => 'A TCR draft cannot be created for a future day.']);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @param  bool  $logoutAppend  clock-out append only: the employee's own
     *                              task must not 422 solely for a missing
     *                              project_members row (2026-12-14). The general
     *                              TCR editor keeps the membership requirement.
     * @return list<array<string, mixed>>
     */
    private function normalizeEntries(int $employeeId, string $workDate, string $timezone, array $entries, bool $logoutAppend = false): array
    {
        $memberRows = [];
        $normalized = [];
        $ranges = [];
        $totalMinutes = 0;
        $dayStart = CarbonImmutable::parse($workDate, $timezone)->startOfDay()->utc();
        $dayEnd = CarbonImmutable::parse($workDate, $timezone)->addDay()->startOfDay()->utc();
        $breakIntervals = DB::table('attendance_break_sessions as breaks')
            ->join('attendance_sessions as sessions', 'sessions.id', '=', 'breaks.attendance_session_id')
            ->join('attendance_days as days', 'days.id', '=', 'sessions.attendance_day_id')
            ->where('days.employee_id', $employeeId)->whereDate('days.work_date', $workDate)
            ->where('breaks.status', 'ended')->whereNotNull('breaks.ended_at_utc')
            ->get(['breaks.started_at_utc', 'breaks.ended_at_utc'])
            ->map(fn (object $break): array => [
                CarbonImmutable::parse($break->started_at_utc, 'UTC'), CarbonImmutable::parse($break->ended_at_utc, 'UTC'),
            ])->all();

        foreach ($entries as $index => $entry) {
            $minutes = ((int) $entry['hours'] * 60) + (int) $entry['minutes'];
            $totalMinutes += $minutes;
            if ($minutes < 1 || $minutes > 1440) {
                throw ValidationException::withMessages(["entries.$index.minutes" => 'Entry duration must be between 1 minute and 24 hours.']);
            }

            $projectId = isset($entry['project_id']) ? (int) $entry['project_id'] : null;
            $taskId = isset($entry['project_task_id']) ? (int) $entry['project_task_id'] : null;
            $allocatorId = null;
            $member = null;
            if ($projectId !== null) {
                $member = $this->membershipForDate($employeeId, $projectId, $dayStart, $dayEnd);
                $assignment = null;
                $ownTask = null;
                if ($taskId !== null) {
                    $assignment = DB::table('project_task_assignments as assignments')
                        ->join('project_tasks as tasks', 'tasks.id', '=', 'assignments.project_task_id')
                        ->where('assignments.project_task_id', $taskId)->where('tasks.project_id', $projectId)
                        ->where(function ($query) use ($employeeId, $member): void {
                            $query->where('assignments.employee_id', $employeeId);
                            if ($member !== null && $member->team_id !== null) {
                                $query->orWhere('assignments.team_id', $member->team_id);
                            }
                        })
                        ->where('assignments.effective_from_utc', '<', $dayEnd)
                        ->where(fn ($query) => $query->whereNull('assignments.effective_to_utc')
                            ->orWhere('assignments.effective_to_utc', '>', $dayStart))
                        ->orderByDesc('assignments.effective_from_utc')
                        ->first(['assignments.employee_id', 'assignments.assigned_by_user_id']);
                    if ($assignment === null) {
                        // A task directly assigned to the employee counts even
                        // without a project_task_assignments row covering the
                        // work date (assignment created after the work date,
                        // legacy/seeded tasks): clock-out work summary must
                        // not 422 on the employee's own task (2026-12-14).
                        $ownTask = DB::table('project_tasks')
                            ->where('id', $taskId)->where('project_id', $projectId)
                            ->where('assigned_employee_id', $employeeId)
                            ->first(\App\Support\RequestMemo::hasColumn('project_tasks', 'assigned_by_user_id')
                                ? ['assigned_by_user_id'] : ['id']);
                    }
                }
                $isOwnTask = $ownTask !== null
                    || ($assignment !== null && (int) $assignment->employee_id === $employeeId);
                if ($member === null && ! ($logoutAppend && $taskId !== null && $isOwnTask)) {
                    throw ValidationException::withMessages(["entries.$index.project_id" => 'You were not allocated to this project on that work date.']);
                }
                $project = DB::table('projects')->where('id', $projectId)->first(['id', 'project_manager_employee_id']);
                if ($project === null) {
                    throw ValidationException::withMessages(["entries.$index.project_id" => 'Choose an existing project.']);
                }
                if ($taskId !== null) {
                    if ($assignment !== null) {
                        $allocatorId = $assignment->assigned_by_user_id === null ? null : (int) $assignment->assigned_by_user_id;
                    } elseif ($ownTask !== null) {
                        $allocatorId = ($ownTask->assigned_by_user_id ?? null) === null ? null : (int) $ownTask->assigned_by_user_id;
                    } else {
                        throw ValidationException::withMessages(["entries.$index.project_task_id" => 'Choose a task allocated to you or your project team on that date.']);
                    }
                } elseif ($project->project_manager_employee_id !== null) {
                    $allocatorId = DB::table('employees')->where('id', $project->project_manager_employee_id)->value('user_id');
                }
            } elseif ($taskId !== null) {
                throw ValidationException::withMessages(["entries.$index.project_task_id" => 'A task requires its project.']);
            }

            $startedAt = null;
            if (isset($entry['start_time'])) {
                $startedAt = $this->localStartToUtc($workDate, $entry['start_time'], $timezone, $index);
                $endsAt = $startedAt->addMinutes($minutes);
                $ranges[] = ['index' => $index, 'start' => $startedAt, 'end' => $endsAt];
            }

            $normalized[] = [
                'project_id' => $projectId,
                'project_task_id' => $taskId,
                'work_task_id' => isset($entry['work_task_id']) ? (int) $entry['work_task_id'] : null,
                'allocated_by_user_id' => $allocatorId,
                'work_description' => trim($entry['work_description']),
                'work_completed' => isset($entry['work_completed']) ? trim($entry['work_completed']) : null,
                'started_at_utc' => $startedAt,
                'duration_minutes' => $minutes,
                'additional_allocation' => isset($entry['additional_allocation']) ? trim($entry['additional_allocation']) : null,
                'remarks' => isset($entry['remarks']) ? trim($entry['remarks']) : null,
            ];
        }

        if ($totalMinutes > 1440) {
            throw ValidationException::withMessages(['entries' => 'Daily TCR total cannot exceed 24 hours.']);
        }
        usort($ranges, fn (array $left, array $right): int => $left['start']->getTimestamp() <=> $right['start']->getTimestamp());
        for ($index = 1, $count = count($ranges); $index < $count; $index++) {
            if ($ranges[$index]['start']->lessThan($ranges[$index - 1]['end'])) {
                throw ValidationException::withMessages(["entries.{$ranges[$index]['index']}.start_time" => 'This time overlaps another TCR entry.']);
            }
        }
        foreach ($ranges as $range) {
            foreach ($breakIntervals as [$breakStart, $breakEnd]) {
                if ($range['start']->lessThan($breakEnd) && $breakStart->lessThan($range['end'])) {
                    throw ValidationException::withMessages(["entries.{$range['index']}.start_time" => 'A TCR work interval cannot overlap a recorded break.']);
                }
            }
        }

        return $normalized;
    }

    private function membershipForDate(int $employeeId, int $projectId, CarbonImmutable $dayStart, CarbonImmutable $dayEnd): ?object
    {
        return DB::table('project_members')->where('project_id', $projectId)->where('employee_id', $employeeId)
            ->whereIn('status', ['active', 'ended'])
            ->where('effective_from_utc', '<', $dayEnd)
            ->where(fn ($query) => $query->whereNull('effective_to_utc')->orWhere('effective_to_utc', '>', $dayStart))
            ->orderByDesc('effective_from_utc')->first(['id', 'team_id']);
    }

    private function localStartToUtc(string $workDate, string $time, string $timezoneName, int $index): CarbonImmutable
    {
        $wallTime = $workDate.' '.$time.':00';
        $naive = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $wallTime, new DateTimeZone('UTC'));
        if ($naive === false) {
            throw ValidationException::withMessages(["entries.$index.start_time" => 'Enter a valid start time.']);
        }
        $timestamp = $naive->getTimestamp();
        $timezone = new DateTimeZone($timezoneName);
        $transitions = $timezone->getTransitions($timestamp - 172800, $timestamp + 172800);
        $offsets = $transitions === false ? [$timezone->getOffset($naive)] : array_unique(array_column($transitions, 'offset'));
        $candidates = [];
        foreach ($offsets as $offset) {
            $candidate = (new DateTimeImmutable('@'.($timestamp - $offset)))->setTimezone($timezone);
            if ($candidate->format('Y-m-d H:i:s') === $wallTime) {
                $candidates[$candidate->getTimestamp()] = CarbonImmutable::instance($candidate)->utc();
            }
        }
        if (count($candidates) !== 1) {
            throw ValidationException::withMessages(["entries.$index.start_time" => 'Start time is ambiguous or does not exist in the employee timezone.']);
        }

        return array_values($candidates)[0];
    }

    /** @return array<string, mixed> */
    private function workEvidence(User $actor, int $employeeId, string $workDate, int $claimedMinutes, ?DailyTcrReport $report): array
    {
        $summary = $this->workModes->dailySummary($actor, $employeeId, $workDate);
        $dayId = $summary['attendance_day_id'];
        $sessions = $dayId === null ? collect() : DB::table('attendance_sessions')
            ->where('attendance_day_id', $dayId)->where('status', 'active')
            ->get(['id', 'check_in_at_utc', 'check_out_at_utc']);
        $sessionIds = $sessions->pluck('id')->all();
        $nonSystemIntervals = $sessionIds === [] ? collect() : DB::table('attendance_work_mode_intervals')
            ->whereIn('attendance_session_id', $sessionIds)->where('mode', 'NON_SYSTEM_WORK')
            ->orderBy('started_at_utc')->orderBy('id')
            ->get(['non_system_category', 'description', 'started_at_utc', 'ended_at_utc']);
        $nonSystemDetails = $nonSystemIntervals->map(function (object $interval): array {
            $duration = $interval->ended_at_utc === null ? null
                : CarbonImmutable::parse($interval->ended_at_utc, 'UTC')->getTimestamp()
                    - CarbonImmutable::parse($interval->started_at_utc, 'UTC')->getTimestamp();

            return [
                'category' => $interval->non_system_category,
                'description' => $interval->description,
                'started_at_utc' => CarbonImmutable::parse($interval->started_at_utc, 'UTC')->toIso8601String(),
                'ended_at_utc' => $interval->ended_at_utc === null
                    ? null : CarbonImmutable::parse($interval->ended_at_utc, 'UTC')->toIso8601String(),
                'recorded_seconds' => $duration,
            ];
        })->all();

        $classification = $summary['classification'];
        $activity = $summary['activity'];
        $recordedNetSeconds = (int) $classification['recorded_work_seconds'];
        $difference = ($claimedMinutes * 60) - $recordedNetSeconds;
        $submittedBy = $report === null ? null : DB::table('daily_tcr_reports')->where('id', $report->getKey())->value('submitted_by_user_id');
        $submitted = $report !== null && $report->submitted_at_utc !== null
            && (int) $submittedBy === (int) $actor->getKey()
            && in_array($report->status, ['submitted', 'pending_review', 'clarification_requested', 'approved', 'locked'], true);
        $dailyReconciliation = $this->dailyEvidence->forEmployeeOnWorkDate(
            $actor, $employeeId, $workDate, CarbonImmutable::now('UTC'),
        );
        $entryCount = $report === null ? 0 : DB::table('tcr_entries')->where('daily_tcr_report_id', $report->getKey())->count();
        $rangedEntryCount = $report === null ? 0 : DB::table('tcr_entries')->where('daily_tcr_report_id', $report->getKey())
            ->whereNotNull('started_at_utc')->count();
        $overtimeRequests = DB::table('overtime_requests')->where('employee_id', $employeeId)->whereDate('work_date', $workDate)
            ->orderBy('id')->get(['id', 'status', 'requested_minutes', 'eligible_minutes', 'approved_minutes',
                'planned_start_at_utc', 'planned_end_at_utc']);
        $requestIds = $overtimeRequests->pluck('id')->all();
        $latestOvertimeVersions = $requestIds === [] ? null : DB::table('overtime_work_reports')
            ->whereIn('overtime_request_id', $requestIds)->select('overtime_request_id')
            ->selectRaw('MAX(version) AS version')->groupBy('overtime_request_id');
        $overtimeReports = $latestOvertimeVersions === null ? collect() : DB::table('overtime_work_reports as reports')
            ->joinSub($latestOvertimeVersions, 'latest', function ($join): void {
                $join->on('latest.overtime_request_id', '=', 'reports.overtime_request_id')
                    ->on('latest.version', '=', 'reports.version');
            })->get(['reports.overtime_request_id', 'reports.version', 'reports.status', 'reports.reported_minutes',
                'reports.actual_start_at_utc', 'reports.actual_end_at_utc'])->keyBy('overtime_request_id');
        $overtime = $overtimeRequests->map(function (object $request) use ($overtimeReports): array {
            $report = $overtimeReports->get($request->id);

            return [
                'request_id' => (int) $request->id, 'status' => $request->status,
                'requested_minutes' => (int) $request->requested_minutes,
                'approved_minutes' => $request->approved_minutes === null ? null : (int) $request->approved_minutes,
                'latest_work_report' => $report === null ? null : [
                    'version' => (int) $report->version, 'status' => $report->status,
                    'reported_minutes' => (int) $report->reported_minutes,
                    'recorded_minutes' => $report->status === 'accepted' ? (int) $report->reported_minutes : null,
                    'actual_start_at_utc' => CarbonImmutable::parse($report->actual_start_at_utc, 'UTC')->toIso8601String(),
                    'actual_end_at_utc' => CarbonImmutable::parse($report->actual_end_at_utc, 'UTC')->toIso8601String(),
                ],
            ];
        })->all();

        return [
            'attendance_available' => $dayId !== null,
            'attendance_day_id' => $dayId === null ? null : (int) $dayId,
            'session_count' => $sessions->count(),
            'complete_session_count' => $sessions->filter(fn (object $session): bool => $session->check_in_at_utc !== null
                && $session->check_out_at_utc !== null)->count(),
            'time_classification' => $classification,
            'computer_activity' => $activity,
            'daily_reconciliation' => $dailyReconciliation,
            'non_system_work' => $nonSystemDetails,
            'overtime' => [
                'requests' => $overtime,
                'requested_minutes' => array_sum(array_column($overtime, 'requested_minutes')),
                'approved_minutes' => array_sum(array_map(fn (array $row): int => $row['approved_minutes'] ?? 0, $overtime)),
                'recorded_minutes' => array_sum(array_map(fn (array $row): int => $row['latest_work_report']['recorded_minutes'] ?? 0, $overtime)),
                'counted_again_in_tcr_total' => false,
            ],
            'time_range_coverage' => ['entries_with_start_time' => $rangedEntryCount,
                'entries_without_start_time' => max(0, $entryCount - $rangedEntryCount)],
            'tcr_claimed_seconds' => $claimedMinutes * 60,
            'claimed_minus_net_attendance_seconds' => $difference,
            'manual_review_flag' => $dayId === null || $difference !== 0,
            'employee_confirmed_allocations' => $submitted,
            'productivity_certified' => false,
            'interpretation' => 'Attendance and computer activity are evidence only. A difference may reflect valid offline work and never marks an employee absent or reduces pay.',
        ];
    }

    /** @return array<string, mixed> */
    private function present(?DailyTcrReport $report, string $timezone): array
    {
        if ($report === null) {
            return ['report' => null, 'entries' => [], 'total_minutes' => 0, 'work_timezone' => $timezone];
        }
        $entries = $report->entries()->orderBy('entry_number')->get()->map(function ($entry) use ($timezone): array {
            $duration = (int) $entry->duration_minutes;

            return [
                'id' => (int) $entry->getKey(), 'entry_number' => (int) $entry->entry_number,
                'project_id' => $entry->project_id === null ? null : (int) $entry->project_id,
                'project_task_id' => $entry->project_task_id === null ? null : (int) $entry->project_task_id,
                'work_task_id' => ($entry->work_task_id ?? null) === null ? null : (int) $entry->work_task_id,
                'allocator_user_id' => $entry->allocated_by_user_id === null ? null : (int) $entry->allocated_by_user_id,
                'work_description' => $entry->work_description, 'work_completed' => $entry->work_completed,
                'start_time' => $entry->started_at_utc === null
                    ? null : CarbonImmutable::parse($entry->started_at_utc, 'UTC')->setTimezone($timezone)->format('H:i'),
                'hours' => intdiv($duration, 60), 'minutes' => $duration % 60,
                'additional_allocation' => $entry->additional_allocation, 'remarks' => $entry->remarks,
            ];
        })->all();

        return [
            'report' => ['id' => (int) $report->getKey(), 'work_date' => $report->work_date->toDateString(),
                'work_timezone' => $report->work_timezone, 'version' => (int) $report->version, 'status' => $report->status,
                'supersedes_report_id' => $report->supersedes_report_id === null ? null : (int) $report->supersedes_report_id,
                'revision_reason' => $report->revision_reason],
            'entries' => $entries,
            'total_minutes' => array_sum(array_map(fn (array $entry): int => $entry['hours'] * 60 + $entry['minutes'], $entries)),
        ];
    }
}
