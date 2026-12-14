<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\Concerns\ProductivityFixtures;
use Tests\TestCase;

/**
 * Spec-compliance worker 3: workflow efficiency report (task completion
 * vs tracked time) + per-employee day activity timeline.
 *
 * Fixture math (period 2026-11-01..2026-11-30, as-of 2026-11-30):
 * employee A tracked day = seedLiveDay (active 1800s, idle 361s,
 * productive 1806s). Tasks created in period: 4 work tasks (2 done —
 * 1 on time 172800s, 1 late 432000s — 1 overdue, 1 declined) + 2 project
 * tasks (1 completed on time 604800s, 1 overdue). Totals: assigned 6,
 * completed 3, on-time 2/3, overdue 2, avg completion 403200s.
 */
class WorkflowEfficiencyTimelineTest extends TestCase
{
    use ProductivityFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
        $this->createTaskSchema();
    }

    private function createTaskSchema(): void
    {
        Schema::create('work_tasks', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->unsignedBigInteger('assigner_employee_id');
            $table->unsignedBigInteger('assignee_employee_id');
            $table->unsignedBigInteger('project_id')->nullable();
            $table->date('due_date');
            $table->date('original_due_date')->nullable();
            $table->string('priority')->default('medium');
            $table->string('status')->default('not_started');
            $table->unsignedTinyInteger('progress_percent')->default(0);
            $table->boolean('can_decline')->default(true);
            $table->text('decline_reason')->nullable();
            $table->dateTime('declined_at_utc', 6)->nullable();
            $table->dateTime('completed_at_utc', 6)->nullable();
            $table->timestamps();
        });
        Schema::create('project_tasks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('milestone_id')->nullable();
            $table->unsignedBigInteger('parent_task_id')->nullable();
            $table->unsignedBigInteger('assigned_employee_id')->nullable();
            $table->unsignedBigInteger('assigned_team_id')->nullable();
            $table->unsignedBigInteger('assigned_by_user_id');
            $table->string('task_code')->nullable();
            $table->string('title');
            $table->string('priority')->default('normal');
            $table->string('status')->default('not_started');
            $table->date('starts_on')->nullable();
            $table->date('due_on')->nullable();
            $table->unsignedTinyInteger('completion_percent')->default(0);
            $table->timestamps();
        });
        Schema::create('project_task_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_task_id');
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('assigned_by_user_id');
            $table->dateTime('effective_from_utc', 6);
            $table->dateTime('effective_to_utc', 6)->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('project_task_status_history', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_task_id');
            $table->unsignedBigInteger('changed_by_user_id')->nullable();
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->text('reason')->nullable();
            $table->dateTime('changed_at_utc', 6);
            $table->timestamp('created_at')->nullable();
        });
    }

    /** @return array{admin: array, a: array, b: array, team_id: int} */
    private function seedScenario(): array
    {
        $a = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'w3-a@example.test', 'EEV-W3-01');
        $b = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'w3-b@example.test', 'EEV-W3-02');
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all'], 'w3-admin@example.test', 'EEV-W3-03');
        $teamId = $this->seedTeam((int) $a['employee_id'], (int) $b['employee_id'], (int) $admin['user']->getKey());
        $this->seedLiveDay((int) $a['employee_id'], '2026-11-11');

        $work = fn (array $row) => DB::table('work_tasks')->insert([
            'title' => 'Task', 'assigner_employee_id' => $b['employee_id'],
            'assignee_employee_id' => $a['employee_id'], ...$row,
        ]);
        // Done on time: created Nov 2 04:00Z, completed Nov 4 04:00Z (172800s), due Nov 5.
        $work(['due_date' => '2026-11-05', 'status' => 'done', 'created_at' => '2026-11-02 04:00:00',
            'updated_at' => '2026-11-04 04:00:00', 'completed_at_utc' => '2026-11-04 04:00:00']);
        // Done late: created Nov 3, completed Nov 8 (432000s), due Nov 6.
        $work(['due_date' => '2026-11-06', 'status' => 'done', 'created_at' => '2026-11-03 04:00:00',
            'updated_at' => '2026-11-08 04:00:00', 'completed_at_utc' => '2026-11-08 04:00:00']);
        // Open + overdue at as-of Nov 30.
        $work(['due_date' => '2026-11-20', 'status' => 'in_progress', 'created_at' => '2026-11-10 04:00:00',
            'updated_at' => '2026-11-10 04:00:00', 'completed_at_utc' => null]);
        // Declined: assigned counts, never overdue.
        $work(['due_date' => '2026-11-20', 'status' => 'declined', 'created_at' => '2026-11-10 05:00:00',
            'updated_at' => '2026-11-11 05:00:00', 'completed_at_utc' => null]);
        // Outside the period: excluded entirely.
        $work(['due_date' => '2026-11-05', 'status' => 'done', 'created_at' => '2026-10-31 04:00:00',
            'updated_at' => '2026-11-02 04:00:00', 'completed_at_utc' => '2026-11-02 04:00:00']);

        // Project task completed on time: created Nov 2, history completion Nov 9 (604800s), due Nov 10.
        $pt1 = (int) DB::table('project_tasks')->insertGetId([
            'project_id' => 1, 'assigned_employee_id' => $a['employee_id'],
            'assigned_by_user_id' => $admin['user']->getKey(), 'title' => 'PT1', 'status' => 'completed',
            'due_on' => '2026-11-10', 'created_at' => '2026-11-02 04:00:00', 'updated_at' => '2026-11-09 04:00:00',
        ]);
        DB::table('project_task_status_history')->insert([
            'project_task_id' => $pt1, 'from_status' => 'in_progress', 'to_status' => 'completed',
            'changed_at_utc' => '2026-11-09 04:00:00', 'created_at' => '2026-11-09 04:00:00',
        ]);
        // Project task via assignment row, open + overdue.
        $pt2 = (int) DB::table('project_tasks')->insertGetId([
            'project_id' => 1, 'assigned_employee_id' => null,
            'assigned_by_user_id' => $admin['user']->getKey(), 'title' => 'PT2', 'status' => 'in_progress',
            'due_on' => '2026-11-25', 'created_at' => '2026-11-05 04:00:00', 'updated_at' => '2026-11-05 04:00:00',
        ]);
        DB::table('project_task_assignments')->insert([
            'project_task_id' => $pt2, 'employee_id' => $a['employee_id'],
            'assigned_by_user_id' => $admin['user']->getKey(),
            'effective_from_utc' => '2026-11-05 04:00:00', 'effective_to_utc' => null, 'status' => 'active',
            'created_at' => '2026-11-05 04:00:00', 'updated_at' => '2026-11-05 04:00:00',
        ]);
        // Another employee's project task: must not leak into A's row.
        DB::table('project_tasks')->insert([
            'project_id' => 1, 'assigned_employee_id' => $b['employee_id'],
            'assigned_by_user_id' => $admin['user']->getKey(), 'title' => 'PT3', 'status' => 'completed',
            'due_on' => '2026-11-10', 'created_at' => '2026-11-02 04:00:00', 'updated_at' => '2026-11-03 04:00:00',
        ]);

        return ['admin' => $admin, 'a' => $a, 'b' => $b, 'team_id' => $teamId];
    }

    public function test_admin_report_math_is_exact_per_employee_team_and_totals(): void
    {
        $s = $this->seedScenario();
        $this->authenticate($s['admin']['user'], 'Admin');

        $response = $this->getJson('/api/v1/analytics/workflow-efficiency?from=2026-11-01&to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.period.from', '2026-11-01')
            ->assertJsonPath('data.period.to', '2026-11-30')
            ->assertJsonPath('data.period.as_of', '2026-11-30')
            ->assertJsonPath('data.scope.employee_count', 3);

        $rowA = collect($response->json('data.employees'))->firstWhere('employee_id', (int) $s['a']['employee_id']);
        self::assertSame(6, $rowA['tasks']['assigned']);
        self::assertSame(3, $rowA['tasks']['completed']);
        self::assertSame(2, $rowA['tasks']['on_time']);
        self::assertSame(3, $rowA['tasks']['on_time_eligible']);
        self::assertSame(2, $rowA['tasks']['overdue']);
        self::assertSame(50, $rowA['tasks']['completion_rate_percent']);
        self::assertSame(67, $rowA['tasks']['on_time_rate_percent']);
        self::assertSame(403200, $rowA['tasks']['avg_completion_seconds']);
        self::assertSame(4, $rowA['work_tasks']['assigned']);
        self::assertSame(2, $rowA['work_tasks']['completed']);
        self::assertSame(302400, $rowA['work_tasks']['avg_completion_seconds']);
        self::assertSame(2, $rowA['project_tasks']['assigned']);
        self::assertSame(1, $rowA['project_tasks']['completed']);
        self::assertSame(604800, $rowA['project_tasks']['avg_completion_seconds']);
        self::assertSame(1800, $rowA['tracked']['active_seconds']);
        self::assertSame(361, $rowA['tracked']['idle_seconds']);
        self::assertSame(1806, $rowA['tracked']['productive_seconds']);
        self::assertSame(83, $rowA['tracked']['productivity_percent']);
        self::assertSame(5.98, $rowA['efficiency']['completed_per_productive_hour']);
        self::assertSame(602, $rowA['efficiency']['productive_seconds_per_completed_task']);
        self::assertArrayNotHasKey('_raw', $rowA);

        $rowB = collect($response->json('data.employees'))->firstWhere('employee_id', (int) $s['b']['employee_id']);
        self::assertSame(1, $rowB['tasks']['assigned']);
        self::assertSame(1, $rowB['tasks']['completed']);
        self::assertSame(0, $rowB['tracked']['productive_seconds']);
        self::assertNull($rowB['efficiency']['completed_per_productive_hour']);

        $team = collect($response->json('data.teams'))->firstWhere('team_id', $s['team_id']);
        self::assertSame(2, $team['member_count']);
        self::assertSame(7, $team['tasks']['assigned']);
        self::assertSame(4, $team['tasks']['completed']);
        self::assertSame(1806, $team['tracked']['productive_seconds']);

        $totals = $response->json('data.totals');
        self::assertSame(7, $totals['tasks']['assigned']);
        self::assertSame(4, $totals['tasks']['completed']);
        self::assertSame(1800, $totals['tracked']['active_seconds']);
    }

    public function test_employee_sees_only_self_and_leakage_is_denied(): void
    {
        $s = $this->seedScenario();
        $this->authenticate($s['a']['user'], 'Employee');

        $response = $this->getJson('/api/v1/analytics/workflow-efficiency?from=2026-11-01&to=2026-11-30')
            ->assertOk()->assertJsonPath('data.scope.employee_count', 1);
        self::assertCount(1, $response->json('data.employees'));
        self::assertSame((int) $s['a']['employee_id'], $response->json('data.employees.0.employee_id'));

        $this->getJson('/api/v1/analytics/workflow-efficiency?from=2026-11-01&to=2026-11-30&employee_id='.$s['b']['employee_id'])
            ->assertNotFound();
        // A team the employee can see members of still only exposes self.
        $teamResponse = $this->getJson('/api/v1/analytics/workflow-efficiency?from=2026-11-01&to=2026-11-30&team_id='.$s['team_id'])
            ->assertOk();
        self::assertCount(1, $teamResponse->json('data.employees'));
        // Period longer than 31 days is rejected (tracked-total cap).
        $this->getJson('/api/v1/analytics/workflow-efficiency?from=2026-11-01&to=2026-12-15')
            ->assertStatus(422);
    }

    public function test_team_leader_sees_team_members(): void
    {
        $s = $this->seedScenario();
        $tl = $this->makeEmployeeUser('Team Leader',
            ['attendance.history.view.team', 'attendance.history.view-own'], 'w3-tl@example.test', 'EEV-W3-04');
        // TL leads a team containing A (seedTeam inserts member + leader).
        $this->seedTeam((int) $s['a']['employee_id'], (int) $tl['employee_id'], (int) $s['admin']['user']->getKey());
        $this->authenticate($tl['user'], 'Team Leader');

        $response = $this->getJson('/api/v1/analytics/workflow-efficiency?from=2026-11-01&to=2026-11-30')->assertOk();
        $ids = collect($response->json('data.employees'))->pluck('employee_id')->all();
        self::assertContains((int) $s['a']['employee_id'], $ids);
        self::assertNotContains((int) $s['b']['employee_id'], $ids);
        $this->getJson('/api/v1/analytics/workflow-efficiency?from=2026-11-01&to=2026-11-30&employee_id='.$s['b']['employee_id'])
            ->assertNotFound();
    }

    public function test_exports_csv_xlsx_pdf_carry_same_numbers(): void
    {
        $s = $this->seedScenario();
        $this->authenticate($s['admin']['user'], 'Admin');
        $base = '/api/v1/analytics/workflow-efficiency/export?from=2026-11-01&to=2026-11-30';

        $csv = $this->get($base)->assertOk()->streamedContent();
        self::assertStringContainsString('employee_id,employee_number,full_name,assigned,completed', $csv);
        self::assertStringContainsString('TOTAL', $csv);
        self::assertMatchesRegularExpression('/,6,3,2,3,2,50,67,403200,/', $csv);

        $xlsx = $this->get($base.'&format=xlsx')->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = tempnam(sys_get_temp_dir(), 'w3-efficiency-').'.xlsx';
        file_put_contents($path, $xlsx->getContent());
        try {
            $sheet = IOFactory::load($path)->getActiveSheet();
            $values = [];
            foreach ($sheet->getRowIterator() as $row) {
                foreach ($row->getCellIterator() as $cell) {
                    $values[] = (string) $cell->getValue();
                }
            }
            self::assertContains('403200', $values);
            self::assertContains('TOTAL', $values);
        } finally {
            @unlink($path);
        }

        $pdf = $this->get($base.'&format=pdf')->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        self::assertStringStartsWith('%PDF', (string) $pdf->getContent());
    }

    public function test_activity_timeline_segments_reconcile_with_buckets(): void
    {
        $s = $this->seedScenario();
        $this->authenticate($s['a']['user'], 'Employee');

        // seedLiveDay 2026-11-11: session 18:21:07–18:57:14Z, active
        // 18:21:07–18:51:07 (1800s), idle 18:51:07–18:57:08 (361s),
        // remaining 6s unknown.
        $response = $this->getJson('/api/v1/attendance/me/activity-timeline?date=2026-11-11')
            ->assertOk()
            ->assertJsonPath('data.employee_id', (int) $s['a']['employee_id'])
            ->assertJsonPath('data.has_attendance_day', true)
            ->assertJsonPath('data.totals.active_seconds', 1800)
            ->assertJsonPath('data.totals.idle_seconds', 361)
            ->assertJsonPath('data.totals.productive_seconds', 1806)
            ->assertJsonPath('data.segment_totals.active', 1800)
            ->assertJsonPath('data.segment_totals.idle', 361)
            ->assertJsonPath('data.reconciliation.active_seconds', 0)
            ->assertJsonPath('data.reconciliation.idle_seconds', 0)
            ->assertJsonPath('data.reconciliation.unknown_seconds', 0);

        $segments = $response->json('data.segments');
        self::assertSame(['active', 'idle', 'unknown'], array_column($segments, 'type'));
        self::assertSame(1800, $segments[0]['seconds']);
        self::assertSame(361, $segments[1]['seconds']);
        self::assertSame(6, $segments[2]['seconds']);
        self::assertSame(
            $response->json('data.totals.gross_seconds'),
            array_sum(array_column($segments, 'seconds')),
        );
    }

    public function test_activity_timeline_lock_break_non_system_and_leakage(): void
    {
        $a = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'w3-tl-a@example.test', 'EEV-W3-11');
        $b = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'w3-tl-b@example.test', 'EEV-W3-12');
        // Lock day: active 09:00–09:10 (screen_locked), gap 09:10–09:15,
        // active 09:15–09:20. Bucket lock = 300s (subset of unknown).
        $this->seedLockDay((int) $a['employee_id'], '2026-11-12');
        $this->authenticate($a['user'], 'Employee');

        $response = $this->getJson('/api/v1/attendance/me/activity-timeline?date=2026-11-12')->assertOk();
        self::assertSame(300, $response->json('data.totals.lock_seconds'));
        self::assertSame(300, $response->json('data.segment_totals.lock'));
        self::assertSame(900, $response->json('data.segment_totals.active'));
        self::assertSame(0, $response->json('data.reconciliation.lock_seconds'));
        self::assertContains('lock', array_column($response->json('data.segments'), 'type'));

        // No attendance day: empty segments, zero totals, still 200.
        $this->getJson('/api/v1/attendance/me/activity-timeline?date=2026-11-13')
            ->assertOk()
            ->assertJsonPath('data.has_attendance_day', false)
            ->assertJsonPath('data.segments', [])
            ->assertJsonPath('data.totals.active_seconds', 0);

        // Another employee's timeline is denied for a plain employee.
        $this->getJson('/api/v1/attendance/employees/'.$b['employee_id'].'/activity-timeline?date=2026-11-12')
            ->assertNotFound();
        $this->getJson('/api/v1/attendance/me/activity-timeline?date=not-a-date')
            ->assertStatus(422);
    }
}
