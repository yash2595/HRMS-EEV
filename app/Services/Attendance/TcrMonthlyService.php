<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Models\TcrCorrectionRequest;
use App\Models\TcrMonthlySubmission;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use App\Services\Employees\PolicySettings;
use App\Support\RequestMemo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * TCR monthly flow (Yash spec 2026-12-14).
 *
 * Daily logout work reports accumulate in the employee's OWN account all
 * month (existing mandatory logout summary -> daily TCR draft); they are
 * NOT sent to the TL daily. Overtime keeps its existing immediate-to-TL
 * flow and is untouched here. At month end the employee compiles and
 * submits the full month: it becomes visible to TL + Manager + Admin, all
 * three are notified, and the month locks. Post-submit corrections need a
 * TL-approved correction request.
 *
 * Totals are cross-checked against attendance/tracking time (completed
 * session time minus ended breaks, per work_date); any day whose claimed
 * minutes differ from tracked minutes is flagged `mismatch` in the API
 * and in the Excel/PDF document. A mismatch is a flag for review, never
 * an automatic penalty.
 */
class TcrMonthlyService
{
    public const MONTH_LOCKED_CODE = 'TCR_MONTH_LOCKED';

    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly OrganizationAudit $audit,
        private readonly PolicySettings $policies,
        private readonly NotificationPublisher $notifications,
        private readonly ReportExportService $exports,
    ) {}

    // ------------------------------------------------------------------
    // Own month
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function ownMonth(User $actor, string $month): array
    {
        $employeeId = $this->requireEmployee($actor, 'tcr.view.own');
        $this->assertMonth($month);
        $this->evaluateMissingReportReminder($actor);

        return $this->presentMonth($employeeId, $month);
    }

    /** @return array<string, mixed> */
    public function submitMonth(User $actor, string $month): array
    {
        $employeeId = $this->requireEmployee($actor, 'tcr.manage.own');
        $this->assertMonth($month);
        $today = $this->todayLocal();
        if ($month > $today->format('Y-m')) {
            throw ValidationException::withMessages(['month' => 'A future month cannot be submitted.']);
        }
        if ($month === $today->format('Y-m') && $today->day !== $today->daysInMonth) {
            throw ValidationException::withMessages(['month' => 'The monthly TCR can be submitted at month end (last day of the month onwards).']);
        }

        $submission = DB::transaction(function () use ($actor, $employeeId, $month): TcrMonthlySubmission {
            Employee::query()->whereKey($employeeId)->active()->whereNull('employment_ended_at')
                ->lockForUpdate()->first() ?? abort(403);
            // Last-day guard: submitting while the last working day is
            // still running (or any session in the month is still open)
            // would lock the month before that day's clock-out summary
            // and tracked minutes exist. Checked under the employee
            // lock so a concurrent clock-in cannot slip past.
            $this->assertMonthDayEnded($month);
            if ($this->hasOpenSessionInMonth($employeeId, $month)) {
                throw ValidationException::withMessages(['month' => 'A work session in this month is still open. Clock out first, then submit the monthly TCR.']);
            }
            $existing = TcrMonthlySubmission::query()->where('employee_id', $employeeId)
                ->where('month', $month)->lockForUpdate()->first();
            if ($existing !== null && $existing->status !== 'draft') {
                throw new ConflictHttpException('This month is already submitted and locked.');
            }
            $compiled = $this->compile($employeeId, $month);
            $now = CarbonImmutable::now('UTC');
            $attributes = [
                'status' => 'submitted',
                'submitted_by_user_id' => $actor->getKey(),
                'submitted_at_utc' => $now,
                'deadline_date' => $this->deadlineFor($month)->toDateString(),
                'total_minutes' => $compiled['totals']['total_minutes'],
                'tracked_minutes' => $compiled['totals']['tracked_minutes'],
                'mismatch' => $compiled['totals']['mismatch'],
                'updated_at' => $now,
            ];
            if ($existing === null) {
                $submission = TcrMonthlySubmission::query()->forceCreate(array_merge($attributes, [
                    'employee_id' => $employeeId, 'month' => $month, 'created_at' => $now,
                ]));
            } else {
                $existing->forceFill($attributes)->save();
                $submission = $existing;
            }
            $this->audit->record($actor, 'tcr.monthly.submitted', 'tcr_monthly_submission',
                (int) $submission->getKey(), ['status' => 'draft'],
                ['status' => 'submitted', 'month' => $month,
                    'total_minutes' => $attributes['total_minutes'],
                    'tracked_minutes' => $attributes['tracked_minutes'],
                    'mismatch' => $attributes['mismatch']]);

            return $submission;
        }, 3);

        $this->notifyMonthlyReviewers($actor, $employeeId, $submission);

        // Master Drive copies of the submitted Excel + PDF (Admin-only,
        // append-only, queued). No-op while disabled; never blocks submit.
        app(\App\Services\Drive\EmployeeDriveSyncService::class)
            ->queueTcrSubmission($submission, $actor);

        return $this->presentMonth($employeeId, $month);
    }

    // ------------------------------------------------------------------
    // Reviewer views (TL team / Manager subtree / Admin org-wide)
    // ------------------------------------------------------------------

    /** @return array{data: list<array<string, mixed>>} */
    public function reviewList(User $actor, string $month): array
    {
        $this->assertMonth($month);
        $employeeIds = $this->reviewerEmployeeIds($actor);
        $ownEmployeeId = $this->scope->activeEmployeeId($actor);

        $rows = TcrMonthlySubmission::query()
            ->where('month', $month)->whereIn('status', ['submitted', 'locked'])
            ->whereIn('employee_id', $employeeIds)
            ->when($ownEmployeeId !== null, fn ($query) => $query->where('employee_id', '!=', $ownEmployeeId))
            ->orderBy('submitted_at_utc')->orderBy('id')->get();

        $summaries = $this->employeeSummaries(
            $rows->map(static fn (TcrMonthlySubmission $row): int => (int) $row->employee_id)->all());

        return ['data' => $rows->map(fn (TcrMonthlySubmission $row): array => array_merge(
            $summaries[(int) $row->employee_id],
            [
                'submission_id' => (int) $row->getKey(),
                'month' => $row->month,
                'status' => $row->status,
                'submitted_at' => $row->submitted_at_utc?->toIso8601String(),
                'total_minutes' => (int) $row->total_minutes,
                'tracked_minutes' => (int) $row->tracked_minutes,
                'mismatch' => (bool) $row->mismatch,
            ],
        ))->all()];
    }

    /** @return array<string, mixed> */
    public function reviewDetail(User $actor, int $employeeId, string $month): array
    {
        $this->assertMonth($month);
        $this->assertReviewerScope($actor, $employeeId);
        $submission = $this->submittedRow($employeeId, $month);
        abort_if($submission === null, 404);

        $present = $this->presentMonth($employeeId, $month);
        $present['employee'] = $this->employeeSummary($employeeId);

        return $present;
    }

    // ------------------------------------------------------------------
    // Export (Excel / PDF)
    // ------------------------------------------------------------------

    /** @return array{contents: string, filename: string, mime: string} */
    public function export(User $actor, string $month, string $format, ?int $employeeId): array
    {
        $this->assertMonth($month);
        $ownEmployeeId = $this->scope->activeEmployeeId($actor);
        if ($employeeId === null || $employeeId === $ownEmployeeId) {
            $employeeId = $this->requireEmployee($actor, 'tcr.view.own');
        } else {
            $this->assertReviewerScope($actor, $employeeId);
            abort_if($this->submittedRow($employeeId, $month) === null, 404);
        }

        $compiled = $this->compile($employeeId, $month);
        $employee = $this->employeeSummary($employeeId);
        $submission = $this->submissionRow($employeeId, $month);
        $headers = ['Date', 'Day status', 'Work / task', 'Work completed', 'Minutes',
            'Day total minutes', 'Tracked minutes', 'Mismatch'];
        $rows = [];
        foreach ($compiled['days'] as $day) {
            if ($day['entries'] === []) {
                $rows[] = [$day['date'], $day['status'], '', '', 0,
                    $day['total_minutes'], $day['tracked_minutes'], $day['mismatch'] ? 'YES' : ''];
                continue;
            }
            foreach ($day['entries'] as $index => $entry) {
                $rows[] = [
                    $index === 0 ? $day['date'] : '',
                    $index === 0 ? $day['status'] : '',
                    $entry['work_description'],
                    $entry['work_completed'] ?? '',
                    $entry['duration_minutes'],
                    $index === 0 ? $day['total_minutes'] : '',
                    $index === 0 ? $day['tracked_minutes'] : '',
                    $index === 0 && $day['mismatch'] ? 'YES' : '',
                ];
            }
        }
        $totals = $compiled['totals'];
        $rows[] = ['', '', 'MONTH TOTAL', '', $totals['total_minutes'],
            $totals['total_minutes'], $totals['tracked_minutes'], $totals['mismatch'] ? 'YES' : ''];
        $rows[] = ['', '', 'Filled days: '.$totals['filled_days'].' | Missing days: '.$totals['missing_days']
            .' | No-work days: '.$totals['no_work_days']
            .($totals['mismatch'] ? ' | MISMATCH: claimed time differs from attendance/tracking time — flagged for review' : ' | Totals match attendance/tracking time'),
            '', '', '', '', ''];

        $title = 'Monthly TCR '.$month.' — '.($employee['employee_name'] ?? 'Employee')
            .' ('.($employee['employee_number'] ?? '').')'
            .($submission !== null && $submission->status !== 'draft'
                ? ' — submitted '.$submission->submitted_at_utc?->toDateString() : ' — draft');
        $note = 'Generated '.CarbonImmutable::now('UTC')->toDateTimeString().' UTC. '
            .'Tracked minutes = completed attendance session time minus breaks. '
            .'Mismatch = claimed minutes differ from tracked minutes (review flag only).';

        if ($format === 'pdf') {
            return ['contents' => $this->exports->pdf($title, $headers, $rows, $note),
                'filename' => 'monthly-tcr-'.$month.'-'.$employeeId.'.pdf', 'mime' => 'application/pdf'];
        }

        return ['contents' => $this->exports->xlsx($headers, $rows, 'Monthly TCR '.$month, $title.' — '.$note),
            'filename' => 'monthly-tcr-'.$month.'-'.$employeeId.'.xlsx',
            'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
    }

    // ------------------------------------------------------------------
    // Correction requests (post-submit, TL-approved)
    // ------------------------------------------------------------------

    /**
     * @param  list<array<string, mixed>>  $changes
     * @return array<string, mixed>
     */
    public function createCorrectionRequest(User $actor, string $month, string $reason, array $changes): array
    {
        $employeeId = $this->requireEmployee($actor, 'tcr.manage.own');
        $this->assertMonth($month);
        $submission = $this->submittedRow($employeeId, $month);
        if ($submission === null) {
            throw ValidationException::withMessages(['month' => 'TCR_MONTH_NOT_SUBMITTED: corrections apply only after the month is submitted. Edit the daily entries directly instead.']);
        }
        $normalized = $this->normalizeChanges($month, $changes);

        $request = DB::transaction(function () use ($actor, $employeeId, $month, $reason, $normalized, $submission): TcrCorrectionRequest {
            $now = CarbonImmutable::now('UTC');
            $request = TcrCorrectionRequest::query()->forceCreate([
                'tcr_monthly_submission_id' => $submission->getKey(),
                'employee_id' => $employeeId, 'month' => $month,
                'requested_by_user_id' => $actor->getKey(),
                'reason' => trim($reason), 'changes' => $normalized, 'status' => 'pending',
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'tcr.monthly.correction_requested', 'tcr_correction_request',
                (int) $request->getKey(), null,
                ['month' => $month, 'days' => array_column($normalized, 'date')]);

            return $request;
        }, 3);

        // Notify whoever can actually decide: the TL normally; when there is
        // no TL other than the employee themselves, the fallback Manager/Admin.
        $recipients = []; // user_id => permission
        $tlUserId = $this->notifications->assignedTeamReviewer($employeeId, 'tcr.review.team');
        if ($tlUserId !== null && $tlUserId !== (int) $actor->getKey()) {
            $recipients[$tlUserId] = 'tcr.review.team';
        } else {
            foreach ($this->reportingAncestors($employeeId) as $ancestor) {
                $user = User::query()->find($ancestor['user_id']);
                if ($user !== null && $user->canCompleteAuthentication()
                    && $user->roles()->whereHas('permissions', fn ($q) => $q->where('name', 'tcr.review.direct'))->exists()) {
                    $recipients[$ancestor['user_id']] = 'tcr.review.direct';
                    break;
                }
            }
            $admins = User::query()->where('account_status', 'active')
                ->whereHas('roles', fn ($roles) => $roles->where('name', 'Admin')
                    ->whereHas('permissions', fn ($q) => $q->where('name', 'tcr.review.all')))
                ->orderBy('id')->get();
            foreach ($admins as $admin) {
                if ($admin->canCompleteAuthentication()) {
                    $recipients[(int) $admin->getKey()] ??= 'tcr.review.all';
                }
            }
            unset($recipients[(int) $actor->getKey()]);
        }
        foreach ($recipients as $userId => $permission) {
            $this->notifications->publish((int) $userId, 'tcr.monthly.correction_requested', 'tcr',
                'tcr_correction_request', (int) $request->getKey(),
                'Monthly TCR correction requested',
                $actor->name.' requested a correction to the submitted '.$month.' TCR. Please review it.',
                'tcr-correction-'.$request->getKey(), $permission,
                ['employee_id' => $employeeId, 'month' => $month]);
        }

        return $this->presentCorrection($request);
    }

    /** @return array{data: list<array<string, mixed>>} */
    public function ownCorrectionRequests(User $actor, string $month): array
    {
        $employeeId = $this->requireEmployee($actor, 'tcr.view.own');
        $this->assertMonth($month);
        $rows = TcrCorrectionRequest::query()->where('employee_id', $employeeId)
            ->where('month', $month)->orderByDesc('id')->get();

        return ['data' => $rows->map(fn (TcrCorrectionRequest $row): array => $this->presentCorrection($row))->all()];
    }

    /**
     * Reviewer queue: pending correction requests this actor can decide
     * right now, oldest first. The decidable set is exactly the decide
     * rule (assertCorrectionDecider): the employee's TL decides; a
     * Manager (tcr.review.direct) or Admin (tcr.review.all) is only a
     * fallback when the employee has no TL other than themselves (a
     * TL's own correction therefore lands in the Manager/Admin queue).
     * Self-requests are excluded (self-approval is always denied), so
     * a TL never sees their own correction here. An actor who can
     * decide nothing gets an empty list, not an error.
     *
     * @return array{data: list<array<string, mixed>>, meta: array{count: int}}
     */
    public function pendingCorrectionRequestsForReviewer(User $actor): array
    {
        if (! RequestMemo::hasTable('tcr_correction_requests')) {
            return ['data' => [], 'meta' => ['count' => 0]];
        }
        $candidateIds = $this->correctionDeciderCandidateEmployeeIds($actor);
        if ($candidateIds !== null && $candidateIds === []) {
            return ['data' => [], 'meta' => ['count' => 0]];
        }

        $query = TcrCorrectionRequest::query()
            ->join('employees as correction_employees', 'correction_employees.id', '=', 'tcr_correction_requests.employee_id')
            ->leftJoin('users as correction_users', 'correction_users.id', '=', 'correction_employees.user_id')
            ->where('tcr_correction_requests.status', 'pending')
            // Self excluded both ways decideCorrectionRequest denies it:
            // the requester and the employee whose month it is.
            ->where('tcr_correction_requests.requested_by_user_id', '!=', (int) $actor->getKey())
            ->where(fn ($q) => $q->whereNull('correction_employees.user_id')
                ->orWhere('correction_employees.user_id', '!=', (int) $actor->getKey()))
            ->orderBy('tcr_correction_requests.created_at')
            ->orderBy('tcr_correction_requests.id')
            // Bounded scan; the exact decide rule is applied per row
            // below (a Manager/Admin candidate row is dropped when the
            // employee does have a TL other than themselves). 500
            // pending is far beyond this company's queue; the first
            // 100 decidable are returned.
            ->limit(500)
            ->select([
                'tcr_correction_requests.*',
                'correction_employees.employee_number as queue_employee_number',
                'correction_users.name as queue_employee_name',
            ]);
        if ($candidateIds !== null) {
            $query->whereIn('tcr_correction_requests.employee_id', $candidateIds);
        }

        $data = [];
        foreach ($query->get() as $request) {
            if (! $this->canDecideCorrection($actor, (int) $request->employee_id)) {
                continue;
            }
            $data[] = [
                ...$this->presentCorrection($request),
                'employee_name' => $request->getAttribute('queue_employee_name'),
                'employee_number' => $request->getAttribute('queue_employee_number'),
                'changes_summary' => $this->changesSummary((array) $request->changes),
            ];
            if (count($data) >= 100) {
                break;
            }
        }

        return ['data' => $data, 'meta' => ['count' => count($data)]];
    }

    /** @return array<string, mixed> */
    public function decideCorrectionRequest(User $actor, int $requestId, bool $approve, ?string $reason): array
    {
        $identity = TcrCorrectionRequest::query()->whereKey($requestId)->firstOrFail();
        $employeeId = (int) $identity->employee_id;
        // Self-approval is always denied, even for a TL/Admin correcting
        // their own month.
        $employeeUserId = Employee::query()->whereKey($employeeId)->value('user_id');
        abort_if((int) $identity->requested_by_user_id === (int) $actor->getKey()
            || ($employeeUserId !== null && (int) $employeeUserId === (int) $actor->getKey()), 403);
        $this->assertCorrectionDecider($actor, $employeeId);

        $request = DB::transaction(function () use ($actor, $requestId, $approve, $reason, $employeeId): TcrCorrectionRequest {
            $request = TcrCorrectionRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();
            if ($request->status !== 'pending') {
                throw new ConflictHttpException('This correction request is already decided.');
            }
            $now = CarbonImmutable::now('UTC');
            if ($approve) {
                $this->applyChanges($actor, $employeeId, (string) $request->month, (array) $request->changes);
                // Re-compile so the submission snapshot matches the
                // corrected entries exactly.
                $compiled = $this->compile($employeeId, (string) $request->month);
                TcrMonthlySubmission::query()->whereKey($request->tcr_monthly_submission_id)
                    ->update(['total_minutes' => $compiled['totals']['total_minutes'],
                        'tracked_minutes' => $compiled['totals']['tracked_minutes'],
                        'mismatch' => $compiled['totals']['mismatch'], 'updated_at' => $now]);
            }
            $request->forceFill([
                'status' => $approve ? 'approved' : 'rejected',
                'decided_by_user_id' => $actor->getKey(),
                'decision_reason' => $reason === null ? null : trim($reason),
                'decided_at_utc' => $now, 'updated_at' => $now,
            ])->save();
            $this->audit->record($actor,
                $approve ? 'tcr.monthly.correction_approved' : 'tcr.monthly.correction_rejected',
                'tcr_correction_request', (int) $request->getKey(),
                ['status' => 'pending'],
                ['status' => $request->status, 'month' => $request->month, 'reason' => $reason]);

            return $request;
        }, 3);

        if ($employeeUserId !== null) {
            $this->notifications->publish((int) $employeeUserId,
                $approve ? 'tcr.monthly.correction_approved' : 'tcr.monthly.correction_rejected', 'tcr',
                'tcr_correction_request', (int) $request->getKey(),
                $approve ? 'Monthly TCR correction approved' : 'Monthly TCR correction rejected',
                'Your '.$request->month.' TCR correction request was '.($approve ? 'approved and applied.' : 'rejected.')
                    .($reason !== null && trim($reason) !== '' ? ' Reason: '.trim($reason) : ''),
                'tcr-correction-decided-'.$request->getKey(), 'tcr.view.own',
                ['month' => $request->month]);
        }

        return $this->presentCorrection($request);
    }

    // ------------------------------------------------------------------
    // Lock + missing-report reminder (used by daily edit / lazy loads)
    // ------------------------------------------------------------------

    /** Block daily edits once the month is submitted/locked (422, clear code). */
    public function assertDayEditable(int $employeeId, string $workDate): void
    {
        if (! RequestMemo::hasTable('tcr_monthly_submissions')) {
            return;
        }
        $month = substr($workDate, 0, 7);
        $locked = TcrMonthlySubmission::query()->where('employee_id', $employeeId)
            ->where('month', $month)->whereIn('status', ['submitted', 'locked'])->exists();
        if ($locked) {
            throw ValidationException::withMessages(['month_locked' => self::MONTH_LOCKED_CODE
                .': the '.$month.' monthly TCR is already submitted and locked. Raise a correction request instead.']);
        }
    }

    public function isMonthLocked(int $employeeId, string $month): bool
    {
        return RequestMemo::hasTable('tcr_monthly_submissions')
            && $this->submittedRow($employeeId, $month) !== null;
    }

    /**
     * Missing logout report -> next-day reminder to the employee.
     * Render free has no scheduler, so this is evaluated lazily on
     * dashboard/login/monthly loads (like idle alerts) and deduped per
     * employee+day by the notification idempotency key. Only yesterday
     * (employee-local) is checked: worked (completed session) but no TCR
     * entries for that day. Never throws into the caller's request.
     */
    public function evaluateMissingReportReminder(User $actor): void
    {
        try {
            if (! RequestMemo::hasTable('tcr_monthly_submissions')
                || ! RequestMemo::hasTable('notifications')) {
                return;
            }
            $employeeId = $this->scope->activeEmployeeId($actor);
            if ($employeeId === null) {
                return;
            }
            $yesterday = $this->todayLocal()->subDay()->toDateString();
            if ($this->isMonthLocked($employeeId, substr($yesterday, 0, 7))) {
                return;
            }
            $worked = DB::table('attendance_days as days')
                ->join('attendance_sessions as sessions', 'sessions.attendance_day_id', '=', 'days.id')
                ->where('days.employee_id', $employeeId)->whereDate('days.work_date', $yesterday)
                ->where('sessions.status', 'active')->whereNotNull('sessions.check_out_at_utc')
                ->exists();
            if (! $worked) {
                return;
            }
            $hasEntries = DB::table('daily_tcr_reports as reports')
                ->join('tcr_entries as entries', 'entries.daily_tcr_report_id', '=', 'reports.id')
                ->where('reports.employee_id', $employeeId)->whereDate('reports.work_date', $yesterday)
                ->exists();
            if ($hasEntries) {
                return;
            }
            $this->notifications->publish((int) $actor->getKey(), 'tcr.daily.missing_report', 'tcr',
                'daily_tcr_report', $employeeId,
                'Yesterday\'s work report is missing',
                'You worked on '.$yesterday.' but no logout work report was filled. Please fill it from your TCR page — it compiles into your monthly report.',
                'tcr-missing-'.$employeeId.'-'.$yesterday, 'tcr.view.own',
                ['work_date' => $yesterday]);
        } catch (\Throwable $exception) {
            Log::warning('tcr.missing_reminder_failed', ['exception_class' => $exception::class]);
        }
    }

    // ------------------------------------------------------------------
    // Compile / present
    // ------------------------------------------------------------------

    /**
     * @return array{days: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function compile(int $employeeId, string $month): array
    {
        $this->assertMonth($month);
        $first = CarbonImmutable::createFromFormat('!Y-m-d', $month.'-01');
        $last = $first->endOfMonth();
        $from = $first->toDateString();
        $to = $last->toDateString();

        // Latest daily report version per work_date.
        $reports = DB::table('daily_tcr_reports')->where('employee_id', $employeeId)
            ->whereBetween('work_date', [$from, $to])
            ->orderBy('work_date')->orderByDesc('version')->orderByDesc('id')
            ->get(['id', 'work_date', 'status', 'version']);
        $latestByDate = [];
        foreach ($reports as $report) {
            $date = substr((string) $report->work_date, 0, 10);
            $latestByDate[$date] ??= $report;
        }
        $reportIds = array_map(static fn (object $r): int => (int) $r->id, array_values($latestByDate));
        $hasWorkTask = RequestMemo::hasColumn('tcr_entries', 'work_task_id');
        $entryColumns = ['id', 'daily_tcr_report_id', 'entry_number', 'project_id', 'project_task_id',
            'work_description', 'work_completed', 'duration_minutes', 'remarks'];
        if ($hasWorkTask) {
            $entryColumns[] = 'work_task_id';
        }
        $entriesByReport = $reportIds === [] ? collect() : DB::table('tcr_entries')
            ->whereIn('daily_tcr_report_id', $reportIds)->orderBy('entry_number')
            ->get($entryColumns)->groupBy('daily_tcr_report_id');

        $trackedByDate = $this->trackedMinutesByDate($employeeId, $from, $to);

        $days = [];
        $totals = ['total_minutes' => 0, 'tracked_minutes' => 0, 'mismatch' => false,
            'filled_days' => 0, 'missing_days' => 0, 'no_work_days' => 0];
        for ($day = $first; $day->lessThanOrEqualTo($last); $day = $day->addDay()) {
            $date = $day->toDateString();
            $report = $latestByDate[$date] ?? null;
            $entries = $report === null ? [] : ($entriesByReport->get((int) $report->id) ?? collect())
                ->map(static fn (object $entry): array => [
                    'id' => (int) $entry->id,
                    'entry_number' => (int) $entry->entry_number,
                    'project_id' => $entry->project_id === null ? null : (int) $entry->project_id,
                    'project_task_id' => $entry->project_task_id === null ? null : (int) $entry->project_task_id,
                    'work_task_id' => ($entry->work_task_id ?? null) === null ? null : (int) $entry->work_task_id,
                    'work_description' => $entry->work_description,
                    'work_completed' => $entry->work_completed,
                    'duration_minutes' => (int) $entry->duration_minutes,
                    'remarks' => $entry->remarks,
                ])->values()->all();
            $totalMinutes = array_sum(array_column($entries, 'duration_minutes'));
            $tracked = $trackedByDate[$date] ?? ['minutes' => 0, 'worked' => false];
            $status = $entries !== [] ? 'filled' : ($tracked['worked'] ? 'missing' : 'no_work');
            $mismatch = $totalMinutes !== $tracked['minutes'];
            $days[] = [
                'date' => $date, 'status' => $status, 'entries' => $entries,
                'total_minutes' => $totalMinutes, 'tracked_minutes' => $tracked['minutes'],
                'mismatch' => $mismatch,
            ];
            $totals['total_minutes'] += $totalMinutes;
            $totals['tracked_minutes'] += $tracked['minutes'];
            $totals['mismatch'] = $totals['mismatch'] || $mismatch;
            $totals[$status === 'filled' ? 'filled_days' : ($status === 'missing' ? 'missing_days' : 'no_work_days')]++;
        }

        return ['days' => $days, 'totals' => $totals];
    }

    /** @return array<string, mixed> */
    private function presentMonth(int $employeeId, string $month): array
    {
        $compiled = $this->compile($employeeId, $month);
        $submission = $this->submissionRow($employeeId, $month);
        $submitted = $submission !== null && $submission->status !== 'draft';
        $deadline = $this->deadlineFor($month);
        $today = $this->todayLocal();
        $canSubmit = ! $submitted && $month <= $today->format('Y-m')
            && ($month < $today->format('Y-m') || $today->day === $today->daysInMonth)
            && $this->monthDayEnded($month)
            && ! $this->hasOpenSessionInMonth($employeeId, $month);

        return [
            'month' => $month,
            'employee_id' => $employeeId,
            'days' => $compiled['days'],
            'totals' => $compiled['totals'],
            'submission' => [
                'id' => $submission === null ? null : (int) $submission->getKey(),
                'status' => $submitted ? $submission->status : 'draft',
                'submitted_at' => $submitted ? $submission->submitted_at_utc?->toIso8601String() : null,
                'deadline' => $deadline->toDateString(),
                'overdue' => ! $submitted && $today->greaterThan($deadline),
                'locked' => $submitted,
            ],
            'can_submit' => $canSubmit,
            'can_edit' => ! $submitted,
        ];
    }

    /**
     * Tracked minutes per work_date = completed session time minus ended
     * breaks (the attendance/tracking cross-check source).
     *
     * C8 (2026-12-16 hardening): sessions and breaks are UNIONED and
     * breaks are clipped to the session union before subtraction, so
     * overlapping sessions never double-count and overlapping/outside
     * breaks never erase valid time. Minutes FLOOR the net seconds
     * (same direction as overtime): 09:00:00-18:00:30 is 540 tracked
     * minutes, matching a 540-minute claim, not 541.
     *
     * @return array<string, array{minutes: int, worked: bool}>
     */
    private function trackedMinutesByDate(int $employeeId, string $from, string $to): array
    {
        $sessions = DB::table('attendance_days as days')
            ->join('attendance_sessions as sessions', 'sessions.attendance_day_id', '=', 'days.id')
            ->where('days.employee_id', $employeeId)->whereBetween('days.work_date', [$from, $to])
            ->where('sessions.status', 'active')
            ->whereNotNull('sessions.check_in_at_utc')->whereNotNull('sessions.check_out_at_utc')
            ->get(['days.work_date', 'sessions.id as session_id',
                'sessions.check_in_at_utc', 'sessions.check_out_at_utc']);
        if ($sessions->isEmpty()) {
            return [];
        }
        $breaksBySession = DB::table('attendance_break_sessions')
            ->whereIn('attendance_session_id', $sessions->pluck('session_id')->all())
            ->where('status', 'ended')->whereNotNull('ended_at_utc')
            ->get(['attendance_session_id', 'started_at_utc', 'ended_at_utc'])
            ->groupBy('attendance_session_id');

        $sessionsByDate = [];
        $breaksByDate = [];
        foreach ($sessions as $session) {
            $date = substr((string) $session->work_date, 0, 10);
            $sessionsByDate[$date][] = [
                CarbonImmutable::parse($session->check_in_at_utc, 'UTC')->getTimestamp(),
                CarbonImmutable::parse($session->check_out_at_utc, 'UTC')->getTimestamp(),
            ];
            foreach ($breaksBySession->get($session->session_id) ?? [] as $break) {
                $breaksByDate[$date][] = [
                    CarbonImmutable::parse($break->started_at_utc, 'UTC')->getTimestamp(),
                    CarbonImmutable::parse($break->ended_at_utc, 'UTC')->getTimestamp(),
                ];
            }
        }

        $byDate = [];
        foreach ($sessionsByDate as $date => $dateSessions) {
            $byDate[$date] = [
                'minutes' => self::netTrackedMinutes($dateSessions, $breaksByDate[$date] ?? []),
                'worked' => true,
            ];
        }

        return $byDate;
    }

    /**
     * Net tracked minutes: union(sessions) minus union(breaks clipped
     * to the session union), floored to whole minutes.
     *
     * @param  list<array{0: int, 1: int}>  $sessions  [startTs, endTs]
     * @param  list<array{0: int, 1: int}>  $breaks  [startTs, endTs]
     */
    public static function netTrackedMinutes(array $sessions, array $breaks): int
    {
        $sessionUnion = self::unionIntervals($sessions);
        $clippedBreaks = [];
        foreach ($breaks as [$breakStart, $breakEnd]) {
            foreach ($sessionUnion as [$sessionStart, $sessionEnd]) {
                $start = max($breakStart, $sessionStart);
                $end = min($breakEnd, $sessionEnd);
                if ($end > $start) {
                    $clippedBreaks[] = [$start, $end];
                }
            }
        }
        $seconds = self::unionSeconds($sessionUnion) - self::unionSeconds(self::unionIntervals($clippedBreaks));

        return intdiv(max(0, $seconds), 60);
    }

    /**
     * @param  list<array{0: int, 1: int}>  $intervals
     * @return list<array{0: int, 1: int}>
     */
    private static function unionIntervals(array $intervals): array
    {
        $intervals = array_values(array_filter($intervals, static fn (array $i): bool => $i[1] > $i[0]));
        usort($intervals, static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
        $union = [];
        foreach ($intervals as [$start, $end]) {
            $last = array_key_last($union);
            if ($last !== null && $start <= $union[$last][1]) {
                $union[$last][1] = max($union[$last][1], $end);
            } else {
                $union[] = [$start, $end];
            }
        }

        return $union;
    }

    /** @param list<array{0: int, 1: int}> $union */
    private static function unionSeconds(array $union): int
    {
        return array_sum(array_map(static fn (array $i): int => $i[1] - $i[0], $union));
    }

    // ------------------------------------------------------------------
    // Hierarchy / recipients
    // ------------------------------------------------------------------

    /** @return list<int> employee ids visible to the reviewer (any held review scope) */
    private function reviewerEmployeeIds(User $actor): array
    {
        $ids = [];
        $anyPermission = false;
        foreach ($this->reviewScopes($actor) as [$permission, $scopes]) {
            $anyPermission = true;
            $ids = array_merge($ids, $this->scope->employees($actor, $permission, $scopes)
                ->pluck('employees.id')->map(static fn ($id): int => (int) $id)->all());
        }
        abort_unless($anyPermission, 403);

        return array_values(array_unique($ids));
    }

    private function assertReviewerScope(User $actor, int $employeeId): void
    {
        foreach ($this->reviewScopes($actor) as [$permission, $scopes]) {
            if ($this->scope->containsEmployee($actor, $permission, $employeeId, $scopes)) {
                return;
            }
        }
        // Cross-team / out-of-subtree: 404, no existence leak.
        abort(404);
    }

    /** @return list<array{string, list<string>}> */
    private function reviewScopes(User $actor): array
    {
        $scopes = [];
        if ($this->scope->hasPermission($actor, 'tcr.review.team')) {
            $scopes[] = ['tcr.review.team', ['shared_teams']];
        }
        if ($this->scope->hasPermission($actor, 'tcr.review.direct')) {
            $scopes[] = ['tcr.review.direct', ['direct_reports', 'indirect_reports']];
        }
        if ($this->scope->hasPermission($actor, 'tcr.review.all')) {
            $scopes[] = ['tcr.review.all', ['organization']];
        }

        return $scopes;
    }

    /**
     * Correction decider = the employee's TL; fallback Manager/Admin
     * only when no (other-person) TL exists.
     */
    private function assertCorrectionDecider(User $actor, int $employeeId): void
    {
        abort_unless($this->canDecideCorrection($actor, $employeeId), 404);
    }

    /** The exact decide rule, shared by the decision and the reviewer queue. */
    private function canDecideCorrection(User $actor, int $employeeId): bool
    {
        $employeeUserId = Employee::query()->whereKey($employeeId)->value('user_id');
        // Self-approval is always denied (decideCorrectionRequest also
        // 403s it; the queue excludes self rows as well).
        if ($employeeUserId !== null && (int) $employeeUserId === (int) $actor->getKey()) {
            return false;
        }
        $tlUserId = $this->notifications->assignedTeamReviewer($employeeId, 'tcr.review.team');
        // A TL who leads their own team is their own reviewer: that
        // counts as no TL, otherwise nobody could ever decide their
        // correction (self-approval is denied). The Manager/Admin
        // fallback below then applies, exactly as for an employee
        // with no TL at all.
        if ($tlUserId !== null
            && ($employeeUserId === null || $tlUserId !== (int) $employeeUserId)) {
            return $tlUserId === (int) $actor->getKey();
        }
        foreach ([['tcr.review.direct', ['direct_reports', 'indirect_reports']],
            ['tcr.review.all', ['organization']]] as [$permission, $scopes]) {
            if ($this->scope->hasPermission($actor, $permission)
                && $this->scope->containsEmployee($actor, $permission, $employeeId, $scopes)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Employee ids whose pending corrections could be decidable by this
     * actor (superset of the exact rule, used to scope the queue query):
     * members of teams the actor leads, plus reporting descendants for a
     * Manager (which includes a TL whose own correction falls back to
     * that Manager). Null means organization-wide (Admin,
     * tcr.review.all). Rows are still filtered by
     * canDecideCorrection() afterwards.
     *
     * @return list<int>|null
     */
    private function correctionDeciderCandidateEmployeeIds(User $actor): ?array
    {
        if ($this->scope->hasPermission($actor, 'tcr.review.all')) {
            return null;
        }
        $ids = [];
        if (RequestMemo::hasTable('team_members') && RequestMemo::hasTable('teams')
            && RequestMemo::hasTable('team_lead_assignments')) {
            $at = CarbonImmutable::now('UTC');
            $ids = DB::table('team_lead_assignments as leadership')
                ->join('employees as leaders', 'leaders.id', '=', 'leadership.employee_id')
                ->join('teams', 'teams.id', '=', 'leadership.team_id')
                ->join('team_members as members', 'members.team_id', '=', 'leadership.team_id')
                ->where('leaders.user_id', (int) $actor->getKey())
                ->where('leadership.status', 'active')->where('leadership.effective_from', '<=', $at)
                ->where(fn ($q) => $q->whereNull('leadership.effective_to')->orWhere('leadership.effective_to', '>', $at))
                ->where('teams.status', 'active')->whereNull('teams.deleted_at')
                ->where('members.status', 'active')->where('members.effective_from', '<=', $at)
                ->where(fn ($q) => $q->whereNull('members.effective_to')->orWhere('members.effective_to', '>', $at))
                ->pluck('members.employee_id')
                ->map(static fn ($id): int => (int) $id)->all();
        }
        if ($this->scope->hasPermission($actor, 'tcr.review.direct')) {
            $ids = array_merge($ids, $this->scope->descendantEmployeeIds($actor));
        }

        return array_values(array_unique($ids));
    }

    /**
     * Compact summary of a correction's day changes for queue display.
     *
     * @param  list<array<string, mixed>>  $changes
     * @return array{days: int, dates: list<string>, entries_count: int, total_minutes: int}
     */
    private function changesSummary(array $changes): array
    {
        $dates = [];
        $entriesCount = 0;
        $totalMinutes = 0;
        foreach ($changes as $change) {
            if (! is_array($change)) {
                continue;
            }
            if (is_string($change['date'] ?? null)) {
                $dates[] = $change['date'];
            }
            foreach ((array) ($change['entries'] ?? []) as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $entriesCount++;
                $totalMinutes += isset($entry['duration_minutes'])
                    ? (int) $entry['duration_minutes']
                    : ((int) ($entry['hours'] ?? 0) * 60) + (int) ($entry['minutes'] ?? 0);
            }
        }
        sort($dates);

        return ['days' => count($dates), 'dates' => $dates,
            'entries_count' => $entriesCount, 'total_minutes' => $totalMinutes];
    }

    private function notifyMonthlyReviewers(User $actor, int $employeeId, TcrMonthlySubmission $submission): void
    {
        try {
            $recipients = []; // user_id => [role label, permission]
            $tlUserId = $this->notifications->assignedTeamReviewer($employeeId, 'tcr.review.team');
            if ($tlUserId !== null) {
                $recipients[$tlUserId] = ['Team Leader', 'tcr.review.team'];
            }
            foreach ($this->reportingAncestors($employeeId) as $ancestor) {
                $user = User::query()->find($ancestor['user_id']);
                if ($user === null || ! $user->canCompleteAuthentication()) {
                    continue;
                }
                if (! isset($recipients[$ancestor['user_id']])
                    && $user->roles()->whereHas('permissions', fn ($q) => $q->where('name', 'tcr.review.direct'))->exists()) {
                    $recipients[$ancestor['user_id']] = ['Manager', 'tcr.review.direct'];
                    break;
                }
            }
            $admins = User::query()->where('account_status', 'active')
                ->whereHas('roles', fn ($roles) => $roles->where('name', 'Admin')
                    ->whereHas('permissions', fn ($q) => $q->where('name', 'tcr.review.all')))
                ->orderBy('id')->get();
            foreach ($admins as $admin) {
                if ($admin->canCompleteAuthentication()) {
                    $recipients[(int) $admin->getKey()] ??= ['Admin', 'tcr.review.all'];
                }
            }
            unset($recipients[(int) $actor->getKey()]);

            foreach ($recipients as $userId => [$roleLabel, $permission]) {
                $this->notifications->publish((int) $userId, 'tcr.monthly.submitted', 'tcr',
                    'tcr_monthly_submission', (int) $submission->getKey(),
                    'Monthly TCR submitted for '.$submission->month,
                    $actor->name.' submitted the compiled monthly TCR for '.$submission->month
                        .' ('.(int) $submission->total_minutes.' minutes claimed vs '
                        .(int) $submission->tracked_minutes.' tracked'
                        .($submission->mismatch ? '; MISMATCH flagged' : '').'). Please review it.',
                    'tcr-monthly-submit-'.$submission->getKey(), $permission,
                    ['employee_id' => $employeeId, 'month' => $submission->month,
                        'reviewer_role' => $roleLabel]);
            }
        } catch (\Throwable $exception) {
            Log::warning('tcr.monthly.notify_failed', ['exception_class' => $exception::class]);
        }
    }

    /** @return list<array{employee_id: int, user_id: int}> nearest first */
    private function reportingAncestors(int $employeeId): array
    {
        if (! RequestMemo::hasTable('reporting_relationships')) {
            return [];
        }
        $ancestors = [];
        $seen = [$employeeId => true];
        $current = $employeeId;
        $at = CarbonImmutable::now('UTC');
        for ($depth = 0; $depth < 32; $depth++) {
            $row = DB::table('reporting_relationships as reports')
                ->join('employees as managers', 'managers.id', '=', 'reports.reports_to_employee_id')
                ->where('reports.employee_id', $current)->where('reports.relationship_type', 'primary')
                ->where('reports.status', 'active')->where('reports.effective_from', '<=', $at)
                ->where(fn ($q) => $q->whereNull('reports.effective_to')->orWhere('reports.effective_to', '>', $at))
                ->where('managers.status', 'active')->whereNull('managers.archived_at')
                ->whereNotNull('managers.user_id')
                ->first(['managers.id as employee_id', 'managers.user_id']);
            if ($row === null || isset($seen[(int) $row->employee_id])) {
                break;
            }
            $seen[(int) $row->employee_id] = true;
            $ancestors[] = ['employee_id' => (int) $row->employee_id, 'user_id' => (int) $row->user_id];
            $current = (int) $row->employee_id;
        }

        return $ancestors;
    }

    // ------------------------------------------------------------------
    // Correction changes
    // ------------------------------------------------------------------

    /**
     * @param  list<array<string, mixed>>  $changes
     * @return list<array{date: string, entries: list<array<string, mixed>>}>
     */
    private function normalizeChanges(string $month, array $changes): array
    {
        if ($changes === [] || count($changes) > 31) {
            throw ValidationException::withMessages(['changes' => 'Specify 1 to 31 day changes.']);
        }
        $normalized = [];
        $seenDates = [];
        foreach ($changes as $index => $change) {
            $date = (string) ($change['date'] ?? '');
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || substr($date, 0, 7) !== $month
                || isset($seenDates[$date])) {
                throw ValidationException::withMessages(["changes.$index.date" => 'Each change date must be a unique day inside '.$month.'.']);
            }
            $seenDates[$date] = true;
            $entries = $change['entries'] ?? null;
            if (! is_array($entries) || $entries === [] || count($entries) > 50) {
                throw ValidationException::withMessages(["changes.$index.entries" => 'Each day change needs 1 to 50 entries.']);
            }
            $dayEntries = [];
            $dayTotal = 0;
            foreach ($entries as $entryIndex => $entry) {
                $minutes = isset($entry['duration_minutes'])
                    ? (int) $entry['duration_minutes']
                    : ((int) ($entry['hours'] ?? 0) * 60) + (int) ($entry['minutes'] ?? 0);
                $description = trim((string) ($entry['work_description'] ?? ''));
                if ($description === '' || mb_strlen($description) > 1000 || $minutes < 1 || $minutes > 1440) {
                    throw ValidationException::withMessages(["changes.$index.entries.$entryIndex" => 'Each entry needs a work description and 1 to 1440 minutes.']);
                }
                $dayTotal += $minutes;
                $dayEntries[] = [
                    'work_description' => $description,
                    'work_completed' => isset($entry['work_completed']) ? trim((string) $entry['work_completed']) : null,
                    'duration_minutes' => $minutes,
                    'project_id' => isset($entry['project_id']) ? (int) $entry['project_id'] : null,
                    'project_task_id' => isset($entry['project_task_id']) ? (int) $entry['project_task_id'] : null,
                    'work_task_id' => isset($entry['work_task_id']) ? (int) $entry['work_task_id'] : null,
                    'remarks' => isset($entry['remarks']) ? trim((string) $entry['remarks']) : null,
                ];
            }
            if ($dayTotal > 1440) {
                throw ValidationException::withMessages(["changes.$index.entries" => 'Daily TCR total cannot exceed 24 hours.']);
            }
            $normalized[] = ['date' => $date, 'entries' => $dayEntries];
        }

        return $normalized;
    }

    /** @param list<array{date: string, entries: list<array<string, mixed>>}> $changes */
    private function applyChanges(User $actor, int $employeeId, string $month, array $changes): void
    {
        $hasWorkTask = RequestMemo::hasColumn('tcr_entries', 'work_task_id');
        foreach ($changes as $change) {
            $date = (string) $change['date'];
            $report = DB::table('daily_tcr_reports')->where('employee_id', $employeeId)
                ->whereDate('work_date', $date)->orderByDesc('version')->orderByDesc('id')
                ->lockForUpdate()->first();
            $now = CarbonImmutable::now('UTC');
            if ($report === null) {
                $reportId = (int) DB::table('daily_tcr_reports')->insertGetId([
                    'employee_id' => $employeeId, 'work_date' => $date,
                    'work_timezone' => (string) config('app.business_timezone', 'Asia/Kolkata'),
                    'version' => 1, 'status' => 'submitted',
                    'submitted_by_user_id' => null, 'submitted_at_utc' => $now,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $before = [];
            } else {
                $reportId = (int) $report->id;
                $before = DB::table('tcr_entries')->where('daily_tcr_report_id', $reportId)
                    ->orderBy('entry_number')
                    ->get(['work_description', 'duration_minutes'])
                    ->map(static fn (object $e): array => ['work_description' => $e->work_description,
                        'duration_minutes' => (int) $e->duration_minutes])->all();
                DB::table('tcr_entries')->where('daily_tcr_report_id', $reportId)->delete();
            }
            foreach (array_values((array) $change['entries']) as $index => $entry) {
                $row = [
                    'daily_tcr_report_id' => $reportId, 'employee_id' => $employeeId,
                    'project_id' => $entry['project_id'] ?? null,
                    'project_task_id' => $entry['project_task_id'] ?? null,
                    'allocated_by_user_id' => null, 'entry_number' => $index + 1,
                    'work_description' => $entry['work_description'],
                    'work_completed' => $entry['work_completed'] ?? null,
                    'started_at_utc' => null, 'duration_minutes' => (int) $entry['duration_minutes'],
                    'additional_allocation' => null, 'remarks' => $entry['remarks'] ?? null,
                    'created_at' => $now, 'updated_at' => $now,
                ];
                if ($hasWorkTask) {
                    $row['work_task_id'] = $entry['work_task_id'] ?? null;
                }
                DB::table('tcr_entries')->insert($row);
            }
            $this->audit->record($actor, 'tcr.monthly.correction_applied', 'daily_tcr_report', $reportId,
                ['work_date' => $date, 'entries' => $before],
                ['work_date' => $date, 'month' => $month, 'entries' => $change['entries']]);
        }
    }

    /** @return array<string, mixed> */
    private function presentCorrection(TcrCorrectionRequest $request): array
    {
        return [
            'id' => (int) $request->getKey(),
            'submission_id' => (int) $request->tcr_monthly_submission_id,
            'employee_id' => (int) $request->employee_id,
            'month' => $request->month,
            'reason' => $request->reason,
            'changes' => $request->changes,
            'status' => $request->status,
            'requested_by_user_id' => (int) $request->requested_by_user_id,
            'decided_by_user_id' => $request->decided_by_user_id === null ? null : (int) $request->decided_by_user_id,
            'decision_reason' => $request->decision_reason,
            'decided_at' => $request->decided_at_utc?->toIso8601String(),
            'created_at' => $request->created_at?->toIso8601String(),
        ];
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function submissionRow(int $employeeId, string $month): ?TcrMonthlySubmission
    {
        if (! RequestMemo::hasTable('tcr_monthly_submissions')) {
            return null;
        }

        return TcrMonthlySubmission::query()->where('employee_id', $employeeId)
            ->where('month', $month)->first();
    }

    private function submittedRow(int $employeeId, string $month): ?TcrMonthlySubmission
    {
        $row = $this->submissionRow($employeeId, $month);

        return $row !== null && $row->status !== 'draft' ? $row : null;
    }

    private function deadlineFor(string $month): CarbonImmutable
    {
        $first = CarbonImmutable::createFromFormat('!Y-m-d', $month.'-01');

        return $first->addMonth()->day($this->policies->tcrMonthlySubmitDeadlineDay())->startOfDay();
    }

    private function todayLocal(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('app.business_timezone', 'Asia/Kolkata'))->startOfDay();
    }

    /**
     * On the last day of the current month the working day must be over
     * (common shift / office hours ended) before the month can lock;
     * earlier months are already over. Sunday is the weekly off, so a
     * Sunday month-end has no shift to wait for (the open-session
     * guard still applies).
     */
    private function monthDayEnded(string $month): bool
    {
        $now = CarbonImmutable::now((string) config('app.business_timezone', 'Asia/Kolkata'));
        if ($month !== $now->format('Y-m') || $now->day !== $now->daysInMonth
            || $now->dayOfWeek === CarbonImmutable::SUNDAY) {
            return true;
        }
        $officeHours = app(\App\Services\Employees\OfficeHoursSetting::class)->effective();
        $dayEndsAt = CarbonImmutable::createFromFormat(
            '!Y-m-d H:i', $now->toDateString().' '.$officeHours['end'], $officeHours['timezone']);

        return $now->greaterThanOrEqualTo($dayEndsAt);
    }

    private function assertMonthDayEnded(string $month): void
    {
        if (! $this->monthDayEnded($month)) {
            $officeHours = app(\App\Services\Employees\OfficeHoursSetting::class)->effective();
            throw ValidationException::withMessages(['month' => 'The monthly TCR for the last day of the month can be submitted after the working day ends (office hours end at '
                .$officeHours['end'].') and after clock-out.']);
        }
    }

    /** Any still-open (not clocked out) session whose work date is in $month. */
    private function hasOpenSessionInMonth(int $employeeId, string $month): bool
    {
        if (! RequestMemo::hasTable('attendance_sessions') || ! RequestMemo::hasTable('attendance_days')) {
            return false;
        }
        $first = CarbonImmutable::createFromFormat('!Y-m-d', $month.'-01');

        return DB::table('attendance_days as days')
            ->join('attendance_sessions as sessions', 'sessions.attendance_day_id', '=', 'days.id')
            ->where('days.employee_id', $employeeId)
            ->whereBetween('days.work_date', [$first->toDateString(), $first->endOfMonth()->toDateString()])
            ->where('sessions.status', 'active')
            ->whereNotNull('sessions.check_in_at_utc')
            ->whereNull('sessions.check_out_at_utc')
            ->exists();
    }

    private function assertMonth(string $month): void
    {
        $parsed = CarbonImmutable::createFromFormat('!Y-m', $month);
        if ($parsed === false || $parsed->format('Y-m') !== $month) {
            throw ValidationException::withMessages(['month' => 'Month must be yyyy-mm.']);
        }
    }

    private function requireEmployee(User $actor, string $permission): int
    {
        abort_unless($this->scope->hasPermission($actor, $permission), 403);
        $employeeId = $this->scope->activeEmployeeId($actor);
        abort_if($employeeId === null, 403);

        return $employeeId;
    }

    /** @return array{employee_id: int, employee_name: ?string, employee_number: ?string} */
    private function employeeSummary(int $employeeId): array
    {
        return $this->employeeSummaries([$employeeId])[$employeeId];
    }

    /**
     * Batch form: one query for any number of employees (reviewList
     * previously paid one query per submitted row).
     *
     * @param  list<int>  $employeeIds
     * @return array<int, array{employee_id: int, employee_name: ?string, employee_number: ?string}>
     */
    private function employeeSummaries(array $employeeIds): array
    {
        $employeeIds = array_values(array_unique(array_map('intval', $employeeIds)));
        $result = [];
        foreach ($employeeIds as $employeeId) {
            $result[$employeeId] = ['employee_id' => $employeeId,
                'employee_name' => null, 'employee_number' => null];
        }
        if ($employeeIds === []) {
            return $result;
        }
        $rows = DB::table('employees as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->whereIn('e.id', $employeeIds)
            ->get(['e.id as employee_id', 'e.employee_number', 'u.name']);
        foreach ($rows as $row) {
            $result[(int) $row->employee_id] = ['employee_id' => (int) $row->employee_id,
                'employee_name' => $row->name,
                'employee_number' => $row->employee_number];
        }

        return $result;
    }
}
