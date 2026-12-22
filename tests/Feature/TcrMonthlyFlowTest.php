<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Attendance\AttendanceService;
use App\Services\Attendance\TcrDraftService;
use App\Services\Attendance\TcrMonthlyService;
use App\Services\Attendance\TcrWorkflowService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Concerns\IdleExceptionFixtures;
use Tests\TestCase;

/**
 * TCR monthly flow (Yash spec 2026-12-14): daily reports stay in the
 * employee's account, month-end submit locks + notifies TL/Manager/Admin,
 * corrections need TL approval, hierarchy scoping has zero cross-team
 * leakage, missing-day reminder dedupes, deadline = 3rd of next month.
 *
 * In-memory SQLite, minimal schema (IdleExceptionFixtures + below).
 * "Today" is frozen at 2026-12-14 IST; the month under test is 2026-11.
 */
class TcrMonthlyFlowTest extends TestCase
{
    use IdleExceptionFixtures;

    /** @var array<string, list<string>> */
    private array $rolePermissions = [
        'Employee' => ['tcr.view.own', 'tcr.manage.own', 'attendance.history.view-own'],
        'Team Leader' => ['tcr.view.own', 'tcr.manage.own', 'tcr.review.team', 'attendance.history.view-own'],
        'Manager' => ['tcr.view.own', 'tcr.manage.own', 'tcr.review.direct', 'attendance.history.view-own'],
        'Admin' => ['tcr.view.own', 'tcr.manage.own', 'tcr.review.all', 'tcr.view.all', 'attendance.history.view-own'],
    ];

