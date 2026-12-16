<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Attendance\AttendanceCorrectionService;
use App\Services\Attendance\IdleExceptionService;
use App\Services\Attendance\OfficialDutyService;
use App\Services\Attendance\OvertimeRequestService;
use App\Services\Attendance\TcrWorkflowService;
use App\Services\Employees\CentralApprovalService;
use App\Services\Employees\EmployeeWfhRequestService;
use App\Services\Employees\NotificationPublisher;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Concerns\IdleExceptionFixtures;
use Tests\TestCase;

/**
 * Hierarchy approval visibility (Dec 2026 overnight mission):
 *
 *  1. TCR / overtime submission notifies the Team Leader (team-scoped
 *     permission), not nobody; idle-exception submission notifies too.
 *  2. Admin/HR (organisation-wide .all permissions) see and can decide
 *     TCR / overtime / WFH / official-duty requests, including a
 *     Manager's own requests; self-approval stays denied.
 *  3. A Manager who is not a team member sees subtree teams in the
 *     organisation list, team members, and analytics; other teams 404.
 *  4. Category review queues exclude the actor's own items.
 *
 * Runs on the isolated in-memory SQLite connection with a minimal schema
 * (IdleExceptionFixtures + approval tables below). Role permission sets
 * mirror DatabaseSeeder for the permissions under test.
 */
class HierarchyApprovalVisibilityTest extends TestCase
{
    use IdleExceptionFixtures;

    /** @var array<string, list<string>> */
    private array $rolePermissions = [
        'Employee' => [
            'tcr.manage.own', 'overtime.requests.manage-own', 'wfh.requests.manage-own',
            'official-duty.requests.manage-own', 'attendance.corrections.manage-own',
            'attendance.history.view-own',
        ],
        'Team Leader' => [
            'tcr.manage.own', 'tcr.review.team',
            'overtime.requests.manage-own', 'overtime.requests.review.team',
            'wfh.requests.manage-own', 'wfh.requests.decide',
            'official-duty.requests.manage-own', 'official-duty.requests.assign', 'official-duty.requests.decide',
            'attendance.corrections.manage-own', 'attendance.corrections.review.team',
            'attendance.history.view-own', 'attendance.history.view.team',
            'employees.team-members.view',
        ],
        'Manager' => [
            'tcr.manage.own', 'tcr.review.direct',
            'overtime.requests.manage-own', 'overtime.requests.review.direct',
            'wfh.requests.manage-own', 'wfh.requests.decide',
            'official-duty.requests.manage-own', 'official-duty.requests.assign', 'official-duty.requests.decide',
            'attendance.corrections.manage-own', 'attendance.corrections.review.department',
            'attendance.history.view-own', 'attendance.history.view.department',
            'employees.team-members.view',
        ],
        'HR' => [
            'tcr.manage.own', 'tcr.review.all', 'tcr.view.all',
            'overtime.requests.manage-own', 'overtime.requests.review.all',
            'wfh.requests.manage-own', 'wfh.requests.decide.all',
            'official-duty.requests.manage-own', 'official-duty.requests.decide.all',
            'attendance.corrections.manage-own', 'attendance.corrections.review.all',
            'attendance.history.view-own', 'attendance.history.view.all',
            'organization.teams.view',
        ],
        'Admin' => [
            'tcr.manage.own', 'tcr.review.all', 'tcr.view.all',
            'overtime.requests.manage-own', 'overtime.requests.review.all',
            'wfh.requests.manage-own', 'wfh.requests.decide.all',
            'official-duty.requests.manage-own', 'official-duty.requests.decide.all',
            'attendance.corrections.manage-own', 'attendance.corrections.review.all',
            'attendance.history.view-own', 'attendance.history.view.all',
            'organization.teams.view',
        ],
    ];

    /** @var array<string, array{user: User, employee_id: int, role: string}> */
    private array $people = [];

    private int $alphaTeamId;

