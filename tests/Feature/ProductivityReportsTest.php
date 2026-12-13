<?php

namespace Tests\Feature;

use App\Services\Employees\AdminDashboardService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Smalot\PdfParser\Parser;
use Tests\Feature\Concerns\ProductivityFixtures;
use Tests\TestCase;

/**
 * Spec-gaps G1 (PDF §3 + §9): weekly productivity score, team/department
 * comparison, XLSX/PDF exports, admin department-productivity widget.
 *
 * Reuses the ProductivityFixtures live-verification day (11 Dec 2026:
 * stored active 1800s / idle 361s — and, since the backfill-guard fix
 * (Dec 2026, spec-gaps §1 FLAG), counted the same way: productive
 * 1806s, 83%, the same numbers the SSE live presence reports).
 * Backfill behaviour is NOT changed here for threshold-crossing shapes.
 */
class ProductivityReportsTest extends TestCase
{
    use ProductivityFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
    }

    // ------------------------------------------------------------------
    // Weekly productivity score (#13b, per-employee endpoint)
    // ------------------------------------------------------------------

    public function test_weekly_score_own_returns_score_with_per_day_breakdown(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'g1-emp@example.test', 'EEV-G1-01');
        $this->seedLiveDay((int) $emp['employee_id'], '2026-12-11');
        $this->authenticate($emp['user'], 'Employee');

        // 2026-12-11 is a Friday; the week snaps to Mon 2026-12-07 – Sun 2026-12-13.
        $this->getJson('/api/v1/attendance/me/weekly-score?week_start=2026-12-11')
            ->assertOk()
            ->assertJsonPath('data.employee_id', (int) $emp['employee_id'])
            ->assertJsonPath('data.week_start', '2026-12-07')
            ->assertJsonPath('data.week_end', '2026-12-13')
            ->assertJsonPath('data.score', 83)
            ->assertJsonPath('data.active_seconds', 1800)
            ->assertJsonPath('data.idle_seconds', 361)
            ->assertJsonPath('data.productive_seconds', 1806)
            ->assertJsonPath('data.worked_days', 1)
            ->assertJsonPath('data.previous_week.score', null);

        $days = $this->getJson('/api/v1/attendance/me/weekly-score?week_start=2026-12-11')->json('data.days');
        self::assertCount(7, $days);
        $day11 = collect($days)->firstWhere('date', '2026-12-11');
        self::assertTrue($day11['worked']);
        self::assertSame(83, $day11['productivity_percent']);
        self::assertFalse(collect($days)->firstWhere('date', '2026-12-10')['worked']);
    }

    public function test_weekly_score_two_days_is_the_worked_weighted_mean(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'g1-emp2@example.test', 'EEV-G1-02');
        $this->seedLiveDay((int) $emp['employee_id'], '2026-12-11');
        // Second day: session 09:00–10:00, stored active 1800s / idle 1800s.
        // The 1800s idle is a complete episode from its start, so the
        // backfill guard keeps the 300s before it as active: active 1800s,
        // idle 1800s -> 50%. Week: active 3600, idle 2161 -> 62%.
        $this->seedCustomDay((int) $emp['employee_id'], '2026-12-10');
        $this->authenticate($emp['user'], 'Employee');

        $this->getJson('/api/v1/attendance/me/weekly-score?week_start=2026-12-11')
            ->assertOk()
            ->assertJsonPath('data.score', 62)
            ->assertJsonPath('data.active_seconds', 3600)
            ->assertJsonPath('data.idle_seconds', 2161)
            ->assertJsonPath('data.productive_seconds', 3606)
            ->assertJsonPath('data.worked_days', 2);

        $days = $this->getJson('/api/v1/attendance/me/weekly-score?week_start=2026-12-11')->json('data.days');
        self::assertSame(50, collect($days)->firstWhere('date', '2026-12-10')['productivity_percent']);
    }

    public function test_weekly_score_for_other_employee_is_denied_for_employee(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'g1-emp3@example.test', 'EEV-G1-03');
        $other = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'g1-emp4@example.test', 'EEV-G1-04');
        $this->authenticate($emp['user'], 'Employee');

        $this->getJson('/api/v1/attendance/employees/'.$other['employee_id'].'/weekly-score')
            ->assertNotFound();
        $this->getJson('/api/v1/attendance/me/weekly-score?week_start=not-a-date')
            ->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // Team / department comparison
    // ------------------------------------------------------------------

    public function test_teams_comparison_ranks_teams_for_admin(): void
    {
        $empA = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'g1-emp5@example.test', 'EEV-G1-05');
        $empB = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'g1-emp6@example.test', 'EEV-G1-06');
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all'], 'g1-admin@example.test', 'EEV-G1-07');
        $teamA = $this->seedTeam((int) $empA['employee_id'], (int) $empA['employee_id'], (int) $admin['user']->getKey());
        $teamB = $this->seedTeam((int) $empB['employee_id'], (int) $empB['employee_id'], (int) $admin['user']->getKey());
        $this->seedLiveDay((int) $empA['employee_id'], '2026-12-11');
        $this->seedCustomDay((int) $empB['employee_id'], '2026-12-11');

        $this->authenticate($admin['user'], 'Admin');
        $response = $this->getJson('/api/v1/analytics/teams?month=2026-12')->assertOk();
        $rows = $response->json('data.rows');
        self::assertCount(2, $rows);
        // Team A 83% ranks first; team B 50% second; org aggregate 62%.
        self::assertSame($teamA, (int) $rows[0]['team_id']);
        self::assertSame(1, $rows[0]['rank']);
        self::assertSame(83, $rows[0]['productivity_percent']);
        self::assertSame(1800, $rows[0]['active_seconds']);
        self::assertSame(361, $rows[0]['idle_seconds']);
        self::assertSame($teamB, (int) $rows[1]['team_id']);
        self::assertSame(2, $rows[1]['rank']);
        self::assertSame(50, $rows[1]['productivity_percent']);
        self::assertSame(62, $response->json('data.organization_productivity_percent'));
        self::assertSame(3600, $response->json('data.organization_active_seconds'));
        self::assertSame(2161, $response->json('data.organization_idle_seconds'));
    }

    public function test_teams_comparison_scopes_to_led_teams_and_empty_for_employee(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'g1-emp7@example.test', 'EEV-G1-08');
        $tl = $this->makeEmployeeUser('Team Leader', ['attendance.history.view.team'], 'g1-tl@example.test', 'EEV-G1-09');
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all'], 'g1-admin2@example.test', 'EEV-G1-10');
        $teamId = $this->seedTeam((int) $emp['employee_id'], (int) $tl['employee_id'], (int) $admin['user']->getKey());
        // Second team is led by the admin's own employee record, so the
        // plain employee leads nothing and the TL leads only team 1.
        $this->seedTeam((int) $emp['employee_id'], (int) $admin['employee_id'], (int) $admin['user']->getKey());
        $this->seedLiveDay((int) $emp['employee_id'], '2026-12-11');

        $this->authenticate($tl['user'], 'Team Leader');
        $rows = $this->getJson('/api/v1/analytics/teams?month=2026-12')->assertOk()->json('data.rows');
        self::assertCount(1, $rows);
        self::assertSame($teamId, (int) $rows[0]['team_id']);

        $this->authenticate($emp['user'], 'Employee');
        $response = $this->getJson('/api/v1/analytics/teams?month=2026-12')->assertOk();
        self::assertSame([], $response->json('data.rows'));
        self::assertNotNull($response->json('data.note'));

        $this->authenticate($admin['user'], 'Admin');
        self::assertCount(2, $this->getJson('/api/v1/analytics/teams?month=2026-12')->assertOk()->json('data.rows'));
    }

    public function test_departments_comparison_ranks_departments_for_admin(): void
    {
        $empA = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'g1-emp8@example.test', 'EEV-G1-11');
        $empB = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'g1-emp9@example.test', 'EEV-G1-12');
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all'], 'g1-admin3@example.test', 'EEV-G1-13');
        $deptA = $this->seedDepartmentEmployee((int) $empA['employee_id'], 'G1-DEPT-A', 'G1 dept A');
        $deptB = $this->seedDepartmentEmployee((int) $empB['employee_id'], 'G1-DEPT-B', 'G1 dept B');
        $this->seedLiveDay((int) $empA['employee_id'], '2026-12-11');
        $this->seedCustomDay((int) $empB['employee_id'], '2026-12-11');

        $this->authenticate($admin['user'], 'Admin');
        $response = $this->getJson('/api/v1/analytics/departments?month=2026-12')->assertOk();
        $rows = $response->json('data.rows');
        self::assertCount(2, $rows);
        self::assertSame($deptA, (int) $rows[0]['department_id']);
        self::assertSame(83, $rows[0]['productivity_percent']);
        self::assertSame($deptB, (int) $rows[1]['department_id']);
        self::assertSame(50, $rows[1]['productivity_percent']);
        self::assertSame(62, $response->json('data.organization_productivity_percent'));
    }

    // ------------------------------------------------------------------
    // XLSX + PDF exports
    // ------------------------------------------------------------------

    public function test_activity_export_xlsx_parses_and_matches_the_day(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'g1-emp10@example.test', 'EEV-G1-14');
        $this->seedLiveDay((int) $emp['employee_id'], '2026-12-11');
        $this->authenticate($emp['user'], 'Employee');

        $response = $this->get('/api/v1/attendance/employees/'.$emp['employee_id'].'/activity-export?from=2026-12-11&to=2026-12-11&format=xlsx');
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = $this->writeTemp((string) $response->getContent(), 'xlsx');
        try {
            $sheet = IOFactory::load($path)->getActiveSheet();
            self::assertSame('work_date', $sheet->getCell('A3')->getValue());
            self::assertSame('system_active_seconds', $sheet->getCell('E3')->getValue());
            self::assertSame('2026-12-11', $sheet->getCell('A4')->getValue());
            self::assertSame(1800, $sheet->getCell('E4')->getValue());
            self::assertSame(361, $sheet->getCell('F4')->getValue());
        } finally {
            @unlink($path);
        }

        // CSV default is unchanged.
        $this->get('/api/v1/attendance/employees/'.$emp['employee_id'].'/activity-export?from=2026-12-11&to=2026-12-11')
            ->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    }

    public function test_activity_export_pdf_is_valid_and_contains_the_day(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'g1-emp11@example.test', 'EEV-G1-15');
        $this->seedLiveDay((int) $emp['employee_id'], '2026-12-11');
        $this->authenticate($emp['user'], 'Employee');

        $response = $this->get('/api/v1/attendance/employees/'.$emp['employee_id'].'/activity-export?from=2026-12-11&to=2026-12-11&format=pdf');
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $content = (string) $response->getContent();
        self::assertSame('%PDF-', substr($content, 0, 5));
        self::assertGreaterThan(1000, strlen($content));
        $path = $this->writeTemp($content, 'pdf');
        try {
            $text = (new Parser())->parseFile($path)->getText();
            self::assertStringContainsString('Attendance activity 2026-12-11', $text);
            self::assertStringContainsString('1800', $text);
            self::assertStringContainsString('361', $text);
        } finally {
            @unlink($path);
        }
    }

    public function test_attendance_export_xlsx_and_pdf(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own', 'attendance.history.export-own'], 'g1-emp12@example.test', 'EEV-G1-16');
        $this->seedLiveDay((int) $emp['employee_id'], '2026-12-11');
        $this->authenticate($emp['user'], 'Employee');

        $xlsx = $this->get('/api/v1/attendance/employees/'.$emp['employee_id'].'/export?from=2026-12-11&to=2026-12-11&format=xlsx');
        $xlsx->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = $this->writeTemp((string) $xlsx->getContent(), 'xlsx');
        try {
            $sheet = IOFactory::load($path)->getActiveSheet();
            self::assertSame('employee_id', $sheet->getCell('A3')->getValue());
            self::assertSame('2026-12-11', $sheet->getCell('B4')->getValue());
        } finally {
            @unlink($path);
        }

        $pdf = $this->get('/api/v1/attendance/employees/'.$emp['employee_id'].'/export?from=2026-12-11&to=2026-12-11&format=pdf');
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
        self::assertSame('%PDF-', substr((string) $pdf->getContent(), 0, 5));
    }

    public function test_exports_reject_unknown_format(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own', 'attendance.history.export-own'], 'g1-emp13@example.test', 'EEV-G1-17');
        $this->authenticate($emp['user'], 'Employee');

        $this->get('/api/v1/attendance/employees/'.$emp['employee_id'].'/activity-export?from=2026-12-11&to=2026-12-11&format=docx')
            ->assertStatus(422);
        $this->get('/api/v1/attendance/employees/'.$emp['employee_id'].'/export?from=2026-12-11&to=2026-12-11&format=docx')
            ->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // Admin dashboard: department productivity widget
    // ------------------------------------------------------------------

    public function test_admin_dashboard_department_productivity_widget(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'g1-emp14@example.test', 'EEV-G1-18');
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all', 'organization.dashboard.view'], 'g1-admin4@example.test', 'EEV-G1-19');
        $deptId = $this->seedDepartmentEmployee((int) $emp['employee_id'], 'G1-DEPT-C', 'G1 dept C');
        $this->seedLiveDay((int) $emp['employee_id'], '2026-12-11');

        // The dashboard service checks the workspace permission matrix, so
        // the admin workspace must be selected first (same pattern as
        // AdminDashboardAttendanceWidgetTest).
        $this->authenticate($admin['user'], 'Admin');
        $data = app(AdminDashboardService::class)->dashboard($admin['user'], ['from' => '2026-12-01', 'to' => '2026-12-31']);
        $widget = $data['overview']['department_productivity'];
        self::assertSame('available', $widget['availability']);
        $departments = $widget['data']['departments'];
        // Two groups: G1 dept C (the employee) and Unassigned (the admin's
        // own employee record has no designation and no days).
        self::assertCount(2, $departments);
        $deptC = collect($departments)->firstWhere('department_id', $deptId);
        self::assertSame('G1 dept C', $deptC['department_name']);
        self::assertSame(1, $deptC['employee_count']);
        self::assertSame(1800, $deptC['active_seconds']);
        self::assertSame(361, $deptC['idle_seconds']);
        self::assertSame(1806, $deptC['productive_seconds']);
        self::assertSame(83, $deptC['productivity_percent']);
        self::assertSame(0.5, $deptC['worked_hours']);
        self::assertSame(0.1, $deptC['idle_hours']);
        self::assertSame(1, $deptC['worked_days']);
        $unassigned = collect($departments)->firstWhere('department_id', null);
        self::assertSame('Unassigned', $unassigned['department_name']);
        self::assertSame(1, $unassigned['employee_count']);
        self::assertNull($unassigned['productivity_percent']);
        self::assertSame(83, $widget['data']['organization_productivity_percent']);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Second-day shape: session 09:00–10:00, stored active 1800s / idle
     * 1800s. The 1800s idle is a complete episode from its start, so the
     * backfill guard keeps the 300s before it as active: active 1800s,
     * idle 1800s, productive 1800s, 50%.
     */
    private function seedCustomDay(int $employeeId, string $date): void
    {
        $dayId = (int) DB::table('attendance_days')->insertGetId([
            'employee_id' => $employeeId, 'shift_id' => null, 'office_id' => null,
            'work_date' => $date, 'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
        $sessionId = (int) DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $employeeId, 'session_number' => 1,
            'check_in_at_utc' => $date.' 09:00:00', 'check_out_at_utc' => $date.' 10:00:00',
            'check_in_source' => 'manual_entry', 'check_out_source' => 'manual_entry',
            'work_mode' => 'office', 'office_id' => null, 'status' => 'active',
        ]);
        $modeId = (int) DB::table('attendance_work_mode_intervals')->insertGetId([
            'attendance_day_id' => $dayId, 'attendance_session_id' => $sessionId, 'employee_id' => $employeeId,
            'started_by_user_id' => 1, 'mode' => 'SYSTEM_WORK', 'non_system_category' => null,
            'description' => null, 'started_at_utc' => $date.' 09:00:00', 'ended_at_utc' => $date.' 10:00:00',
            'ended_by_user_id' => null, 'ended_reason' => 'session_ended',
        ]);
        $this->seedActivityInterval($employeeId, $sessionId, $dayId, $modeId, 'system_active', $date.' 09:00:00', $date.' 09:30:00');
        $this->seedActivityInterval($employeeId, $sessionId, $dayId, $modeId, 'system_idle', $date.' 09:30:00', $date.' 10:00:00');
    }

    private function seedDepartmentEmployee(int $employeeId, string $code, string $name): int
    {
        $deptId = (int) DB::table('departments')->insertGetId(['code' => $code, 'name' => $name]);
        $desgId = (int) DB::table('designations')->insertGetId(['department_id' => $deptId, 'code' => $code.'-DSG', 'name' => $name.' designation']);
        DB::table('employees')->where('id', $employeeId)->update(['designation_id' => $desgId]);

        return $deptId;
    }

    private function writeTemp(string $contents, string $extension): string
    {
        $path = tempnam(sys_get_temp_dir(), 'g1-export-').'.'.$extension;
        file_put_contents($path, $contents);

        return $path;
    }
}