    /** @var array<string, array{user: User, employee_id: int, role: string}> */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 04:30:00', 'UTC')); // 10:00 IST
        $this->createMinimalSchema();
        $this->createMonthlySchema();
        foreach ($this->rolePermissions as $roleName => $permissions) {
            foreach ($permissions as $permission) {
                \Spatie\Permission\Models\Permission::findOrCreate($permission, 'web');
            }
            \Spatie\Permission\Models\Role::findOrCreate($roleName, 'web')->syncPermissions($permissions);
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->buildHierarchy();
        $this->seedNovember();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function buildHierarchy(): void
    {
        foreach ([['admin', 'Admin'], ['mgrA', 'Manager'], ['tlA', 'Team Leader'], ['empA', 'Employee'],
            ['mgrB', 'Manager'], ['tlB', 'Team Leader'], ['empB', 'Employee']] as [$key, $role]) {
            $made = $this->makeEmployeeUser($role, $this->rolePermissions[$role],
                $key.'@example.test', 'EEV-'.strtoupper($key));
            $this->people[$key] = ['user' => $made['user'], 'employee_id' => (int) $made['employee_id'], 'role' => $role];
        }
        foreach ([['empA', 'tlA'], ['tlA', 'mgrA'], ['mgrA', 'admin'],
            ['empB', 'tlB'], ['tlB', 'mgrB'], ['mgrB', 'admin']] as [$employee, $manager]) {
            DB::table('reporting_relationships')->insert([
                'employee_id' => $this->employeeId($employee),
                'reports_to_employee_id' => $this->employeeId($manager),
                'relationship_type' => 'primary', 'status' => 'active',
                'effective_from' => '2026-01-01 00:00:00', 'effective_to' => null,
            ]);
        }
        $this->makeTeam('ALPHA', 'tlA', ['tlA', 'empA']);
        $this->makeTeam('BETA', 'tlB', ['tlB', 'empB']);
    }

    /** @param list<string> $memberKeys */
    private function makeTeam(string $code, string $leaderKey, array $memberKeys): void
    {
        $deptId = (int) DB::table('departments')->insertGetId(['code' => $code.'-DEPT', 'name' => $code.' dept']);
        $officeId = (int) DB::table('offices')->insertGetId(['code' => $code.'-OFF', 'name' => $code.' office']);
        $teamId = (int) DB::table('teams')->insertGetId([
            'department_id' => $deptId, 'office_id' => $officeId, 'code' => $code, 'name' => $code.' team', 'status' => 'active',
        ]);
        foreach ($memberKeys as $memberKey) {
            DB::table('team_members')->insert([
                'employee_id' => $this->employeeId($memberKey), 'team_id' => $teamId,
                'membership_type' => 'primary', 'status' => 'active',
                'effective_from' => '2026-01-01 00:00:00', 'effective_to' => null,
            ]);
        }
        DB::table('team_lead_assignments')->insert([
            'team_id' => $teamId, 'employee_id' => $this->employeeId($leaderKey),
            'assigned_by_user_id' => $this->userId('admin'),
            'status' => 'active', 'effective_from' => '2026-01-01 00:00:00', 'effective_to' => null,
        ]);
    }

    /**
     * empA November 2026:
     *  Nov 3: tracked 495 (9h session - 45m break), claimed 480 -> mismatch
     *  Nov 4: tracked 480, claimed 480 -> match
     *  Nov 5: tracked 480, no entries -> missing
     * Totals: claimed 960, tracked 1455, mismatch true.
     */
    private function seedNovember(): void
    {
        $this->seedWorkedDay('empA', '2026-11-03', 540, 45);
        $this->seedEntries('empA', '2026-11-03', [['Feature work', 300], ['Review', 180]]);
        $this->seedWorkedDay('empA', '2026-11-04', 480, 0);
        $this->seedEntries('empA', '2026-11-04', [['Feature work', 480]]);
        $this->seedWorkedDay('empA', '2026-11-05', 480, 0);
        // empB: one clean day.
        $this->seedWorkedDay('empB', '2026-11-03', 480, 0);
        $this->seedEntries('empB', '2026-11-03', [['Ops work', 480]]);
    }

    private function seedWorkedDay(string $key, string $date, int $sessionMinutes, int $breakMinutes): void
    {
        $dayId = (int) DB::table('attendance_days')->insertGetId([
            'employee_id' => $this->employeeId($key), 'shift_id' => null, 'office_id' => null,
            'work_date' => $date, 'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
        $start = CarbonImmutable::parse($date.' 03:30:00', 'UTC'); // 09:00 IST
        $sessionId = (int) DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $this->employeeId($key), 'session_number' => 1,
            'check_in_at_utc' => $start->format('Y-m-d H:i:s'),
            'check_out_at_utc' => $start->addMinutes($sessionMinutes)->format('Y-m-d H:i:s'),
            'check_in_source' => 'manual_entry', 'check_out_source' => 'manual_entry',
            'work_mode' => 'office', 'office_id' => null, 'status' => 'active',
        ]);
        if ($breakMinutes > 0) {
            DB::table('attendance_break_sessions')->insert([
                'attendance_day_id' => $dayId, 'attendance_session_id' => $sessionId,
                'employee_id' => $this->employeeId($key), 'started_by_user_id' => $this->userId($key),
                'break_type' => 'scheduled',
                'started_at_utc' => $start->addMinutes(240)->format('Y-m-d H:i:s'),
                'ended_at_utc' => $start->addMinutes(240 + $breakMinutes)->format('Y-m-d H:i:s'),
                'status' => 'ended',
            ]);
        }
    }

    /** @param list<array{string, int}> $entries */
    private function seedEntries(string $key, string $date, array $entries): void
    {
        $reportId = (int) DB::table('daily_tcr_reports')->insertGetId([
            'employee_id' => $this->employeeId($key), 'work_date' => $date,
            'work_timezone' => 'Asia/Kolkata', 'version' => 1, 'status' => 'draft',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        foreach ($entries as $index => [$description, $minutes]) {
            DB::table('tcr_entries')->insert([
                'daily_tcr_report_id' => $reportId, 'employee_id' => $this->employeeId($key),
                'entry_number' => $index + 1, 'work_description' => $description,
                'work_completed' => 'Done', 'duration_minutes' => $minutes,
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
        }
    }

    private function act(string $key): User
    {
        $person = $this->people[$key];
        $this->selectWorkspaceForTest($person['user'], $person['role']);

        return $person['user']->fresh();
    }

    private function userId(string $key): int
    {
        return (int) $this->people[$key]['user']->getKey();
    }

    private function employeeId(string $key): int
    {
        return $this->people[$key]['employee_id'];
    }

    private function monthly(): TcrMonthlyService
    {
        return app(TcrMonthlyService::class);
    }

    private function notificationCount(string $recipientKey, string $eventKey): int
    {
        return DB::table('notifications')
            ->where('notifiable_id', $this->userId($recipientKey))
            ->where('channel', 'in_app')
            ->where('data', 'like', '%"event_key":"'.$eventKey.'"%')
            ->count();
    }

    private function submitEmpA(): array
    {
        return $this->monthly()->submitMonth($this->act('empA'), '2026-11');
    }

    // ------------------------------------------------------------------
    // Compile + mismatch + deadline
    // ------------------------------------------------------------------

    public function test_month_compile_totals_exact_and_mismatch_flagged(): void
    {
        $month = $this->monthly()->ownMonth($this->act('empA'), '2026-11');

        self::assertSame(960, $month['totals']['total_minutes']);
        self::assertSame(1455, $month['totals']['tracked_minutes']);
        self::assertTrue($month['totals']['mismatch']);
        self::assertSame(2, $month['totals']['filled_days']);
        self::assertSame(1, $month['totals']['missing_days']);
        self::assertSame(27, $month['totals']['no_work_days']);
        self::assertCount(30, $month['days']);

        $byDate = collect($month['days'])->keyBy('date');
        self::assertSame('filled', $byDate['2026-11-03']['status']);
        self::assertSame(480, $byDate['2026-11-03']['total_minutes']);
        self::assertSame(495, $byDate['2026-11-03']['tracked_minutes']);
        self::assertTrue($byDate['2026-11-03']['mismatch']);
        self::assertFalse($byDate['2026-11-04']['mismatch']);
        self::assertSame('missing', $byDate['2026-11-05']['status']);
        self::assertTrue($byDate['2026-11-05']['mismatch']);
        self::assertSame('no_work', $byDate['2026-11-06']['status']);
        self::assertFalse($byDate['2026-11-06']['mismatch']);

        self::assertSame('draft', $month['submission']['status']);
        self::assertTrue($month['can_submit']);
        self::assertTrue($month['can_edit']);
    }

    public function test_deadline_is_third_of_next_month_and_overdue_flag(): void
    {
        $november = $this->monthly()->ownMonth($this->act('empA'), '2026-11');
        self::assertSame('2026-12-03', $november['submission']['deadline']);
        self::assertTrue($november['submission']['overdue']); // today 2026-12-14, not submitted

        $december = $this->monthly()->ownMonth($this->act('empA'), '2026-12');
        self::assertSame('2027-01-03', $december['submission']['deadline']);
        self::assertFalse($december['submission']['overdue']);
        self::assertFalse($december['can_submit']); // mid-month: not yet month end
    }

    // ------------------------------------------------------------------
    // Submit: locks + notifies TL/Manager/Admin
    // ------------------------------------------------------------------

    public function test_submit_locks_and_notifies_tl_manager_admin(): void
    {
        $result = $this->submitEmpA();

        self::assertSame('submitted', $result['submission']['status']);
        self::assertTrue($result['submission']['locked']);
        self::assertFalse($result['can_edit']);
        self::assertFalse($result['can_submit']);
        self::assertNotNull($result['submission']['submitted_at']);

        self::assertSame(1, $this->notificationCount('tlA', 'tcr.monthly.submitted'));
        self::assertSame(1, $this->notificationCount('mgrA', 'tcr.monthly.submitted'));
        self::assertSame(1, $this->notificationCount('admin', 'tcr.monthly.submitted'));
        self::assertSame(0, $this->notificationCount('tlB', 'tcr.monthly.submitted'));
        self::assertSame(0, $this->notificationCount('mgrB', 'tcr.monthly.submitted'));
        self::assertSame(0, $this->notificationCount('empA', 'tcr.monthly.submitted'));

        $row = DB::table('tcr_monthly_submissions')->where('employee_id', $this->employeeId('empA'))->first();
        self::assertSame(960, (int) $row->total_minutes);
        self::assertSame(1455, (int) $row->tracked_minutes);
        self::assertSame(1, (int) $row->mismatch);
    }

    public function test_second_submit_is_conflict_and_reviewers_notified_exactly_once(): void
    {
        // Retest 2026-12-16 (worker C): double-click / retry of month
        // submit must not re-notify TL+Manager+Admin or duplicate rows.
        $this->submitEmpA();
        try {
            $this->submitEmpA();
            self::fail('Second submit of a locked month must conflict.');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->getStatusCode());
        }
        self::assertSame(1, DB::table('tcr_monthly_submissions')
            ->where('employee_id', $this->employeeId('empA'))->where('month', '2026-11')->count());
        foreach (['tlA', 'mgrA', 'admin'] as $reviewer) {
            self::assertSame(1, $this->notificationCount($reviewer, 'tcr.monthly.submitted'), $reviewer);
        }
    }

    public function test_daily_edit_blocked_after_month_lock_with_clear_code(): void
    {
        $this->submitEmpA();

        try {
            app(TcrDraftService::class)->save($this->act('empA'), '2026-11-04', [[
                'work_description' => 'Sneaky edit', 'hours' => 1, 'minutes' => 0,
            ]]);
            self::fail('Edit in a submitted month must be blocked.');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('TCR_MONTH_LOCKED', $exception->errors()['month_locked'][0]);
        }
        // Entries unchanged.
        self::assertSame(480, (int) DB::table('tcr_entries')
            ->where('employee_id', $this->employeeId('empA'))->where('duration_minutes', 480)
            ->where('work_description', 'Feature work')->sum('duration_minutes'));
    }

    public function test_month_lock_blocks_prepare_submit_revise_and_review(): void
    {
        // Daily states inside November before the month locks: Nov 3
        // draft (submit target), Nov 4 approved (revise target),
        // Nov 6 submitted (review target).
        DB::table('daily_tcr_reports')->where('employee_id', $this->employeeId('empA'))
            ->where('work_date', '2026-11-04')->update(['status' => 'approved']);
        $this->seedEntries('empA', '2026-11-06', [['Feature work', 480]]);
        DB::table('daily_tcr_reports')->where('employee_id', $this->employeeId('empA'))
            ->where('work_date', '2026-11-06')
            ->update(['status' => 'submitted', 'submitted_by_user_id' => $this->userId('empA')]);
        $reportId = fn (string $date): int => (int) DB::table('daily_tcr_reports')
            ->where('employee_id', $this->employeeId('empA'))->where('work_date', $date)->value('id');

        $this->submitEmpA();

        $attempts = [
            'prepareFromEvidence' => fn () => app(TcrDraftService::class)
                ->prepareFromEvidence($this->act('empA'), '2026-11-10'),
            'submit' => fn () => app(TcrWorkflowService::class)
                ->submit($this->act('empA'), $reportId('2026-11-03')),
            'revise' => fn () => app(TcrWorkflowService::class)
                ->revise($this->act('empA'), $reportId('2026-11-04'), 'Fixing a mistake'),
            'review' => fn () => app(TcrWorkflowService::class)
                ->review($this->act('tlA'), $reportId('2026-11-06'), 'approved', null),
        ];
        foreach ($attempts as $name => $attempt) {
            try {
                $attempt();
                self::fail($name.' in a submitted month must be blocked.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('TCR_MONTH_LOCKED',
                    $exception->errors()['month_locked'][0], $name);
            }
        }
        // Nothing mutated: no Nov 10 draft, no new version, statuses kept.
        self::assertSame(0, DB::table('daily_tcr_reports')
            ->where('employee_id', $this->employeeId('empA'))->where('work_date', '2026-11-10')->count());
        self::assertSame('draft', DB::table('daily_tcr_reports')->where('id', $reportId('2026-11-03'))->value('status'));
        self::assertSame(1, DB::table('daily_tcr_reports')
            ->where('employee_id', $this->employeeId('empA'))->where('work_date', '2026-11-04')->count());
        self::assertSame('submitted', DB::table('daily_tcr_reports')->where('id', $reportId('2026-11-06'))->value('status'));
    }

    public function test_submit_month_last_day_waits_for_day_end_and_clock_out(): void
    {
        // Last day of December, 10:30 IST: working day not over.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-31 05:00:00', 'UTC'));
        self::assertFalse($this->monthly()->ownMonth($this->act('empA'), '2026-12')['can_submit']);
        try {
            $this->monthly()->submitMonth($this->act('empA'), '2026-12');
            self::fail('Last-day submit before office hours end must be blocked.');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('working day ends', $exception->errors()['month'][0]);
        }

        // 18:30 IST but a session is still open: blocked until clock-out.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-31 13:00:00', 'UTC'));
        $dayId = (int) DB::table('attendance_days')->insertGetId([
            'employee_id' => $this->employeeId('empA'), 'shift_id' => null, 'office_id' => null,
            'work_date' => '2026-12-31', 'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
        $sessionId = (int) DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $this->employeeId('empA'),
            'session_number' => 1, 'check_in_at_utc' => '2026-12-31 03:30:00',
            'check_out_at_utc' => null, 'check_in_source' => 'manual_entry',
            'check_out_source' => null, 'work_mode' => 'office', 'office_id' => null,
            'status' => 'active',
        ]);
        self::assertFalse($this->monthly()->ownMonth($this->act('empA'), '2026-12')['can_submit']);
        try {
            $this->monthly()->submitMonth($this->act('empA'), '2026-12');
            self::fail('Submit with an open session must be blocked.');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('still open', $exception->errors()['month'][0]);
        }

        // Clocked out after day end: submit succeeds and locks.
        DB::table('attendance_sessions')->where('id', $sessionId)
            ->update(['check_out_at_utc' => '2026-12-31 12:30:00', 'check_out_source' => 'manual_entry']);
        $month = $this->monthly()->submitMonth($this->act('empA'), '2026-12');
        self::assertSame('submitted', $month['submission']['status']);
        self::assertTrue($month['submission']['locked']);
    }

    public function test_daily_edit_before_submit_is_audit_recorded(): void
    {
        // Logout-summary append shares storeEntries() with the daily
        // editor save path (same audit snapshot code); save() itself
        // additionally builds work-evidence, which needs tables outside
        // this minimal schema.
        $this->seedEntries('empA', '2026-11-06', [['Feature work', 480]]);
        app(TcrDraftService::class)->appendLogoutSummary(
            $this->employeeId('empA'), '2026-11-06',
            [['work_done' => 'Extra task', 'minutes' => 60, 'work_task_id' => 42]],
            $this->act('empA'));

        $entry = DB::table('tcr_entries')->where('employee_id', $this->employeeId('empA'))
            ->where('work_description', 'Extra task')->first();
        self::assertNotNull($entry);
        self::assertSame(60, (int) $entry->duration_minutes);
        self::assertSame(42, (int) $entry->work_task_id);

        $audit = DB::table('audit_logs')->where('action', 'tcr.draft.logout_summary_appended')
            ->orderByDesc('id')->first();
        self::assertNotNull($audit);
        self::assertStringContainsString('Feature work', (string) $audit->before_state);
        self::assertStringContainsString('Extra task', (string) $audit->after_state);
    }

    public function test_clock_out_summary_work_task_id_reaches_tcr_entry_and_invalid_id_is_rejected(): void
    {
        // Gap-fix 2026-12-14: AttendanceService::validateLogoutWorkSummary
        // used to drop work_task_id, so the TCR draft entry lost the
        // anyone-to-anyone task link the clock-out picker had set.
        Schema::create('work_tasks', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->unsignedBigInteger('assigner_employee_id');
            $table->unsignedBigInteger('assignee_employee_id');
            $table->timestamps();
        });
        Schema::create('attendance_location_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('system_access_session_id')->nullable();
            $table->unsignedBigInteger('attendance_session_id')->nullable();
            $table->unsignedBigInteger('approved_work_location_id')->nullable();
            $table->string('event_type');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->integer('accuracy_meters')->nullable();
            $table->dateTime('captured_at_utc', 6)->nullable();
            $table->string('verification_status');
            $table->timestamps();
        });
        Schema::create('employee_task_time_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_session_id')->nullable();
            $table->dateTime('started_at_utc', 6)->nullable();
            $table->dateTime('ended_at_utc', 6)->nullable();
            $table->timestamps();
        });
        // Clock-out's afterCommit reconciliation refresh needs these.
        Schema::create('biometric_attendance_punches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->dateTime('occurred_at_utc', 6);
            $table->timestamps();
        });
        Schema::create('attendance_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('daily_tcr_report_id')->nullable();
            $table->string('biometric_status')->nullable();
            $table->string('system_session_status')->nullable();
            $table->string('tcr_status')->nullable();
            $table->string('result_status')->nullable();
            $table->string('system_status')->nullable();
            $table->text('context_flags')->nullable();
            $table->unsignedInteger('rules_version')->default(1);
            $table->dateTime('reconciled_at_utc', 6)->nullable();
            $table->timestamps();
        });
        Schema::create('attendance_exceptions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_reconciliation_id')->nullable();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('assigned_to_user_id')->nullable();
            $table->string('exception_code');
            $table->string('source')->nullable();
            $table->string('severity')->nullable();
            $table->string('status')->default('open');
            $table->text('description')->nullable();
            $table->dateTime('raised_at_utc', 6)->nullable();
            $table->unsignedBigInteger('resolved_by_user_id')->nullable();
            $table->dateTime('resolved_at_utc', 6)->nullable();
            $table->text('resolution_notes')->nullable();
            $table->timestamps();
            $table->unique(['attendance_day_id', 'exception_code']);
        });
        \Spatie\Permission\Models\Permission::findOrCreate('attendance.sessions.manage-own', 'web');
        \Spatie\Permission\Models\Role::findByName('Employee', 'web')
            ->givePermissionTo('attendance.sessions.manage-own');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $myTaskId = (int) DB::table('work_tasks')->insertGetId([
            'title' => 'Automate ops report',
            'assigner_employee_id' => $this->employeeId('tlA'),
            'assignee_employee_id' => $this->employeeId('empA'),
        ]);
        $othersTaskId = (int) DB::table('work_tasks')->insertGetId([
            'title' => 'Someone else task',
            'assigner_employee_id' => $this->employeeId('tlA'),
            'assignee_employee_id' => $this->employeeId('empB'),
        ]);

        // Open session yesterday (frozen now: 2026-12-14 10:00 IST).
        $dayId = (int) DB::table('attendance_days')->insertGetId([
            'employee_id' => $this->employeeId('empA'), 'shift_id' => null, 'office_id' => null,
            'work_date' => '2026-12-13', 'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
        $sessionId = (int) DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $this->employeeId('empA'),
            'session_number' => 1, 'check_in_at_utc' => '2026-12-13 03:30:00',
            'check_out_at_utc' => null, 'check_in_source' => 'manual_entry',
            'check_out_source' => null, 'work_mode' => 'office', 'office_id' => null,
            'status' => 'active',
        ]);
        $attendance = app(AttendanceService::class);
        $request = Request::create('/api/v1/attendance/work-sessions/'.$sessionId.'/end', 'POST');

        // Invalid ids are rejected (422), never silently nulled, and the
        // session stays open: nonexistent id and another employee's task.
        foreach ([999999, $othersTaskId] as $invalidId) {
            try {
                $attendance->end($this->act('empA'), $request, $sessionId, ['work_summary' => [[
                    'minutes' => 45, 'work_done' => 'Worked on the automation report',
                    'work_task_id' => $invalidId,
                ]]]);
                self::fail('Invalid work_task_id must be rejected.');
            } catch (ValidationException $exception) {
                self::assertArrayHasKey('work_summary.0.work_task_id', $exception->errors());
            }
            self::assertNull(DB::table('attendance_sessions')->where('id', $sessionId)->value('check_out_at_utc'));
        }

        // Valid: clock-out succeeds and the TCR draft entry carries it.
        $ended = $attendance->end($this->act('empA'), $request, $sessionId, ['work_summary' => [[
            'minutes' => 45, 'work_done' => 'Worked on the automation report',
            'work_task_id' => $myTaskId,
        ]]]);
        self::assertNotNull($ended->check_out_at_utc);
        $entry = DB::table('tcr_entries')->where('employee_id', $this->employeeId('empA'))
            ->where('work_description', 'Worked on the automation report')->first();
        self::assertNotNull($entry);
        self::assertSame($myTaskId, (int) $entry->work_task_id);
        self::assertSame(45, (int) $entry->duration_minutes);
    }

    // ------------------------------------------------------------------
    // Hierarchy visibility / leakage
    // ------------------------------------------------------------------

    public function test_reviewer_list_and_detail_are_hierarchy_scoped(): void
    {
        $this->submitEmpA();
        $this->monthly()->submitMonth($this->act('empB'), '2026-11');

        $tlList = collect($this->monthly()->reviewList($this->act('tlA'), '2026-11')['data'])
            ->pluck('employee_id')->all();
        self::assertSame([$this->employeeId('empA')], $tlList);

        $mgrList = collect($this->monthly()->reviewList($this->act('mgrA'), '2026-11')['data'])
            ->pluck('employee_id')->all();
        self::assertSame([$this->employeeId('empA')], $mgrList);

        $adminList = collect($this->monthly()->reviewList($this->act('admin'), '2026-11')['data'])
            ->pluck('employee_id')->sort()->values()->all();
        self::assertSame(
            collect([$this->employeeId('empA'), $this->employeeId('empB')])->sort()->values()->all(),
            $adminList);

        // Manager subtree + Admin detail OK.
        $detail = $this->monthly()->reviewDetail($this->act('mgrA'), $this->employeeId('empA'), '2026-11');
        self::assertSame(960, $detail['totals']['total_minutes']);
        self::assertTrue($detail['totals']['mismatch']);
        $this->monthly()->reviewDetail($this->act('admin'), $this->employeeId('empB'), '2026-11');

        // Cross-team TL / Manager: 404, no leakage.
        foreach (['tlB', 'mgrB'] as $outsider) {
            try {
                $this->monthly()->reviewDetail($this->act($outsider), $this->employeeId('empA'), '2026-11');
                self::fail($outsider.' must not see empA monthly TCR.');
            } catch (HttpException $exception) {
                self::assertSame(404, $exception->getStatusCode());
            }
        }
        // Plain employee has no review scope at all.
        try {
            $this->monthly()->reviewList($this->act('empA'), '2026-11');
            self::fail('Employee must not list reviewer queue.');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_draft_month_not_visible_to_reviewers(): void
    {
        try {
            $this->monthly()->reviewDetail($this->act('tlA'), $this->employeeId('empA'), '2026-11');
            self::fail('Unsubmitted month must not be reviewer-visible.');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->getStatusCode());
        }
    }

    // ------------------------------------------------------------------
    // Corrections
    // ------------------------------------------------------------------

    public function test_correction_approve_applies_and_recompiles_reject_does_not(): void
    {
        $this->submitEmpA();

        $request = $this->monthly()->createCorrectionRequest($this->act('empA'), '2026-11',
            'Nov 5 report was missed at logout', [[
                'date' => '2026-11-05',
                'entries' => [['work_description' => 'Missed day work', 'duration_minutes' => 480]],
            ]]);
        self::assertSame('pending', $request['status']);
        self::assertSame(1, $this->notificationCount('tlA', 'tcr.monthly.correction_requested'));

        // Cross-team TL cannot decide.
        try {
            $this->monthly()->decideCorrectionRequest($this->act('tlB'), $request['id'], true, null);
            self::fail('Cross-team TL must not decide.');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->getStatusCode());
        }

        $decided = $this->monthly()->decideCorrectionRequest($this->act('tlA'), $request['id'], true, 'Verified');
        self::assertSame('approved', $decided['status']);

        $month = $this->monthly()->ownMonth($this->act('empA'), '2026-11');
        self::assertSame(1440, $month['totals']['total_minutes']); // 960 + 480
        self::assertSame(0, $month['totals']['missing_days']);
        $row = DB::table('tcr_monthly_submissions')->where('employee_id', $this->employeeId('empA'))->first();
        self::assertSame(1440, (int) $row->total_minutes); // snapshot recompiled
        self::assertSame(1, $this->notificationCount('empA', 'tcr.monthly.correction_approved'));

        // Reject path: no change.
        $second = $this->monthly()->createCorrectionRequest($this->act('empA'), '2026-11',
            'Inflate Nov 4', [[
                'date' => '2026-11-04',
                'entries' => [['work_description' => 'Inflated', 'duration_minutes' => 900]],
            ]]);
        $rejected = $this->monthly()->decideCorrectionRequest($this->act('tlA'), $second['id'], false, 'Not verified');
        self::assertSame('rejected', $rejected['status']);
        $monthAfter = $this->monthly()->ownMonth($this->act('empA'), '2026-11');
        self::assertSame(1440, $monthAfter['totals']['total_minutes']);
        self::assertSame(1, $this->notificationCount('empA', 'tcr.monthly.correction_rejected'));
    }

    public function test_self_approval_denied_even_for_team_leader(): void
    {
        // TL submits own month and raises a correction: TL cannot approve
        // own correction (403), even though TL is the usual decider.
        // tlA leads the team tlA belongs to, so tlA is their own
        // reviewer: that counts as no TL and the Manager/Admin
        // fallback decides instead (otherwise nobody could).
        $this->seedWorkedDay('tlA', '2026-11-03', 480, 0);
        $this->seedEntries('tlA', '2026-11-03', [['Lead work', 480]]);
        $this->monthly()->submitMonth($this->act('tlA'), '2026-11');
        $request = $this->monthly()->createCorrectionRequest($this->act('tlA'), '2026-11',
            'Fix my day', [[
                'date' => '2026-11-03',
                'entries' => [['work_description' => 'Lead work fixed', 'duration_minutes' => 470]],
            ]]);

        try {
            $this->monthly()->decideCorrectionRequest($this->act('tlA'), $request['id'], true, null);
            self::fail('Self-approval must be denied.');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->getStatusCode());
        }

        // Not in tlA's own queue; in the Manager's and Admin's queues.
        self::assertSame([], $this->monthly()->pendingCorrectionRequestsForReviewer($this->act('tlA'))['data']);
        self::assertSame([$request['id']],
            array_column($this->monthly()->pendingCorrectionRequestsForReviewer($this->act('mgrA'))['data'], 'id'));
        self::assertSame([$request['id']],
            array_column($this->monthly()->pendingCorrectionRequestsForReviewer($this->act('admin'))['data'], 'id'));

        // Manager (fallback) can approve, and it applies.
        $decided = $this->monthly()->decideCorrectionRequest($this->act('mgrA'), $request['id'], true, 'Verified');
        self::assertSame('approved', $decided['status']);
        self::assertSame(470, $this->monthly()->ownMonth($this->act('tlA'), '2026-11')['totals']['total_minutes']);
        self::assertSame(1, $this->notificationCount('tlA', 'tcr.monthly.correction_approved'));
        self::assertSame([], $this->monthly()->pendingCorrectionRequestsForReviewer($this->act('mgrA'))['data']);
    }

    public function test_pending_correction_queue_is_decider_scoped_and_excludes_self(): void
    {
        // empA (team ALPHA, TL tlA) and empB (team BETA, TL tlB) both
        // submit November and raise a correction.
        $this->submitEmpA();
        $empACorrection = $this->monthly()->createCorrectionRequest($this->act('empA'), '2026-11',
            'Nov 5 report was missed at logout', [[
                'date' => '2026-11-05',
                'entries' => [['work_description' => 'Missed day work', 'duration_minutes' => 480]],
            ]]);
        $this->monthly()->submitMonth($this->act('empB'), '2026-11');
        $empBCorrection = $this->monthly()->createCorrectionRequest($this->act('empB'), '2026-11',
            'Fix Nov 3 minutes', [[
                'date' => '2026-11-03',
                'entries' => [['work_description' => 'Ops work corrected', 'duration_minutes' => 470]],
            ]]);
        // tlA raises a correction on their OWN month: self must never
        // appear in tlA's queue. tlA leads their own team, so they are
        // their own reviewer = no TL: the Manager/Admin fallback queue
        // must carry it instead.
        $this->seedWorkedDay('tlA', '2026-11-03', 480, 0);
        $this->seedEntries('tlA', '2026-11-03', [['Lead work', 480]]);
        $this->monthly()->submitMonth($this->act('tlA'), '2026-11');
        $tlACorrection = $this->monthly()->createCorrectionRequest($this->act('tlA'), '2026-11',
            'Fix my day', [[
                'date' => '2026-11-03',
                'entries' => [['work_description' => 'Lead work fixed', 'duration_minutes' => 470]],
            ]]);
        // mgrA has no team/TL: Manager/Admin fallback applies. Admin
        // (tcr.review.all) can decide mgrA's correction.
        $this->seedWorkedDay('mgrA', '2026-11-03', 480, 0);
        $this->seedEntries('mgrA', '2026-11-03', [['Planning', 480]]);
        $this->monthly()->submitMonth($this->act('mgrA'), '2026-11');
        $mgrACorrection = $this->monthly()->createCorrectionRequest($this->act('mgrA'), '2026-11',
            'Fix planning minutes', [[
                'date' => '2026-11-03',
                'entries' => [['work_description' => 'Planning corrected', 'duration_minutes' => 460]],
            ]]);

        // TL sees only own team's pending correction, with queue fields.
        $tlQueue = $this->monthly()->pendingCorrectionRequestsForReviewer($this->act('tlA'));
        self::assertSame([$empACorrection['id']], array_column($tlQueue['data'], 'id'));
        $row = $tlQueue['data'][0];
        self::assertSame($this->employeeId('empA'), $row['employee_id']);
        self::assertSame(DB::table('users')->where('id', $this->userId('empA'))->value('name'), $row['employee_name']);
        self::assertSame('2026-11', $row['month']);
        self::assertSame('Nov 5 report was missed at logout', $row['reason']);
        self::assertSame(['days' => 1, 'dates' => ['2026-11-05'], 'entries_count' => 1, 'total_minutes' => 480],
            $row['changes_summary']);
        self::assertNotNull($row['created_at']);
        self::assertSame('pending', $row['status']);

        // Cross-team TL sees only their own team's, never ALPHA's.
        $tlBQueue = $this->monthly()->pendingCorrectionRequestsForReviewer($this->act('tlB'));
        self::assertSame([$empBCorrection['id']], array_column($tlBQueue['data'], 'id'));

        // Manager/Admin are fallback ONLY when no TL other than the
        // employee themselves exists: empA/empB have real TLs, so
        // neither mgrA nor admin sees their corrections (normal
        // employee corrections stay TL-only), and mgrA cannot decide
        // empA's either. tlA's own correction (own reviewer = no TL)
        // and mgrA's (no TL) fall back: Admin sees both, mgrA sees
        // tlA's but never their own.
        $adminQueue = $this->monthly()->pendingCorrectionRequestsForReviewer($this->act('admin'));
        self::assertSame([$tlACorrection['id'], $mgrACorrection['id']],
            array_column($adminQueue['data'], 'id'));
        $mgrAQueue = $this->monthly()->pendingCorrectionRequestsForReviewer($this->act('mgrA'));
        self::assertSame([$tlACorrection['id']], array_column($mgrAQueue['data'], 'id'));
        try {
            $this->monthly()->decideCorrectionRequest($this->act('mgrA'), $empACorrection['id'], true, null);
            self::fail('Manager must not decide a correction whose employee has a real TL.');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->getStatusCode());
        }

        // A plain employee can decide nothing: empty queue, no error.
        self::assertSame([], $this->monthly()->pendingCorrectionRequestsForReviewer($this->act('empA'))['data']);

        // HTTP contract: scope is required and validated.
        $this->authenticate($this->people['tlA']['user'], 'Team Leader');
        $this->getJson('/api/v1/tcr/monthly/correction-requests?scope=pending_for_me')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $empACorrection['id'])
            ->assertJsonPath('data.0.changes_summary.total_minutes', 480)
            ->assertJsonPath('meta.count', 1);
        $this->getJson('/api/v1/tcr/monthly/correction-requests')->assertUnprocessable();
        $this->getJson('/api/v1/tcr/monthly/correction-requests?scope=all')->assertUnprocessable();

        // Once decided, the request leaves the queue.
        $this->monthly()->decideCorrectionRequest($this->act('tlA'), $empACorrection['id'], true, 'Verified');
        self::assertSame([], $this->monthly()->pendingCorrectionRequestsForReviewer($this->act('tlA'))['data']);
    }

    public function test_correction_requires_submitted_month(): void
    {
        try {
            $this->monthly()->createCorrectionRequest($this->act('empA'), '2026-11', 'Too early', [[
                'date' => '2026-11-04',
                'entries' => [['work_description' => 'X', 'duration_minutes' => 60]],
            ]]);
            self::fail('Correction before submit must be rejected.');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('TCR_MONTH_NOT_SUBMITTED', $exception->errors()['month'][0]);
        }
    }

    // ------------------------------------------------------------------
    // Missing-day reminder dedupe
    // ------------------------------------------------------------------

    public function test_missing_report_reminder_next_day_deduped(): void
    {
        // Yesterday = 2026-12-13 IST. empA worked, no report.
        $this->seedWorkedDay('empA', '2026-12-13', 480, 0);

        $this->monthly()->evaluateMissingReportReminder($this->act('empA'));
        $this->monthly()->evaluateMissingReportReminder($this->act('empA'));
        $this->monthly()->ownMonth($this->act('empA'), '2026-12'); // lazy path too

        self::assertSame(1, $this->notificationCount('empA', 'tcr.daily.missing_report'));

        // Once filled, no new reminder for that day (dedupe key anyway).
        $this->seedEntries('empA', '2026-12-13', [['Filled late', 480]]);
        $this->monthly()->evaluateMissingReportReminder($this->act('empA'));
        self::assertSame(1, $this->notificationCount('empA', 'tcr.daily.missing_report'));

        // empB did not work yesterday: no reminder.
        $this->monthly()->evaluateMissingReportReminder($this->act('empB'));
        self::assertSame(0, $this->notificationCount('empB', 'tcr.daily.missing_report'));
    }

    // ------------------------------------------------------------------
    // Export
    // ------------------------------------------------------------------

    public function test_export_xlsx_and_pdf_with_mismatch_flag_and_scope(): void
    {
        $this->submitEmpA();

        $xlsx = $this->monthly()->export($this->act('empA'), '2026-11', 'xlsx', null);
        self::assertStringStartsWith('PK', $xlsx['contents']); // zip container
        self::assertStringEndsWith('.xlsx', $xlsx['filename']);

        $pdf = $this->monthly()->export($this->act('tlA'), '2026-11', 'pdf', $this->employeeId('empA'));
        self::assertStringStartsWith('%PDF', $pdf['contents']);

        // Cross-team reviewer export: 404.
        try {
            $this->monthly()->export($this->act('tlB'), '2026-11', 'xlsx', $this->employeeId('empA'));
            self::fail('Cross-team export must be denied.');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->getStatusCode());
        }
    }

    // ------------------------------------------------------------------
    // HTTP contract smoke
    // ------------------------------------------------------------------

    public function test_http_contract_endpoints(): void
    {
        $this->authenticate($this->people['empA']['user'], 'Employee');
        $this->getJson('/api/v1/tcr/monthly/2026-11')->assertOk()
            ->assertJsonPath('data.totals.total_minutes', 960)
            ->assertJsonPath('data.submission.deadline', '2026-12-03')
            ->assertJsonPath('data.can_submit', true);

        $this->postJson('/api/v1/tcr/monthly/2026-11/submit')->assertOk()
            ->assertJsonPath('data.submission.status', 'submitted')
            ->assertJsonPath('data.can_edit', false);

        // Daily edit now locked over HTTP too.
        $this->putJson('/api/v1/tcr/daily/2026-11-04', ['entries' => [[
            'work_description' => 'Nope', 'hours' => 1, 'minutes' => 0,
        ]]])->assertUnprocessable()->assertJsonValidationErrors('month_locked');

        $this->authenticate($this->people['tlA']['user'], 'Team Leader');
        $this->getJson('/api/v1/tcr/monthly/review?month=2026-11')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.mismatch', true);
        $this->getJson('/api/v1/tcr/monthly/review/'.$this->employeeId('empA').'/2026-11')
            ->assertOk()->assertJsonPath('data.totals.tracked_minutes', 1455);

        $this->authenticate($this->people['tlB']['user'], 'Team Leader');
        $this->getJson('/api/v1/tcr/monthly/review/'.$this->employeeId('empA').'/2026-11')
            ->assertNotFound();
    }

    // ------------------------------------------------------------------
    // Schema
    // ------------------------------------------------------------------

    private function createMonthlySchema(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('temporary_password_expires_at')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
        });
        Schema::table('employees', function (Blueprint $table): void {
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
        });
        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->text('reason')->nullable();
        });
        Schema::create('reporting_relationships', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('reports_to_employee_id');
            $table->string('relationship_type')->default('primary');
            $table->string('status')->default('active');
            $table->dateTime('effective_from');
            $table->dateTime('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('type');
            $table->string('notifiable_type');
            $table->unsignedBigInteger('notifiable_id');
            $table->text('data');
            $table->string('idempotency_key')->nullable()->unique();
            $table->string('category')->nullable();
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('channel')->default('in_app');
            $table->string('delivery_status')->default('delivered');
            $table->dateTime('delivered_at_utc', 6)->nullable();
            $table->dateTime('next_attempt_at_utc', 6)->nullable();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->string('last_error_code')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
        Schema::create('notification_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key');
            $table->string('status')->default('active');
            $table->boolean('enabled')->default(true);
            $table->text('channels')->nullable();
            $table->text('conditions')->nullable();
            $table->unsignedInteger('delay_minutes')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });
        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('event_key');
            $table->string('channel');
            $table->boolean('enabled')->default(true);
            $table->string('quiet_hours_start')->nullable();
            $table->string('quiet_hours_end')->nullable();
            $table->string('timezone')->nullable();
            $table->timestamps();
        });
        Schema::create('daily_tcr_reports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->date('work_date');
            $table->string('work_timezone', 64);
            $table->unsignedInteger('version')->default(1);
            $table->string('status')->default('draft');
            $table->unsignedBigInteger('submitted_by_user_id')->nullable();
            $table->dateTime('submitted_at_utc', 6)->nullable();
            $table->dateTime('approved_at_utc', 6)->nullable();
            $table->unsignedBigInteger('supersedes_report_id')->nullable();
            $table->unsignedInteger('supersedes_version')->nullable();
            $table->text('revision_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('tcr_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('daily_tcr_report_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('project_task_id')->nullable();
            $table->unsignedBigInteger('work_task_id')->nullable();
            $table->unsignedBigInteger('allocated_by_user_id')->nullable();
            $table->unsignedInteger('entry_number');
            $table->text('work_description')->nullable();
            $table->text('work_completed')->nullable();
            $table->dateTime('started_at_utc', 6)->nullable();
            $table->unsignedInteger('duration_minutes');
            $table->string('additional_allocation')->nullable();
            $table->text('remarks')->nullable();
            $table->timestamps();
        });
        Schema::create('tcr_monthly_submissions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->char('month', 7);
            $table->string('status')->default('draft');
            $table->unsignedBigInteger('submitted_by_user_id')->nullable();
            $table->dateTime('submitted_at_utc', 6)->nullable();
            $table->date('deadline_date')->nullable();
            $table->unsignedInteger('total_minutes')->default(0);
            $table->unsignedInteger('tracked_minutes')->default(0);
            $table->boolean('mismatch')->default(false);
            $table->timestamps();
            $table->unique(['employee_id', 'month']);
        });
        Schema::create('tcr_correction_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tcr_monthly_submission_id');
            $table->unsignedBigInteger('employee_id');
            $table->char('month', 7);
            $table->unsignedBigInteger('requested_by_user_id');
            $table->text('reason');
            $table->json('changes');
            $table->string('status')->default('pending');
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->text('decision_reason')->nullable();
            $table->dateTime('decided_at_utc', 6)->nullable();
            $table->timestamps();
        });
    }
}
