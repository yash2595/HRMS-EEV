<?php

namespace Tests\Feature;

use App\Jobs\DeliverNotificationEmail;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Office;
use App\Models\Team;
use App\Models\User;
use App\Services\Attendance\TcrWorkflowService;
use App\Services\Employees\ApprovalReminderService;
use App\Services\Employees\LeaveBalanceService;
use App\Services\Employees\NotificationPublisher;
use App\Services\Projects\EmployeeTaskTimeTrackingService;
use App\Services\Projects\ProjectMembershipService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\TransientToken;
use PDO;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class ProjectManagementTest extends TestCase
{
    private ?string $previousConnection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $settings = [];
        foreach (['HOST', 'PORT', 'DATABASE', 'USERNAME', 'PASSWORD', 'SSL_CA'] as $key) {
            $settings[$key] = getenv('ORG_TEST_DB_'.$key) ?: null;
        }
        if (in_array(null, $settings, true)) {
            $this->markTestSkipped('The dedicated isolated MySQL database is required.');
        }
        $this->assertSame('127.0.0.1', $settings['HOST']);
        $this->assertSame('13318', $settings['PORT']);
        $this->assertSame('eev_workforce_test', $settings['DATABASE']);
        $this->assertSame('eev_test_runner', $settings['USERNAME']);
        $this->previousConnection = config('database.default');
        config(['database.connections.project_test' => [
            'driver' => 'mysql', 'host' => $settings['HOST'], 'port' => $settings['PORT'],
            'database' => $settings['DATABASE'], 'username' => $settings['USERNAME'],
            'password' => $settings['PASSWORD'], 'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
            'engine' => 'InnoDB', 'timezone' => '+00:00',
            'options' => [PDO::MYSQL_ATTR_SSL_CA => $settings['SSL_CA'],
                PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
        ]]);
        DB::purge('project_test');
        DB::setDefaultConnection('project_test');
        $identity = DB::selectOne('SELECT DATABASE() schema_name, CURRENT_USER() account_name');
        $this->assertSame('eev_workforce_test', $identity->schema_name);
        $this->assertSame('eev_test_runner@127.0.0.1', $identity->account_name);
        $this->assertNotEmpty(DB::selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value);
        $this->seed(DatabaseSeeder::class);
        DB::beginTransaction();
        Storage::fake('private');
    }

    protected function tearDown(): void
    {
        if ($this->previousConnection !== null) {
            DB::rollBack();
            DB::setDefaultConnection($this->previousConnection);
            DB::purge('project_test');
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
        parent::tearDown();
    }

    public function test_catalogue_enforces_scope_financial_boundary_and_lifecycle_history(): void
    {
        $org = $this->organization();
        $admin = $this->employee($org, 'Admin');
        $worker = $this->employee($org, 'Employee');
        $this->authenticate($admin['user'], 'Admin');
        $code = $this->code('PRJ');
        $payload = [
            'project_code' => $code, 'name' => 'Synthetic project', 'client_or_partner' => 'Example client',
            'description' => 'Synthetic test work', 'project_manager_employee_id' => $admin['employee']->id,
            'starts_on' => now()->subDay()->toDateString(), 'ends_on' => now()->addMonth()->toDateString(),
        ];
        $project = $this->postJson('/api/v1/projects', $payload)->assertCreated()->json('data');
        $this->assertArrayNotHasKey('approved_budget', $project);
        $this->assertArrayNotHasKey('expected_revenue', $project);
        $this->postJson('/api/v1/projects', [...$payload, 'project_code' => $this->code('PRJ'),
            'approved_budget' => 100])->assertUnprocessable()->assertJsonValidationErrors('approved_budget');
        $this->postJson('/api/v1/projects', $payload)->assertUnprocessable()->assertJsonValidationErrors('project_code');
        $this->postJson('/api/v1/projects/'.$project['id'].'/status', ['status' => 'active'])->assertOk();
        $this->postJson('/api/v1/projects/'.$project['id'].'/status', ['status' => 'planning'])->assertUnprocessable();
        $this->getJson('/api/v1/projects/'.$project['id'].'/history')->assertOk()
            ->assertJsonPath('meta.total', 2);
        $this->authenticate($worker['user'], 'Employee');
        $this->getJson('/api/v1/projects/'.$project['id'])->assertNotFound();
        $this->postJson('/api/v1/projects/'.$project['id'].'/archive')->assertForbidden();
        $this->authenticate($admin['user'], 'Admin');
        $this->postJson('/api/v1/projects/'.$project['id'].'/archive')->assertOk()
            ->assertJsonPath('data.status', 'archived');
    }

    public function test_allocation_rejects_unrelated_people_and_task_completion_requires_reviewer(): void
    {
        $org = $this->organization();
        $manager = $this->employee($org, 'Manager');
        $worker = $this->employee($org, 'Employee');
        $outsider = $this->employee($org, 'Employee');
        $disabled = $this->employee($org, 'Employee');
        $this->teamMember($org['team']->id, $manager['employee']->id);
        $this->teamMember($org['team']->id, $worker['employee']->id);
        $this->teamMember($org['team']->id, $disabled['employee']->id);
        $disabled['user']->forceFill(['account_status' => 'disabled'])->save();
        $this->authenticate($manager['user'], 'Manager');
        $project = $this->project($manager['employee']->id);
        $eligibleUrl = '/api/v1/projects/'.$project['id'].'/eligible-employees?team_id='.$org['team']->id;
        $this->getJson($eligibleUrl)->assertOk()
            ->assertJsonFragment(['employee_number' => $worker['employee']->employee_number])
            ->assertJsonMissing(['employee_number' => $outsider['employee']->employee_number])
            ->assertJsonMissing(['employee_number' => $disabled['employee']->employee_number]);
        $assignment = [
            'employee_id' => $worker['employee']->id, 'team_id' => $org['team']->id,
            'project_role' => 'Developer', 'effective_from_utc' => now('UTC')->format('Y-m-d\TH:i:sP'),
        ];
        $this->postJson('/api/v1/projects/'.$project['id'].'/members', [
            ...$assignment, 'employee_id' => $outsider['employee']->id,
        ])->assertForbidden();
        $this->postJson('/api/v1/projects/'.$project['id'].'/members', [
            ...$assignment, 'employee_id' => $disabled['employee']->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('employee_id');
        $this->postJson('/api/v1/projects/'.$project['id'].'/members', $assignment)->assertCreated();
        $this->getJson($eligibleUrl)->assertOk()
            ->assertJsonMissing(['employee_number' => $worker['employee']->employee_number]);
        $this->postJson('/api/v1/projects/'.$project['id'].'/members', $assignment)->assertStatus(409);
        $this->postJson('/api/v1/projects/'.$project['id'].'/status', ['status' => 'active'])->assertOk();
        $task = $this->postJson('/api/v1/projects/'.$project['id'].'/tasks', [
            'title' => 'Synthetic deliverable', 'assigned_employee_id' => $worker['employee']->id,
            'assigned_team_id' => $org['team']->id, 'priority' => 'high',
            'due_on' => now()->addWeek()->toDateString(),
        ])->assertCreated()->json('data');
        $this->authenticate($worker['user'], 'Employee');
        $this->postJson('/api/v1/projects/'.$project['id'].'/tasks/'.$task['id'].'/status',
            ['status' => 'in_progress'])->assertOk();
        $this->postJson('/api/v1/projects/'.$project['id'].'/tasks/'.$task['id'].'/status',
            ['status' => 'pending_review'])->assertOk();
        $this->postJson('/api/v1/projects/'.$project['id'].'/tasks/'.$task['id'].'/status',
            ['status' => 'completed'])->assertForbidden();
        $this->getJson('/api/v1/project-dashboard/employee')->assertOk();
        $this->authenticate($manager['user'], 'Manager');
        $this->postJson('/api/v1/projects/'.$project['id'].'/tasks/'.$task['id'].'/status',
            ['status' => 'completed'])->assertOk()->assertJsonPath('data.completion_percent', 100);
        $this->getJson('/api/v1/project-dashboard/team')->assertOk();
        $this->assertSame(4, DB::table('project_task_status_history')->where('project_task_id', $task['id'])->count());
    }

    public function test_task_access_reassignment_and_history_stay_scoped(): void
    {
        $org = $this->organization();
        $manager = $this->employee($org, 'Manager');
        $first = $this->employee($org, 'Employee');
        $second = $this->employee($org, 'Employee');
        foreach ([$manager, $first, $second] as $person) {
            $this->teamMember($org['team']->id, $person['employee']->id);
        }
        $this->authenticate($manager['user'], 'Manager');
        $project = $this->project($manager['employee']->id);
        $memberIds = [];
        foreach ([$first, $second] as $person) {
            $memberIds[] = $this->postJson('/api/v1/projects/'.$project['id'].'/members', [
                'employee_id' => $person['employee']->id, 'team_id' => $org['team']->id,
                'project_role' => 'Developer', 'effective_from_utc' => now('UTC')->format('Y-m-d\TH:i:sP'),
            ])->assertCreated()->json('data.id');
        }
        $this->postJson('/api/v1/projects/'.$project['id'].'/status', ['status' => 'active'])->assertOk();
        $task = $this->postJson('/api/v1/projects/'.$project['id'].'/tasks', [
            'title' => 'Scoped task', 'assigned_employee_id' => $first['employee']->id,
            'assigned_team_id' => $org['team']->id,
        ])->assertCreated()->json('data');
        $url = '/api/v1/projects/'.$project['id'].'/tasks/'.$task['id'];
        $this->authenticate($second['user'], 'Employee');
        $this->getJson($url)->assertNotFound();
        $this->postJson($url.'/comments', ['body' => 'Unauthorized'])->assertForbidden();
        $this->authenticate($manager['user'], 'Manager');
        sleep(1); // The existing assignment timestamps have one-second precision.
        $this->postJson($url.'/reassign', [
            'employee_id' => $second['employee']->id, 'team_id' => $org['team']->id,
            'reason' => 'Correcting the task assignment after review.',
        ])->assertOk();
        $this->assertSame(2, DB::table('project_task_assignments')->where('project_task_id', $task['id'])->count());
        $this->getJson($url.'/assignments')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/project-dashboard/team')->assertOk()
            ->assertJsonCount(1, 'data.recent_reassignments')
            ->assertJsonStructure(['data' => ['projects', 'allocations', 'workloads',
                'pending_reviews', 'deliverables', 'recent_reassignments']]);
        $this->postJson($url.'/reassign', [
            'employee_id' => $second['employee']->id, 'team_id' => $org['team']->id,
            'reason' => 'Repeat assignment should still conflict.',
        ])->assertStatus(409);
        $this->authenticate($first['user'], 'Employee');
        $this->getJson($url)->assertNotFound();
        $this->getJson($url.'/assignments')->assertForbidden();
        $this->authenticate($second['user'], 'Employee');
        $this->getJson($url)->assertOk();
        $this->authenticate($manager['user'], 'Manager');
        $this->postJson('/api/v1/projects/'.$project['id'].'/members/'.$memberIds[1].'/end')->assertOk();
        $this->authenticate($second['user'], 'Employee');
        $this->postJson($url.'/status', ['status' => 'in_progress'])->assertForbidden();
    }

    public function test_project_dates_archival_and_private_attachment_fail_closed(): void
    {
        $org = $this->organization();
        $admin = $this->employee($org, 'Admin');
        $worker = $this->employee($org, 'Employee');
        $this->teamMember($org['team']->id, $worker['employee']->id);
        $this->authenticate($admin['user'], 'Admin');
        $project = $this->project($admin['employee']->id);
        $this->postJson('/api/v1/projects/'.$project['id'].'/members', [
            'employee_id' => $worker['employee']->id, 'team_id' => $org['team']->id,
            'project_role' => 'Developer', 'effective_from_utc' => now('UTC')->format('Y-m-d\TH:i:sP'),
        ])->assertCreated();
        $this->travel(6)->seconds();
        $this->postJson('/api/v1/projects/'.$project['id'].'/status', ['status' => 'active'])->assertOk();
        $this->postJson('/api/v1/projects/'.$project['id'].'/tasks', [
            'title' => 'Outside project', 'due_on' => now()->addYear()->toDateString(),
        ])->assertUnprocessable();
        $task = $this->postJson('/api/v1/projects/'.$project['id'].'/tasks', [
            'title' => 'Private document task', 'assigned_employee_id' => $worker['employee']->id,
            'assigned_team_id' => $org['team']->id,
        ])->assertCreated()->json('data');
        $url = '/api/v1/projects/'.$project['id'].'/tasks/'.$task['id'];
        $this->patchJson($url, ['due_on' => now()->addYear()->toDateString()])->assertUnprocessable();
        config(['employee-documents.scanner_binary' => null]);
        $this->post($url.'/attachments', ['file' => UploadedFile::fake()->createWithContent(
            'synthetic.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n")], ['Accept' => 'application/json'])
            ->assertStatus(503);
        $this->assertSame(0, DB::table('project_task_attachments')->where('project_task_id', $task['id'])->count());
        $this->postJson('/api/v1/projects/'.$project['id'].'/archive')->assertOk();
        $this->postJson($url.'/status', ['status' => 'in_progress'])->assertStatus(409);
    }

    public function test_employee_can_save_and_resume_one_daily_tcr_only_for_allocated_project_work(): void
    {
        $org = $this->organization();
        $manager = $this->employee($org, 'Manager');
        $worker = $this->employee($org, 'Employee');
        $outsider = $this->employee($org, 'Employee');
        $this->teamMember($org['team']->id, $manager['employee']->id);
        $this->teamMember($org['team']->id, $worker['employee']->id);
        $this->teamMember($org['team']->id, $outsider['employee']->id);

        $this->authenticate($manager['user'], 'Manager');
        $project = $this->project($manager['employee']->id);
        $this->postJson('/api/v1/projects/'.$project['id'].'/status', ['status' => 'active'])->assertOk();
        $this->postJson('/api/v1/projects/'.$project['id'].'/members', [
            'employee_id' => $worker['employee']->id,
            'team_id' => $org['team']->id,
            'project_role' => 'Developer',
            'effective_from_utc' => now('UTC')->format('Y-m-d\TH:i:sP'),
        ])->assertCreated();

        $workDate = CarbonImmutable::now('Asia/Kolkata')->toDateString();
        $url = '/api/v1/tcr/daily/'.$workDate;
        $payload = ['entries' => [[
            'project_id' => $project['id'], 'work_description' => 'Synthetic API implementation',
            'work_completed' => 'Added one endpoint', 'start_time' => '09:00',
            'hours' => 2, 'minutes' => 15, 'remarks' => 'Fictional test work',
        ]]];

        $this->authenticate($worker['user'], 'Employee');
        $this->putJson($url, $payload)->assertOk()->assertJsonPath('data.report.status', 'draft')
            ->assertJsonPath('data.total_minutes', 135)
            ->assertJsonPath('data.work_evidence.attendance_available', false)
            ->assertJsonPath('data.work_evidence.productivity_certified', false)
            ->assertJsonPath('data.entries.0.allocator_user_id', $manager['user']->id);
        $this->putJson($url, ['entries' => [[
            'project_id' => $project['id'], 'work_description' => 'Revised draft description',
            'hours' => 1, 'minutes' => 30,
        ]]])->assertOk()->assertJsonPath('data.total_minutes', 90);
        $this->assertSame(1, DB::table('daily_tcr_reports')->where('employee_id', $worker['employee']->id)
            ->where('work_date', $workDate)->count());
        $this->assertSame(1, DB::table('tcr_entries')->where('employee_id', $worker['employee']->id)->count());
        $this->getJson($url)->assertOk()->assertJsonPath('data.entries.0.work_description', 'Revised draft description');
        $this->getJson('/api/v1/tcr/history?from='.$workDate.'&to='.$workDate)->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.total_minutes', 90);

        $this->putJson($url, [...$payload, 'employee_id' => $outsider['employee']->id])
            ->assertUnprocessable()->assertJsonValidationErrors('employee_id');
        $this->putJson($url, ['entries' => [[
            'project_id' => $project['id'], 'work_description' => 'Forged allocation', 'hours' => 1,
            'minutes' => 0, 'start_time' => '09:00',
        ], [
            'project_id' => $project['id'], 'work_description' => 'Overlapping allocation', 'hours' => 1,
            'minutes' => 0, 'start_time' => '09:30',
        ]]])->assertUnprocessable()->assertJsonValidationErrors('entries.1.start_time');
        $this->authenticate($outsider['user'], 'Employee');
        $this->putJson($url, ['entries' => [[
            'project_id' => $project['id'], 'work_description' => 'Unallocated employee', 'hours' => 1,
            'minutes' => 0,
        ]]])->assertUnprocessable()->assertJsonValidationErrors('entries.0.project_id');

        $this->getJson($url)->assertOk()->assertJsonPath('data.report', null);
        $this->getJson('/api/v1/tcr/history?from='.$workDate.'&to='.$workDate)->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_tcr_submission_and_manager_reduction_preserve_the_original_report_version(): void
    {
        $org = $this->organization();
        $manager = $this->employee($org, 'Manager');
        $worker = $this->employee($org, 'Employee');
        DB::table('reporting_relationships')->insert([
            'employee_id' => $worker['employee']->id, 'reports_to_employee_id' => $manager['employee']->id,
            'relationship_type' => 'primary', 'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDay(),
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $workDate = CarbonImmutable::now('Asia/Kolkata')->toDateString();
        $url = '/api/v1/tcr/daily/'.$workDate;

        $this->authenticate($worker['user'], 'Employee');
        $draft = $this->putJson($url, ['entries' => [
            ['work_description' => 'Synthetic work item one', 'hours' => 2, 'minutes' => 0],
            ['work_description' => 'Synthetic work item two', 'hours' => 1, 'minutes' => 0],
        ]])->assertOk()->json('data');
        $reportId = (int) $draft['report']['id'];
        $firstEntryId = (int) $draft['entries'][0]['id'];
        $submitUrl = '/api/v1/tcr/reports/'.$reportId.'/submit';
        $this->postJson($submitUrl)->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->postJson($submitUrl)->assertStatus(409);
        $this->putJson($url, ['entries' => [['work_description' => 'Cannot edit submitted report', 'hours' => 1, 'minutes' => 0]]])
            ->assertStatus(409);
        $this->postJson('/api/v1/approvals/tcr/'.$reportId.'/decision', [
            'decision' => 'approved', 'reason' => 'Employee cannot approve their own report.',
        ])->assertForbidden();

        $this->authenticate($manager['user'], 'Manager');
        $this->getJson('/api/v1/approvals?category=tcr&status=pending')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/approvals/tcr/'.$reportId)->assertOk()
            ->assertJsonPath('data.request.total_minutes', 180)
            ->assertJsonCount(2, 'data.request.entries');
        $decision = $this->postJson('/api/v1/approvals/tcr/'.$reportId.'/decision', [
            'decision' => 'modified', 'reason' => 'Remove one unsupported hour from entry one.',
            'entry_adjustments' => [['entry_id' => $firstEntryId, 'hours' => 1, 'minutes' => 0]],
        ])->assertOk()->json('data');

        $this->assertSame('locked', $decision['reviewed_report']['status']);
        $this->assertSame('approved', $decision['approved_version']['status']);
        $this->assertSame(2, $decision['approved_version']['version']);
        $this->assertSame(120, $decision['approved_version']['total_minutes']);
        $this->assertSame(2, DB::table('daily_tcr_reports')->where('employee_id', $worker['employee']->id)->count());
        $this->assertSame(180, (int) DB::table('tcr_entries')->where('daily_tcr_report_id', $reportId)->sum('duration_minutes'));
        $this->assertSame(120, (int) DB::table('tcr_entries')->where('daily_tcr_report_id', $decision['approved_version']['id'])->sum('duration_minutes'));
        $this->assertSame('modified', DB::table('tcr_approvals')->where('daily_tcr_report_id', $reportId)->value('decision'));
        $this->assertSame('Remove one unsupported hour from entry one.', DB::table('tcr_approvals')->where('daily_tcr_report_id', $reportId)->value('reason'));

        $this->authenticate($worker['user'], 'Employee');
        $this->getJson('/api/v1/tcr/history?from='.$workDate.'&to='.$workDate)->assertOk()
            ->assertJsonPath('meta.total', 2);
        $approvedReportId = (int) $decision['approved_version']['id'];
        $this->postJson('/api/v1/tcr/reports/'.$approvedReportId.'/revisions', [])->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
        $revision = $this->postJson('/api/v1/tcr/reports/'.$approvedReportId.'/revisions', [
            'reason' => 'Add a missing task reference after reviewing the approved TCR.',
        ])->assertCreated()->json('data');
        $this->assertSame(3, $revision['version']);
        $this->assertSame(120, $revision['total_minutes']);
        $this->postJson('/api/v1/tcr/reports/'.$revision['id'].'/submit')->assertOk();
        $this->authenticate($manager['user'], 'Manager');
        $this->postJson('/api/v1/approvals/tcr/'.$revision['id'].'/decision', [
            'decision' => 'modified',
            'entry_adjustments' => [['entry_id' => $firstEntryId, 'hours' => 0, 'minutes' => 30]],
        ])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson('/api/v1/approvals/tcr/'.$revision['id'].'/decision', [
            'decision' => 'rejected', 'reason' => 'The revised entry still lacks the required task reference.',
        ])->assertOk()->assertJsonPath('data.reviewed_report.status', 'rejected');
    }

    public function test_tcr_submission_notifies_the_reporting_manager(): void
    {
        $org = $this->organization();
        $manager = $this->employee($org, 'Manager');
        $worker = $this->employee($org, 'Employee');
        DB::table('reporting_relationships')->insert([
            'employee_id' => $worker['employee']->id, 'reports_to_employee_id' => $manager['employee']->id,
            'relationship_type' => 'primary', 'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDay(),
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $workDate = CarbonImmutable::now('Asia/Kolkata')->toDateString();
        $url = '/api/v1/tcr/daily/'.$workDate;

        $this->authenticate($worker['user'], 'Employee');
        $draft = $this->putJson($url, ['entries' => [
            ['work_description' => 'Synthetic work item for manager notification', 'hours' => 2, 'minutes' => 30],
        ]])->assertOk()->json('data');
        $reportId = (int) $draft['report']['id'];

        try {
            $this->postJson('/api/v1/tcr/reports/'.$reportId.'/submit')->assertOk()
                ->assertJsonPath('data.status', 'submitted');

            // The notification is queued in a DB::afterCommit callback, so
            // commit the test transaction to flush it (queue is sync in
            // tests). Mirrors the two-database-connections tests below.
            DB::commit();

            $notification = DB::table('notifications')->where('notifiable_id', $manager['user']->id)
                ->where('category', 'tcr')->where('reference_type', 'daily_tcr_report')
                ->where('reference_id', $reportId)->where('channel', 'in_app')->first();
            $this->assertNotNull($notification);
            $data = json_decode($notification->data, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('tcr.submitted', $data['event_key']);
            $this->assertSame('TCR submitted for review', $data['title']);
            $this->assertSame('tcr.review.direct', $data['required_permission']);
            $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $manager['user']->id)
                ->where('category', 'tcr')->where('reference_type', 'daily_tcr_report')
                ->where('reference_id', $reportId)->where('channel', 'in_app')->count());
        } finally {
            // tearDown's rollback is a no-op after the commit above, so
            // remove the rows this test created.
            DB::table('notifications')->where('reference_type', 'daily_tcr_report')
                ->where('reference_id', $reportId)->delete();
            DB::table('tcr_entries')->where('daily_tcr_report_id', $reportId)->delete();
            DB::table('daily_tcr_reports')->where('id', $reportId)->delete();
            DB::table('audit_logs')->where('entity_type', 'daily_tcr_report')
                ->where('entity_id', $reportId)->delete();
            DB::table('reporting_relationships')->where('employee_id', $worker['employee']->id)->delete();
            DB::table('model_has_roles')->where('model_type', $manager['user']->getMorphClass())
                ->whereIn('model_id', [$manager['user']->id, $worker['user']->id])->delete();
            DB::table('employees')->whereIn('id', [$manager['employee']->id, $worker['employee']->id])->delete();
            DB::table('users')->whereIn('id', [$manager['user']->id, $worker['user']->id])->delete();
            if (DB::transactionLevel() === 0) {
                DB::beginTransaction();
            }
        }
    }

    public function test_two_database_connections_serialize_conflicting_tcr_approval_decisions(): void
    {
        $org = $this->organization();
        $manager = $this->employee($org, 'Manager');
        $worker = $this->employee($org, 'Employee');
        DB::table('reporting_relationships')->insert([
            'employee_id' => $worker['employee']->id, 'reports_to_employee_id' => $manager['employee']->id,
            'relationship_type' => 'primary', 'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDay(),
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $workDate = CarbonImmutable::now('Asia/Kolkata')->toDateString();
        $this->authenticate($worker['user'], 'Employee');
        $draft = $this->putJson('/api/v1/tcr/daily/'.$workDate, ['entries' => [[
            'work_description' => 'Synthetic concurrent approval test', 'hours' => 1, 'minutes' => 0,
        ]]])->assertOk()->json('data');
        $reportId = (int) $draft['report']['id'];
        $this->postJson('/api/v1/tcr/reports/'.$reportId.'/submit')->assertOk();
        $this->authenticate($manager['user'], 'Manager');

        DB::commit();
        config(['database.connections.project_test_contender' => config('database.connections.project_test')]);
        DB::purge('project_test_contender');
        try {
            DB::connection('project_test')->beginTransaction();
            DB::table('daily_tcr_reports')->where('id', $reportId)->lockForUpdate()->firstOrFail();
            DB::connection('project_test_contender')->statement('SET SESSION innodb_lock_wait_timeout = 1');
            DB::setDefaultConnection('project_test_contender');
            try {
                app(TcrWorkflowService::class)->review($manager['user'], $reportId, 'approved', 'Synthetic review decision');
                $this->fail('A competing approval must wait for the report lock.');
            } catch (QueryException $error) {
                $this->assertSame(1205, (int) ($error->errorInfo[1] ?? 0));
            } finally {
                DB::setDefaultConnection('project_test');
            }
            DB::connection('project_test')->commit();
            DB::connection('project_test')->beginTransaction();

            $accepted = app(TcrWorkflowService::class)->review($manager['user'], $reportId, 'approved', 'Reviewed after lock release');
            $this->assertSame('approved', $accepted['reviewed_report']['status']);
            $this->assertSame(1, DB::table('tcr_approvals')->where('daily_tcr_report_id', $reportId)->count());
        } finally {
            DB::setDefaultConnection('project_test');
            if (DB::connection('project_test')->transactionLevel() > 0) {
                DB::connection('project_test')->rollBack();
            }
            DB::purge('project_test_contender');
        }
    }

    public function test_tcr_review_reminders_use_the_configured_rule_and_are_idempotent(): void
    {
        $org = $this->organization();
        $manager = $this->employee($org, 'Manager');
        $worker = $this->employee($org, 'Employee');
        DB::table('reporting_relationships')->insert([
            'employee_id' => $worker['employee']->id, 'reports_to_employee_id' => $manager['employee']->id,
            'relationship_type' => 'primary', 'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDay(),
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        DB::table('notification_rules')->insert([
            'code' => $this->code('TCR-REMINDER'), 'version' => 1, 'event_key' => 'approval.reminder',
            'channels' => json_encode(['in_app'], JSON_THROW_ON_ERROR),
            'recipient_rules' => json_encode(['reviewer'], JSON_THROW_ON_ERROR),
            'conditions' => json_encode(['after_minutes' => 5, 'repeat_minutes' => 60], JSON_THROW_ON_ERROR),
            'delay_minutes' => 0, 'enabled' => true, 'status' => 'active',
            'updated_by_user_id' => $manager['user']->id, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);

        $this->authenticate($worker['user'], 'Employee');
        $workDate = CarbonImmutable::now('Asia/Kolkata')->toDateString();
        $draft = $this->putJson('/api/v1/tcr/daily/'.$workDate, ['entries' => [[
            'work_description' => 'Synthetic reminder workflow', 'hours' => 1, 'minutes' => 0,
        ]]])->assertOk()->json('data');
        $reportId = (int) $draft['report']['id'];
        $this->postJson('/api/v1/tcr/reports/'.$reportId.'/submit')->assertOk();
        DB::table('daily_tcr_reports')->where('id', $reportId)
            ->update(['submitted_at_utc' => CarbonImmutable::now('UTC')->subMinutes(10)]);

        $reminders = app(ApprovalReminderService::class);
        $firstRun = $reminders->run();
        $secondRun = $reminders->run();
        $this->assertGreaterThanOrEqual(1, $firstRun);
        $this->assertSame(0, $secondRun);
        $this->assertSame(1, DB::table('notifications')->where('category', 'tcr')
            ->where('reference_type', 'daily_tcr_report')->where('reference_id', $reportId)->count());
        $notification = DB::table('notifications')->where('notifiable_id', $manager['user']->id)
            ->where('category', 'tcr')->where('reference_type', 'daily_tcr_report')->where('reference_id', $reportId)
            ->first();
        $this->assertNotNull($notification);
        $this->assertSame('in_app', $notification->channel);
        $this->assertSame('tcr.review.direct', json_decode($notification->data, true)['required_permission']);
    }

    public function test_leave_approval_reminders_follow_the_assigned_reporting_manager(): void
    {
        $org = $this->organization();
        $manager = $this->employee($org, 'Manager');
        $worker = $this->employee($org, 'Employee');
        $now = CarbonImmutable::now('UTC');
        DB::table('reporting_relationships')->insert([
            'employee_id' => $worker['employee']->id, 'reports_to_employee_id' => $manager['employee']->id,
            'relationship_type' => 'primary', 'status' => 'active', 'effective_from' => $now->subDay(),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $leaveTypeId = DB::table('leave_types')->insertGetId([
            'code' => $this->code('LEAVE'), 'name' => 'Reminder leave '.$this->code('NAME'),
            'is_paid' => true, 'requires_supporting_document' => false, 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $policyId = DB::table('leave_policies')->insertGetId([
            'code' => $this->code('POLICY'), 'version' => 1, 'name' => 'Reminder policy',
            'effective_from' => $now->subYear()->toDateString(), 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('leave_policy_leave_types')->insert([
            'leave_policy_id' => $policyId, 'leave_type_id' => $leaveTypeId,
            'annual_entitlement_days' => 10, 'monthly_accrual_days' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $applicationId = DB::table('leave_applications')->insertGetId([
            'employee_id' => $worker['employee']->id, 'leave_type_id' => $leaveTypeId,
            'leave_policy_id' => $policyId, 'starts_on' => $now->addMonth()->toDateString(),
            'ends_on' => $now->addMonth()->toDateString(), 'requested_days' => 1,
            'pay_classification' => 'policy_decided', 'reason' => 'Synthetic reminder fixture',
            'status' => 'pending', 'submitted_at_utc' => $now->subMinutes(20),
            'created_at' => $now->subMinutes(20), 'updated_at' => $now->subMinutes(20),
        ]);
        DB::table('approval_records')->insert([
            'request_type' => 'leave_application', 'request_id' => $applicationId, 'step_number' => 1,
            'requested_by_user_id' => $worker['user']->id, 'assigned_to_user_id' => $manager['user']->id,
            'decision' => 'pending', 'requested_at_utc' => $now->subMinutes(20),
            'created_at' => $now->subMinutes(20), 'updated_at' => $now->subMinutes(20),
        ]);
        DB::table('notification_rules')->insert([
            'code' => $this->code('LEAVE-REMINDER'), 'version' => 1, 'event_key' => 'approval.reminder',
            'channels' => json_encode(['in_app'], JSON_THROW_ON_ERROR),
            'recipient_rules' => json_encode(['reporting_manager'], JSON_THROW_ON_ERROR),
            'conditions' => json_encode(['after_minutes' => 5, 'repeat_minutes' => 60], JSON_THROW_ON_ERROR),
            'delay_minutes' => 0, 'enabled' => true, 'status' => 'active',
            'updated_by_user_id' => $manager['user']->id, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $reminders = app(ApprovalReminderService::class);
        $targetNotifications = DB::table('notifications')->where('notifiable_id', $manager['user']->id)
            ->where('category', 'leave')->where('reference_type', 'leave_application')
            ->where('reference_id', $applicationId);
        $beforeCount = $targetNotifications->count();
        $reminders->run('approval_reminders');
        $this->assertSame($beforeCount + 1, $targetNotifications->count());
        $reminders->run('approval_reminders');
        $this->assertSame($beforeCount + 1, $targetNotifications->count());
        $notification = $targetNotifications->first();
        $this->assertNotNull($notification);
        $this->assertSame('leave.applications.review.direct', json_decode($notification->data, true)['required_permission']);
    }

    public function test_leave_policy_activation_and_monthly_accrual_use_approved_rules_idempotently(): void
    {
        $org = $this->organization();
        $hr = $this->employee($org, 'HR');
        $worker = $this->employee($org, 'Employee');
        $worker['employee']->forceFill(['employment_started_at' => '2024-01-15'])->save();

        $this->authenticate($worker['user'], 'Employee');
        $this->postJson('/api/v1/leave/types', ['code' => 'TEST', 'name' => 'Synthetic Leave'])->assertForbidden();
        $this->getJson('/api/v1/leave/balances')->assertOk()->assertJsonCount(0, 'data');

        $this->authenticate($hr['user'], 'HR');
        $type = $this->postJson('/api/v1/leave/types', [
            'code' => 'SYNTH-'.$this->code('LV'), 'name' => 'Synthetic Leave '.$this->code('NAME'),
            'is_paid' => true, 'requires_supporting_document' => false,
        ])->assertCreated()->json('data');
        $policy = $this->postJson('/api/v1/leave/policies', [
            'code' => $this->code('LEAVE-POLICY'), 'name' => 'Synthetic policy',
            'effective_from' => '2025-01-01', 'leave_types' => [[
                'leave_type_id' => $type['id'], 'minimum_service_months' => 0,
                'annual_entitlement_days' => 10, 'monthly_accrual_days' => 1,
                'maximum_carry_forward_days' => 2, 'allow_half_day' => true,
            ]],
            'application_rules' => [
                'advance_notice_days' => 0, 'advance_exempt_type_codes' => [],
                'exclude_weekly_offs' => true, 'exclude_holidays' => true,
                'allow_unpaid' => false, 'sandwich_review' => true,
            ],
        ])->assertCreated()->json('data');
        $this->assertSame('draft', $policy['status']);
        $this->postJson('/api/v1/leave/policies/'.$policy['id'].'/activate', [])->assertUnprocessable()
            ->assertJsonValidationErrors('approval_reason');
        $this->postJson('/api/v1/leave/policies/'.$policy['id'].'/activate', [
            'approval_reason' => 'HR confirms this synthetic policy is approved for the test.',
        ])->assertOk()->assertJsonPath('data.status', 'active');

        DB::table('leave_balances')->insert([
            'employee_id' => $worker['employee']->id, 'leave_type_id' => $type['id'],
            'leave_policy_id' => $policy['id'], 'period_year' => 2025, 'accrued_days' => 4,
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $leaves = app(LeaveBalanceService::class);
        // C7: December accrual first (2025 accrued 4 + 1 = 5), then
        // January carries min(5, 2) = 2 and expires 3. A January run
        // before December would defer carry-forward to February.
        $leaves->accrueMonth('2025-12');
        $leaves->accrueMonth('2026-01');
        $leaves->accrueMonth('2026-01');

        $previous = DB::table('leave_balances')->where('employee_id', $worker['employee']->id)
            ->where('leave_type_id', $type['id'])->where('period_year', 2025)->first();
        $current = DB::table('leave_balances')->where('employee_id', $worker['employee']->id)
            ->where('leave_type_id', $type['id'])->where('period_year', 2026)->first();
        $this->assertSame('-3.000', number_format((float) $previous->adjusted_days, 3, '.', ''));
        $this->assertSame('2.000', number_format((float) $current->opening_days, 3, '.', ''));
        $this->assertSame('1.000', number_format((float) $current->accrued_days, 3, '.', ''));
        $this->assertSame(4, DB::table('leave_balance_transactions')->where('employee_id', $worker['employee']->id)
            ->whereIn('transaction_type', ['accrual', 'expiry', 'adjustment'])->count());

        $this->authenticate($worker['user'], 'Employee');
        $this->getJson('/api/v1/leave/balances?year=2026')->assertOk()
            ->assertJsonPath('data.0.available_days', '3.000')
            ->assertJsonMissingPath('data.0.leave_policy_id');
    }

    public function test_meeting_creation_enforces_scope_and_reports_conflicts_without_losing_responses(): void
    {
        $org = $this->organization();
        $manager = $this->employee($org, 'Manager');
        $hr = $this->employee($org, 'HR');
        $worker = $this->employee($org, 'Employee');
        $outsider = $this->employee($org, 'Employee');
        $this->teamMember($org['team']->id, $manager['employee']->id);
        $this->teamMember($org['team']->id, $worker['employee']->id);

        $startsAt = CarbonImmutable::now('Asia/Kolkata')->addDay()->setTime(10, 0);
        $payload = [
            'subject' => 'Synthetic team sync', 'description' => 'Synthetic agenda context',
            'agenda' => 'Review fictional milestones', 'starts_at' => $startsAt->format('Y-m-d\\TH:i:sP'),
            'ends_at' => $startsAt->addHour()->format('Y-m-d\\TH:i:sP'), 'timezone' => 'Asia/Kolkata',
            'meeting_type' => 'team', 'team_id' => $org['team']->id,
            'participants' => [['employee_id' => $worker['employee']->id, 'role' => 'required']],
        ];
        $this->authenticate($worker['user'], 'Employee');
        $this->postJson('/api/v1/meetings', $payload)->assertForbidden();

        $this->authenticate($manager['user'], 'Manager');
        $created = $this->postJson('/api/v1/meetings', $payload)->assertCreated()->json('data');
        $eventId = (int) $created['meeting']['id'];
        $this->assertSame([], $created['conflict_warnings']);
        $this->assertFalse($created['reminders']['configured']);
        $this->assertSame(2, DB::table('calendar_event_audiences')->where('calendar_event_id', $eventId)->count());

        $this->authenticate($worker['user'], 'Employee');
        $this->getJson('/api/v1/meetings?from='.$startsAt->toDateString().'&to='.$startsAt->toDateString().'&timezone=Asia%2FKolkata')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.subject', 'Synthetic team sync');
        $this->getJson('/api/v1/calendar?from='.$startsAt->toDateString().'&to='.$startsAt->toDateString()
            .'&timezone=Asia%2FKolkata&visibility=personal&sources%5B0%5D=meeting')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.source', 'meeting');
        $this->getJson('/api/v1/meetings/'.$eventId)->assertOk()->assertJsonPath('data.agenda', 'Review fictional milestones');

        $this->authenticate($outsider['user'], 'Employee');
        $this->getJson('/api/v1/meetings/'.$eventId)->assertNotFound();

        DB::table('meeting_participants')->where('meeting_id', $created['meeting']['meeting_id'])
            ->where('employee_id', $worker['employee']->id)->update(['response_status' => 'accepted']);
        $this->authenticate($manager['user'], 'Manager');
        $updated = $this->patchJson('/api/v1/meetings/'.$eventId, [...$payload,
            'subject' => 'Updated synthetic team sync', 'starts_at' => $startsAt->addHours(2)->format('Y-m-d\\TH:i:sP'),
            'ends_at' => $startsAt->addHours(3)->format('Y-m-d\\TH:i:sP'), ])->assertOk()->json('data');
        $this->assertSame('Updated synthetic team sync', $updated['meeting']['subject']);
        $this->assertSame('accepted', DB::table('meeting_participants')->where('meeting_id', $created['meeting']['meeting_id'])
            ->where('employee_id', $worker['employee']->id)->value('response_status'));

        $conflict = $this->postJson('/api/v1/meetings', [...$payload, 'subject' => 'Overlapping synthetic meeting',
            'starts_at' => $startsAt->addHours(2)->format('Y-m-d\\TH:i:sP'),
            'ends_at' => $startsAt->addHours(3)->format('Y-m-d\\TH:i:sP'), ])
            ->assertCreated()->json('data');
        $this->assertNotEmpty($conflict['conflict_warnings']);
        $this->postJson('/api/v1/meetings/'.$eventId.'/cancel', ['reason' => 'Synthetic cancellation reason.'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->authenticate($hr['user'], 'HR');
        $this->postJson('/api/v1/calendar/custom-events', [
            'title' => 'Synthetic private reminder', 'timezone' => 'Asia/Kolkata', 'all_day' => true,
            'starts_on' => $startsAt->toDateString(), 'ends_on' => $startsAt->toDateString(), 'is_private' => true,
            'audiences' => [['type' => 'employee', 'id' => $worker['employee']->id]],
        ])->assertCreated()->assertJsonPath('data.all_day', true);
        $this->authenticate($worker['user'], 'Employee');
        $this->getJson('/api/v1/calendar?from='.$startsAt->toDateString().'&to='.$startsAt->toDateString()
            .'&timezone=Asia%2FKolkata&visibility=personal&sources%5B0%5D=custom')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.all_day', true);
        $this->authenticate($outsider['user'], 'Employee');
        $this->getJson('/api/v1/calendar?from='.$startsAt->toDateString().'&to='.$startsAt->toDateString()
            .'&timezone=Asia%2FKolkata&visibility=personal&sources%5B0%5D=custom')
            ->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_two_database_connections_serialize_member_reassignment(): void
    {
        $org = $this->organization();
        $manager = $this->employee($org, 'Manager');
        $worker = $this->employee($org, 'Employee');
        $this->teamMember($org['team']->id, $manager['employee']->id);
        $this->teamMember($org['team']->id, $worker['employee']->id);
        $this->authenticate($manager['user'], 'Manager');
        $project = $this->project($manager['employee']->id);
        $payload = [
            'employee_id' => $worker['employee']->id,
            'team_id' => $org['team']->id,
            'project_role' => 'Developer',
            'effective_from_utc' => now('UTC')->format('Y-m-d\TH:i:sP'),
        ];
        $membershipId = $this->postJson('/api/v1/projects/'.$project['id'].'/members', $payload)
            ->assertCreated()->json('data.id');

        // Commit only this synthetic fixture so the second MySQL connection can see it.
        DB::commit();
        config(['database.connections.project_test_contender' => config('database.connections.project_test')]);
        DB::purge('project_test_contender');
        try {
            sleep(1); // Membership timestamps may be stored with second precision.
            DB::connection('project_test')->beginTransaction();
            DB::table('projects')->where('id', $project['id'])->lockForUpdate()->firstOrFail();
            DB::connection('project_test_contender')->statement('SET SESSION innodb_lock_wait_timeout = 1');
            DB::setDefaultConnection('project_test_contender');
            try {
                app(ProjectMembershipService::class)->assign($manager['user'], (int) $project['id'],
                    [...$payload, 'project_role' => 'Reviewer',
                        'effective_from_utc' => now('UTC')->format('Y-m-d\TH:i:sP')], (int) $membershipId);
                $this->fail('A competing reassignment must wait for the locked project.');
            } catch (QueryException $error) {
                $this->assertSame(1205, (int) ($error->errorInfo[1] ?? 0));
            } finally {
                DB::setDefaultConnection('project_test');
            }
            DB::connection('project_test')->commit();
            $new = app(ProjectMembershipService::class)->assign($manager['user'], (int) $project['id'],
                [...$payload, 'project_role' => 'Reviewer',
                    'effective_from_utc' => now('UTC')->format('Y-m-d\TH:i:sP')], (int) $membershipId);
            $this->assertSame('ended', DB::table('project_members')->where('id', $membershipId)->value('status'));
            $this->assertSame('active', $new['status']);
            $this->assertSame(1, DB::table('project_members')->where('project_id', $project['id'])
                ->where('status', 'active')->count());
        } finally {
            DB::setDefaultConnection('project_test');
            foreach (['project_test_contender', 'project_test'] as $connection) {
                if (DB::connection($connection)->transactionLevel() > 0) {
                    DB::connection($connection)->rollBack();
                }
            }
            DB::table('notifications')->where('notifiable_type', $manager['user']->getMorphClass())
                ->whereIn('notifiable_id', [$manager['user']->id, $worker['user']->id])->delete();
            DB::table('audit_logs')->where('actor_user_id', $manager['user']->id)->delete();
            DB::table('project_members')->where('project_id', $project['id'])->delete();
            DB::table('projects')->where('id', $project['id'])->delete();
            DB::table('team_members')->where('team_id', $org['team']->id)->delete();
            DB::table('model_has_roles')->where('model_type', $manager['user']->getMorphClass())
                ->whereIn('model_id', [$manager['user']->id, $worker['user']->id])->delete();
            DB::table('employees')->whereIn('id', [$manager['employee']->id, $worker['employee']->id])->delete();
            DB::table('users')->whereIn('id', [$manager['user']->id, $worker['user']->id])->delete();
            DB::table('teams')->where('id', $org['team']->id)->delete();
            DB::table('offices')->where('id', $org['office']->id)->delete();
            DB::table('designations')->where('id', $org['designation']->id)->delete();
            DB::table('departments')->where('id', $org['designation']->department_id)->delete();
            DB::beginTransaction(); // Match the existing test fixture's tearDown contract.
        }
    }

    public function test_kpi_drafts_require_approved_weights_and_owner_actuals(): void
    {
        $org = $this->organization();
        $hr = $this->employee($org, 'HR');
        $worker = $this->employee($org, 'Employee');
        $outsider = $this->employee($org, 'Employee');

        $this->authenticate($hr['user'], 'HR');
        $template = $this->postJson('/api/v1/performance/kpi-templates', [
            'code' => $this->code('KPI'), 'name' => 'Synthetic completed deliverables',
            'measurement_type' => 'numeric', 'default_target' => 10,
        ])->assertCreated()->assertJsonPath('data.status', 'inactive')->json('data');
        $this->postJson('/api/v1/performance/kpi-templates/'.$template['id'].'/activate', [
            'approval_reason' => 'Synthetic HR approval for this exact KPI version.',
        ])->assertOk()->assertJsonPath('data.status', 'active');

        $cyclePayload = [
            'code' => $this->code('CYCLE'), 'name' => 'Synthetic review cycle',
            'starts_on' => now()->startOfMonth()->toDateString(), 'ends_on' => now()->endOfMonth()->toDateString(),
        ];
        $this->postJson('/api/v1/performance/cycles', [
            ...$cyclePayload, 'score_component_weights' => ['kpi' => 60, 'manager_evaluation' => 30],
        ])->assertUnprocessable()->assertJsonValidationErrors('score_component_weights');
        $cycle = $this->postJson('/api/v1/performance/cycles', [
            ...$cyclePayload, 'score_component_weights' => ['kpi' => 70, 'manager_evaluation' => 30],
        ])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data');
        $this->postJson('/api/v1/performance/cycles/'.$cycle['id'].'/open', [
            'approval_reason' => 'Synthetic HR approval for this cycle weighting model.',
        ])->assertOk()->assertJsonPath('data.status', 'open');
        $record = $this->postJson('/api/v1/performance/kpis', [
            'employee_id' => $worker['employee']->id, 'performance_cycle_id' => $cycle['id'],
            'kpi_template_id' => $template['id'], 'target_value' => 10, 'weight_percent' => 100,
        ])->assertCreated()->json('data');
        $this->postJson('/api/v1/performance/kpis', [
            'employee_id' => $worker['employee']->id, 'performance_cycle_id' => $cycle['id'],
            'kpi_template_id' => $template['id'], 'target_value' => 10, 'weight_percent' => 100,
        ])->assertStatus(409);

        $this->authenticate($outsider['user'], 'Employee');
        $this->putJson('/api/v1/performance/kpis/'.$record['id'].'/actual', ['actual_value' => 8])->assertNotFound();
        $this->getJson('/api/v1/performance/cycles/'.$cycle['id'].'/kpis?employee_id='.$worker['employee']->id)->assertNotFound();
        $this->authenticate($worker['user'], 'Employee');
        $this->putJson('/api/v1/performance/kpis/'.$record['id'].'/actual', ['actual_value' => 8])
            ->assertOk()->assertJsonPath('data.actual_value', '8.0000');
        $this->postJson('/api/v1/performance/cycles/'.$cycle['id'].'/submit')->assertOk();
        $this->postJson('/api/v1/performance/cycles/'.$cycle['id'].'/submit')->assertStatus(409);
        $this->authenticate($hr['user'], 'HR');
        $this->postJson('/api/v1/performance/kpis/'.$record['id'].'/review', [
            'reviewer_comments' => 'Synthetic achievement evidence reviewed.',
        ])->assertOk()->assertJsonPath('data.status', 'reviewed');
        $this->assertNull(DB::table('employee_kpi_records')->where('id', $record['id'])->value('weighted_score'));
    }

    public function test_asset_assignment_preserves_transfer_history_and_rejects_duplicate_issue(): void
    {
        $org = $this->organization();
        $hr = $this->employee($org, 'HR');
        $first = $this->employee($org, 'Employee');
        $second = $this->employee($org, 'Employee');
        $this->authenticate($first['user'], 'Employee');
        $this->postJson('/api/v1/assets', [
            'asset_tag' => $this->code('ASSET'), 'asset_type' => 'laptop', 'name' => 'Synthetic device',
        ])->assertForbidden();

        $this->authenticate($hr['user'], 'HR');
        $asset = $this->postJson('/api/v1/assets', [
            'asset_tag' => $this->code('ASSET'), 'asset_type' => 'laptop', 'name' => 'Synthetic device',
        ])->assertCreated()->json('data');
        $assignment = $this->postJson('/api/v1/assets/'.$asset['id'].'/issue', [
            'employee_id' => $first['employee']->id, 'issued_on' => now()->toDateString(),
        ])->assertCreated()->assertJsonPath('data.status', 'issued')->json('data');
        $this->postJson('/api/v1/assets/'.$asset['id'].'/issue', [
            'employee_id' => $second['employee']->id, 'issued_on' => now()->toDateString(),
        ])->assertStatus(409);
        $transferred = $this->postJson('/api/v1/asset-assignments/'.$assignment['id'].'/transfer', [
            'employee_id' => $second['employee']->id, 'transferred_on' => now()->toDateString(),
        ])->assertCreated()->assertJsonPath('data.employee_id', $second['employee']->id)->json('data');
        $this->assertSame('returned', DB::table('asset_assignments')->where('id', $assignment['id'])->value('status'));
        $this->postJson('/api/v1/asset-assignments/'.$transferred['id'].'/return', [
            'returned_on' => now()->toDateString(), 'status' => 'cleared',
        ])->assertOk()->assertJsonPath('data.status', 'cleared');
        $this->assertSame('in_stock', DB::table('assets')->where('id', $asset['id'])->value('status'));
        $this->authenticate($first['user'], 'Employee');
        $this->getJson('/api/v1/assets?employee_id='.$second['employee']->id)->assertNotFound();
    }

    public function test_employee_exit_blocks_outstanding_assets_then_archives_and_revokes_access(): void
    {
        $org = $this->organization();
        $hr = $this->employee($org, 'HR');
        $worker = $this->employee($org, 'Employee');
        $token = $worker['user']->createToken('synthetic-exit-test');
        $this->authenticate($hr['user'], 'HR');
        $asset = $this->postJson('/api/v1/assets', [
            'asset_tag' => $this->code('ASSET'), 'asset_type' => 'laptop', 'name' => 'Synthetic exit asset',
        ])->assertCreated()->json('data');
        $assignment = $this->postJson('/api/v1/assets/'.$asset['id'].'/issue', [
            'employee_id' => $worker['employee']->id, 'issued_on' => now()->toDateString(),
        ])->assertCreated()->json('data');
        $exit = $this->postJson('/api/v1/employee-exits', [
            'employee_id' => $worker['employee']->id, 'exit_type' => 'resignation',
            'notice_given_on' => now()->toDateString(), 'last_working_day' => now()->toDateString(),
            'reason' => 'Synthetic employee resignation for test.',
        ])->assertCreated()->json('data');
        $this->postJson('/api/v1/employee-exits', [
            'employee_id' => $worker['employee']->id, 'exit_type' => 'resignation',
            'notice_given_on' => now()->toDateString(), 'last_working_day' => now()->toDateString(),
            'reason' => 'Synthetic employee resignation for test.',
        ])->assertStatus(409);

        $this->assertSame(1, (int) DB::selectOne("SELECT GET_LOCK('eev_workforce_employee_structure_v1', 10) acquired")->acquired);
        try {
            $this->postJson('/api/v1/employee-exits/'.$exit['id'].'/complete', [
                'confirmation_reason' => 'Synthetic HR review and asset clearance confirmation.',
            ])->assertStatus(409);
            $this->postJson('/api/v1/asset-assignments/'.$assignment['id'].'/return', [
                'returned_on' => now()->toDateString(), 'status' => 'cleared', 'employee_exit_record_id' => $exit['id'],
            ])->assertOk();
            $this->postJson('/api/v1/employee-exits/'.$exit['id'].'/complete', [
                'confirmation_reason' => 'Synthetic HR review and asset clearance confirmation.',
            ])->assertOk()->assertJsonPath('data.status', 'completed');
            $this->assertSame('archived', $worker['employee']->fresh()->status);
            $this->assertSame('disabled', $worker['user']->fresh()->account_status);
            $this->assertNull($token->accessToken->fresh());
        } finally {
            DB::selectOne("SELECT RELEASE_LOCK('eev_workforce_employee_structure_v1') released");
        }
    }

    public function test_employee_directory_is_scoped_to_hr_and_redacts_private_fields(): void
    {
        $org = $this->organization();
        $hr = $this->employee($org, 'HR');
        $worker = $this->employee($org, 'Employee');
        $suspended = $this->employee($org, 'Employee');
        $archived = $this->employee($org, 'Employee');
        $suspended['user']->forceFill(['account_status' => 'suspended'])->save();
        $archived['employee']->forceFill([
            'status' => 'archived', 'archived_at' => now('UTC'), 'employment_ended_at' => now('UTC'),
        ])->save();
        $this->authenticate($worker['user'], 'Employee');
        $this->getJson('/api/v1/employee-directory')->assertForbidden();

        $this->authenticate($hr['user'], 'HR');
        $response = $this->getJson('/api/v1/employee-directory?designation_id='.$org['designation']->id.'&search='.$worker['employee']->employee_number)
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $worker['employee']->id);
        $this->assertArrayNotHasKey('email', $response->json('data.0'));
        $this->assertArrayNotHasKey('salary', $response->json('data.0'));
        $this->assertArrayNotHasKey('mobile_number', $response->json('data.0'));

        $activeIds = array_map(static fn (array $row): int => (int) $row['id'], $this->getJson('/api/v1/employee-directory?status=active&per_page=100')
            ->assertOk()->json('data'));
        $archivedIds = array_map(static fn (array $row): int => (int) $row['id'], $this->getJson('/api/v1/employee-directory?status=archived&per_page=100')
            ->assertOk()->json('data'));
        $this->assertNotContains((int) $archived['employee']->id, $activeIds);
        $this->assertContains((int) $archived['employee']->id, $archivedIds);

        $eligibleManagers = $this->getJson('/api/v1/employee-directory?reporting_manager_eligible=1&per_page=100')
            ->assertOk()->json('data');
        $eligibleIds = array_map(static fn (array $row): int => (int) $row['id'], $eligibleManagers);
        $this->assertContains((int) $worker['employee']->id, $eligibleIds);
        $this->assertNotContains((int) $suspended['employee']->id, $eligibleIds);
        $this->getJson('/api/v1/employee-directory?reporting_manager_eligible=maybe')->assertUnprocessable();
    }

    public function test_directory_filters_use_latest_onboarding_and_document_versions(): void
    {
        $org = $this->organization();
        $hr = $this->employee($org, 'HR');
        $worker = $this->employee($org, 'Employee');
        $id = $worker['employee']->id;
        foreach ([1 => 'approved', 2 => 'draft'] as $version => $status) {
            DB::table('employee_onboarding_records')->insert([
                'employee_id' => $id, 'created_by_user_id' => $hr['user']->id,
                'submission_version' => $version, 'status' => $status,
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
        }
        $this->authenticate($hr['user'], 'HR');
        $search = '/api/v1/employee-directory?search='.$worker['employee']->employee_number;
        $this->getJson($search.'&onboarding_status=approved')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson($search.'&onboarding_status=draft')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($search.'&document_type=identity&document_verification_status=missing')
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($search.'&document_verification_status=verified')->assertUnprocessable();

        foreach (['verified', 'pending'] as $status) {
            DB::table('employee_documents')->insert([
                'employee_id' => $id, 'uploaded_by_user_id' => $worker['user']->id,
                'document_type' => 'identity', 'storage_disk' => 'private',
                'storage_key' => 'employees/'.$id.'/'.bin2hex(random_bytes(16)).'.pdf',
                'original_filename' => 'synthetic.pdf', 'mime_type' => 'application/pdf',
                'size_bytes' => 10, 'sha256' => str_repeat('a', 64),
                'verification_status' => $status, 'uploaded_at_utc' => now('UTC'),
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
        }
        $this->getJson($search.'&document_type=identity&document_verification_status=verified')
            ->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson($search.'&document_type=identity&document_verification_status=pending')
            ->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_notices_require_hr_permission_and_only_reach_the_selected_active_audience(): void
    {
        $org = $this->organization();
        $hr = $this->employee($org, 'HR');
        $worker = $this->employee($org, 'Employee');
        $outsider = $this->employee($org, 'Employee');
        $this->authenticate($worker['user'], 'Employee');
        $payload = ['title' => 'Synthetic notice', 'body' => 'Synthetic notice body for staff only.',
            'audience_type' => 'selected_employees', 'employee_ids' => [$worker['employee']->id]];
        $this->postJson('/api/v1/notices', $payload)->assertForbidden();

        $this->authenticate($hr['user'], 'HR');
        $this->postJson('/api/v1/notices', [...$payload, 'employee_ids' => [$worker['employee']->id, $worker['employee']->id]])
            ->assertUnprocessable();
        $notice = $this->postJson('/api/v1/notices', $payload)->assertCreated()
            ->assertJsonPath('data.status', 'draft')->json('data');
        $this->authenticate($worker['user'], 'Employee');
        $this->getJson('/api/v1/notices')->assertOk()->assertJsonPath('meta.total', 0);

        $this->authenticate($hr['user'], 'HR');
        $this->postJson('/api/v1/notices/'.$notice['id'].'/publish', [
            'expires_at_utc' => now('UTC')->subDay()->format('Y-m-d\TH:i:s\Z'),
        ])->assertUnprocessable();
        $this->postJson('/api/v1/notices/'.$notice['id'].'/publish')->assertOk()
            ->assertJsonPath('data.status', 'published');
        $this->postJson('/api/v1/notices/'.$notice['id'].'/publish')->assertStatus(409);
        $notification = DB::table('notifications')->where('notifiable_id', $worker['user']->id)
            ->where('reference_type', 'notice')->where('reference_id', $notice['id'])->where('channel', 'in_app')->first();
        $this->assertNotNull($notification);
        $notificationData = json_decode($notification->data, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Company notice available', $notificationData['title']);
        $this->assertStringNotContainsString('staff only', $notificationData['body']);
        $this->assertDatabaseMissing('notifications', [
            'notifiable_id' => $outsider['user']->id, 'reference_type' => 'notice',
            'reference_id' => $notice['id'], 'channel' => 'in_app',
        ]);
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $worker['user']->id)
            ->where('reference_type', 'notice')->where('reference_id', $notice['id'])->where('channel', 'in_app')->count());
        $this->authenticate($outsider['user'], 'Employee');
        $this->getJson('/api/v1/notices')->assertOk()->assertJsonPath('meta.total', 0);
        $this->postJson('/api/v1/notices/'.$notice['id'].'/read')->assertNotFound();

        $this->authenticate($worker['user'], 'Employee');
        $this->getJson('/api/v1/notices')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $notice['id']);
        $this->postJson('/api/v1/notices/'.$notice['id'].'/read')->assertNoContent();
        $this->postJson('/api/v1/notices/'.$notice['id'].'/read')->assertNoContent();
        $this->assertSame(1, DB::table('notice_recipients')->where('notice_id', $notice['id'])->count());
        $this->assertNotNull(DB::table('notice_recipients')->where('notice_id', $notice['id'])->value('read_at_utc'));

        $this->authenticate($hr['user'], 'HR');
        $this->postJson('/api/v1/notices/'.$notice['id'].'/withdraw')->assertOk()
            ->assertJsonPath('data.status', 'withdrawn');
        $this->authenticate($worker['user'], 'Employee');
        $this->getJson('/api/v1/notices')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_team_notice_uses_current_membership_and_future_notice_stays_hidden(): void
    {
        $org = $this->organization();
        $hr = $this->employee($org, 'HR');
        $worker = $this->employee($org, 'Employee');
        $outsider = $this->employee($org, 'Employee');
        $this->teamMember($org['team']->id, $worker['employee']->id);
        $this->authenticate($hr['user'], 'HR');
        $payload = ['title' => 'Synthetic team notice', 'body' => 'Synthetic notice for an assigned team only.',
            'audience_type' => 'team', 'team_id' => $org['team']->id];
        $notice = $this->postJson('/api/v1/notices', $payload)->assertCreated()->json('data');
        $publishAt = now('UTC')->addHour();
        $this->postJson('/api/v1/notices/'.$notice['id'].'/publish', [
            'publish_at_utc' => $publishAt->format('Y-m-d\TH:i:s\Z'),
        ])->assertOk()->assertJsonPath('data.status', 'scheduled');
        $this->assertDatabaseMissing('notifications', [
            'notifiable_id' => $worker['user']->id, 'reference_type' => 'notice',
            'reference_id' => $notice['id'], 'channel' => 'in_app',
        ]);
        $this->authenticate($worker['user'], 'Employee');
        $this->getJson('/api/v1/notices')->assertOk()->assertJsonPath('meta.total', 0);
        $this->travelTo($publishAt->addMinute());
        $this->artisan('notices:dispatch')->assertExitCode(0);
        $this->assertDatabaseHas('notices', ['id' => $notice['id'], 'status' => 'published']);
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $worker['user']->id, 'reference_type' => 'notice',
            'reference_id' => $notice['id'], 'channel' => 'in_app',
        ]);
        $this->assertDatabaseMissing('notifications', [
            'notifiable_id' => $outsider['user']->id, 'reference_type' => 'notice',
            'reference_id' => $notice['id'], 'channel' => 'in_app',
        ]);
        $this->artisan('notices:dispatch')->assertExitCode(0);
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $worker['user']->id)
            ->where('reference_type', 'notice')->where('reference_id', $notice['id'])->where('channel', 'in_app')->count());
        $this->authenticate($hr['user'], 'HR');
        $immediate = $this->postJson('/api/v1/notices', $payload)->assertCreated()->json('data');
        $this->postJson('/api/v1/notices/'.$immediate['id'].'/publish')->assertOk();
        $this->authenticate($worker['user'], 'Employee');
        $this->getJson('/api/v1/notices')->assertOk()->assertJsonPath('meta.total', 2);
        $this->authenticate($outsider['user'], 'Employee');
        $this->getJson('/api/v1/notices')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_withdrawn_notice_suppresses_queued_email_without_sending(): void
    {
        $org = $this->organization();
        $hr = $this->employee($org, 'HR');
        $worker = $this->employee($org, 'Employee');
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'test.invalid',
            'mail.mailers.smtp.username' => 'synthetic', 'mail.mailers.smtp.password' => 'synthetic',
            'mail.from.address' => 'test@example.invalid']);
        Mail::fake();
        DB::table('notification_rules')->insert([
            'code' => 'NOTICE-EMAIL-'.strtoupper($this->code('RULE')), 'version' => 1,
            'event_key' => 'notice.published', 'channels' => json_encode(['in_app', 'email']),
            'recipient_rules' => json_encode(['eligible_notice_audience']), 'status' => 'active', 'enabled' => true,
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->authenticate($hr['user'], 'HR');
        $notice = $this->postJson('/api/v1/notices', [
            'title' => 'Synthetic confidential audience notice', 'body' => 'Synthetic body not copied into email payload.',
            'audience_type' => 'selected_employees', 'employee_ids' => [$worker['employee']->id],
        ])->assertCreated()->json('data');
        $this->postJson('/api/v1/notices/'.$notice['id'].'/publish')->assertOk();
        $emailId = DB::table('notifications')->where('notifiable_id', $worker['user']->id)
            ->where('reference_type', 'notice')->where('reference_id', $notice['id'])
            ->where('channel', 'email')->value('id');
        $this->assertNotNull($emailId);
        $this->postJson('/api/v1/notices/'.$notice['id'].'/withdraw')->assertOk();

        (new DeliverNotificationEmail((string) $emailId))->handle(app(NotificationPublisher::class));

        $this->assertSame('suppressed', DB::table('notifications')->where('id', $emailId)->value('delivery_status'));
        Mail::assertNothingSent();
    }

    public function test_hr_holiday_configuration_is_permission_scoped_audited_and_keeps_history(): void
    {
        $org = $this->organization();
        $hr = $this->employee($org, 'HR');
        $worker = $this->employee($org, 'Employee');
        $payload = ['office_id' => $org['office']->id, 'name' => 'Synthetic company holiday',
            'holiday_date' => '2027-01-26', 'holiday_type' => 'company'];

        $this->authenticate($worker['user'], 'Employee');
        $this->postJson('/api/v1/hr/holidays', $payload)->assertForbidden();
        $this->authenticate($hr['user'], 'HR');
        $holiday = $this->postJson('/api/v1/hr/holidays', $payload)->assertCreated()
            ->assertJsonPath('data.status', 'active')->json('data');
        $this->postJson('/api/v1/hr/holidays', $payload)->assertStatus(409);
        $this->patchJson('/api/v1/hr/holidays/'.$holiday['id'], [
            'name' => 'Updated synthetic company holiday', 'holiday_date' => '2027-01-27',
        ])->assertOk()->assertJsonPath('data.name', 'Updated synthetic company holiday');
        $this->assertSame(2, DB::table('audit_logs')->where('entity_type', 'holiday')
            ->where('entity_id', $holiday['id'])->count());
        $this->postJson('/api/v1/hr/holidays/'.$holiday['id'].'/cancel', [
            'reason' => 'Synthetic holiday change approved by human review.',
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->getJson('/api/v1/hr/holidays?from=2027-01-01&to=2027-12-31&office_id='.$org['office']->id)
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.status', 'cancelled');
        $this->assertSame(3, DB::table('audit_logs')->where('entity_type', 'holiday')
            ->where('entity_id', $holiday['id'])->count());
    }

    public function test_salary_requires_second_approver_and_incentive_uses_hr_then_admin(): void
    {
        $org = $this->organization();
        $hr = $this->employee($org, 'HR');
        $admin = $this->employee($org, 'Admin');
        $manager = $this->employee($org, 'Manager');
        $worker = $this->employee($org, 'Employee');
        $this->teamMember($org['team']->id, $manager['employee']->id);
        $this->teamMember($org['team']->id, $worker['employee']->id);
        $componentId = DB::table('salary_components')->insertGetId([
            'code' => $this->code('BASIC'), 'name' => 'Synthetic basic pay '.bin2hex(random_bytes(4)),
            'component_type' => 'earning', 'status' => 'active', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);

        $this->authenticate($hr['user'], 'HR');
        $draft = $this->postJson('/api/v1/salary/records', [
            'employee_id' => $worker['employee']->id, 'effective_from' => now()->toDateString(),
            'pay_frequency' => 'monthly', 'gross_amount' => '50000.00', 'currency' => 'INR',
            'components' => [['salary_component_id' => $componentId, 'amount' => '50000.00']],
        ])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data');
        $this->postJson('/api/v1/salary/records/'.$draft['id'].'/activate', [
            'approval_reason' => 'Synthetic independently reviewed salary approval.',
        ])->assertForbidden();
        $this->authenticate($admin['user'], 'Admin');
        $this->postJson('/api/v1/salary/records/'.$draft['id'].'/activate', [
            'approval_reason' => 'Synthetic independently reviewed salary approval.',
        ])->assertOk()->assertJsonPath('data.status', 'active');
        $this->authenticate($manager['user'], 'Manager');
        $this->getJson('/api/v1/salary/history?employee_id='.$worker['employee']->id)->assertNotFound();
        $incentive = $this->postJson('/api/v1/incentives', [
            'employee_id' => $worker['employee']->id, 'requested_amount' => '1500.00', 'currency' => 'INR',
            'achievement' => 'Synthetic delivery milestone',
            'justification' => 'Synthetic milestone completed and reviewed by project team.',
        ])->assertCreated()->assertJsonPath('data.status', 'submitted')->json('data');
        $this->postJson('/api/v1/incentives', [
            'employee_id' => $worker['employee']->id, 'requested_amount' => '1500.00', 'currency' => 'INR',
            'achievement' => 'Synthetic delivery milestone',
            'justification' => 'Synthetic milestone completed and reviewed by project team.',
        ])->assertStatus(409);
        $this->authenticate($hr['user'], 'HR');
        $this->postJson('/api/v1/approvals/incentive/'.$incentive['id'].'/decision', [
            'decision' => 'approved', 'reason' => 'Synthetic HR review completed.',
        ])->assertOk()->assertJsonPath('data.status', 'pending_authorized_approval');
        $this->postJson('/api/v1/approvals/incentive/'.$incentive['id'].'/decision', [
            'decision' => 'approved', 'reason' => 'Synthetic HR approval repeated.',
        ])->assertNotFound();
        $this->authenticate($admin['user'], 'Admin');
        $this->postJson('/api/v1/approvals/incentive/'.$incentive['id'].'/decision', [
            'decision' => 'approved', 'reason' => 'Synthetic Admin authorization completed.',
        ])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame(2, DB::table('approval_records')->where('request_type', 'incentive_request')
            ->where('request_id', $incentive['id'])->count());
    }

    public function test_task_time_tracking_serializes_employee_starts_and_preserves_scoped_idempotent_history(): void
    {
        $org = $this->organization();
        $manager = $this->employee($org, 'Manager');
        $worker = $this->employee($org, 'Employee');
        $outsider = $this->employee($org, 'Employee');
        foreach ([$manager, $worker, $outsider] as $person) {
            $this->teamMember($org['team']->id, $person['employee']->id);
        }

        $this->authenticate($manager['user'], 'Manager');
        $project = $this->project((int) $manager['employee']->id);
        $this->postJson('/api/v1/projects/'.$project['id'].'/members', [
            'employee_id' => $worker['employee']->id,
            'team_id' => $org['team']->id,
            'project_role' => 'Developer',
            'effective_from_utc' => now('UTC')->addSeconds(5)->format('Y-m-d\TH:i:sP'),
        ])->assertCreated();
        sleep(6);
        $this->postJson('/api/v1/projects/'.$project['id'].'/status', ['status' => 'active'])->assertOk();
        $task = $this->postJson('/api/v1/projects/'.$project['id'].'/tasks', [
            'title' => 'Task timer integration fixture',
            'assigned_employee_id' => $worker['employee']->id,
            'assigned_team_id' => $org['team']->id,
        ])->assertCreated()->json('data');
        $assignmentId = (int) DB::table('project_task_assignments')
            ->where('project_task_id', $task['id'])->where('employee_id', $worker['employee']->id)
            ->where('status', 'active')->value('id');

        $this->authenticate($worker['user'], 'Employee');
        $accessSessionId = $this->createTaskTimerAccessSession((int) $worker['employee']->id, true);
        $attendance = $this->createTaskTimerAttendance((int) $worker['employee']->id, (int) $worker['employee']->office_id);
        $workerBrowserSessionId = app('session')->driver()->getId();
        $outsiderAttendance = $this->createTaskTimerAttendance((int) $outsider['employee']->id, (int) $outsider['employee']->office_id);
        $client = ['source' => 'browser', 'system_access_session_id' => $accessSessionId, 'desktop_device_id' => null];
        $firstEvent = (string) Str::uuid();
        $started = false;
        try {
            // Commit only these synthetic fixtures so the independent MySQL connection can contend on the employee lock.
            DB::commit();
            $started = true;
            config(['database.connections.project_test_contender' => config('database.connections.project_test')]);
            DB::purge('project_test_contender');

            DB::connection('project_test')->beginTransaction();
            DB::connection('project_test')->table('employees')->where('id', $worker['employee']->id)
                ->lockForUpdate()->firstOrFail();
            DB::connection('project_test_contender')->statement('SET SESSION innodb_lock_wait_timeout = 1');
            DB::setDefaultConnection('project_test_contender');
            try {
                app(EmployeeTaskTimeTrackingService::class)->start(
                    $worker['user'], (int) $project['id'], (int) $task['id'], $firstEvent, $client,
                );
                $this->fail('A simultaneous task start must wait for the employee serialization lock.');
            } catch (QueryException $error) {
                $this->assertSame(1205, (int) ($error->errorInfo[1] ?? 0));
            } finally {
                DB::setDefaultConnection('project_test');
            }
            DB::connection('project_test')->commit();

            $tracking = app(EmployeeTaskTimeTrackingService::class);
            $first = $tracking->start($worker['user'], (int) $project['id'], (int) $task['id'], $firstEvent, $client);
            $startReplay = $tracking->start($worker['user'], (int) $project['id'], (int) $task['id'], $firstEvent, $client);
            $this->assertSame($first->id, $startReplay->id);
            $this->assertSame(1, DB::table('employee_task_time_intervals')
                ->where('employee_id', $worker['employee']->id)->whereNull('ended_at_utc')->count());
            try {
                $tracking->start($worker['user'], (int) $project['id'], (int) $task['id'], (string) Str::uuid(), $client);
                $this->fail('A second active timer must be rejected.');
            } catch (ConflictHttpException) {
                $this->assertSame(1, DB::table('employee_task_time_intervals')
                    ->where('employee_id', $worker['employee']->id)->whereNull('ended_at_utc')->count());
            }

            $sessionVerifier = new class extends \App\Services\Employees\SystemAccessSessionService
            {
                public ?string $observedSessionId = null;
                public ?string $observedSessionCookie = null;
                public ?int $matchedSessionId = null;

                public function activeSessionIdForEmployee(int $employeeId, \Illuminate\Http\Request $request): ?int
                {
                    $this->observedSessionId = $request->session()->getId();
                    $this->observedSessionCookie = $request->cookie(config('session.cookie'));
                    $this->matchedSessionId = parent::activeSessionIdForEmployee($employeeId, $request);

                    return $this->matchedSessionId;
                }
            };
            $this->app->instance(\App\Services\Employees\SystemAccessSessionService::class, $sessionVerifier);
            $pauseEvent = (string) Str::uuid();
            $this->withCookie(config('session.cookie'), $workerBrowserSessionId)->withCredentials();
            $pauseResponse = $this->postJson('/api/v1/attendance/me/task-time/pause-on-tab-close', ['event_id' => $pauseEvent], ['Origin' => 'http://localhost']);
            $this->assertSame(200, $pauseResponse->status(), $pauseResponse->getContent()
                .' request-session='.$sessionVerifier->observedSessionId
                .' request-cookie='.$sessionVerifier->observedSessionCookie
                .' expected-session='.$workerBrowserSessionId
                .' matched-access-session='.$sessionVerifier->matchedSessionId);
            $this->assertSame($workerBrowserSessionId, $sessionVerifier->observedSessionId);
            $paused = $pauseResponse->json('data');
            $this->assertSame('paused', $paused['end_reason']);
            $pauseReplay = $tracking->pauseCurrent($worker['user'], $pauseEvent, $client);
            $this->assertSame($paused['id'], $pauseReplay?->id);
            $this->assertNull($tracking->current($worker['user']));
            $resumed = $tracking->resume($worker['user'], (int) $project['id'], (int) $task['id'], (string) Str::uuid(), $client);
            $stopEvent = (string) Str::uuid();
            usleep(100000);
            $stopped = $tracking->stop($worker['user'], (int) $project['id'], (int) $task['id'], $stopEvent, $client);
            $stopReplay = $tracking->stop($worker['user'], (int) $project['id'], (int) $task['id'], $stopEvent, $client);
            $this->assertSame($stopped->id, $stopReplay->id);
            $this->assertSame('paused', DB::table('employee_task_time_intervals')->where('id', $first->id)->value('end_reason'));
            $this->assertSame('stopped', DB::table('employee_task_time_intervals')->where('id', $resumed->id)->value('end_reason'));
            $this->assertNotNull(DB::table('employee_task_time_intervals')->where('id', $resumed->id)->value('ended_at_utc'));
            $this->assertNull($tracking->current($worker['user']));
            $this->postJson('/api/v1/projects/'.$project['id'].'/tasks/'.$task['id'].'/task-time/start',
                ['event_id' => (string) Str::uuid(), 'employee_id' => $worker['employee']->id], ['Origin' => 'http://localhost'])
                ->assertUnprocessable()->assertJsonValidationErrors('employee_id');

            $this->authenticate($outsider['user'], 'Employee');
            $outsiderAccessSessionId = $this->createTaskTimerAccessSession((int) $outsider['employee']->id, true);
            $currentTimer = $this->getJson('/api/v1/attendance/me/task-time/current', ['Origin' => 'http://localhost']);
            $this->assertSame(401, $currentTimer->status(), $currentTimer->getContent());
            try {
                app(EmployeeTaskTimeTrackingService::class)->start(
                    $outsider['user'], (int) $project['id'], (int) $task['id'], (string) Str::uuid(),
                    ['source' => 'browser', 'system_access_session_id' => $outsiderAccessSessionId, 'desktop_device_id' => null],
                );
                $this->fail('An unrelated employee must not start the task timer.');
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }

            // A valid attendance context for another employee cannot be paired with the worker's task assignment.
            $invalidStart = CarbonImmutable::now('UTC');
            $invalidEnd = $invalidStart->addSecond();
            $this->assertThrows(fn () => DB::table('employee_task_time_intervals')->insert([
                'employee_id' => $outsider['employee']->id,
                'project_id' => $project['id'],
                'project_task_id' => $task['id'],
                'project_task_assignment_id' => $assignmentId,
                'attendance_day_id' => $outsiderAttendance['day_id'],
                'attendance_session_id' => $outsiderAttendance['session_id'],
                'official_duty_request_id' => null,
                'system_access_session_id' => $outsiderAccessSessionId,
                'desktop_device_id' => null,
                'started_by_user_id' => $outsider['user']->id,
                'ended_by_user_id' => $outsider['user']->id,
                'source' => 'browser',
                'started_at_utc' => $invalidStart->format('Y-m-d H:i:s.u'),
                'ended_at_utc' => $invalidEnd->format('Y-m-d H:i:s.u'),
                'end_reason' => 'stopped',
                'started_event_id' => (string) Str::uuid(),
                'started_event_hash' => hash('sha256', 'invalid cross-employee assignment'),
                'ended_event_id' => (string) Str::uuid(),
                'ended_event_hash' => hash('sha256', 'invalid cross-employee close'),
                'created_at' => $invalidStart->format('Y-m-d H:i:s.u'),
                'updated_at' => $invalidStart->format('Y-m-d H:i:s.u'),
            ]), QueryException::class);
        } finally {
            DB::setDefaultConnection('project_test');
            foreach (['project_test_contender', 'project_test'] as $connection) {
                if (DB::connection($connection)->transactionLevel() > 0) {
                    DB::connection($connection)->rollBack();
                }
            }

            if ($started) {
                DB::connection('project_test')->beginTransaction();
                DB::connection('project_test')->table('employee_task_time_intervals')
                    ->where('employee_id', $worker['employee']->id)->delete();
                DB::connection('project_test')->table('attendance_sessions')
                    ->whereIn('employee_id', [$worker['employee']->id, $outsider['employee']->id])->delete();
                DB::connection('project_test')->table('attendance_days')
                    ->whereIn('employee_id', [$worker['employee']->id, $outsider['employee']->id])->delete();
                DB::connection('project_test')->table('system_access_sessions')
                    ->whereIn('employee_id', [$worker['employee']->id, $outsider['employee']->id])->delete();
                DB::connection('project_test')->table('project_task_status_history')
                    ->where('project_task_id', $task['id'])->delete();
                DB::connection('project_test')->table('project_task_assignments')
                    ->where('project_task_id', $task['id'])->delete();
                DB::connection('project_test')->table('project_tasks')->where('project_id', $project['id'])->delete();
                DB::connection('project_test')->table('notifications')->whereIn('notifiable_id', [
                    $manager['user']->id, $worker['user']->id, $outsider['user']->id,
                ])->delete();
                DB::connection('project_test')->table('audit_logs')->where('actor_user_id', $manager['user']->id)->delete();
                DB::connection('project_test')->table('project_members')->where('project_id', $project['id'])->delete();
                DB::connection('project_test')->table('projects')->where('id', $project['id'])->delete();
                DB::connection('project_test')->table('team_members')->where('team_id', $org['team']->id)->delete();
                DB::connection('project_test')->table('model_has_roles')->where('model_type', $manager['user']->getMorphClass())
                    ->whereIn('model_id', [$manager['user']->id, $worker['user']->id, $outsider['user']->id])->delete();
                DB::connection('project_test')->table('employees')
                    ->whereIn('id', [$manager['employee']->id, $worker['employee']->id, $outsider['employee']->id])->delete();
                DB::connection('project_test')->table('users')
                    ->whereIn('id', [$manager['user']->id, $worker['user']->id, $outsider['user']->id])->delete();
                DB::connection('project_test')->table('teams')->where('id', $org['team']->id)->delete();
                DB::connection('project_test')->table('offices')->where('id', $org['office']->id)->delete();
                DB::connection('project_test')->table('designations')->where('id', $org['designation']->id)->delete();
                DB::connection('project_test')->table('departments')->where('id', $org['designation']->department_id)->delete();
                DB::connection('project_test')->commit();
                DB::connection('project_test')->beginTransaction();
            }

            DB::purge('project_test_contender');
        }
    }

    private function organization(): array
    {
        $suffix = strtoupper(bin2hex(random_bytes(5)));
        $department = Department::query()->create(['code' => 'DEP-'.$suffix, 'name' => 'Test department '.$suffix]);
        $designation = Designation::query()->create(['department_id' => $department->id,
            'code' => 'DSG-'.$suffix, 'name' => 'Test designation']);
        $office = Office::query()->create(['code' => 'OFF-'.$suffix, 'name' => 'Test office']);
        $team = Team::query()->create(['department_id' => $department->id, 'office_id' => $office->id,
            'code' => 'TEM-'.$suffix, 'name' => 'Test team']);

        return compact('designation', 'office', 'team');
    }

    private function employee(array $org, string $role): array
    {
        $user = User::query()->create(['name' => 'Test '.$role, 'email' => strtolower($role).'-'.bin2hex(random_bytes(6)).'@example.test',
            'password' => bin2hex(random_bytes(24))]);
        $user->forceFill(['account_status' => 'active', 'email_verified_at' => now('UTC'),
            'must_change_password' => false, 'password_changed_at' => now('UTC')])->save();
        $user->assignRole(Role::findByName($role, 'web'));
        $employee = Employee::query()->create(['user_id' => $user->id, 'designation_id' => $org['designation']->id,
            'office_id' => $org['office']->id, 'employee_number' => $this->code('EMP'),
            'employment_started_at' => now()->subYear()->toDateString()]);

        return compact('user', 'employee');
    }

    private function teamMember(int $teamId, int $employeeId): void
    {
        DB::table('team_members')->insert(['team_id' => $teamId, 'employee_id' => $employeeId,
            'membership_type' => 'primary', 'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDay(),
            'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
    }

    private function createTaskTimerAccessSession(int $employeeId, bool $currentSession = false): int
    {
        $session = app('session')->driver();
        $session->setId(Str::random(40));
        $session->start();
        $fingerprint = $currentSession ? hash('sha256', $session->getId()) : hash('sha256', Str::random(48));
        if ($currentSession) {
            $session->save();
            $this->withCookie(config('session.cookie'), $session->getId())->withCredentials();
        }
        $now = CarbonImmutable::now('UTC');

        return DB::table('system_access_sessions')->insertGetId([
            'employee_id' => $employeeId,
            'session_fingerprint' => $fingerprint,
            'logged_in_at_utc' => $now->subMinute()->format('Y-m-d H:i:s.u'),
            'status' => 'active',
            'created_at' => $now->format('Y-m-d H:i:s.u'),
            'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ]);
    }

    /** @return array{day_id:int,session_id:int} */
    private function createTaskTimerAttendance(int $employeeId, int $officeId): array
    {
        $now = CarbonImmutable::now('UTC');
        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $employeeId,
            'shift_id' => null,
            'office_id' => $officeId,
            'work_date' => $now->setTimezone('Asia/Kolkata')->toDateString(),
            'work_timezone' => 'Asia/Kolkata',
            'status' => 'open',
            'created_at' => $now->format('Y-m-d H:i:s.u'),
            'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ]);
        $sessionId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId,
            'employee_id' => $employeeId,
            'session_number' => 1,
            'check_in_at_utc' => $now->subHour()->format('Y-m-d H:i:s.u'),
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $officeId,
            'status' => 'active',
            'created_at' => $now->format('Y-m-d H:i:s.u'),
            'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ]);

        return ['day_id' => $dayId, 'session_id' => $sessionId];
    }

    private function project(int $managerId): array
    {
        return $this->postJson('/api/v1/projects', [
            'project_code' => $this->code('PRJ'), 'name' => 'Synthetic project',
            'client_or_partner' => 'Example client', 'description' => 'Test work',
            'project_manager_employee_id' => $managerId,
            'starts_on' => now()->subDay()->toDateString(), 'ends_on' => now()->addMonth()->toDateString(),
        ])->assertCreated()->json('data');
    }

    private function authenticate(User $user, string $role): void
    {
        Auth::forgetGuards();
        app('session')->driver()->forget([
            'auth.wfh_exempt', 'auth.field_duty_id', 'auth.field_duty_pending',
            'auth.initial_organization_setup_user_id', 'auth.mfa_verified',
        ]);
        $authenticatedUser = $user->fresh()->withAccessToken(new TransientToken);
        $this->selectWorkspaceForTest($authenticatedUser, $role);
        $this->actingAs($authenticatedUser, 'web');
    }

    private function code(string $prefix): string
    {
        return $prefix.'-'.strtoupper(bin2hex(random_bytes(6)));
    }
}