    private int $betaTeamId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
        $this->createApprovalSchema();
        // Pre-create every role: assigning Manager auto-assigns Team Leader
        // + Employee (User::assignRole), so those roles must already exist.
        foreach ($this->rolePermissions as $roleName => $permissions) {
            foreach ($permissions as $permission) {
                \Spatie\Permission\Models\Permission::findOrCreate($permission, 'web');
            }
            \Spatie\Permission\Models\Role::findOrCreate($roleName, 'web')->syncPermissions($permissions);
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->buildHierarchy();
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function buildHierarchy(): void
    {
        $this->person('admin', 'Admin');
        $this->person('hr', 'HR');
        $this->person('mgrA', 'Manager');
        $this->person('tlA', 'Team Leader');
        $this->person('empA', 'Employee');
        $this->person('mgrB', 'Manager');
        $this->person('tlB', 'Team Leader');
        $this->person('empB', 'Employee');

        $this->reportsTo('empA', 'tlA');
        $this->reportsTo('tlA', 'mgrA');
        $this->reportsTo('mgrA', 'admin');
        $this->reportsTo('empB', 'tlB');
        $this->reportsTo('tlB', 'mgrB');
        $this->reportsTo('mgrB', 'admin');
        $this->reportsTo('hr', 'admin');

        // Managers are deliberately NOT team members.
        $this->alphaTeamId = $this->makeTeam('ALPHA', 'tlA', ['tlA', 'empA']);
        $this->betaTeamId = $this->makeTeam('BETA', 'tlB', ['tlB', 'empB']);
    }

    private function person(string $key, string $role): void
    {
        $made = $this->makeEmployeeUser($role, $this->rolePermissions[$role],
            $key.'@example.test', 'EEV-'.strtoupper($key));
        $this->people[$key] = ['user' => $made['user'], 'employee_id' => (int) $made['employee_id'], 'role' => $role];
    }

    private function reportsTo(string $employee, string $manager): void
    {
        DB::table('reporting_relationships')->insert([
            'employee_id' => $this->people[$employee]['employee_id'],
            'reports_to_employee_id' => $this->people[$manager]['employee_id'],
            'relationship_type' => 'primary',
            'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDays(30),
            'effective_to' => null,
        ]);
    }

    /** @param list<string> $memberKeys */
    private function makeTeam(string $code, string $leaderKey, array $memberKeys): int
    {
        $deptId = (int) DB::table('departments')->insertGetId(['code' => $code.'-DEPT', 'name' => $code.' dept', 'status' => 'active']);
        $officeId = (int) DB::table('offices')->insertGetId(['code' => $code.'-OFF', 'name' => $code.' office', 'status' => 'active']);
        $teamId = (int) DB::table('teams')->insertGetId([
            'department_id' => $deptId, 'office_id' => $officeId, 'code' => $code, 'name' => $code.' team', 'status' => 'active',
        ]);
        $now = CarbonImmutable::now('UTC')->subDays(30)->format('Y-m-d H:i:s');
        foreach ($memberKeys as $memberKey) {
            DB::table('team_members')->insert([
                'employee_id' => $this->people[$memberKey]['employee_id'], 'team_id' => $teamId,
                'membership_type' => 'primary', 'status' => 'active',
                'effective_from' => $now, 'effective_to' => null,
            ]);
        }
        DB::table('team_lead_assignments')->insert([
            'team_id' => $teamId, 'employee_id' => $this->people[$leaderKey]['employee_id'],
            'assigned_by_user_id' => $this->people['admin']['user']->getKey(),
            'status' => 'active', 'effective_from' => $now, 'effective_to' => null,
        ]);

        return $teamId;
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

    /** @return list<int> */
    private function centralQueueIds(string $actorKey, string $category): array
    {
        $actor = $this->act($actorKey);
        $queue = app(CentralApprovalService::class)->queue($actor, ['category' => $category, 'per_page' => 100]);

        return collect($queue['data'])->pluck('request_id')->map(fn ($id): int => (int) $id)->all();
    }

    private function notificationCount(string $recipientKey, string $eventKey): int
    {
        return DB::table('notifications')
            ->where('notifiable_id', $this->userId($recipientKey))
            ->where('channel', 'in_app')
            ->where('data', 'like', '%"event_key":"'.$eventKey.'"%')
            ->count();
    }

    private function makeTcrDraft(string $key, string $workDate): int
    {
        $reportId = (int) DB::table('daily_tcr_reports')->insertGetId([
            'employee_id' => $this->employeeId($key), 'work_date' => $workDate,
            'work_timezone' => 'Asia/Kolkata', 'version' => 1, 'status' => 'draft',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        DB::table('tcr_entries')->insert([
            'daily_tcr_report_id' => $reportId, 'employee_id' => $this->employeeId($key),
            'entry_number' => 1, 'work_description' => 'Feature work', 'work_completed' => 'Done',
            'duration_minutes' => 420, 'additional_allocation' => false,
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);

        return $reportId;
    }

    private function submitTcr(string $key, string $workDate): int
    {
        $reportId = $this->makeTcrDraft($key, $workDate);
        app(TcrWorkflowService::class)->submit($this->act($key), $reportId);

        return $reportId;
    }

    private function submitOvertime(string $key, string $workDate): int
    {
        $shiftId = (int) DB::table('shifts')->insertGetId([
            'code' => 'GEN-'.$key, 'version' => 1, 'name' => 'General',
            'start_time' => '09:00:00', 'end_time' => '18:00:00', 'break_duration_minutes' => 45,
        ]);
        $dayId = (int) DB::table('attendance_days')->insertGetId([
            'employee_id' => $this->employeeId($key), 'shift_id' => $shiftId, 'office_id' => null,
            'work_date' => $workDate, 'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
        // 09:00-19:00 IST = 03:30-13:30 UTC; 60 after-shift minutes.
        $sessionId = (int) DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $this->employeeId($key), 'session_number' => 1,
            'check_in_at_utc' => $workDate.' 03:30:00', 'check_out_at_utc' => $workDate.' 13:30:00',
            'check_in_source' => 'manual_entry', 'check_out_source' => 'manual_entry',
            'work_mode' => 'office', 'office_id' => null, 'status' => 'active',
        ]);
        $request = app(OvertimeRequestService::class)->submit($this->act($key), [
            'attendance_day_id' => $dayId,
            'attendance_session_ids' => [$sessionId],
            'requested_minutes' => 60,
            'reason' => 'Release work',
            'regular_work_summary' => 'Regular feature work',
            'overtime_work_summary' => 'Release deployment work',
        ]);

        return (int) $request->getKey();
    }

    private function insertWfh(string $key): int
    {
        $now = CarbonImmutable::now('UTC');
        $id = (int) DB::table('employee_wfh_requests')->insertGetId([
            'employee_id' => $this->employeeId($key), 'requested_by_user_id' => $this->userId($key),
            'period_type' => 'full_day', 'reason' => 'Home work', 'work_timezone' => 'Asia/Kolkata',
            'starts_at_utc' => $now->addDays(2)->format('Y-m-d H:i:s.u'),
            'ends_at_utc' => $now->addDays(2)->addHours(9)->format('Y-m-d H:i:s.u'),
            'status' => 'pending', 'requested_at_utc' => $now->format('Y-m-d H:i:s.u'),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->insertApproval('employee_wfh', $id, $key);

        return $id;
    }

    private function submitOfficialDuty(string $key, int $daysAhead): int
    {
        $local = CarbonImmutable::now('Asia/Kolkata')->addDays($daysAhead)->startOfDay();
        $request = app(OfficialDutyService::class)->submit($this->act($key), [
            'duty_date' => $local->toDateString(), 'work_timezone' => 'Asia/Kolkata',
            'purpose' => 'Client visit', 'period_type' => 'partial_day',
            'intervals' => [[
                'starts_at' => $local->addHours(10)->format('Y-m-d\TH:i:sP'),
                'ends_at' => $local->addHours(12)->format('Y-m-d\TH:i:sP'),
                'visit_location' => 'Client office',
            ]],
        ]);

        return (int) $request->getKey();
    }

    private function insertApproval(string $type, int $requestId, string $requesterKey): void
    {
        DB::table('approval_records')->insert([
            'request_type' => $type, 'request_id' => $requestId, 'step_number' => 1,
            'requested_by_user_id' => $this->userId($requesterKey), 'assigned_to_user_id' => null,
            'decision' => 'pending', 'requested_at_utc' => now('UTC'),
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }

    /**
     * One pending request per category for a Manager (whose reporting
     * manager is Admin).
     *
     * @return array<string, int> category => request id
     */
    private function managerRequests(string $managerKey, string $tcrDate, string $overtimeDate, int $dutyDaysAhead): array
    {
        return [
            'tcr' => $this->submitTcr($managerKey, $tcrDate),
            'overtime' => $this->submitOvertime($managerKey, $overtimeDate),
            'wfh' => $this->insertWfh($managerKey),
            'official_duty' => $this->submitOfficialDuty($managerKey, $dutyDaysAhead),
        ];
    }

    // ------------------------------------------------------------------
    // Issue 1: submission notifications resolve to the Team Leader
    // ------------------------------------------------------------------

    public function test_employee_tcr_and_overtime_submission_notifies_team_leader(): void
    {
        $this->submitTcr('empA', '2026-12-10');
        self::assertSame(1, $this->notificationCount('tlA', 'tcr.submitted'));
        self::assertSame(0, $this->notificationCount('mgrA', 'tcr.submitted'));
        $tcrNotification = DB::table('notifications')->where('notifiable_id', $this->userId('tlA'))->first();
        self::assertSame('tcr.review.team', json_decode($tcrNotification->data, true)['required_permission']);

        $this->submitOvertime('empA', '2026-12-10');
        self::assertSame(1, $this->notificationCount('tlA', 'overtime.submitted'));
        self::assertSame(0, $this->notificationCount('mgrA', 'overtime.submitted'));
    }

    public function test_manager_submission_notifies_admin_org_reviewer(): void
    {
        $this->submitTcr('mgrA', '2026-12-10');
        self::assertSame(1, $this->notificationCount('admin', 'tcr.submitted'));

        $this->submitOvertime('mgrA', '2026-12-10');
        self::assertSame(1, $this->notificationCount('admin', 'overtime.submitted'));

        $this->submitOfficialDuty('mgrA', 3);
        self::assertSame(1, $this->notificationCount('admin', 'official_duty.requested'));
    }

    public function test_official_duty_and_idle_exception_submission_notify_team_leader(): void
    {
        $this->submitOfficialDuty('empA', 3);
        self::assertSame(1, $this->notificationCount('tlA', 'official_duty.requested'));

        // WFH reviewer resolution: TL holds wfh.requests.decide and is the
        // reporting manager, so it already resolved; pin it.
        self::assertSame($this->userId('tlA'),
            app(NotificationPublisher::class)->assignedReviewer($this->employeeId('empA'), 'wfh.requests.decide'));

        $seeded = $this->seedIdleDay($this->employeeId('empA'), '2026-12-11');
        app(IdleExceptionService::class)->raise($this->act('empA'), [
            'desktop_activity_interval_id' => $seeded['idle_interval_id'],
            'reason' => 'Was on a client call.',
        ]);
        self::assertSame(1, $this->notificationCount('tlA', 'idle_exception.requested'));
    }

    // ------------------------------------------------------------------
    // Issue 2: Admin/HR org-wide visibility and decisions
    // ------------------------------------------------------------------

    public function test_admin_and_hr_see_and_decide_manager_requests_via_central_approvals(): void
    {
        $alpha = $this->managerRequests('mgrA', '2026-12-09', '2026-12-10', 3);
        $beta = $this->managerRequests('mgrB', '2026-12-09', '2026-12-10', 4);

        foreach (['admin', 'hr'] as $orgActor) {
            foreach (['tcr', 'overtime', 'wfh', 'official_duty'] as $category) {
                $ids = $this->centralQueueIds($orgActor, $category);
                self::assertContains($alpha[$category], $ids, "{$orgActor} must see mgrA {$category}");
                self::assertContains($beta[$category], $ids, "{$orgActor} must see mgrB {$category}");
            }
        }

        // Admin decides the Alpha manager's four requests.
        $admin = $this->act('admin');
        $central = app(CentralApprovalService::class);
        $central->decide($admin, 'tcr', $alpha['tcr'], 'approved', null, null);
        $central->decide($admin, 'overtime', $alpha['overtime'], 'approved', null, 60);
        $central->decide($admin, 'wfh', $alpha['wfh'], 'approved', null, null);
        $central->decide($admin, 'official_duty', $alpha['official_duty'], 'approved', null, null);

        // HR decides the Beta manager's four requests.
        $hr = $this->act('hr');
        $central->decide($hr, 'tcr', $beta['tcr'], 'approved', null, null);
        $central->decide($hr, 'overtime', $beta['overtime'], 'approved', null, 60);
        $central->decide($hr, 'wfh', $beta['wfh'], 'rejected', 'Coverage needed', null);
        $central->decide($hr, 'official_duty', $beta['official_duty'], 'approved', null, null);

        self::assertSame('approved', DB::table('daily_tcr_reports')->where('id', $alpha['tcr'])->value('status'));
        self::assertSame('approved', DB::table('daily_tcr_reports')->where('id', $beta['tcr'])->value('status'));
        self::assertSame('approved', DB::table('overtime_requests')->where('id', $alpha['overtime'])->value('status'));
        self::assertSame('approved', DB::table('overtime_requests')->where('id', $beta['overtime'])->value('status'));
        self::assertSame('approved', DB::table('employee_wfh_requests')->where('id', $alpha['wfh'])->value('status'));
        self::assertSame('rejected', DB::table('employee_wfh_requests')->where('id', $beta['wfh'])->value('status'));
        self::assertSame('approved', DB::table('official_duty_requests')->where('id', $alpha['official_duty'])->value('status'));
        self::assertSame('approved', DB::table('official_duty_requests')->where('id', $beta['official_duty'])->value('status'));
    }

    public function test_admin_cannot_decide_own_requests(): void
    {
        $own = [
            'tcr' => $this->submitTcr('admin', '2026-12-10'),
            'overtime' => $this->submitOvertime('admin', '2026-12-10'),
            'wfh' => $this->insertWfh('admin'),
            'official_duty' => $this->submitOfficialDuty('admin', 3),
        ];

        foreach ($own as $category => $id) {
            self::assertNotContains($id, $this->centralQueueIds('admin', $category),
                "Admin queue must exclude own {$category}");
            try {
                app(CentralApprovalService::class)->decide($this->act('admin'), $category, $id,
                    'approved', null, $category === 'overtime' ? 60 : null);
                self::fail("Admin must not decide own {$category}");
            } catch (HttpException $exception) {
                self::assertContains($exception->getStatusCode(), [403, 404]);
            }
        }

        // Direct domain guard: TCR self-review is 403 even with tcr.review.all.
        try {
            app(TcrWorkflowService::class)->review($this->act('admin'), $own['tcr'], 'approved', null);
            self::fail('Admin must not review own TCR directly');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->getStatusCode());
        }
        self::assertSame('submitted', DB::table('daily_tcr_reports')->where('id', $own['tcr'])->value('status'));
    }

    public function test_team_leader_cross_team_tcr_still_denied(): void
    {
        $reportId = $this->submitTcr('empA', '2026-12-10');

        self::assertNotContains($reportId, $this->centralQueueIds('tlB', 'tcr'));
        self::assertContains($reportId, $this->centralQueueIds('tlA', 'tcr'));

        try {
            app(CentralApprovalService::class)->detail($this->act('tlB'), 'tcr', $reportId);
            self::fail('Cross-team TL must not view Alpha TCR');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->getStatusCode());
        }
        try {
            app(TcrWorkflowService::class)->review($this->act('tlB'), $reportId, 'approved', null);
            self::fail('Cross-team TL must not decide Alpha TCR');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->getStatusCode());
        }
    }


    public function test_manager_sees_and_decides_indirect_report_tcr_and_overtime(): void
    {
        // Hierarchy rule: Manager sees TL + team. empA reports to tlA, who
        // reports to mgrA, so empA is mgrA's INDIRECT report — the Manager
        // workspace must show and decide empA's TCR/overtime, while the
        // other team's employee stays invisible (404) and the Manager's
        // own requests stay out of the queue.
        $tcrId = $this->submitTcr('empA', '2026-12-10');
        $overtimeId = $this->submitOvertime('empA', '2026-12-11');
        $crossTcrId = $this->submitTcr('empB', '2026-12-10');
        $crossOvertimeId = $this->submitOvertime('empB', '2026-12-11');
        $ownOvertimeId = $this->submitOvertime('mgrA', '2026-12-11');

        self::assertContains($tcrId, $this->centralQueueIds('mgrA', 'tcr'));
        self::assertContains($overtimeId, $this->centralQueueIds('mgrA', 'overtime'));
        self::assertNotContains($crossTcrId, $this->centralQueueIds('mgrA', 'tcr'));
        self::assertNotContains($crossOvertimeId, $this->centralQueueIds('mgrA', 'overtime'));
        self::assertNotContains($ownOvertimeId, $this->centralQueueIds('mgrA', 'overtime'));

        $queueIds = app(OvertimeRequestService::class)->reviewQueue($this->act('mgrA'), 50)
            ->getCollection()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        self::assertContains($overtimeId, $queueIds);
        self::assertNotContains($crossOvertimeId, $queueIds);

        $central = app(CentralApprovalService::class);
        self::assertSame($tcrId, (int) $central->detail($this->act('mgrA'), 'tcr', $tcrId)['request_id']);
        try {
            $central->detail($this->act('mgrA'), 'tcr', $crossTcrId);
            self::fail('Manager must not view cross-team TCR');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->getStatusCode());
        }

        $central->decide($this->act('mgrA'), 'overtime', $overtimeId, 'approved', null, 60);
        self::assertSame('approved', DB::table('overtime_requests')->where('id', $overtimeId)->value('status'));
        $central->decide($this->act('mgrA'), 'tcr', $tcrId, 'approved', null, null);
        self::assertSame('approved', DB::table('daily_tcr_reports')->where('id', $tcrId)->value('status'));
    }

    public function test_org_review_permissions_migration_and_seeder(): void
    {
        $permissions = ['tcr.review.all', 'overtime.requests.review.all', 'wfh.requests.decide.all', 'official-duty.requests.decide.all'];

        $migration = require database_path('migrations/2026_12_14_020000_grant_org_review_permissions_to_admin_hr.php');
        $migration->down();
        foreach (['Admin', 'HR'] as $roleName) {
            $roleId = DB::table('roles')->where('name', $roleName)->value('id');
            $granted = DB::table('role_has_permissions')
                ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                ->where('role_has_permissions.role_id', $roleId)
                ->whereIn('permissions.name', $permissions)->distinct()->count('permissions.name');
            self::assertSame(0, $granted, "down() must remove {$roleName} grants");
        }
        $migration->up();
        $migration->up(); // idempotent
        foreach (['Admin', 'HR'] as $roleName) {
            $roleId = DB::table('roles')->where('name', $roleName)->value('id');
            $granted = DB::table('role_has_permissions')
                ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                ->where('role_has_permissions.role_id', $roleId)
                ->whereIn('permissions.name', $permissions)->distinct()->count('permissions.name');
            self::assertSame(4, $granted, "up() must grant {$roleName} all four");
        }

        $this->seed(DatabaseSeeder::class);
        foreach (['Admin', 'HR'] as $roleName) {
            $roleId = DB::table('roles')->where('name', $roleName)->value('id');
            $granted = DB::table('role_has_permissions')
                ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                ->where('role_has_permissions.role_id', $roleId)
                ->whereIn('permissions.name', $permissions)->distinct()->count('permissions.name');
            self::assertSame(4, $granted, "Seeder must grant {$roleName} all four");
        }
        // TL/Manager scopes are not widened by the seeder.
        foreach (['Team Leader', 'Manager'] as $roleName) {
            $roleId = DB::table('roles')->where('name', $roleName)->value('id');
            $granted = DB::table('role_has_permissions')
                ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                ->where('role_has_permissions.role_id', $roleId)
                ->whereIn('permissions.name', $permissions)->distinct()->count('permissions.name');
            self::assertSame(0, $granted, "Seeder must not grant {$roleName} org review");
        }
    }

    // ------------------------------------------------------------------
    // Issue 3: Manager (not a team member) sees subtree team surfaces
    // ------------------------------------------------------------------

    public function test_manager_not_member_sees_subtree_team_everywhere(): void
    {
        $this->authenticate($this->people['mgrA']['user'], 'Manager');

        $teams = $this->getJson('/api/v1/organization/teams')->assertOk()->json('data');
        $teamIds = collect($teams)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        self::assertContains($this->alphaTeamId, $teamIds);
        self::assertNotContains($this->betaTeamId, $teamIds);

        $members = $this->getJson('/api/v1/organization/teams/'.$this->alphaTeamId.'/members')
            ->assertOk()->json('data');
        $memberEmployeeIds = collect($members)->pluck('employee_id')->map(fn ($id): int => (int) $id)->all();
        self::assertContains($this->employeeId('empA'), $memberEmployeeIds);
        self::assertContains($this->employeeId('tlA'), $memberEmployeeIds);
        $this->getJson('/api/v1/organization/teams/'.$this->betaTeamId.'/members')->assertNotFound();

        $monthly = $this->getJson('/api/v1/analytics/monthly?month=2026-12&team_id='.$this->alphaTeamId);
        self::assertSame(200, $monthly->getStatusCode(), $monthly->getContent());
        $monthly
            ->assertJsonPath('data.scope.team_id', $this->alphaTeamId)
            ->assertJsonPath('data.scope.employee_count', 2);
        $this->getJson('/api/v1/analytics/monthly?month=2026-12&team_id='.$this->betaTeamId)
            ->assertNotFound();

        $rows = $this->getJson('/api/v1/analytics/teams?month=2026-12')->assertOk()->json('data.rows');
        $rowTeamIds = collect($rows)->pluck('team_id')->map(fn ($id): int => (int) $id)->all();
        self::assertContains($this->alphaTeamId, $rowTeamIds);
        self::assertNotContains($this->betaTeamId, $rowTeamIds);
        $alphaRow = collect($rows)->firstWhere('team_id', $this->alphaTeamId);
        self::assertSame(2, $alphaRow['member_count']);
    }

    // ------------------------------------------------------------------
    // Issue 4: category queues exclude the actor's own items
    // ------------------------------------------------------------------

    public function test_category_queues_exclude_own_items(): void
    {
        // WFH reporting queue (TL): own request hidden, employee's shown.
        $ownWfh = $this->insertWfh('tlA');
        $empWfh = $this->insertWfh('empA');
        $wfhIds = app(EmployeeWfhRequestService::class)->reportingRequests($this->act('tlA'), 50)
            ->getCollection()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        self::assertContains($empWfh, $wfhIds);
        self::assertNotContains($ownWfh, $wfhIds);

        // Idle exception review queue (TL).
        $ownIdle = $this->insertIdleException('tlA');
        $empIdle = $this->insertIdleException('empA');
        $idleIds = app(IdleExceptionService::class)->reviewQueue($this->act('tlA'), 50)
            ->getCollection()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        self::assertContains($empIdle, $idleIds);
        self::assertNotContains($ownIdle, $idleIds);

        // Attendance correction review queue (TL).
        $ownCorrection = $this->insertCorrection('tlA');
        $empCorrection = $this->insertCorrection('empA');
        $correctionIds = app(AttendanceCorrectionService::class)->reviewQueue($this->act('tlA'), 50)
            ->getCollection()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        self::assertContains($empCorrection, $correctionIds);
        self::assertNotContains($ownCorrection, $correctionIds);

        // Overtime review queue (TL).
        $ownOvertime = $this->submitOvertime('tlA', '2026-12-09');
        $empOvertime = $this->submitOvertime('empA', '2026-12-09');
        $overtimeIds = app(OvertimeRequestService::class)->reviewQueue($this->act('tlA'), 50)
            ->getCollection()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        self::assertContains($empOvertime, $overtimeIds);
        self::assertNotContains($ownOvertime, $overtimeIds);

        // Official duty review queue (TL).
        $ownDuty = $this->submitOfficialDuty('tlA', 5);
        $empDuty = $this->submitOfficialDuty('empA', 5);
        $dutyIds = app(OfficialDutyService::class)->review($this->act('tlA'), 50)
            ->getCollection()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        self::assertContains($empDuty, $dutyIds);
        self::assertNotContains($ownDuty, $dutyIds);
    }


    public function test_attendance_correction_approve_applies_exactly_and_reject_leaves_session_unchanged(): void
    {
        // E2E 2026-12-16 (Worker C): approve/reject application previously
        // only executed in the MySQL-only AttendanceFoundation suite.
        if (! Schema::hasTable('biometric_attendance_punches')) {
            Schema::create('biometric_attendance_punches', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('employee_id')->nullable();
                $table->timestamp('occurred_at_utc')->nullable();
            });
        }
        if (! Schema::hasTable('attendance_reconciliations')) {
            Schema::create('attendance_reconciliations', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('attendance_day_id')->unique();
                $table->unsignedBigInteger('employee_id')->nullable();
                $table->unsignedBigInteger('daily_tcr_report_id')->nullable();
                foreach (['biometric_status', 'system_session_status', 'tcr_status', 'result_status', 'system_status', 'final_status'] as $col) {
                    $table->string($col)->nullable();
                }
                $table->json('context_flags')->nullable();
                $table->text('final_reason')->nullable();
                $table->unsignedBigInteger('finalized_by_user_id')->nullable();
                $table->dateTime('finalized_at_utc')->nullable();
                $table->unsignedBigInteger('locked_by_user_id')->nullable();
                $table->dateTime('locked_at_utc')->nullable();
                $table->unsignedSmallInteger('decision_version')->default(0);
                $table->unsignedInteger('rules_version')->default(1);
                $table->timestamp('reconciled_at_utc')->nullable();
                $table->timestamps();
            });
            Schema::create('attendance_reconciliation_rule_sets', function (Blueprint $table): void {
                $table->id();
                $table->unsignedSmallInteger('version')->unique();
                $table->json('rules')->nullable();
                $table->unsignedSmallInteger('tcr_late_grace_minutes')->default(30);
                $table->string('status')->default('draft');
            });
            Schema::create('attendance_exceptions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('attendance_reconciliation_id')->nullable();
                $table->unsignedBigInteger('attendance_day_id')->nullable();
                $table->unsignedBigInteger('employee_id')->nullable();
                $table->string('exception_code')->nullable();
                $table->string('source')->nullable();
                $table->string('severity')->default('warning');
                $table->string('status')->default('open');
                $table->text('description')->nullable();
                $table->timestamp('raised_at_utc')->nullable();
                $table->unsignedBigInteger('resolved_by_user_id')->nullable();
                $table->unsignedBigInteger('assigned_to_user_id')->nullable();
                $table->timestamp('resolved_at_utc')->nullable();
                $table->text('resolution_notes')->nullable();
                $table->timestamps();
            });
        }
        $approveId = $this->insertCorrection('empA');
        $row = DB::table('attendance_correction_requests')->where('id', $approveId)->first();
        $sessionId = (int) $row->attendance_session_id;
        self::assertSame('2026-12-08 12:30:00', (string) DB::table('attendance_sessions')
            ->where('id', $sessionId)->value('check_out_at_utc'));

        // Self-approval denied even though empA is the requester.
        try {
            app(AttendanceCorrectionService::class)->review($this->act('empA'), $approveId, 'approved');
            self::fail('Self-approval must be denied.');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }

        $decided = app(AttendanceCorrectionService::class)
            ->review($this->act('tlA'), $approveId, 'approved', 'Verified with employee.');
        self::assertSame('approved', $decided->status);
        // Proposed 13:30 UTC applied exactly (+3600s vs original 12:30).
        self::assertSame('2026-12-08 13:30:00', substr((string) DB::table('attendance_sessions')
            ->where('id', $sessionId)->value('check_out_at_utc'), 0, 19));

        // Reject path: session value byte-identical afterwards.
        $rejectId = $this->insertCorrection('empA');
        $rejectRow = DB::table('attendance_correction_requests')->where('id', $rejectId)->first();
        $rejected = app(AttendanceCorrectionService::class)
            ->review($this->act('tlA'), $rejectId, 'rejected', 'No evidence.');
        self::assertSame('rejected', $rejected->status);
        self::assertSame('2026-12-08 12:30:00', (string) DB::table('attendance_sessions')
            ->where('id', (int) $rejectRow->attendance_session_id)->value('check_out_at_utc'));
    }

    /** Session on a 09:00-18:00 IST shift day; returns [dayId, sessionId]. */
    private function overtimeSession(string $key, string $workDate, string $inUtc, string $outUtc): array
    {
        $shiftId = (int) DB::table('shifts')->insertGetId([
            'code' => 'GEN-'.$key.'-'.$workDate, 'version' => 1, 'name' => 'General',
            'start_time' => '09:00:00', 'end_time' => '18:00:00', 'break_duration_minutes' => 45,
        ]);
        $dayId = (int) DB::table('attendance_days')->insertGetId([
            'employee_id' => $this->employeeId($key), 'shift_id' => $shiftId, 'office_id' => null,
            'work_date' => $workDate, 'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
        $sessionId = (int) DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $this->employeeId($key), 'session_number' => 1,
            'check_in_at_utc' => $inUtc, 'check_out_at_utc' => $outUtc,
            'check_in_source' => 'manual_entry', 'check_out_source' => 'manual_entry',
            'work_mode' => 'remote', 'office_id' => null, 'status' => 'active',
        ]);

        return [$dayId, $sessionId];
    }

    public function test_before_shift_overtime_logout_report_is_creditable_and_tl_decides(): void
    {
        // Mon 2026-12-14 01:00-03:00 IST (pre-shift, outside office hours):
        // all 120 minutes are overtime via the logout-report path; the TL
        // approves and it counts, exactly like after-shift overtime.
        [$dayId, $sessionId] = $this->overtimeSession('empA', '2026-12-14', '2026-12-13 19:30:00', '2026-12-13 21:30:00');
        $request = app(OvertimeRequestService::class)->submitLogoutReport($this->act('empA'), [
            'attendance_day_id' => $dayId,
            'attendance_session_ids' => [$sessionId],
            'work_summary' => 'Night release work from home',
        ]);
        self::assertSame(120, (int) $request->eligible_minutes);
        self::assertSame(120, (int) $request->requested_minutes);
        self::assertSame('submitted', $request->status);

        $decided = app(OvertimeRequestService::class)
            ->decide($this->act('tlA'), (int) $request->getKey(), 'approved', 120, null);
        self::assertSame('approved', $decided->status);
        self::assertSame(120, (int) $decided->approved_minutes);
    }

    public function test_early_arrival_claims_only_pre_shift_minutes(): void
    {
        // 08:30 in, works through the shift to 18:00 IST: only the 30
        // pre-shift minutes are overtime, never the whole day.
        [$dayId, $sessionId] = $this->overtimeSession('empA', '2026-12-14', '2026-12-14 03:00:00', '2026-12-14 12:30:00');
        $request = app(OvertimeRequestService::class)->submit($this->act('empA'), [
            'attendance_day_id' => $dayId,
            'attendance_session_ids' => [$sessionId],
            'requested_minutes' => 30,
            'reason' => 'Early deployment',
            'regular_work_summary' => 'Regular feature work',
            'overtime_work_summary' => 'Early deployment work',
        ]);
        self::assertSame(30, (int) $request->eligible_minutes);
    }

    public function test_midnight_crossing_session_claims_outside_shift_minutes(): void
    {
        // Mon 21:00 IST -> Tue 01:00 IST, session on Monday's work date:
        // 240 after-shift minutes.
        [$dayId, $sessionId] = $this->overtimeSession('empA', '2026-12-14', '2026-12-14 15:30:00', '2026-12-14 19:30:00');
        $request = app(OvertimeRequestService::class)->submitLogoutReport($this->act('empA'), [
            'attendance_day_id' => $dayId,
            'attendance_session_ids' => [$sessionId],
            'work_summary' => 'Late night incident work',
        ]);
        self::assertSame(240, (int) $request->eligible_minutes);
    }

    public function test_holiday_work_is_overtime_eligible(): void
    {
        // Admin holiday: no shift window that day, so verified work is
        // outside office hours and overtime-eligible (TL decides).
        DB::table('holidays')->insert([
            'office_id' => null, 'name' => 'Company holiday', 'holiday_date' => '2026-12-15',
            'status' => 'active',
        ]);
        [$dayId, $sessionId] = $this->overtimeSession('empA', '2026-12-15', '2026-12-15 04:30:00', '2026-12-15 06:30:00');
        $request = app(OvertimeRequestService::class)->submitLogoutReport($this->act('empA'), [
            'attendance_day_id' => $dayId,
            'attendance_session_ids' => [$sessionId],
            'work_summary' => 'Holiday support work',
        ]);
        self::assertSame(120, (int) $request->eligible_minutes);
    }

    private function insertIdleException(string $key): int
    {
        $now = CarbonImmutable::now('UTC');

        return (int) DB::table('idle_exceptions')->insertGetId([
            'employee_id' => $this->employeeId($key),
            'started_at_utc' => $now->subHour()->format('Y-m-d H:i:s.u'),
            'ended_at_utc' => $now->subMinutes(50)->format('Y-m-d H:i:s.u'),
            'reason' => 'Meeting', 'status' => 'pending',
            'requested_by_user_id' => $this->userId($key),
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function insertCorrection(string $key): int
    {
        $dayId = (int) DB::table('attendance_days')->insertGetId([
            'employee_id' => $this->employeeId($key), 'shift_id' => null, 'office_id' => null,
            'work_date' => '2026-12-08', 'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
        $sessionId = (int) DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $this->employeeId($key), 'session_number' => 1,
            'check_in_at_utc' => '2026-12-08 03:30:00', 'check_out_at_utc' => '2026-12-08 12:30:00',
            'check_in_source' => 'manual_entry', 'check_out_source' => 'manual_entry',
            'work_mode' => 'office', 'office_id' => null, 'status' => 'active',
        ]);

        return (int) DB::table('attendance_correction_requests')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $this->employeeId($key),
            'attendance_session_id' => $sessionId, 'requested_by_user_id' => $this->userId($key),
            'boundary' => 'check_out', 'action' => 'change',
            'original_at_utc' => '2026-12-08 12:30:00', 'proposed_at_utc' => '2026-12-08 13:30:00',
            'reason' => 'Forgot to clock out', 'status' => 'pending',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }

    // ------------------------------------------------------------------
    // Extra schema on top of IdleExceptionFixtures::createMinimalSchema
    // ------------------------------------------------------------------

    private function createApprovalSchema(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('temporary_password_expires_at')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
        });
        Schema::table('employees', function (Blueprint $table): void {
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
        });
        Schema::table('departments', function (Blueprint $table): void {
            $table->string('status')->default('active');
            $table->softDeletes();
        });
        Schema::table('offices', function (Blueprint $table): void {
            $table->string('status')->default('active');
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->softDeletes();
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
        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
        });
        Schema::create('project_tasks', function (Blueprint $table): void {
            $table->id();
            $table->string('title')->nullable();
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
            $table->unsignedBigInteger('allocated_by_user_id')->nullable();
            $table->unsignedInteger('entry_number');
            $table->text('work_description')->nullable();
            $table->text('work_completed')->nullable();
            $table->dateTime('started_at_utc', 6)->nullable();
            $table->unsignedInteger('duration_minutes');
            $table->boolean('additional_allocation')->default(false);
            $table->text('remarks')->nullable();
            $table->timestamps();
        });
        Schema::create('tcr_approvals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('daily_tcr_report_id');
            $table->unsignedBigInteger('reviewed_by_user_id');
            $table->unsignedInteger('decision_number');
            $table->string('decision');
            $table->text('reason')->nullable();
            $table->unsignedInteger('reported_minutes_before')->nullable();
            $table->unsignedInteger('reported_minutes_after')->nullable();
            $table->dateTime('decided_at_utc', 6)->nullable();
            $table->timestamps();
        });
        Schema::create('approval_records', function (Blueprint $table): void {
            $table->id();
            $table->string('request_type');
            $table->unsignedBigInteger('request_id');
            $table->unsignedInteger('step_number')->default(1);
            $table->unsignedBigInteger('requested_by_user_id');
            $table->unsignedBigInteger('assigned_to_user_id')->nullable();
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->string('decision')->default('pending');
            $table->text('reason')->nullable();
            $table->text('decision_metadata')->nullable();
            $table->dateTime('requested_at_utc', 6)->nullable();
            $table->dateTime('decided_at_utc', 6)->nullable();
            $table->timestamps();
        });
        Schema::create('approval_record_history', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('approval_record_id');
            $table->unsignedInteger('event_number');
            $table->unsignedBigInteger('acted_by_user_id');
            $table->unsignedBigInteger('assigned_to_user_id')->nullable();
            $table->string('event_type');
            $table->string('from_decision')->nullable();
            $table->string('to_decision')->nullable();
            $table->text('reason')->nullable();
            $table->text('metadata')->nullable();
            $table->dateTime('occurred_at_utc', 6)->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::drop('overtime_requests');
        Schema::create('overtime_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('requested_by_user_id');
            $table->date('work_date');
            $table->dateTime('planned_start_at_utc', 6)->nullable();
            $table->dateTime('planned_end_at_utc', 6)->nullable();
            $table->unsignedInteger('requested_minutes');
            $table->unsignedInteger('eligible_minutes');
            $table->unsignedInteger('approved_minutes')->nullable();
            $table->dateTime('evidence_calculated_at_utc', 6)->nullable();
            $table->text('reason')->nullable();
            $table->string('status')->default('submitted');
            $table->timestamps();
        });
        Schema::create('overtime_request_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('overtime_request_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->dateTime('observed_check_in_at_utc', 6)->nullable();
            $table->dateTime('observed_check_out_at_utc', 6)->nullable();
            $table->unsignedInteger('recorded_minutes')->default(0);
            $table->unsignedInteger('eligible_minutes')->default(0);
            $table->timestamps();
        });
        Schema::create('overtime_work_reports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('overtime_request_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('submitted_by_user_id');
            $table->unsignedInteger('version')->default(1);
            $table->dateTime('actual_start_at_utc', 6)->nullable();
            $table->dateTime('actual_end_at_utc', 6)->nullable();
            $table->unsignedInteger('reported_minutes')->default(0);
            $table->text('work_summary')->nullable();
            $table->text('regular_work_summary')->nullable();
            $table->string('status')->default('submitted');
            $table->dateTime('submitted_at_utc', 6)->nullable();
            $table->timestamps();
        });
        Schema::create('holidays', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('name')->nullable();
            $table->date('holiday_date');
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('employee_wfh_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('requested_by_user_id');
            $table->string('period_type');
            $table->text('reason')->nullable();
            $table->string('work_timezone', 64);
            $table->dateTime('starts_at_utc', 6);
            $table->dateTime('ends_at_utc', 6);
            $table->string('status')->default('pending');
            $table->dateTime('requested_at_utc', 6)->nullable();
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->dateTime('decided_at_utc', 6)->nullable();
            $table->text('decision_reason')->nullable();
            $table->unsignedBigInteger('cancelled_by_user_id')->nullable();
            $table->dateTime('cancelled_at_utc', 6)->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->unsignedBigInteger('revoked_by_user_id')->nullable();
            $table->dateTime('revoked_at_utc', 6)->nullable();
            $table->text('revocation_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('official_duty_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('employee_user_id')->nullable();
            $table->unsignedBigInteger('requested_by_user_id');
            $table->string('origin')->default('employee');
            $table->string('period_type');
            $table->date('duty_date');
            $table->string('work_timezone', 64);
            $table->text('purpose')->nullable();
            $table->text('work_description')->nullable();
            $table->unsignedBigInteger('supporting_document_id')->nullable();
            $table->string('status')->default('pending');
            $table->boolean('field_access_approved')->default(false);
            $table->dateTime('requested_at_utc', 6)->nullable();
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->dateTime('decided_at_utc', 6)->nullable();
            $table->text('decision_reason')->nullable();
            $table->unsignedBigInteger('cancelled_by_user_id')->nullable();
            $table->dateTime('cancelled_at_utc', 6)->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('official_duty_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('official_duty_request_id');
            $table->unsignedBigInteger('employee_id');
            $table->dateTime('starts_at_utc', 6);
            $table->dateTime('ends_at_utc', 6);
            $table->string('visit_location')->nullable();
            $table->text('work_description')->nullable();
            $table->timestamps();
        });
        Schema::create('leave_applications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('pending');
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->timestamps();
        });
        Schema::create('attendance_correction_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_session_id')->nullable();
            $table->unsignedBigInteger('requested_by_user_id');
            $table->string('boundary');
            $table->string('action');
            $table->dateTime('original_at_utc', 6)->nullable();
            $table->dateTime('proposed_at_utc', 6)->nullable();
            $table->text('reason')->nullable();
            $table->string('status')->default('pending');
            $table->unsignedBigInteger('reviewed_by_user_id')->nullable();
            $table->dateTime('reviewed_at', 6)->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestamps();
        });
    }
}
