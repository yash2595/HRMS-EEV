<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Attendance\AdminAttendanceVisibilityService;
use App\Services\Attendance\MissingAttendanceReportService;
use App\Services\Employees\AttendanceAlertService;
use App\Services\Employees\CentralApprovalService;
use App\Services\Employees\OrganizationAudit;
use App\Services\Employees\PolicySettings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Spec-compliance worker 1: configurable attendance policies (flag
 * only), missing login/logout report, attendance warning
 * notifications, missing-TCR escalation, approval-centre completion
 * (document verification / performance review / salary adjustment +
 * overdue SLA). Defaults must preserve prior behaviour exactly.
 *
 * Calendar anchor: 2026-12-14 is a Monday, so 11th = Friday,
 * 10th = Thursday, 9th = Wednesday.
 */
class SpecComplianceWorker1Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
        // User::assignRole() auto-adds Team Leader + Employee for
        // Managers, so those roles must exist before any Manager user.
        Role::findOrCreate('Team Leader', 'web');
        Role::findOrCreate('Employee', 'web');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // 1. Configurable attendance policies
    // ------------------------------------------------------------------

    public function test_policy_defaults_preserve_current_behaviour(): void
    {
        $policies = app(PolicySettings::class);
        self::assertSame(240, $policies->attendanceHalfDayThresholdMinutes());
        self::assertSame(0, $policies->attendanceMinWorkingMinutes());
        self::assertSame(0, $policies->attendanceAllowedIdleMinutes());
        self::assertSame(0, $policies->attendanceMaxBreakMinutesPerDay());
        self::assertSame(0, $policies->attendanceMaxBreaksPerDay());
        self::assertSame(0, $policies->tcrMissingEscalationCutoffHours());
        self::assertSame(0, $policies->approvalsSlaHours());

        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all'], 'w1-admin@example.test', 'EEV-W1-01');
        $emp = $this->makeEmployeeUser('Employee', [], 'w1-emp@example.test', 'EEV-W1-02');
        // 200 net minutes on Fri 2026-12-11: Half-day under the
        // historical 240 rule, and no policy flags while rules are off.
        $this->seedWorkedDay((int) $emp['employee_id'], '2026-12-11', '03:30:00', '06:50:00');
        $this->freeze('2026-12-14 04:30:00');

        $result = app(AdminAttendanceVisibilityService::class)->records(
            $admin['user'], Request::create('/'), ['from' => '2026-12-11', 'to' => '2026-12-11', 'employee_id' => $emp['employee_id']],
        );
        $row = collect($result['items'])->firstWhere('employee_id', (int) $emp['employee_id']);
        self::assertSame('Half-day', $row['status']);
        self::assertSame([], $row['policy_flags']);
        self::assertSame(0, $result['summary']['policy_flagged']);
    }

    public function test_configured_attendance_policies_flag_without_pay_effect(): void
    {
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all'], 'w1-admin2@example.test', 'EEV-W1-03');
        $emp = $this->makeEmployeeUser('Employee', [], 'w1-emp2@example.test', 'EEV-W1-04');
        // Gross 360 min (09:00-15:00 IST), two 45-min breaks => net 270,
        // tracked idle 70 min.
        $dayId = $this->seedWorkedDay((int) $emp['employee_id'], '2026-12-11', '03:30:00', '09:30:00');
        $sessionId = (int) DB::table('attendance_sessions')->where('attendance_day_id', $dayId)->value('id');
        foreach ([['2026-12-11 05:00:00', '2026-12-11 05:45:00'], ['2026-12-11 07:00:00', '2026-12-11 07:45:00']] as [$start, $end]) {
            DB::table('attendance_break_sessions')->insert([
                'attendance_day_id' => $dayId, 'attendance_session_id' => $sessionId,
                'employee_id' => $emp['employee_id'], 'started_by_user_id' => $emp['user']->getKey(),
                'break_type' => 'scheduled', 'started_at_utc' => $start, 'ended_at_utc' => $end,
                'status' => 'ended', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
        }
        DB::table('desktop_activity_intervals')->insert([
            'desktop_device_id' => 1, 'employee_id' => $emp['employee_id'],
            'attendance_session_id' => $sessionId, 'attendance_day_id' => $dayId,
            'work_mode_interval_id' => 1, 'offline_lease_id' => (string) Str::uuid(),
            'client_event_uuid' => (string) Str::uuid(), 'activity_state' => 'system_idle',
            'connectivity_state' => 'connected', 'client_end_reason' => null,
            'started_at_utc' => '2026-12-11 04:00:00', 'ended_at_utc' => '2026-12-11 05:10:00',
            'payload_hash' => hash('sha256', 'w1-idle'), 'received_at_utc' => '2026-12-11 05:10:00',
        ]);

        $policies = app(PolicySettings::class);
        $audit = app(OrganizationAudit::class);
        foreach ([
            'attendance.min_working_minutes' => 480,
            'attendance.allowed_idle_minutes' => 60,
            'attendance.max_break_minutes_per_day' => 60,
            'attendance.max_breaks_per_day' => 1,
        ] as $suffix => $value) {
            $policies->configure($admin['user'], $suffix, $value, 'Worker 1 policy test', $audit);
        }
        $this->freeze('2026-12-14 04:30:00');

        $result = app(AdminAttendanceVisibilityService::class)->records(
            $admin['user'], Request::create('/'), ['from' => '2026-12-11', 'to' => '2026-12-11', 'employee_id' => $emp['employee_id']],
        );
        $row = collect($result['items'])->firstWhere('employee_id', (int) $emp['employee_id']);
        self::assertSame(270, $row['worked_minutes']);
        self::assertSame(90, $row['break_minutes']);
        self::assertSame(2, $row['break_count']);
        self::assertSame(70, $row['idle_minutes']);
        self::assertSame('Present', $row['status']); // 270 >= default half-day 240
        self::assertSame(
            ['below_min_working_minutes', 'excess_idle', 'excess_break_minutes', 'excess_break_count'],
            $row['policy_flags'],
        );
        self::assertSame(1, $result['summary']['policy_flagged']);
        self::assertSame(1, $result['summary']['below_min_working']);
        self::assertSame(1, $result['summary']['excess_idle']);

        // Raising the half-day threshold above 270 flips the same day.
        $policies->configure($admin['user'], 'attendance.half_day_threshold_minutes', 300, 'Worker 1 half-day test', $audit);
        $result = app(AdminAttendanceVisibilityService::class)->records(
            $admin['user'], Request::create('/'), ['from' => '2026-12-11', 'to' => '2026-12-11', 'employee_id' => $emp['employee_id']],
        );
        $row = collect($result['items'])->firstWhere('employee_id', (int) $emp['employee_id']);
        self::assertSame('Half-day', $row['status']);
    }

    // ------------------------------------------------------------------
    // 2. Missing login/logout report
    // ------------------------------------------------------------------

    public function test_missing_report_is_hierarchy_scoped_with_exports(): void
    {
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all'], 'w1-admin3@example.test', 'EEV-W1-05');
        $manager = $this->makeEmployeeUser('Manager', ['attendance.history.view.department'], 'w1-mgr@example.test', 'EEV-W1-06');
        $tl = $this->makeEmployeeUser('Team Leader', ['attendance.history.view.team'], 'w1-tl@example.test', 'EEV-W1-07');
        $empA = $this->makeEmployeeUser('Employee', [], 'w1-empa@example.test', 'EEV-W1-08');
        $empB = $this->makeEmployeeUser('Employee', [], 'w1-empb@example.test', 'EEV-W1-09');
        $empC = $this->makeEmployeeUser('Employee', [], 'w1-empc@example.test', 'EEV-W1-10');
        $this->seedManager((int) $empA['employee_id'], (int) $manager['employee_id']);
        $this->seedTeam((int) $empB['employee_id'], (int) $tl['employee_id'], (int) $tl['user']->getKey());

        // empA: worked Thu with TCR, absent Fri => missing_clock_in Fri.
        $this->seedWorkedDay((int) $empA['employee_id'], '2026-12-10', '03:30:00', '12:30:00');
        $this->seedTcr((int) $empA['employee_id'], '2026-12-10');
        // empB: open session Thu, no TCR => missing_clock_out + missing_tcr Thu;
        // also no clock-in Fri => missing_clock_in Fri.
        $dayB = $this->seedDay((int) $empB['employee_id'], '2026-12-10');
        $this->seedSession($dayB, (int) $empB['employee_id'], '2026-12-10 03:30:00', null);
        // empC: clean both days.
        foreach (['2026-12-10', '2026-12-11'] as $date) {
            $this->seedWorkedDay((int) $empC['employee_id'], $date, '03:30:00', '12:30:00');
            $this->seedTcr((int) $empC['employee_id'], $date);
        }
        $this->freeze('2026-12-14 04:30:00'); // Mon 10:00 IST
        $filters = ['from' => '2026-12-10', 'to' => '2026-12-11', 'per_page' => 100];
        $service = app(MissingAttendanceReportService::class);

        $this->authenticate($admin['user'], 'Admin');
        $org = $service->report($admin['user']->fresh(), Request::create('/'), $filters);
        $orgKeys = collect($org['all_rows'])->map(fn (array $row): string => $row['employee_id'].'|'.$row['work_date'].'|'.implode(',', $row['issues']))->all();
        self::assertContains($empA['employee_id'].'|2026-12-11|missing_clock_in', $orgKeys);
        self::assertContains($empB['employee_id'].'|2026-12-10|missing_clock_out,missing_tcr', $orgKeys);
        self::assertContains($empB['employee_id'].'|2026-12-11|missing_clock_in', $orgKeys);
        // empA Fri + empB Fri + Admin/Manager/TL absent both days (org scope).
        self::assertSame(8, $org['summary']['missing_clock_in']);
        self::assertSame(1, $org['summary']['missing_clock_out']);
        self::assertSame(1, $org['summary']['missing_tcr']);
        // Admin/manager/TL themselves have no clock-ins those days and
        // are in org scope; empC must be clean.
        self::assertFalse(collect($org['all_rows'])->contains(fn (array $row): bool => $row['employee_id'] === (int) $empC['employee_id']));

        $this->authenticate($manager['user'], 'Manager');
        $subtree = $service->report($manager['user']->fresh(), Request::create('/'), $filters);
        self::assertSame([(int) $empA['employee_id']],
            collect($subtree['all_rows'])->pluck('employee_id')->unique()->values()->all());

        $this->authenticate($tl['user'], 'Team Leader');
        $team = $service->report($tl['user']->fresh(), Request::create('/'), $filters);
        // Team scope = shared-team members, which includes the TL.
        self::assertSame([(int) $tl['employee_id'], (int) $empB['employee_id']],
            collect($team['all_rows'])->pluck('employee_id')->unique()->values()->all());

        // Employee without history access: 403.
        $this->authenticate($empC['user'], 'Employee');
        try {
            $service->report($empC['user']->fresh(), Request::create('/'), $filters);
            self::fail('Expected 403 for employee without attendance history access.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            self::assertSame(403, $exception->getStatusCode());
        }

        // Exports carry the same rows.
        $this->authenticate($admin['user'], 'Admin');
        $csv = $service->exportCsv($admin['user']->fresh(), Request::create('/'), $filters);
        ob_start();
        $csv->sendContent();
        $csvBody = (string) ob_get_clean();
        self::assertStringContainsString('work_date,employee_id,employee_number', $csvBody);
        self::assertStringContainsString('missing_clock_out, missing_tcr', $csvBody);
        $xlsx = $service->exportXlsx($admin['user']->fresh(), Request::create('/'), $filters);
        self::assertStringStartsWith('PK', $xlsx);

        // HTTP surface.
        $this->authenticate($manager['user'], 'Manager');
        $this->getJson('/api/v1/attendance/missing-report?from=2026-12-10&to=2026-12-11')
            ->assertOk()
            ->assertJsonPath('summary.missing_clock_in', 1)
            ->assertJsonPath('data.0.employee_id', (int) $empA['employee_id']);
    }

    // ------------------------------------------------------------------
    // 3 + 4. Warning notifications and TCR escalation
    // ------------------------------------------------------------------

    public function test_attendance_warnings_fire_once_and_dedupe(): void
    {
        $tl = $this->makeEmployeeUser('Team Leader', [], 'w1-wtl@example.test', 'EEV-W1-11');
        $manager = $this->makeEmployeeUser('Manager', [], 'w1-wmgr@example.test', 'EEV-W1-12');
        $noIn = $this->makeEmployeeUser('Employee', [], 'w1-noin@example.test', 'EEV-W1-13');
        $absent = $this->makeEmployeeUser('Employee', [], 'w1-absent@example.test', 'EEV-W1-14');
        $open = $this->makeEmployeeUser('Employee', [], 'w1-open@example.test', 'EEV-W1-15');
        foreach ([$noIn, $absent, $open] as $emp) {
            $this->seedTeam((int) $emp['employee_id'], (int) $tl['employee_id'], (int) $tl['user']->getKey());
            $this->seedManager((int) $emp['employee_id'], (int) $manager['employee_id']);
        }
        // TL + manager present both days so they raise no warnings.
        foreach ([$tl, $manager] as $person) {
            $this->seedWorkedDay((int) $person['employee_id'], '2026-12-10', '03:30:00', '12:30:00');
            $this->seedWorkedDay((int) $person['employee_id'], '2026-12-11', '03:30:00', null);
        }
        // noIn worked Thu, nothing Fri. absent: nothing Thu, in Fri.
        // open: open session Thu (shift 09:00-18:00), nothing Fri.
        $this->seedWorkedDay((int) $noIn['employee_id'], '2026-12-10', '03:30:00', '12:30:00');
        $this->seedWorkedDay((int) $absent['employee_id'], '2026-12-11', '03:30:00', null);
        $shiftId = $this->seedShift('09:00:00', '18:00:00', 15);
        $dayOpen = $this->seedDay((int) $open['employee_id'], '2026-12-10', $shiftId);
        $this->seedSession($dayOpen, (int) $open['employee_id'], '2026-12-10 03:30:00', null);

        $this->freeze('2026-12-11 05:30:00'); // Fri 11:00 IST
        $created = app(AttendanceAlertService::class)->evaluateAttendanceWarnings();
        self::assertSame(3, $created[AttendanceAlertService::EVENT_ABSENT]); // absent emp + TL + manager
        self::assertSame(4, $created[AttendanceAlertService::EVENT_MISSING_CLOCK_IN]); // noIn + open, each emp + TL
        self::assertSame(3, $created[AttendanceAlertService::EVENT_MISSING_CLOCK_OUT]); // open emp + TL + manager
        self::assertSame(0, $created[AttendanceAlertService::EVENT_TCR_ESCALATION]); // disabled by default

        $again = app(AttendanceAlertService::class)->evaluateAttendanceWarnings();
        self::assertSame([0, 0, 0, 0], array_values($again));
        self::assertSame(10, DB::table('notifications')->count());
    }

    public function test_disabled_warning_rule_suppresses_automation(): void
    {
        $emp = $this->makeEmployeeUser('Employee', [], 'w1-rule@example.test', 'EEV-W1-16');
        DB::table('notification_rules')->insert([
            'code' => 'ADMIN_ATTENDANCE_ABSENT', 'version' => 1,
            'event_key' => AttendanceAlertService::EVENT_ABSENT,
            'channels' => json_encode(['in_app']), 'recipient_rules' => json_encode(['employee']),
            'conditions' => json_encode([]), 'delay_minutes' => 0, 'enabled' => false,
            'status' => 'active', 'updated_by_user_id' => null,
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->freeze('2026-12-11 05:30:00');

        $created = app(AttendanceAlertService::class)->evaluateAttendanceWarnings();
        self::assertSame(0, $created[AttendanceAlertService::EVENT_ABSENT]);
        self::assertSame(0, DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_ABSENT)->count());
    }

    public function test_missing_tcr_escalation_is_disabled_until_admin_sets_cutoff(): void
    {
        $admin = $this->makeEmployeeUser('Admin', [], 'w1-tadmin@example.test', 'EEV-W1-17');
        $hr = $this->makeEmployeeUser('HR', [], 'w1-thr@example.test', 'EEV-W1-18');
        $manager = $this->makeEmployeeUser('Manager', [], 'w1-tmgr@example.test', 'EEV-W1-19');
        $emp = $this->makeEmployeeUser('Employee', [], 'w1-temp@example.test', 'EEV-W1-20');
        $this->seedManager((int) $emp['employee_id'], (int) $manager['employee_id']);
        // Worked Wed, closed, no TCR. Everyone else present Wed-Fri so
        // only the escalation is under test.
        $this->seedWorkedDay((int) $emp['employee_id'], '2026-12-09', '03:30:00', '12:30:00');
        foreach ([$admin, $hr, $manager, $emp] as $person) {
            $this->seedWorkedDay((int) $person['employee_id'], '2026-12-10', '03:30:00', '12:30:00');
            $this->seedTcr((int) $person['employee_id'], '2026-12-10');
            $this->seedWorkedDay((int) $person['employee_id'], '2026-12-11', '03:30:00', null);
        }
        $this->freeze('2026-12-11 05:30:00'); // Fri 11:00 IST

        $alerts = app(AttendanceAlertService::class);
        self::assertSame(0, $alerts->evaluateAttendanceWarnings()[AttendanceAlertService::EVENT_TCR_ESCALATION]);

        app(PolicySettings::class)->configure($admin['user'], 'tcr.missing_escalation_cutoff_hours', 24,
            'Worker 1 escalation test', app(OrganizationAudit::class));
        $created = $alerts->evaluateAttendanceWarnings();
        self::assertSame(2, $created[AttendanceAlertService::EVENT_TCR_ESCALATION]); // manager + HR, not employee
        $recipients = DB::table('notifications')
            ->where('data->event_key', AttendanceAlertService::EVENT_TCR_ESCALATION)
            ->pluck('notifiable_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        self::assertSame(
            collect([$manager['user']->getKey(), $hr['user']->getKey()])->sort()->values()->all(),
            $recipients,
        );
        self::assertSame(0, $alerts->evaluateAttendanceWarnings()[AttendanceAlertService::EVENT_TCR_ESCALATION]);
    }

    // ------------------------------------------------------------------
    // 5. Approval centre completion
    // ------------------------------------------------------------------

    public function test_approval_centre_new_categories_decide_and_self_approval_denied(): void
    {
        $hr = $this->makeEmployeeUser('HR', [
            'employees.documents.review.all', 'performance.review.all', 'salary.records.manage',
        ], 'w1-ahr@example.test', 'EEV-W1-21');
        $emp = $this->makeEmployeeUser('Employee', [], 'w1-aemp@example.test', 'EEV-W1-22');
        $reviewer = $this->makeEmployeeUser('Manager', [], 'w1-arev@example.test', 'EEV-W1-23');
        $this->freeze('2026-12-14 04:30:00');

        $docId = $this->seedDocument((int) $emp['employee_id'], 'aadhaar', (int) $emp['user']->getKey(), '2026-12-13 04:30:00');
        $salaryDocId = $this->seedDocument((int) $emp['employee_id'], 'salary_slip', (int) $emp['user']->getKey(), '2026-12-13 04:30:00');
        $ownDocId = $this->seedDocument((int) $hr['employee_id'], 'aadhaar', (int) $hr['user']->getKey(), '2026-12-13 04:30:00');
        $reviewId = (int) DB::table('performance_reviews')->insertGetId([
            'employee_id' => $emp['employee_id'], 'performance_cycle_id' => 1,
            'reviewer_employee_id' => $reviewer['employee_id'], 'final_score' => 82.5,
            'reviewer_comments' => 'Strong quarter', 'status' => 'pending_approval',
            'created_at' => '2026-12-13 04:30:00', 'updated_at' => '2026-12-13 04:30:00',
        ]);
        $adjustmentId = $this->seedSalaryAdjustment((int) $emp['employee_id'], (int) $reviewer['user']->getKey(), '2026-12-13 04:30:00');
        $selfAdjustmentId = $this->seedSalaryAdjustment((int) $emp['employee_id'], (int) $hr['user']->getKey(), '2026-12-13 04:30:00');

        $this->authenticate($hr['user'], 'HR');
        $approvals = app(CentralApprovalService::class);
        $queue = $approvals->queue($hr['user']->fresh(), ['status' => 'pending', 'per_page' => 100]);
        $keys = collect($queue['data'])->map(fn (array $row): string => $row['category'].':'.$row['request_id'])->all();
        self::assertContains('document_verification:'.$docId, $keys);
        self::assertContains('performance_review:'.$reviewId, $keys);
        self::assertContains('salary_adjustment:'.$adjustmentId, $keys);
        self::assertNotContains('document_verification:'.$salaryDocId, $keys); // salary evidence guard
        self::assertNotContains('document_verification:'.$ownDocId, $keys); // self-approval denied
        self::assertNotContains('salary_adjustment:'.$selfAdjustmentId, $keys); // self-approval denied
        foreach ($queue['data'] as $row) {
            self::assertFalse($row['is_overdue']); // SLA off by default
        }

        $counts = $approvals->counts($hr['user']->fresh());
        self::assertSame(3, $counts['total']);
        self::assertSame(0, $counts['overdue_total']);
        self::assertSame(0, $counts['sla_hours']);

        // Decide all three over HTTP, consistent with other categories.
        $this->postJson("/api/v1/approvals/document_verification/{$docId}/decision",
            ['decision' => 'approved', 'reason' => 'Document verified against original'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        self::assertSame('verified', DB::table('employee_documents')->where('id', $docId)->value('verification_status'));
        self::assertSame((int) $hr['user']->getKey(), (int) DB::table('employee_documents')->where('id', $docId)->value('reviewed_by_user_id'));

        $this->postJson("/api/v1/approvals/performance_review/{$reviewId}/decision",
            ['decision' => 'approved', 'reason' => 'Review approved in calibration'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        self::assertSame('approved', DB::table('performance_reviews')->where('id', $reviewId)->value('status'));

        $this->postJson("/api/v1/approvals/salary_adjustment/{$adjustmentId}/decision",
            ['decision' => 'rejected', 'reason' => 'Awaiting payroll rules from Director'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $adjustment = DB::table('salary_adjustment_requests')->where('id', $adjustmentId)->first();
        self::assertSame('rejected', $adjustment->status);
        self::assertSame('Awaiting payroll rules from Director', $adjustment->decision_reason);
        self::assertNotNull($adjustment->decided_at_utc);

        // Self-approval attempt is a 404 (never enters the scoped queue).
        $this->postJson("/api/v1/approvals/salary_adjustment/{$selfAdjustmentId}/decision",
            ['decision' => 'approved', 'reason' => 'Trying to approve my own request'])
            ->assertNotFound();
        self::assertSame('submitted', DB::table('salary_adjustment_requests')->where('id', $selfAdjustmentId)->value('status'));

        // Audit trail written for each decision.
        self::assertSame(3, DB::table('audit_logs')->whereIn('action', [
            'employee_document.verified', 'performance_review.approved', 'salary_adjustment.rejected',
        ])->count());
    }

    public function test_approval_overdue_flag_and_filter_follow_admin_sla(): void
    {
        $admin = $this->makeEmployeeUser('Admin', [], 'w1-oadmin@example.test', 'EEV-W1-24');
        $hr = $this->makeEmployeeUser('HR', ['employees.documents.review.all'], 'w1-ohr@example.test', 'EEV-W1-25');
        $emp = $this->makeEmployeeUser('Employee', [], 'w1-oemp@example.test', 'EEV-W1-26');
        $oldDoc = $this->seedDocument((int) $emp['employee_id'], 'aadhaar', (int) $emp['user']->getKey(), '2026-12-10 04:30:00');
        $newDoc = $this->seedDocument((int) $emp['employee_id'], 'pan', (int) $emp['user']->getKey(), '2026-12-14 03:30:00');
        $this->freeze('2026-12-14 04:30:00');

        app(PolicySettings::class)->configure($admin['user'], 'approvals.sla_hours', 24,
            'Worker 1 SLA test', app(OrganizationAudit::class));

        $this->authenticate($hr['user'], 'HR');
        $approvals = app(CentralApprovalService::class);
        $queue = $approvals->queue($hr['user']->fresh(), ['status' => 'pending', 'per_page' => 100]);
        $byId = collect($queue['data'])->keyBy('request_id');
        self::assertTrue($byId[$oldDoc]['is_overdue']);
        self::assertFalse($byId[$newDoc]['is_overdue']);

        $overdueOnly = $approvals->queue($hr['user']->fresh(), ['overdue' => true, 'per_page' => 100]);
        self::assertSame([$oldDoc], collect($overdueOnly['data'])->pluck('request_id')->all());

        $counts = $approvals->counts($hr['user']->fresh());
        self::assertSame(24, $counts['sla_hours']);
        self::assertSame(1, $counts['overdue_total']);
        self::assertSame(1, $counts['overdue_by_category']['document_verification']);
    }

    public function test_performance_review_team_scope_for_team_leader(): void
    {
        $tl = $this->makeEmployeeUser('Team Leader', ['performance.review.team'], 'w1-ptl@example.test', 'EEV-W1-27');
        $member = $this->makeEmployeeUser('Employee', [], 'w1-pmem@example.test', 'EEV-W1-28');
        $outsider = $this->makeEmployeeUser('Employee', [], 'w1-pout@example.test', 'EEV-W1-29');
        $reviewer = $this->makeEmployeeUser('Manager', [], 'w1-prev@example.test', 'EEV-W1-30');
        $this->seedTeam((int) $member['employee_id'], (int) $tl['employee_id'], (int) $tl['user']->getKey());
        $memberReview = $this->seedPerformanceReview((int) $member['employee_id'], (int) $reviewer['employee_id']);
        $outsiderReview = $this->seedPerformanceReview((int) $outsider['employee_id'], (int) $reviewer['employee_id']);
        $this->freeze('2026-12-14 04:30:00');

        $this->authenticate($tl['user'], 'Team Leader');
        $queue = app(CentralApprovalService::class)->queue($tl['user']->fresh(), ['status' => 'pending', 'per_page' => 100]);
        $ids = collect($queue['data'])->where('category', 'performance_review')->pluck('request_id')->all();
        self::assertContains($memberReview, $ids);
        self::assertNotContains($outsiderReview, $ids);
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function freeze(string $utc): void
    {
        Carbon::setTestNow(CarbonImmutable::parse($utc, 'UTC'));
    }

    /** @param list<string> $permissions @return array{user: User, employee_id: int} */
    private function makeEmployeeUser(string $roleName, array $permissions, string $email, string $employeeNumber): array
    {
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $role = Role::findOrCreate($roleName, 'web');
        // Accumulate: several users share a role across one test.
        $role->syncPermissions(array_values(array_unique([
            ...$role->permissions->pluck('name')->all(), ...$permissions,
        ])));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create([
            'email' => $email,
            'account_status' => 'active',
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        $employeeId = (int) DB::table('employees')->insertGetId([
            'user_id' => $user->id,
            'employee_number' => $employeeNumber,
            'status' => 'active',
            'designation_id' => null,
        ]);

        return ['user' => $user, 'employee_id' => $employeeId];
    }

    private function authenticate(User $user, string $roleName): void
    {
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($user, $roleName);
        Sanctum::actingAs($user->fresh(), [], 'web');
    }

    private function seedShift(string $start, string $end, int $grace): int
    {
        return (int) DB::table('shifts')->insertGetId([
            'code' => 'W1-SHF-'.strtoupper(Str::random(6)), 'version' => 1, 'name' => 'Worker 1 shift',
            'start_time' => $start, 'end_time' => $end, 'break_duration_minutes' => 0,
            'arrival_grace_minutes' => $grace, 'departure_grace_minutes' => 0,
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }

    private function seedDay(int $employeeId, string $date, ?int $shiftId = null): int
    {
        return (int) DB::table('attendance_days')->insertGetId([
            'employee_id' => $employeeId, 'shift_id' => $shiftId, 'office_id' => null,
            'work_date' => $date, 'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }

    private function seedSession(int $dayId, int $employeeId, string $checkInUtc, ?string $checkOutUtc): int
    {
        return (int) DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $employeeId, 'session_number' => 1,
            'check_in_at_utc' => $checkInUtc, 'check_out_at_utc' => $checkOutUtc,
            'check_in_source' => 'manual_entry', 'check_out_source' => $checkOutUtc === null ? null : 'manual_entry',
            'work_mode' => 'office', 'office_id' => null, 'status' => 'active',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }

    private function seedWorkedDay(int $employeeId, string $date, string $checkInTimeUtc, ?string $checkOutTimeUtc): int
    {
        $dayId = $this->seedDay($employeeId, $date);
        $this->seedSession($dayId, $employeeId, $date.' '.$checkInTimeUtc,
            $checkOutTimeUtc === null ? null : $date.' '.$checkOutTimeUtc);

        return $dayId;
    }

    private function seedTcr(int $employeeId, string $date): void
    {
        DB::table('daily_tcr_reports')->insert([
            'employee_id' => $employeeId, 'work_date' => $date, 'status' => 'submitted',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }

    private function seedDocument(int $employeeId, string $type, int $uploadedByUserId, string $uploadedAtUtc): int
    {
        return (int) DB::table('employee_documents')->insertGetId([
            'employee_id' => $employeeId, 'uploaded_by_user_id' => $uploadedByUserId,
            'reviewed_by_user_id' => null, 'document_type' => $type,
            'storage_disk' => 'private', 'storage_key' => 'w1/'.$type.'-'.Str::random(8),
            'original_filename' => $type.'.pdf', 'mime_type' => 'application/pdf',
            'size_bytes' => 1024, 'sha256' => hash('sha256', $type.$employeeId.$uploadedAtUtc),
            'verification_status' => 'pending', 'review_notes' => null,
            'uploaded_at_utc' => $uploadedAtUtc, 'reviewed_at_utc' => null,
            'created_at' => $uploadedAtUtc, 'updated_at' => $uploadedAtUtc,
        ]);
    }

    private function seedPerformanceReview(int $employeeId, int $reviewerEmployeeId): int
    {
        return (int) DB::table('performance_reviews')->insertGetId([
            'employee_id' => $employeeId, 'performance_cycle_id' => 1,
            'reviewer_employee_id' => $reviewerEmployeeId, 'final_score' => 75,
            'reviewer_comments' => 'Solid', 'status' => 'submitted',
            'created_at' => '2026-12-13 04:30:00', 'updated_at' => '2026-12-13 04:30:00',
        ]);
    }

    private function seedSalaryAdjustment(int $employeeId, int $requestedByUserId, string $createdAtUtc): int
    {
        return (int) DB::table('salary_adjustment_requests')->insertGetId([
            'employee_id' => $employeeId, 'employee_salary_record_id' => null,
            'requested_by_user_id' => $requestedByUserId, 'reviewed_by_user_id' => null,
            'approved_by_user_id' => null, 'adjustment_type' => 'salary_revision',
            'amount' => 5000, 'currency' => 'INR', 'effective_on' => '2027-01-01',
            'reason' => 'Annual revision proposal', 'status' => 'submitted',
            'reviewed_at_utc' => null, 'decided_at_utc' => null, 'decision_reason' => null,
            'created_at' => $createdAtUtc, 'updated_at' => $createdAtUtc,
        ]);
    }

    private function seedTeam(int $employeeId, int $leaderEmployeeId, int $assignedByUserId): int
    {
        $deptId = (int) DB::table('departments')->insertGetId(['code' => 'W1-DEPT-'.strtoupper(Str::random(6)), 'name' => 'Worker 1 dept']);
        $officeId = (int) DB::table('offices')->insertGetId(['code' => 'W1-OFF-'.strtoupper(Str::random(6)), 'name' => 'Worker 1 office', 'latitude' => 19.076, 'longitude' => 72.8777, 'geofence_radius_meters' => 500]);
        $teamId = (int) DB::table('teams')->insertGetId([
            'department_id' => $deptId, 'office_id' => $officeId, 'code' => 'W1-TEAM-'.strtoupper(Str::random(6)), 'name' => 'Worker 1 team', 'status' => 'active',
        ]);
        $now = '2026-12-01 00:00:00';
        foreach (array_unique([$employeeId, $leaderEmployeeId]) as $memberId) {
            DB::table('team_members')->insert([
                'employee_id' => $memberId, 'team_id' => $teamId, 'membership_type' => 'primary',
                'status' => 'active', 'effective_from' => $now, 'effective_to' => null,
            ]);
        }
        DB::table('team_lead_assignments')->insert([
            'team_id' => $teamId, 'employee_id' => $leaderEmployeeId, 'assigned_by_user_id' => $assignedByUserId,
            'status' => 'active', 'effective_from' => $now, 'effective_to' => null,
        ]);

        return $teamId;
    }

    private function seedManager(int $employeeId, int $managerEmployeeId): void
    {
        DB::table('reporting_relationships')->insert([
            'employee_id' => $employeeId, 'reports_to_employee_id' => $managerEmployeeId,
            'relationship_type' => 'primary', 'status' => 'active',
            'effective_from' => '2026-12-01 00:00:00',
            'effective_to' => null, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }

    private function createMinimalSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('account_status')->default('active');
            $table->boolean('must_change_password')->default(false);
            $table->rememberToken();
            $table->boolean('initial_setup_required')->default(false);
            $table->timestamp('temporary_password_expires_at')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->string('guard_name'); $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->string('guard_name'); $table->timestamps();
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id'); $table->string('model_type'); $table->unsignedBigInteger('model_id');
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id'); $table->string('model_type'); $table->unsignedBigInteger('model_id');
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id'); $table->unsignedBigInteger('role_id');
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('designation_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('employee_number')->unique();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('employment_ended_at')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_onboarding_records', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('pending'); $table->timestamps();
        });
        Schema::create('system_access_sessions', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->string('session_fingerprint')->nullable();
            $table->string('web_session_id')->nullable();
            $table->timestamp('logged_in_at_utc')->nullable();
            $table->timestamp('logged_out_at_utc')->nullable();
            $table->string('status')->default('active'); $table->timestamps();
        });
        Schema::create('departments', function (Blueprint $table): void {
            $table->id(); $table->string('code')->unique(); $table->string('name'); $table->timestamps();
        });
        Schema::create('designations', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('department_id');
            $table->string('code'); $table->string('name'); $table->softDeletes(); $table->timestamps();
        });
        Schema::create('offices', function (Blueprint $table): void {
            $table->id(); $table->string('code')->unique(); $table->string('name');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->integer('geofence_radius_meters')->nullable(); $table->timestamps();
        });
        Schema::create('teams', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('department_id');
            $table->unsignedBigInteger('office_id'); $table->string('code')->unique();
            $table->string('name'); $table->string('status')->default('active');
            $table->softDeletes(); $table->timestamps();
        });
        Schema::create('team_members', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('team_id');
            $table->string('membership_type')->default('primary');
            $table->string('status')->default('active');
            $table->dateTime('effective_from'); $table->dateTime('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('team_lead_assignments', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('assigned_by_user_id');
            $table->string('status')->default('active');
            $table->dateTime('effective_from'); $table->dateTime('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('reporting_relationships', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('reports_to_employee_id');
            $table->string('relationship_type')->default('primary');
            $table->string('status')->default('active');
            $table->dateTime('effective_from'); $table->dateTime('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('shifts', function (Blueprint $table): void {
            $table->id(); $table->string('code'); $table->integer('version')->default(1);
            $table->string('name')->nullable(); $table->string('start_time')->nullable();
            $table->string('end_time')->nullable(); $table->integer('break_duration_minutes')->default(0);
            $table->integer('arrival_grace_minutes')->default(0);
            $table->integer('departure_grace_minutes')->default(0); $table->timestamps();
        });
        Schema::create('system_settings', function (Blueprint $table): void {
            $table->id(); $table->string('setting_key')->unique();
            $table->string('category')->nullable(); $table->text('setting_value')->nullable();
            $table->string('external_secret_reference')->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('updated_by_user_id')->nullable(); $table->timestamps();
        });
        Schema::create('attendance_days', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->date('work_date'); $table->string('work_timezone', 64);
            $table->string('status')->default('open'); $table->timestamps();
        });
        Schema::create('attendance_sessions', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedSmallInteger('session_number');
            $table->dateTime('check_in_at_utc', 6)->nullable();
            $table->string('check_in_source')->nullable();
            $table->unsignedBigInteger('check_in_punch_id')->nullable();
            $table->dateTime('check_out_at_utc', 6)->nullable();
            $table->string('check_out_source')->nullable();
            $table->unsignedBigInteger('check_out_punch_id')->nullable();
            $table->string('work_mode')->default('office');
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('status')->default('active'); $table->timestamps();
        });
        Schema::create('attendance_break_sessions', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('started_by_user_id');
            $table->unsignedBigInteger('ended_by_user_id')->nullable();
            $table->string('break_type')->default('scheduled');
            $table->dateTime('started_at_utc', 6); $table->dateTime('ended_at_utc', 6)->nullable();
            $table->string('status')->default('active'); $table->timestamps();
        });
        Schema::create('desktop_activity_intervals', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('desktop_device_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('work_mode_interval_id');
            $table->string('offline_lease_id'); $table->string('client_event_uuid');
            $table->string('activity_state');
            $table->string('connectivity_state')->default('unknown');
            $table->string('client_end_reason', 64)->nullable();
            $table->dateTime('started_at_utc', 6); $table->dateTime('ended_at_utc', 6);
            $table->string('payload_hash', 64); $table->dateTime('received_at_utc', 6);
        });
        Schema::create('attendance_exceptions', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('exception_code'); $table->string('status')->default('open');
            $table->timestamps();
        });
        Schema::create('daily_tcr_reports', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->date('work_date'); $table->string('status')->default('draft');
            $table->timestamps();
        });
        Schema::create('holidays', function (Blueprint $table): void {
            $table->id(); $table->date('holiday_date');
            $table->string('status')->default('active'); $table->timestamps();
        });
        Schema::create('leave_applications', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->date('starts_on'); $table->date('ends_on');
            $table->string('status')->default('pending'); $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_role')->nullable(); $table->string('action');
            $table->string('entity_type')->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->text('before_state')->nullable(); $table->text('after_state')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('occurred_at_utc')->nullable(); $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary(); $table->string('type', 255);
            $table->string('notifiable_type', 255); $table->unsignedBigInteger('notifiable_id');
            $table->json('data'); $table->dateTime('read_at')->nullable();
            $table->char('idempotency_key', 64)->nullable()->unique();
            $table->string('category', 64)->nullable();
            $table->string('reference_type', 64)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('channel', 16)->default('in_app');
            $table->string('delivery_status', 16)->default('delivered');
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->string('last_error_code', 64)->nullable();
            $table->dateTime('next_attempt_at_utc', 6)->nullable();
            $table->dateTime('delivered_at_utc', 6)->nullable(); $table->timestamps(6);
        });
        Schema::create('notification_rules', function (Blueprint $table): void {
            $table->id(); $table->string('code', 64);
            $table->unsignedSmallInteger('version'); $table->string('event_key', 100);
            $table->json('channels'); $table->json('recipient_rules');
            $table->json('conditions')->nullable();
            $table->unsignedInteger('delay_minutes')->default(0);
            $table->boolean('enabled')->default(false);
            $table->string('status')->default('draft');
            $table->unsignedBigInteger('updated_by_user_id')->nullable(); $table->timestamps(6);
        });
        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->string('event_key', 100); $table->string('channel', 16);
            $table->boolean('enabled')->default(true);
            $table->time('quiet_hours_start')->nullable();
            $table->time('quiet_hours_end')->nullable();
            $table->string('timezone', 64)->nullable(); $table->timestamps(6);
        });
        Schema::create('employee_documents', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('uploaded_by_user_id')->nullable();
            $table->unsignedBigInteger('reviewed_by_user_id')->nullable();
            $table->string('document_type', 64);
            $table->string('storage_disk', 32)->default('private');
            $table->string('storage_key', 512); $table->string('original_filename', 255);
            $table->string('mime_type', 127)->nullable();
            $table->unsignedBigInteger('size_bytes'); $table->char('sha256', 64)->nullable();
            $table->string('verification_status')->default('pending');
            $table->text('review_notes')->nullable();
            $table->dateTime('uploaded_at_utc', 6);
            $table->dateTime('reviewed_at_utc', 6)->nullable(); $table->timestamps(6);
        });
        Schema::create('performance_reviews', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('performance_cycle_id');
            $table->unsignedBigInteger('reviewer_employee_id');
            $table->decimal('weighted_kpi_score', 7, 3)->nullable();
            $table->decimal('manager_evaluation_score', 7, 3)->nullable();
            $table->decimal('final_score', 7, 3)->nullable();
            $table->text('reviewer_comments')->nullable();
            $table->string('status')->default('draft');
            $table->dateTime('reviewed_at_utc', 6)->nullable(); $table->timestamps(6);
        });
        Schema::create('salary_adjustment_requests', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('employee_salary_record_id')->nullable();
            $table->unsignedBigInteger('requested_by_user_id');
            $table->unsignedBigInteger('reviewed_by_user_id')->nullable();
            $table->unsignedBigInteger('approved_by_user_id')->nullable();
            $table->string('adjustment_type'); $table->decimal('amount', 16, 2);
            $table->char('currency', 3)->default('INR');
            $table->date('effective_on')->nullable(); $table->text('reason');
            $table->string('status')->default('submitted');
            $table->dateTime('reviewed_at_utc', 6)->nullable();
            $table->dateTime('decided_at_utc', 6)->nullable();
            $table->text('decision_reason')->nullable(); $table->timestamps(6);
        });
    }
}
