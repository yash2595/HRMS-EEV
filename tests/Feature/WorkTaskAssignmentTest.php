<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\TransientToken;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\IdleExceptionFixtures;
use Tests\TestCase;

/**
 * Anyone-to-anyone work tasks + deadline extension (Yash spec
 * 2026-12-14): decline rules, TL workload notification, extension
 * approve/reject with preserved history, Director routing
 * (employee -> TL -> assigner), hierarchy visibility, overdue flags,
 * project + project-task extension, TCR for-date pull.
 *
 * Hierarchy: admin > mgrA > tlA > empA (team ALPHA);
 *            admin > mgrB > tlB > empB (team BETA). empB = cross-team
 * colleague for empA. Runs on in-memory SQLite minimal schema; the
 * real migration creates the work-task tables.
 */
class WorkTaskAssignmentTest extends TestCase
{
    use IdleExceptionFixtures;

    /** @var array<string, array{user: User, employee_id: int, role: string}> */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.business_timezone' => 'Asia/Kolkata']);
        $this->createMinimalSchema();
        $this->createWorkTaskSchema();

        foreach (['Employee', 'Team Leader', 'Manager', 'HR', 'Admin'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->person('admin', 'Admin');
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

        $this->makeTeam('ALPHA', 'tlA', ['tlA', 'empA']);
        $this->makeTeam('BETA', 'tlB', ['tlB', 'empB']);
    }

    // ------------------------------------------------------------------
    // Decline rules
    // ------------------------------------------------------------------

    public function test_cross_team_assignment_can_be_declined_and_tl_is_notified(): void
    {
        $this->authenticateAs('empB');
        $task = $this->postJson('/api/v1/work-tasks', [
            'title' => 'Automate ops report',
            'assignee_employee_id' => $this->employeeId('empA'),
            'due_date' => $this->date(5),
            'priority' => 'high',
        ])->assertCreated()
            ->assertJsonPath('data.can_decline', true)
            ->assertJsonPath('data.assigner_employee_id', $this->employeeId('empB'))
            ->json('data');

        // Assignee notified; assignee's TL notified (workload guard).
        $this->assertSame(1, $this->notificationCount('empA', 'work_task.assigned'));
        $this->assertSame(1, $this->notificationCount('tlA', 'work_task.assigned_to_report'));

        $this->authenticateAs('empA');
        $this->getJson('/api/v1/work-tasks?scope=mine')->assertOk()
            ->assertJsonPath('data.0.id', $task['id'])
            ->assertJsonPath('data.0.can_decline', true);

        $this->postJson('/api/v1/work-tasks/'.$task['id'].'/decline', [
            'reason' => 'Sprint is full this week',
        ])->assertOk()->assertJsonPath('data.status', 'declined')
            ->assertJsonPath('data.decline_reason', 'Sprint is full this week');

        $this->assertSame(1, $this->notificationCount('empB', 'work_task.declined'));
        // Worker D E2E 2026-12-16: assignee's TL is notified of the
        // decline itself, not only at assignment time.
        $this->assertSame(1, $this->notificationCount('tlA', 'work_task.declined_by_report'));
    }

    public function test_declined_task_cannot_be_redeclined_or_extended_and_notifies_once(): void
    {
        // Retest 2026-12-16 (worker C): terminal-state guards — a second
        // decline / an extension on a declined task must 422 and must
        // not re-notify assigner or TL.
        $this->authenticateAs('empB');
        $task = $this->postJson('/api/v1/work-tasks', [
            'title' => 'Terminal state probe',
            'assignee_employee_id' => $this->employeeId('empA'),
            'due_date' => $this->date(4),
            'priority' => 'medium',
        ])->assertCreated()->json('data');

        $this->authenticateAs('empA');
        $this->postJson('/api/v1/work-tasks/'.$task['id'].'/decline', ['reason' => 'No capacity'])
            ->assertOk()->assertJsonPath('data.status', 'declined');
        $this->postJson('/api/v1/work-tasks/'.$task['id'].'/decline', ['reason' => 'Again'])
            ->assertUnprocessable();
        $this->postJson('/api/v1/work-tasks/'.$task['id'].'/extension-requests', [
            'reason' => 'More time', 'progress_percent' => 10, 'proposed_due_date' => $this->date(9),
        ])->assertUnprocessable();

        $this->assertSame(1, $this->notificationCount('empB', 'work_task.declined'));
        $this->assertSame(1, $this->notificationCount('tlA', 'work_task.declined_by_report'));
        $this->assertSame('No capacity', DB::table('work_tasks')->where('id', $task['id'])->value('decline_reason'));
    }

    public function test_senior_cross_team_assign_is_declineable_and_inbox_counts_and_mark_read(): void
    {
        // Senior (Manager of another team, not in assignee's chain)
        // assigning to a junior: anyone-to-anyone, declineable.
        $this->authenticateAs('mgrB');
        $task = $this->postJson('/api/v1/work-tasks', [
            'title' => 'Cross-team senior task',
            'assignee_employee_id' => $this->employeeId('empA'),
            'due_date' => $this->date(3),
            'priority' => 'medium',
        ])->assertCreated()->assertJsonPath('data.can_decline', true)->json('data');

        // Assignee cannot edit details or delete; only assigner/TL can.
        $this->authenticateAs('empA');
        $this->patchJson('/api/v1/work-tasks/'.$task['id'].'/details', ['title' => 'Hijack'])
            ->assertForbidden();
        $this->deleteJson('/api/v1/work-tasks/'.$task['id'])->assertForbidden();

        // Inbox: unread count, mark read, other user cannot mark it.
        $this->getJson('/api/v1/notifications/counts')->assertOk()
            ->assertJsonPath('data.unread', 1);
        $notificationId = DB::table('notifications')
            ->where('notifiable_id', $this->userId('empA'))->value('id');
        $this->assertNotEmpty($notificationId);

        $this->authenticateAs('empB');
        $this->postJson('/api/v1/notifications/'.$notificationId.'/read')->assertNotFound();
        $this->getJson('/api/v1/notifications/counts')->assertOk()
            ->assertJsonPath('data.unread', 0);

        $this->authenticateAs('empA');
        $this->postJson('/api/v1/notifications/'.$notificationId.'/read')->assertOk()
            ->assertJsonPath('data.read', true);
        $this->getJson('/api/v1/notifications/counts')->assertOk()
            ->assertJsonPath('data.unread', 0);
        $this->getJson('/api/v1/notifications?state=read')->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_reporting_chain_assignment_cannot_be_declined(): void
    {
        foreach (['tlA', 'mgrA'] as $assigner) {
            $this->authenticateAs($assigner);
            $task = $this->postJson('/api/v1/work-tasks', [
                'title' => 'Chain task from '.$assigner,
                'assignee_employee_id' => $this->employeeId('empA'),
                'due_date' => $this->date(5),
                'priority' => 'medium',
            ])->assertCreated()->assertJsonPath('data.can_decline', false)->json('data');

            $this->authenticateAs('empA');
            $this->postJson('/api/v1/work-tasks/'.$task['id'].'/decline', ['reason' => 'Too much work'])
                ->assertForbidden()
                ->assertJsonPath('code', 'TASK_DECLINE_NOT_ALLOWED');
            $this->assertSame('not_started', DB::table('work_tasks')->where('id', $task['id'])->value('status'));
        }
        // No workload-guard TL notification for chain assignments.
        $this->assertSame(0, $this->notificationCount('tlA', 'work_task.assigned_to_report'));
    }

    public function test_admin_assignment_cannot_be_declined(): void
    {
        $this->authenticateAs('admin');
        $task = $this->postJson('/api/v1/work-tasks', [
            'title' => 'Director task',
            'assignee_employee_id' => $this->employeeId('empA'),
            'due_date' => $this->date(5),
            'priority' => 'urgent',
        ])->assertCreated()->assertJsonPath('data.can_decline', false)->json('data');

        $this->authenticateAs('empA');
        $this->postJson('/api/v1/work-tasks/'.$task['id'].'/decline', ['reason' => 'No time'])
            ->assertForbidden()->assertJsonPath('code', 'TASK_DECLINE_NOT_ALLOWED');
    }

    // ------------------------------------------------------------------
    // Extension: normal route
    // ------------------------------------------------------------------

    public function test_extension_approve_changes_date_and_preserves_history_reject_does_not(): void
    {
        $this->authenticateAs('tlA');
        $task = $this->postJson('/api/v1/work-tasks', [
            'title' => 'Monthly report',
            'assignee_employee_id' => $this->employeeId('empA'),
            'due_date' => $this->date(2),
            'priority' => 'medium',
        ])->assertCreated()->json('data');

        $this->authenticateAs('empA');
        $extension = $this->postJson('/api/v1/work-tasks/'.$task['id'].'/extension-requests', [
            'reason' => 'Waiting on finance data',
            'progress_percent' => 60,
            'proposed_due_date' => $this->date(6),
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending_decision')
            ->assertJsonPath('data.original_due_date', $this->date(2))
            ->json('data');

        // Second pending request is refused.
        $this->postJson('/api/v1/work-tasks/'.$task['id'].'/extension-requests', [
            'reason' => 'Again', 'progress_percent' => 60, 'proposed_due_date' => $this->date(7),
        ])->assertUnprocessable();

        $this->authenticateAs('tlA');
        $this->getJson('/api/v1/work-tasks/extension-requests?scope=pending_for_me')->assertOk()
            ->assertJsonPath('data.0.id', $extension['id']);
        $this->postJson('/api/v1/work-tasks/extension-requests/'.$extension['id'].'/approve', [
            'reason' => 'OK',
        ])->assertOk()->assertJsonPath('data.status', 'approved');

        $row = DB::table('work_tasks')->where('id', $task['id'])->first();
        $this->assertSame($this->date(6), substr((string) $row->due_date, 0, 10));
        $this->assertSame($this->date(2), substr((string) $row->original_due_date, 0, 10));

        // Reject path: date unchanged, history keeps both rows.
        $this->authenticateAs('empA');
        $second = $this->postJson('/api/v1/work-tasks/'.$task['id'].'/extension-requests', [
            'reason' => 'Need more', 'progress_percent' => 80, 'proposed_due_date' => $this->date(10),
        ])->assertCreated()->assertJsonPath('data.original_due_date', $this->date(6))->json('data');

        $this->authenticateAs('tlA');
        $this->postJson('/api/v1/work-tasks/extension-requests/'.$second['id'].'/reject', [
            'reason' => 'Deadline is firm',
        ])->assertOk()->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.decision_reason', 'Deadline is firm');
        $this->assertSame($this->date(6), substr((string) DB::table('work_tasks')->where('id', $task['id'])->value('due_date'), 0, 10));

        $this->authenticateAs('empA');
        $detail = $this->getJson('/api/v1/work-tasks/'.$task['id'])->assertOk()->json('data');
        $this->assertCount(2, $detail['extension_requests']);
        $this->assertSame('approved', $detail['extension_requests'][0]['status']);
        $this->assertSame($this->date(2), $detail['extension_requests'][0]['original_due_date']);
        $this->assertSame('rejected', $detail['extension_requests'][1]['status']);
        $this->assertSame('rejected', $detail['extension_status']);
    }

    public function test_self_assigned_task_extension_cannot_be_requested_or_self_approved(): void
    {
        // empA assigns a task to themselves: decider would be themselves,
        // so the extension request itself is refused (422) — edit the
        // due date directly instead.
        $this->authenticateAs('empA');
        $task = $this->postJson('/api/v1/work-tasks', [
            'title' => 'My own task',
            'assignee_employee_id' => $this->employeeId('empA'),
            'due_date' => $this->date(2),
            'priority' => 'medium',
        ])->assertCreated()->json('data');

        $this->postJson('/api/v1/work-tasks/'.$task['id'].'/extension-requests', [
            'reason' => 'Need more time', 'progress_percent' => 50,
            'proposed_due_date' => $this->date(6),
        ])->assertUnprocessable();
        $this->assertSame(0, DB::table('deadline_extension_requests')->count());

        // Defence in depth: a legacy self-requested row (created before
        // the guard) still cannot be decided by its own requester.
        $legacyId = (int) DB::table('deadline_extension_requests')->insertGetId([
            'subject_type' => 'work_task', 'subject_id' => $task['id'],
            'requested_by_employee_id' => $this->employeeId('empA'),
            'decider_employee_id' => $this->employeeId('empA'),
            'forwarding_tl_employee_id' => null, 'status' => 'pending_decision',
            'original_due_date' => $this->date(2), 'proposed_due_date' => $this->date(6),
            'progress_percent' => 50, 'reason' => 'Legacy self request',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->postJson('/api/v1/work-tasks/extension-requests/'.$legacyId.'/approve', [
            'reason' => 'OK',
        ])->assertForbidden();
        $this->assertSame('pending_decision',
            DB::table('deadline_extension_requests')->where('id', $legacyId)->value('status'));
        $this->assertSame($this->date(2),
            substr((string) DB::table('work_tasks')->where('id', $task['id'])->value('due_date'), 0, 10));
    }

    public function test_task_list_query_count_stays_bounded_at_volume(): void
    {
        // 50 tasks (mixed assigners) + extension history on half of them.
        // Before batching, present() cost 3 queries/task (2x name +
        // extension status) => 150+ queries for this page.
        $rows = [];
        for ($i = 1; $i <= 50; $i++) {
            $rows[] = [
                'title' => 'Bulk task '.$i, 'description' => null,
                'assigner_employee_id' => $this->employeeId($i % 2 === 0 ? 'tlA' : 'empB'),
                'assignee_employee_id' => $this->employeeId('empA'), 'project_id' => null,
                'due_date' => $this->date(10), 'original_due_date' => $this->date(10),
                'priority' => 'medium', 'status' => 'in_progress', 'progress_percent' => 10,
                'can_decline' => 0, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ];
        }
        DB::table('work_tasks')->insert($rows);
        $taskIds = DB::table('work_tasks')->orderBy('id')->pluck('id')->all();
        foreach (array_slice($taskIds, 0, 25) as $taskId) {
            DB::table('deadline_extension_requests')->insert([
                'subject_type' => 'work_task', 'subject_id' => $taskId,
                'requested_by_employee_id' => $this->employeeId('empA'),
                'decider_employee_id' => $this->employeeId('tlA'),
                'status' => 'approved', 'original_due_date' => $this->date(8),
                'proposed_due_date' => $this->date(10), 'progress_percent' => 50,
                'reason' => 'Bulk', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
        }

        $service = app(\App\Services\WorkTasks\WorkTaskService::class);
        $actor = $this->people['empA']['user']->fresh();
        [$result, $queries] = $this->countQueries(fn () => $service->list($actor, 'mine'));
        $this->assertCount(50, $result['data']);
        $this->assertSame(50, $result['meta']['total']);
        $this->assertSame('approved', $result['data'][0]['extension_status']);
        $this->assertNotNull($result['data'][0]['assigner_name']);
        // actor lookup + paginate count/select + names + statuses.
        $this->assertLessThanOrEqual(8, $queries, "work-task list issued $queries queries for 50 tasks");

        // Pagination caps the page while meta keeps the true total.
        $page = $service->list($actor, 'mine', 10, 2);
        $this->assertCount(10, $page['data']);
        $this->assertSame(['current_page' => 2, 'per_page' => 10, 'total' => 50], $page['meta']);
    }

    public function test_overdue_reminders_do_not_republish_on_repeat_list_loads(): void
    {
        $rows = [];
        for ($i = 1; $i <= 20; $i++) {
            $rows[] = [
                'title' => 'Overdue bulk '.$i, 'description' => null,
                'assigner_employee_id' => $this->employeeId('tlA'),
                'assignee_employee_id' => $this->employeeId('empA'), 'project_id' => null,
                'due_date' => $this->date(-1), 'original_due_date' => $this->date(-1),
                'priority' => 'medium', 'status' => 'in_progress', 'progress_percent' => 10,
                'can_decline' => 0, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ];
        }
        DB::table('work_tasks')->insert($rows);

        $service = app(\App\Services\WorkTasks\WorkTaskService::class);
        $actor = $this->people['empA']['user']->fresh();
        $service->list($actor, 'mine'); // first load sends the reminders
        $this->assertSame(20, $this->notificationCount('empA', 'work_task.overdue'));

        // Repeat load: already-sent check is one query; no per-task
        // publish attempts (each publish is several queries).
        [, $queries] = $this->countQueries(fn () => $service->list($actor, 'mine'));
        $this->assertSame(20, $this->notificationCount('empA', 'work_task.overdue'));
        $this->assertLessThanOrEqual(12, $queries, "repeat overdue list issued $queries queries for 20 tasks");
    }

    /** @return array{0: mixed, 1: int} */
    private function countQueries(callable $fn): array
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $result = $fn();

        return [$result, $count];
    }

    // ------------------------------------------------------------------
    // Director routing
    // ------------------------------------------------------------------

    public function test_director_case_routes_through_tl_with_recommendation(): void
    {
        // mgrA is above empA's TL (tlA): Director case.
        $this->authenticateAs('mgrA');
        $task = $this->postJson('/api/v1/work-tasks', [
            'title' => 'Board deck inputs',
            'assignee_employee_id' => $this->employeeId('empA'),
            'due_date' => $this->date(3),
            'priority' => 'high',
        ])->assertCreated()->assertJsonPath('data.can_decline', false)->json('data');

        $this->authenticateAs('empA');
        $extension = $this->postJson('/api/v1/work-tasks/'.$task['id'].'/extension-requests', [
            'reason' => 'Data dependency', 'progress_percent' => 40,
            'proposed_due_date' => $this->date(8),
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending_tl_forward')
            ->assertJsonPath('data.forwarding_tl_employee_id', $this->employeeId('tlA'))
            ->json('data');

        // Employee sees the step; TL has it in inbox; decider cannot decide yet.
        $this->getJson('/api/v1/work-tasks/'.$task['id'])->assertOk()
            ->assertJsonPath('data.extension_status', 'pending_tl_forward');

        $this->authenticateAs('mgrA');
        $this->getJson('/api/v1/work-tasks/extension-requests?scope=pending_for_me')->assertOk()
            ->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/work-tasks/extension-requests/'.$extension['id'].'/approve', [])
            ->assertUnprocessable();

        $this->authenticateAs('tlA');
        $this->getJson('/api/v1/work-tasks/extension-requests?scope=pending_for_me')->assertOk()
            ->assertJsonPath('data.0.id', $extension['id'])
            ->assertJsonPath('data.0.status', 'pending_tl_forward');
        $this->postJson('/api/v1/work-tasks/extension-requests/'.$extension['id'].'/forward', [
            'support' => true, 'note' => 'Dependency is real',
        ])->assertOk()
            ->assertJsonPath('data.status', 'pending_decision')
            ->assertJsonPath('data.tl_support', true)
            ->assertJsonPath('data.tl_note', 'Dependency is real');

        $this->authenticateAs('mgrA');
        $this->getJson('/api/v1/work-tasks/extension-requests?scope=pending_for_me')->assertOk()
            ->assertJsonPath('data.0.id', $extension['id'])
            ->assertJsonPath('data.0.tl_support', true);
        $this->postJson('/api/v1/work-tasks/extension-requests/'.$extension['id'].'/approve', [])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame($this->date(8), substr((string) DB::table('work_tasks')->where('id', $task['id'])->value('due_date'), 0, 10));
        $this->assertSame(1, $this->notificationCount('empA', 'work_task.extension.forwarded'));
        $this->assertSame(1, $this->notificationCount('empA', 'work_task.extension.approved'));
    }

    public function test_admin_assigner_extension_also_routes_through_tl(): void
    {
        $this->authenticateAs('admin');
        $task = $this->postJson('/api/v1/work-tasks', [
            'title' => 'Director review prep',
            'assignee_employee_id' => $this->employeeId('empA'),
            'due_date' => $this->date(3),
            'priority' => 'urgent',
        ])->assertCreated()->json('data');

        $this->authenticateAs('empA');
        $this->postJson('/api/v1/work-tasks/'.$task['id'].'/extension-requests', [
            'reason' => 'Need inputs', 'progress_percent' => 20,
            'proposed_due_date' => $this->date(9),
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending_tl_forward')
            ->assertJsonPath('data.forwarding_tl_employee_id', $this->employeeId('tlA'));
    }

    // ------------------------------------------------------------------
    // Visibility / leakage
    // ------------------------------------------------------------------

    public function test_hierarchy_visibility_and_no_leakage(): void
    {
        $this->authenticateAs('empB');
        $task = $this->postJson('/api/v1/work-tasks', [
            'title' => 'Cross team ask',
            'assignee_employee_id' => $this->employeeId('empA'),
            'due_date' => $this->date(4),
            'priority' => 'low',
        ])->assertCreated()->json('data');

        // Both sides' chain + Admin can view.
        foreach (['empA', 'empB', 'tlA', 'mgrA', 'tlB', 'mgrB', 'admin'] as $viewer) {
            $this->authenticateAs($viewer);
            $this->getJson('/api/v1/work-tasks/'.$task['id'])->assertOk();
        }

        // An unrelated employee (new person, no chain link) gets 404.
        $this->person('outsider', 'Employee');
        $this->authenticateAs('outsider');
        $this->getJson('/api/v1/work-tasks/'.$task['id'])->assertNotFound();
        $this->postJson('/api/v1/work-tasks/'.$task['id'].'/comments', ['body' => 'hi'])->assertNotFound();
        $this->getJson('/api/v1/work-tasks?scope=team')->assertOk()->assertJsonCount(0, 'data');

        // Team scope: TL sees report's task; assignee cannot edit details.
        $this->authenticateAs('tlA');
        $this->getJson('/api/v1/work-tasks?scope=team')->assertOk()
            ->assertJsonPath('data.0.id', $task['id']);
        $this->authenticateAs('empA');
        $this->patchJson('/api/v1/work-tasks/'.$task['id'].'/details', ['title' => 'Renamed'])
            ->assertForbidden();
        $this->deleteJson('/api/v1/work-tasks/'.$task['id'])->assertForbidden();

        // Assignee updates progress/status; comments flow both ways.
        $this->patchJson('/api/v1/work-tasks/'.$task['id'], ['status' => 'in_progress', 'progress_percent' => 30])
            ->assertOk()->assertJsonPath('data.progress_percent', 30);
        $this->postJson('/api/v1/work-tasks/'.$task['id'].'/comments', ['body' => 'Started'])
            ->assertCreated()->assertJsonPath('data.body', 'Started');
        $this->patchJson('/api/v1/work-tasks/'.$task['id'], ['status' => 'done'])
            ->assertOk()->assertJsonPath('data.progress_percent', 100);
        $this->assertSame(1, $this->notificationCount('empB', 'work_task.completed'));
    }

    public function test_overdue_flag_and_lazy_notifications_dedupe(): void
    {
        $this->authenticateAs('tlA');
        $task = $this->postJson('/api/v1/work-tasks', [
            'title' => 'Late task',
            'assignee_employee_id' => $this->employeeId('empA'),
            'due_date' => $this->date(-2),
            'priority' => 'medium',
        ])->assertCreated()->assertJsonPath('data.overdue', true)->json('data');

        $this->authenticateAs('empA');
        $this->getJson('/api/v1/work-tasks?scope=mine')->assertOk()
            ->assertJsonPath('data.0.overdue', true);
        // Second load same day: still one overdue notification each.
        $this->getJson('/api/v1/work-tasks?scope=mine')->assertOk();
        $this->assertSame(1, $this->notificationCount('empA', 'work_task.overdue'));
        $this->assertSame(1, $this->notificationCount('tlA', 'work_task.overdue'));
    }

    public function test_for_date_lists_own_active_tasks_for_tcr_pull(): void
    {
        $this->authenticateAs('tlA');
        $this->postJson('/api/v1/work-tasks', [
            'title' => 'Active today', 'assignee_employee_id' => $this->employeeId('empA'),
            'due_date' => $this->date(3), 'priority' => 'medium',
        ])->assertCreated();
        $this->authenticateAs('empB');
        $declined = $this->postJson('/api/v1/work-tasks', [
            'title' => 'Will decline', 'assignee_employee_id' => $this->employeeId('empA'),
            'due_date' => $this->date(3), 'priority' => 'low',
        ])->assertCreated()->json('data');
        $this->authenticateAs('empA');
        $this->postJson('/api/v1/work-tasks/'.$declined['id'].'/decline', ['reason' => 'No capacity'])
            ->assertOk();

        $today = CarbonImmutable::now('Asia/Kolkata')->toDateString();
        $this->getJson('/api/v1/work-tasks/for-date/'.$today)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Active today');
    }

    // ------------------------------------------------------------------
    // Project + project-task extension
    // ------------------------------------------------------------------

    public function test_project_and_project_task_extension(): void
    {
        $projectId = (int) DB::table('projects')->insertGetId([
            'project_code' => 'PRJ-EXT', 'name' => 'Extension project',
            'project_manager_employee_id' => $this->employeeId('mgrA'),
            'created_by_user_id' => $this->userId('mgrA'),
            'starts_on' => $this->date(-10), 'ends_on' => $this->date(5),
            'status' => 'active', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        DB::table('project_members')->insert([
            'project_id' => $projectId, 'employee_id' => $this->employeeId('empA'),
            'status' => 'active', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $projectTaskId = (int) DB::table('project_tasks')->insertGetId([
            'project_id' => $projectId,
            'assigned_employee_id' => $this->employeeId('empA'),
            'assigned_by_user_id' => $this->userId('tlA'),
            'title' => 'Project task', 'priority' => 'normal', 'status' => 'in_progress',
            'due_on' => $this->date(2), 'completion_percent' => 50,
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);

        // Project extension: mgrA is above empA's TL -> Director routing.
        $this->authenticateAs('empA');
        $projectExtension = $this->postJson('/api/v1/projects/'.$projectId.'/extension-requests', [
            'reason' => 'Scope grew', 'progress_percent' => 70,
            'proposed_due_date' => $this->date(15),
        ])->assertCreated()
            ->assertJsonPath('data.subject_type', 'project')
            ->assertJsonPath('data.status', 'pending_tl_forward')
            ->json('data');

        $this->authenticateAs('tlA');
        $this->postJson('/api/v1/work-tasks/extension-requests/'.$projectExtension['id'].'/forward', [
            'support' => false, 'note' => 'Team can absorb it',
        ])->assertOk()->assertJsonPath('data.tl_support', false);

        $this->authenticateAs('mgrA');
        $this->postJson('/api/v1/work-tasks/extension-requests/'.$projectExtension['id'].'/approve', [])
            ->assertOk();
        $this->assertSame($this->date(15), DB::table('projects')->where('id', $projectId)->value('ends_on'));

        $this->authenticateAs('empA');
        $this->getJson('/api/v1/projects/'.$projectId.'/extension-requests')->assertOk()
            ->assertJsonPath('data.0.original_due_date', $this->date(5))
            ->assertJsonPath('data.0.status', 'approved');

        // Project-task extension: direct to assigner tlA.
        $taskExtension = $this->postJson(
            '/api/v1/projects/'.$projectId.'/tasks/'.$projectTaskId.'/extension-requests', [
                'reason' => 'Blocked on API', 'progress_percent' => 50,
                'proposed_due_date' => $this->date(6),
            ])->assertCreated()
            ->assertJsonPath('data.subject_type', 'project_task')
            ->assertJsonPath('data.status', 'pending_decision')
            ->json('data');

        $this->authenticateAs('tlA');
        $this->postJson('/api/v1/work-tasks/extension-requests/'.$taskExtension['id'].'/approve', [])
            ->assertOk();
        $this->assertSame($this->date(6), DB::table('project_tasks')->where('id', $projectTaskId)->value('due_on'));
    }

    public function test_reassign_recomputes_decline_and_delete_is_assigner_or_tl_only(): void
    {
        // Cross-team task declined, then assigner reassigns to empB's
        // own report chain peer... reassign to empA again is allowed
        // only via details; here reassign declined task to tlB's
        // report empB (assigner empB self) then delete as assigner.
        $this->authenticateAs('empB');
        $task = $this->postJson('/api/v1/work-tasks', [
            'title' => 'Reassign me', 'assignee_employee_id' => $this->employeeId('empA'),
            'due_date' => $this->date(4), 'priority' => 'medium',
        ])->assertCreated()->json('data');
        $this->authenticateAs('empA');
        $this->postJson('/api/v1/work-tasks/'.$task['id'].'/decline', ['reason' => 'No capacity'])->assertOk();

        // Assignee's TL can reassign a declined task; new assignee in
        // assigner's chain (tlA assigns via edit, assigner stays empB)
        // — can_decline recomputed against assigner empB vs empB = self.
        $this->authenticateAs('tlA');
        $this->patchJson('/api/v1/work-tasks/'.$task['id'].'/details', [
            'assignee_employee_id' => $this->employeeId('empB'),
        ])->assertOk()
            ->assertJsonPath('data.status', 'not_started')
            ->assertJsonPath('data.can_decline', false)
            ->assertJsonPath('data.assignee_employee_id', $this->employeeId('empB'));

        $this->authenticateAs('empB');
        $this->getJson('/api/v1/work-tasks?scope=assigned_by_me')->assertOk()
            ->assertJsonPath('data.0.id', $task['id']);
        $this->deleteJson('/api/v1/work-tasks/'.$task['id'])->assertOk()
            ->assertJsonPath('data.deleted', true);
        $this->getJson('/api/v1/work-tasks/'.$task['id'])->assertNotFound();
    }

    // ------------------------------------------------------------------
    // Batch A3: extension decider, decide revalidation, for-date, reassign
    // ------------------------------------------------------------------

    public function test_cross_team_extension_decider_is_assignee_tl_not_assigner(): void
    {
        // Colleague empB assigns; extension decider must be empA's TL.
        $this->authenticateAs('empB');
        $task = $this->postJson('/api/v1/work-tasks', [
            'title' => 'Cross-team extension', 'assignee_employee_id' => $this->employeeId('empA'),
            'due_date' => $this->date(2), 'priority' => 'medium',
        ])->assertCreated()->json('data');

        $this->authenticateAs('empA');
        $extension = $this->postJson('/api/v1/work-tasks/'.$task['id'].'/extension-requests', [
            'reason' => 'Dependency slipped', 'progress_percent' => 40,
            'proposed_due_date' => $this->date(6),
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending_decision')
            ->assertJsonPath('data.decider_employee_id', $this->employeeId('tlA'))
            ->json('data');

        // The assigner cannot decide; the TL can.
        $this->authenticateAs('empB');
        $this->postJson('/api/v1/work-tasks/extension-requests/'.$extension['id'].'/approve', [])
            ->assertForbidden();
        $this->authenticateAs('tlA');
        $this->getJson('/api/v1/work-tasks/extension-requests?scope=pending_for_me')->assertOk()
            ->assertJsonPath('data.0.id', $extension['id']);
        $this->postJson('/api/v1/work-tasks/extension-requests/'.$extension['id'].'/approve', [])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame($this->date(6),
            substr((string) DB::table('work_tasks')->where('id', $task['id'])->value('due_date'), 0, 10));
        // Assigner is told the outcome.
        $this->assertSame(1, $this->notificationCount('empB', 'work_task.extension.approved'));
    }

    public function test_extension_approve_revalidates_subject_state_and_due(): void
    {
        $this->authenticateAs('tlA');
        $task = $this->postJson('/api/v1/work-tasks', [
            'title' => 'Stale extension', 'assignee_employee_id' => $this->employeeId('empA'),
            'due_date' => $this->date(2), 'priority' => 'medium',
        ])->assertCreated()->json('data');
        $this->authenticateAs('empA');
        $extension = $this->postJson('/api/v1/work-tasks/'.$task['id'].'/extension-requests', [
            'reason' => 'Need time', 'progress_percent' => 50,
            'proposed_due_date' => $this->date(6),
        ])->assertCreated()->json('data');

        // Due date edited after the request: approve is stale (422),
        // the request stays pending, and rejection can still close it.
        $this->authenticateAs('tlA');
        $this->patchJson('/api/v1/work-tasks/'.$task['id'].'/details', [
            'due_date' => $this->date(4),
        ])->assertOk();
        $this->postJson('/api/v1/work-tasks/extension-requests/'.$extension['id'].'/approve', [])
            ->assertUnprocessable();
        $this->assertSame('pending_decision',
            DB::table('deadline_extension_requests')->where('id', $extension['id'])->value('status'));
        $this->assertSame($this->date(4),
            substr((string) DB::table('work_tasks')->where('id', $task['id'])->value('due_date'), 0, 10));
        $this->postJson('/api/v1/work-tasks/extension-requests/'.$extension['id'].'/reject', [
            'reason' => 'Stale request',
        ])->assertOk()->assertJsonPath('data.status', 'rejected');

        // Task done after the request: approve blocked too.
        $second = $this->postJson('/api/v1/work-tasks', [
            'title' => 'Done before decision', 'assignee_employee_id' => $this->employeeId('empA'),
            'due_date' => $this->date(2), 'priority' => 'low',
        ])->assertCreated()->json('data');
        $this->authenticateAs('empA');
        $extension2 = $this->postJson('/api/v1/work-tasks/'.$second['id'].'/extension-requests', [
            'reason' => 'Need time', 'progress_percent' => 90,
            'proposed_due_date' => $this->date(5),
        ])->assertCreated()->json('data');
        $this->patchJson('/api/v1/work-tasks/'.$second['id'], ['status' => 'done'])->assertOk();
        $this->authenticateAs('tlA');
        $this->postJson('/api/v1/work-tasks/extension-requests/'.$extension2['id'].'/approve', [])
            ->assertUnprocessable();
        $this->assertSame($this->date(2),
            substr((string) DB::table('work_tasks')->where('id', $second['id'])->value('due_date'), 0, 10));
    }

    public function test_for_date_includes_overdue_active_and_filters_by_completed_at(): void
    {
        $today = CarbonImmutable::now('Asia/Kolkata')->toDateString();
        $mk = function (string $title, string $status, string $due, ?string $completedAtUtc): void {
            DB::table('work_tasks')->insert([
                'title' => $title, 'description' => null,
                'assigner_employee_id' => $this->employeeId('tlA'),
                'assignee_employee_id' => $this->employeeId('empA'), 'project_id' => null,
                'due_date' => $due, 'original_due_date' => $due, 'priority' => 'medium',
                'status' => $status, 'progress_percent' => $status === 'done' ? 100 : 10,
                'can_decline' => 0, 'completed_at_utc' => $completedAtUtc,
                'created_at' => CarbonImmutable::now('UTC')->subDays(5),
                'updated_at' => CarbonImmutable::now('UTC')->subDays(5),
            ]);
        };
        $mk('Overdue active', 'in_progress', $this->date(-3), null);
        $mk('Done yesterday', 'done', $this->date(2),
            CarbonImmutable::now('Asia/Kolkata')->subDay()->setTime(12, 0)->utc()->format('Y-m-d H:i:s'));
        $mk('Done today', 'done', $this->date(-1),
            CarbonImmutable::now('Asia/Kolkata')->setTime(10, 0)->utc()->format('Y-m-d H:i:s'));

        $this->authenticateAs('empA');
        $titles = collect($this->getJson('/api/v1/work-tasks/for-date/'.$today)
            ->assertOk()->json('data'))->pluck('title')->all();
        $this->assertContains('Overdue active', $titles);
        $this->assertContains('Done today', $titles);
        $this->assertNotContains('Done yesterday', $titles);
    }

    public function test_reassigning_done_task_resets_it_for_new_assignee(): void
    {
        $this->authenticateAs('tlA');
        $task = $this->postJson('/api/v1/work-tasks', [
            'title' => 'Redo by someone else', 'assignee_employee_id' => $this->employeeId('empA'),
            'due_date' => $this->date(3), 'priority' => 'medium',
        ])->assertCreated()->json('data');
        $this->authenticateAs('empA');
        $this->patchJson('/api/v1/work-tasks/'.$task['id'], ['status' => 'done'])->assertOk();

        $this->authenticateAs('tlA');
        $this->patchJson('/api/v1/work-tasks/'.$task['id'].'/details', [
            'assignee_employee_id' => $this->employeeId('empB'),
        ])->assertOk()
            ->assertJsonPath('data.status', 'not_started')
            ->assertJsonPath('data.progress_percent', 0)
            ->assertJsonPath('data.assignee_employee_id', $this->employeeId('empB'));
        $this->assertNull(DB::table('work_tasks')->where('id', $task['id'])->value('completed_at_utc'));
    }

    // ------------------------------------------------------------------
    // Colleague picker (gap-fix 2026-12-14)
    // ------------------------------------------------------------------

    public function test_employee_can_search_cross_team_colleague_with_minimal_fields_only(): void
    {
        // Deterministic names + designation/department for empB (BETA).
        DB::table('users')->where('id', $this->userId('empA'))->update(['name' => 'Asha Alpha']);
        DB::table('users')->where('id', $this->userId('empB'))->update(['name' => 'Bhanu Beta']);
        $betaDeptId = (int) DB::table('departments')->where('code', 'BETA-DEPT')->value('id');
        $designationId = (int) DB::table('designations')->insertGetId([
            'department_id' => $betaDeptId, 'code' => 'OPS-EXEC', 'name' => 'Operations Executive',
        ]);
        DB::table('employees')->where('id', $this->employeeId('empB'))
            ->update(['designation_id' => $designationId]);

        // Inactive + archived people must never appear in the picker.
        $gone = $this->makeEmployeeUser('Employee', [], 'gone@example.test', 'EEV-GONE');
        DB::table('users')->where('id', $gone['user']->getKey())->update(['name' => 'Gone Inactive']);
        DB::table('employees')->where('id', $gone['employee_id'])->update(['status' => 'inactive']);
        $archived = $this->makeEmployeeUser('Employee', [], 'archived@example.test', 'EEV-ARCH');
        DB::table('users')->where('id', $archived['user']->getKey())->update(['name' => 'Archived Person']);
        DB::table('employees')->where('id', $archived['employee_id'])
            ->update(['archived_at' => CarbonImmutable::now('UTC')]);

        // Plain Employee (no employees.directory.view) finds the
        // cross-team colleague.
        $this->authenticateAs('empA');
        $response = $this->getJson('/api/v1/colleagues/search?q=Bhanu')->assertOk();
        $rows = $response->json('data');
        self::assertCount(1, $rows);
        self::assertSame($this->employeeId('empB'), $rows[0]['employee_id']);
        self::assertSame('Bhanu Beta', $rows[0]['name']);
        self::assertSame('Operations Executive', $rows[0]['designation']);
        self::assertSame('BETA dept', $rows[0]['department']);
        self::assertSame('BETA team', $rows[0]['team']);
        self::assertFalse($rows[0]['is_self']);
        // ONLY minimal picker fields — no email/phone/salary/number.
        $keys = array_keys($rows[0]);
        sort($keys);
        self::assertSame(['department', 'designation', 'employee_id', 'is_self', 'name', 'team'], $keys);
        foreach (['email', 'phone', 'salary', 'employee_number', 'user_id'] as $sensitive) {
            self::assertArrayNotHasKey($sensitive, $rows[0]);
        }

        // Empty q = base list; self included and flagged is_self.
        $all = $this->getJson('/api/v1/colleagues/search')->assertOk()->json('data');
        $byId = collect($all)->keyBy('employee_id');
        self::assertTrue($byId[$this->employeeId('empA')]['is_self']);
        self::assertArrayHasKey($this->employeeId('empB'), $byId->all());
        self::assertArrayNotHasKey((int) $gone['employee_id'], $byId->all());
        self::assertArrayNotHasKey((int) $archived['employee_id'], $byId->all());

        // Inactive/archived are excluded from search too.
        $this->getJson('/api/v1/colleagues/search?q=Gone')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/colleagues/search?q=Archived')->assertOk()->assertJsonCount(0, 'data');

        // Limit is bounded.
        $this->getJson('/api/v1/colleagues/search?limit=51')->assertUnprocessable();

        // TL and Manager workspaces can use it as well.
        $this->authenticateAs('tlA');
        $this->getJson('/api/v1/colleagues/search?q=Bhanu')->assertOk()->assertJsonCount(1, 'data');
        $this->authenticateAs('mgrA');
        $this->getJson('/api/v1/colleagues/search?q=Bhanu')->assertOk()->assertJsonCount(1, 'data');
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function date(int $daysFromToday): string
    {
        return CarbonImmutable::now('Asia/Kolkata')->addDays($daysFromToday)->toDateString();
    }

    private function person(string $key, string $role): void
    {
        $made = $this->makeEmployeeUser($role, [], $key.'@example.test', 'EEV-'.strtoupper($key));
        $this->people[$key] = ['user' => $made['user'], 'employee_id' => (int) $made['employee_id'], 'role' => $role];
    }

    private function reportsTo(string $employee, string $manager): void
    {
        DB::table('reporting_relationships')->insert([
            'employee_id' => $this->people[$employee]['employee_id'],
            'reports_to_employee_id' => $this->people[$manager]['employee_id'],
            'relationship_type' => 'primary', 'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDays(30),
            'effective_to' => null,
        ]);
    }

    /** @param list<string> $memberKeys */
    private function makeTeam(string $code, string $leaderKey, array $memberKeys): void
    {
        $deptId = (int) DB::table('departments')->insertGetId(['code' => $code.'-DEPT', 'name' => $code.' dept']);
        $officeId = (int) DB::table('offices')->insertGetId(['code' => $code.'-OFF', 'name' => $code.' office']);
        $teamId = (int) DB::table('teams')->insertGetId([
            'department_id' => $deptId, 'office_id' => $officeId, 'code' => $code,
            'name' => $code.' team', 'status' => 'active',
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
    }

    private function authenticateAs(string $key): void
    {
        Auth::forgetGuards();
        app('session')->driver()->forget([
            'auth.wfh_exempt', 'auth.field_duty_id', 'auth.field_duty_pending',
            'auth.initial_organization_setup_user_id', 'auth.mfa_verified',
        ]);
        $person = $this->people[$key];
        $user = $person['user']->fresh()->withAccessToken(new TransientToken);
        $this->selectWorkspaceForTest($user, $person['role']);
        $this->actingAs($user, 'web');
    }

    private function employeeId(string $key): int
    {
        return $this->people[$key]['employee_id'];
    }

    private function userId(string $key): int
    {
        return (int) $this->people[$key]['user']->getKey();
    }

    private function notificationCount(string $recipientKey, string $eventKey): int
    {
        return DB::table('notifications')
            ->where('notifiable_id', $this->userId($recipientKey))
            ->where('channel', 'in_app')
            ->where('data', 'like', '%"event_key":"'.$eventKey.'"%')
            ->count();
    }

    private function createWorkTaskSchema(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('temporary_password_expires_at')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->timestamp('password_changed_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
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
            $table->string('project_code', 48)->unique();
            $table->string('name', 190);
            $table->unsignedBigInteger('project_manager_employee_id')->nullable();
            $table->unsignedBigInteger('created_by_user_id');
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->string('status')->default('planning');
            $table->timestamps();
        });
        Schema::create('project_members', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('status')->default('active');
            $table->dateTime('effective_from_utc', 6)->nullable();
            $table->dateTime('effective_to_utc', 6)->nullable();
            $table->timestamps();
        });
        Schema::create('project_tasks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('assigned_employee_id')->nullable();
            $table->unsignedBigInteger('assigned_team_id')->nullable();
            $table->unsignedBigInteger('assigned_by_user_id');
            $table->string('title', 190);
            $table->string('priority')->default('normal');
            $table->string('status')->default('not_started');
            $table->date('due_on')->nullable();
            $table->unsignedTinyInteger('completion_percent')->default(0);
            $table->timestamps();
        });

        // The real migration creates work_tasks etc. (also proves it
        // runs clean on a fresh schema).
        $migration = require database_path('migrations/2026_12_14_220000_create_work_tasks_and_deadline_extensions.php');
        $migration->up();
        // Idempotent: second run is a no-op.
        $migration->up();
    }
}
