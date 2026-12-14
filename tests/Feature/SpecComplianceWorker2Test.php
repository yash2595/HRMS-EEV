<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\User;
use App\Services\Employees\CompensationManagementService;
use App\Services\Employees\EmployeeArchiveService;
use App\Services\Employees\EmployeeDocumentService;
use App\Services\Employees\EmployeeExitService;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\EmployeeStructureLock;
use App\Services\Employees\ExitStatusLabel;
use App\Services\Employees\OnboardingOrientationService;
use App\Services\Employees\OnboardingPolicyService;
use App\Services\Employees\OrganizationAudit;
use App\Services\Employees\PerformanceManagementService;
use App\Services\Employees\PolicySettings;
use App\Services\Employees\SalaryDocumentService;
use App\Services\Employees\WorkflowEventNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\TransientToken;
use Mockery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\IdleExceptionFixtures;
use Tests\TestCase;

/**
 * Spec-compliance worker 2 (2026-12-14): notification event wiring,
 * warning/appraisal/promotion letters, own approved incentives, asset
 * supporting documents, company/incentive/probation config, location
 * notice capture, PRD exit labels. Minimal in-memory SQLite schema.
 */
class SpecComplianceWorker2Test extends TestCase
{
    use IdleExceptionFixtures;

    /** @var array<string, array{user: User, employee_id: int, role: string}> */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.business_timezone' => 'Asia/Kolkata', 'employee-documents.skip_scanner' => true]);
        $this->createMinimalSchema();
        $this->createWorker2Schema();
        $this->seedRolesAndPeople();
        $this->seedNotificationRules();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // 1+2. Letters / plans + notifications
    // ------------------------------------------------------------------

    public function test_letter_records_issue_acknowledge_transition_and_notify(): void
    {
        $this->authenticateAs('hr');
        $ids = [];
        foreach (['warning_letter', 'appraisal_letter', 'promotion_letter', 'dap'] as $planType) {
            $response = $this->postJson('/api/v1/performance/records', [
                'employee_id' => $this->employeeId('emp'),
                'plan_type' => $planType,
                'issued_on' => CarbonImmutable::now('Asia/Kolkata')->toDateString(),
                'description' => 'Issued after review discussion with the employee.',
            ])->assertCreated()->assertJsonPath('data.plan_type', $planType);
            $ids[$planType] = (int) $response->json('data.id');
        }
        // Employee notified once per issued record (in-app + email attempt).
        $this->assertSame(4, $this->notificationCount('emp', 'performance.plan_issued'));
        $this->assertSame(4, DB::table('notifications')->where('notifiable_id', $this->userId('emp'))
            ->where('channel', 'email')->where('data', 'like', '%performance.plan_issued%')->count());

        // Acknowledge notifies the issuer.
        $this->authenticateAs('emp');
        $this->postJson('/api/v1/performance/records/'.$ids['warning_letter'].'/acknowledge')
            ->assertOk()->assertJsonPath('data.status', 'acknowledged');
        $this->assertSame(1, $this->notificationCount('hr', 'performance.plan_acknowledged'));

        // Transition (update) notifies the employee.
        $this->authenticateAs('hr');
        $this->postJson('/api/v1/performance/records/'.$ids['warning_letter'].'/transition', [
            'status' => 'closed', 'closure_remarks' => 'Warning period completed satisfactorily.',
        ])->assertOk()->assertJsonPath('data.status', 'closed');
        $this->assertSame(1, $this->notificationCount('emp', 'performance.plan_updated'));

        // Invalid plan type is rejected.
        $this->postJson('/api/v1/performance/records', [
            'employee_id' => $this->employeeId('emp'), 'plan_type' => 'memo',
            'issued_on' => CarbonImmutable::now('Asia/Kolkata')->toDateString(),
            'description' => 'Issued after review discussion with the employee.',
        ])->assertUnprocessable();
    }

    public function test_notifier_dedupes_on_occurrence_and_attempts_email(): void
    {
        $notifier = app(WorkflowEventNotifier::class);
        $args = [$this->employeeId('emp'), 'performance.plan_issued', 'performance', 'employee_action_plan', 99,
            'DAP issued', 'Body', 'plan-issued-99'];
        $this->assertTrue($notifier->notifyEmployee(...$args));
        $this->assertFalse($notifier->notifyEmployee(...$args));
        $this->assertSame(1, $this->notificationCount('emp', 'performance.plan_issued'));
        $this->assertSame(1, DB::table('notifications')->where('channel', 'email')
            ->where('data', 'like', '%performance.plan_issued%')->count());
    }

    public function test_notification_rule_seed_migration_is_idempotent_and_preserves_admin_rules(): void
    {
        // Admin already configured one event: seeding must not clobber it.
        DB::table('notification_rules')->where('event_key', 'incentive.decided')->delete();
        DB::table('notification_rules')->insert([
            'code' => 'ADMIN_INCENTIVE_DECIDED', 'version' => 3, 'event_key' => 'incentive.decided',
            'channels' => json_encode(['in_app']), 'recipient_rules' => json_encode(['employee']),
            'conditions' => json_encode(['after_minutes' => 60, 'repeat_minutes' => 1440]),
            'delay_minutes' => 0, 'enabled' => false, 'status' => 'active',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        DB::table('notification_rules')->where('event_key', 'salary.slip_uploaded')->delete();

        $migration = require database_path('migrations/2026_12_14_231500_spec_compliance_worker2.php');
        $migration->up();
        $migration->up();

        $seeded = DB::table('notification_rules')->where('event_key', 'salary.slip_uploaded')->get();
        $this->assertCount(1, $seeded);
        $this->assertTrue((bool) $seeded[0]->enabled);
        $this->assertSame(['in_app', 'email'], json_decode($seeded[0]->channels, true));
        $admin = DB::table('notification_rules')->where('event_key', 'incentive.decided')->get();
        $this->assertCount(1, $admin);
        $this->assertSame(3, (int) $admin[0]->version);
        $this->assertFalse((bool) $admin[0]->enabled);
        foreach (array_keys(WorkflowEventNotifier::EVENTS) as $event) {
            $this->assertTrue(DB::table('notification_rules')->where('event_key', $event)->exists(), $event);
        }
    }

    // ------------------------------------------------------------------
    // 1. Remaining notification families
    // ------------------------------------------------------------------

    public function test_policy_acceptance_notifies_hr(): void
    {
        $pdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF";
        $sha = hash('sha256', $pdf);
        $policyId = DB::table('policy_documents')->insertGetId([
            'policy_type' => 'code_of_conduct', 'version' => 'v1', 'title' => 'Code of Conduct',
            'media_type' => 'pdf', 'storage_disk' => 'database', 'storage_key' => 'db',
            'size_bytes' => strlen($pdf), 'sha256' => $sha, 'mandatory' => true, 'status' => 'published',
            'effective_from_utc' => now('UTC')->subDay(), 'retired_at_utc' => null,
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        DB::table('policy_media_chunks')->insert([
            'policy_document_id' => $policyId, 'chunk_index' => 0, 'payload_base64' => base64_encode($pdf),
        ]);
        DB::table('employee_onboarding_records')->where('employee_id', $this->employeeId('emp'))
            ->update(['status' => 'in_progress', 'submission_version' => 1]);

        $this->actAs('emp');
        $request = Request::create('/api/v1/onboarding/policies/'.$policyId.'/accept', 'POST');
        $session = new Store('test', new ArraySessionHandler(120));
        $session->start();
        $session->put('onboarding.policy_read.'.$this->employeeId('emp').'.'.$policyId.'.'.$sha, ['read_completed' => true]);
        $request->setLaravelSession($session);

        $result = app(OnboardingPolicyService::class)->accept(
            $this->people['emp']['user'], $policyId, ['scroll_acknowledged' => true], $request);
        $this->assertTrue($result['accepted']);
        $this->assertSame(1, $this->notificationCount('hr', 'onboarding.policy_accepted'));
        $this->assertSame(0, $this->notificationCount('emp', 'onboarding.policy_accepted'));
    }

    public function test_orientation_completion_override_notifies_employee(): void
    {
        DB::table('onboarding_orientation_configs')->insert([
            'title' => 'Orientation', 'version' => 'orient-test-1', 'provider' => 'youtube',
            'youtube_video_id' => 'abcdefghijk', 'duration_seconds' => 600, 'max_playback_rate' => 1.0,
            'status' => 'published', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->actAs('hr');
        $result = app(OnboardingOrientationService::class)->grantOverride(
            $this->people['hr']['user'], $this->employeeId('emp'),
            ['reason' => 'Accessibility accommodation approved by HR.']);
        $this->assertTrue($result['is_override']);
        $this->assertSame(1, $this->notificationCount('emp', 'onboarding.orientation_completed'));
    }

    public function test_incentive_decision_notifies_and_own_approved_list_is_self_scoped(): void
    {
        $incentiveId = $this->seedIncentive($this->employeeId('emp'), $this->userId('tl'), 'submitted');
        $pendingId = $this->seedIncentive($this->employeeId('emp'), $this->userId('tl'), 'submitted', 'Pending one');
        $this->seedIncentive($this->employeeId('emp2'), $this->userId('tl'), 'approved', 'Other employee approved');

        $service = app(CompensationManagementService::class);
        // Stage 1 (HR review): requester notified, employee not yet.
        $this->actAs('hr');
        $service->decideIncentive($this->people['hr']['user'], $incentiveId, 'approved', 'Verified achievement.');
        $this->assertSame(1, $this->notificationCount('tl', 'incentive.decided'));
        $this->assertSame(0, $this->notificationCount('emp', 'incentive.decided'));
        // Stage 2 (authorized approval): employee + requester notified.
        $this->actAs('admin');
        $service->decideIncentive($this->people['admin']['user'], $incentiveId, 'approved', 'Approved for payout.');
        $this->assertSame(1, $this->notificationCount('emp', 'incentive.decided'));
        $this->assertSame(2, $this->notificationCount('tl', 'incentive.decided'));

        // Own approved list: only own approved, never pending or others'.
        $this->authenticateAs('emp');
        $response = $this->getJson('/api/v1/incentives/mine')->assertOk();
        $this->assertSame([$incentiveId], array_column($response->json('data'), 'id'));
        $this->assertNotContains($pendingId, array_column($response->json('data'), 'id'));
        $this->authenticateAs('emp2');
        $this->getJson('/api/v1/incentives/mine')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_salary_slip_upload_notifies_employee(): void
    {
        $documents = Mockery::mock(EmployeeDocumentService::class);
        $documents->shouldReceive('upload')->once()->andReturnUsing(
            function (...$args) {
                // Mockery may reorder named arguments; pick by type/position.
                $actor = $args[0];
                $employee = $args[1];
                $onStored = collect($args)->first(fn ($arg) => $arg instanceof \Closure);
                $document = new EmployeeDocument;
                $document->forceFill([
                    'id' => 5, 'storage_disk' => 'database', 'storage_key' => 'employees/1/slip.pdf',
                    'original_filename' => 'document.pdf', 'mime_type' => 'application/pdf',
                    'size_bytes' => 1234, 'sha256' => str_repeat('a', 64), 'uploaded_at_utc' => now('UTC'),
                ]);
                $onStored($document, $employee, $actor);

                return $document;
            });
        $service = new SalaryDocumentService(
            app(EmployeeScopedAuthorization::class), $documents, app(OrganizationAudit::class));
        $this->actAs('hr');
        $file = UploadedFile::fake()->create('slip.pdf', 10, 'application/pdf');
        $slip = $service->uploadSlip($this->people['hr']['user'], $this->employeeId('emp'), 2026, 11, $file);
        $this->assertSame(11, (int) $slip['period_month']);
        $this->assertSame(1, $this->notificationCount('emp', 'salary.slip_uploaded'));
    }

    public function test_exit_initiated_and_completed_notify_hr_and_reporting_manager(): void
    {
        $this->reportsTo('emp', 'tl');
        $this->actAs('hr');
        $exit = app(EmployeeExitService::class)->start($this->people['hr']['user'], [
            'employee_id' => $this->employeeId('emp'), 'exit_type' => 'resignation',
            'notice_given_on' => CarbonImmutable::now('UTC')->subDays(30)->toDateString(),
            'last_working_day' => CarbonImmutable::now('UTC')->subDay()->toDateString(),
            'reason' => 'Resigned for personal reasons, handover planned.',
        ]);
        $this->assertSame('Notice', $exit['exit_status_label']);
        $this->assertSame(1, $this->notificationCount('emp', 'employee.exit_initiated'));
        $this->assertSame(1, $this->notificationCount('tl', 'employee.exit_initiated'));

        // Completion: structure lock is MySQL-only and archive closes many
        // subsystems, so both are stubbed; the exit service wiring is real.
        $lock = new class extends EmployeeStructureLock
        {
            public function run(\Closure $operation): mixed
            {
                return DB::transaction($operation);
            }
        };
        $archive = Mockery::mock(EmployeeArchiveService::class);
        $archive->shouldReceive('archive')->once()->andReturnUsing(function (int $employeeId) {
            DB::table('employees')->where('id', $employeeId)->update([
                'status' => 'archived', 'archived_at' => now('UTC'),
                'employment_ended_at' => CarbonImmutable::now('UTC')->subDay()->toDateString(),
            ]);

            return Employee::query()->findOrFail($employeeId);
        });
        $service = new EmployeeExitService(
            app(EmployeeScopedAuthorization::class), $lock, $archive, app(OrganizationAudit::class));
        $this->actAs('hr');
        $completed = $service->complete($this->people['hr']['user'], (int) $exit['id'],
            'Clearance verified with asset and task handover complete.');
        $this->assertSame('completed', $completed['status']);
        $this->assertSame('Resigned', $completed['exit_status_label']);
        $this->assertSame(1, $this->notificationCount('tl', 'employee.exit_completed'));
    }

    public function test_kpi_submitted_notifies_reviewer_and_review_notifies_employee(): void
    {
        $this->reportsTo('emp', 'tl');
        $this->seedTeam($this->employeeId('emp'), $this->employeeId('tl'), $this->userId('admin'));
        $cycleId = DB::table('performance_cycles')->insertGetId([
            'code' => 'C1', 'name' => 'Cycle 1', 'status' => 'open',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $templateId = DB::table('kpi_templates')->insertGetId([
            'code' => 'K1', 'name' => 'Delivery', 'measurement_type' => 'percentage', 'status' => 'active',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $recordId = DB::table('employee_kpi_records')->insertGetId([
            'employee_id' => $this->employeeId('emp'), 'performance_cycle_id' => $cycleId,
            'kpi_template_id' => $templateId, 'target_value' => 100, 'actual_value' => 90,
            'weight_percent' => 100, 'status' => 'draft',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);

        $service = app(PerformanceManagementService::class);
        $this->actAs('emp');
        $service->submitCycleKpis($this->people['emp']['user'], $cycleId);
        $this->assertSame(1, $this->notificationCount('tl', 'performance.kpi_submitted'));

        $this->actAs('tl');
        $service->reviewKpi($this->people['tl']['user'], $recordId, 'Good delivery this cycle.');
        $this->assertSame(1, $this->notificationCount('emp', 'performance.kpi_reviewed'));
    }

    public function test_task_deadline_reminder_is_lazy_on_inbox_load_and_deduped(): void
    {
        $today = CarbonImmutable::now('Asia/Kolkata')->toDateString();
        DB::table('work_tasks')->insert([
            'title' => 'Due today task', 'assigner_employee_id' => $this->employeeId('tl'),
            'assignee_employee_id' => $this->employeeId('emp'), 'due_date' => $today,
            'original_due_date' => $today, 'priority' => 'high', 'status' => 'not_started',
            'progress_percent' => 0, 'can_decline' => false,
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->authenticateAs('emp');
        $this->getJson('/api/v1/notifications')->assertOk();
        $this->assertSame(1, $this->notificationCount('emp', 'work_task.due_reminder'));
        $this->getJson('/api/v1/notifications')->assertOk();
        $this->assertSame(1, $this->notificationCount('emp', 'work_task.due_reminder'));
    }

    // ------------------------------------------------------------------
    // 4. Asset supporting documents
    // ------------------------------------------------------------------

    public function test_asset_documents_upload_download_and_permission_scope(): void
    {
        $assetId = DB::table('assets')->insertGetId([
            'created_by_user_id' => $this->userId('hr'), 'asset_tag' => 'LAP-001', 'asset_type' => 'laptop',
            'name' => 'Test laptop', 'status' => 'assigned',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        DB::table('asset_assignments')->insert([
            'asset_id' => $assetId, 'employee_id' => $this->employeeId('emp'),
            'issued_by_user_id' => $this->userId('hr'),
            'issued_on' => CarbonImmutable::now('UTC')->toDateString(), 'status' => 'issued',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $pdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF";
        $path = tempnam(sys_get_temp_dir(), 'asset-doc-').'.pdf';
        file_put_contents($path, $pdf);
        $file = new UploadedFile($path, 'invoice.pdf', 'application/pdf', null, true);

        $this->authenticateAs('hr');
        $documentId = (int) $this->postJson('/api/v1/assets/'.$assetId.'/documents', [
            'title' => 'Purchase invoice', 'document_kind' => 'invoice', 'file' => $file,
        ])->assertCreated()->json('data.id');

        // Assigned employee can list + download; another employee cannot.
        $this->authenticateAs('emp');
        $this->getJson('/api/v1/assets/'.$assetId.'/documents')->assertOk()->assertJsonCount(1, 'data');
        $download = $this->get('/api/v1/assets/'.$assetId.'/documents/'.$documentId.'/download');
        $download->assertOk();
        $this->assertSame($pdf, $download->getContent());

        $this->authenticateAs('emp2');
        $this->getJson('/api/v1/assets/'.$assetId.'/documents')->assertNotFound();
        $this->get('/api/v1/assets/'.$assetId.'/documents/'.$documentId.'/download')->assertNotFound();

        // Employee cannot upload.
        $this->authenticateAs('emp');
        $path2 = tempnam(sys_get_temp_dir(), 'asset-doc-').'.pdf';
        file_put_contents($path2, $pdf);
        $this->postJson('/api/v1/assets/'.$assetId.'/documents', [
            'title' => 'Sneaky upload', 'file' => new UploadedFile($path2, 'invoice.pdf', 'application/pdf', null, true),
        ])->assertForbidden();
        @unlink($path);
        @unlink($path2);
    }

    // ------------------------------------------------------------------
    // 5+6. Config + location notice
    // ------------------------------------------------------------------

    public function test_company_profile_and_incentive_rule_config_admin_only(): void
    {
        $this->authenticateAs('hr');
        $this->getJson('/api/v1/admin/company-profiles')->assertForbidden();
        $this->postJson('/api/v1/admin/incentive-rules', [])->assertForbidden();

        $this->authenticateAs('admin');
        $profileId = (int) $this->postJson('/api/v1/admin/company-profiles', [
            'code' => 'EEV', 'legal_name' => 'Employment Express Verband LLP',
            'display_name' => 'EEV', 'support_email' => 'support@example.test',
        ])->assertCreated()->assertJsonPath('data.business_timezone', 'Asia/Kolkata')->json('data.id');
        $this->patchJson('/api/v1/admin/company-profiles/'.$profileId, ['display_name' => 'EEV Workforce'])
            ->assertOk()->assertJsonPath('data.display_name', 'EEV Workforce');
        $this->getJson('/api/v1/admin/company-profiles')->assertOk()->assertJsonCount(1, 'data');

        $ruleV1 = (int) $this->postJson('/api/v1/admin/incentive-rules', [
            'code' => 'STD', 'name' => 'Standard incentive', 'effective_from' => '2026-01-01',
            'eligibility_and_calculation_rules' => ['eligibility' => 'HR approved'],
            'status' => 'active',
        ])->assertCreated()->assertJsonPath('data.version', 1)->json('data.id');
        $ruleV2 = (int) $this->postJson('/api/v1/admin/incentive-rules', [
            'code' => 'STD', 'name' => 'Standard incentive v2', 'effective_from' => '2026-06-01',
            'eligibility_and_calculation_rules' => ['eligibility' => 'HR approved v2'],
            'status' => 'draft',
        ])->assertCreated()->assertJsonPath('data.version', 2)->json('data.id');
        $this->patchJson('/api/v1/admin/incentive-rules/'.$ruleV2, ['status' => 'active'])
            ->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertSame('retired', DB::table('incentive_rules')->where('id', $ruleV1)->value('status'));
    }

    public function test_probation_default_preserves_90_days_and_admin_can_change_it(): void
    {
        $settings = app(PolicySettings::class);
        $this->assertSame(90, $settings->employmentProbationPeriodDays());
        $this->assertStringContainsString('pending HR review', $settings->locationNoticeText());

        $this->authenticateAs('admin');
        $this->patchJson('/api/v1/admin/company-config/policy', [
            'probation_period_days' => 180, 'reason' => 'Director approved six month probation.',
        ])->assertOk()->assertJsonPath('data.probation_period_days', 180);
        $this->assertSame(180, app(PolicySettings::class)->employmentProbationPeriodDays());
    }

    public function test_location_notice_acceptance_record_versioning_and_non_blocking(): void
    {
        $this->authenticateAs('emp');
        $first = $this->getJson('/api/v1/me/location-notice')->assertOk()
            ->assertJsonPath('data.accepted', false)
            ->assertJsonPath('data.reminder_required', true)
            ->assertJsonPath('data.blocks_clock_in', false)
            ->json('data');
        $this->postJson('/api/v1/me/location-notice/accept', ['acknowledged' => true, 'source' => 'clock_in'])
            ->assertOk()->assertJsonPath('data.accepted', true)
            ->assertJsonPath('data.notice_version', $first['notice_version']);
        // Idempotent second accept.
        $this->postJson('/api/v1/me/location-notice/accept', ['acknowledged' => true])
            ->assertOk()->assertJsonPath('data.already_accepted', true);
        $this->assertSame(1, DB::table('location_notice_acceptances')
            ->where('employee_id', $this->employeeId('emp'))->count());
        $this->getJson('/api/v1/me/location-notice')->assertOk()
            ->assertJsonPath('data.accepted', true)
            ->assertJsonPath('data.reminder_required', false);

        // Admin edits the text: version changes and the employee is reminded again.
        $this->authenticateAs('admin');
        $this->patchJson('/api/v1/admin/company-config/policy', [
            'location_notice_text' => 'Updated location notice approved by HR for attendance verification at login and clock-in.',
            'reason' => 'HR reviewed and approved the location notice wording.',
        ])->assertOk();
        $this->authenticateAs('emp');
        $second = $this->getJson('/api/v1/me/location-notice')->assertOk()
            ->assertJsonPath('data.accepted', false)
            ->assertJsonPath('data.blocks_clock_in', false)
            ->json('data');
        $this->assertNotSame($first['notice_version'], $second['notice_version']);
    }

    // ------------------------------------------------------------------
    // 7. Exit labels
    // ------------------------------------------------------------------

    public function test_exit_status_label_derivation(): void
    {
        $this->assertSame('Notice', ExitStatusLabel::derive('active', null, 'resignation', 'notice_period'));
        $this->assertSame('Notice', ExitStatusLabel::derive('active', null, 'termination', 'pending_clearance'));
        $this->assertSame('Resigned', ExitStatusLabel::derive('archived', '2026-12-01', 'resignation', 'completed'));
        $this->assertSame('Terminated', ExitStatusLabel::derive('archived', '2026-12-01', 'termination', 'completed'));
        $this->assertSame('Relieved', ExitStatusLabel::derive('archived', '2026-12-01', 'retirement', 'completed'));
        $this->assertSame('Relieved', ExitStatusLabel::derive('archived', '2026-12-01', 'contract_end', 'completed'));
        $this->assertSame('Inactive', ExitStatusLabel::derive('archived', '2026-12-01', null, null));
        $this->assertSame('Inactive', ExitStatusLabel::derive('inactive', null, null, null));
        $this->assertSame('Active', ExitStatusLabel::derive('active', null, null, null));
    }

    public function test_directory_exposes_exit_status_label(): void
    {
        $deptId = DB::table('departments')->insertGetId(['code' => 'OPS', 'name' => 'Operations']);
        $designationId = DB::table('designations')->insertGetId([
            'department_id' => $deptId, 'code' => 'EXEC', 'name' => 'Executive',
        ]);
        DB::table('employees')->where('id', $this->employeeId('emp'))
            ->update(['designation_id' => $designationId]);
        DB::table('employee_exit_records')->insert([
            'employee_id' => $this->employeeId('emp'), 'initiated_by_user_id' => $this->userId('hr'),
            'exit_type' => 'resignation', 'status' => 'notice_period',
            'notice_given_on' => CarbonImmutable::now('UTC')->toDateString(),
            'last_working_day' => CarbonImmutable::now('UTC')->addDays(30)->toDateString(),
            'asset_clearance_status' => 'pending', 'reason' => 'Resigned.',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->authenticateAs('hr');
        $rows = $this->getJson('/api/v1/employee-directory?per_page=100')->assertOk()->json('data');
        $emp = collect($rows)->firstWhere('id', $this->employeeId('emp'));
        $this->assertSame('Notice', $emp['exit_status_label']);
        $this->assertSame('resignation', $emp['exit_type']);
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function seedIncentive(int $employeeId, int $requestedBy, string $status, string $achievement = 'Automation shipped'): int
    {
        $id = DB::table('incentive_requests')->insertGetId([
            'employee_id' => $employeeId, 'project_id' => null, 'requested_by_user_id' => $requestedBy,
            'requested_amount' => 5000, 'currency' => 'INR', 'achievement' => $achievement,
            'justification' => 'Delivered measurable automation saving team hours.',
            'status' => $status, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        if ($status === 'submitted') {
            DB::table('approval_records')->insert([
                'request_type' => 'incentive_request', 'request_id' => $id, 'step_number' => 1,
                'requested_by_user_id' => $requestedBy, 'decision' => 'pending',
                'requested_at_utc' => now('UTC'), 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
        }

        return $id;
    }

    private function reportsTo(string $employee, string $manager): void
    {
        DB::table('reporting_relationships')->insert([
            'employee_id' => $this->employeeId($employee),
            'reports_to_employee_id' => $this->employeeId($manager),
            'relationship_type' => 'primary', 'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDays(30), 'effective_to' => null,
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }

    private function seedNotificationRules(): void
    {
        foreach (WorkflowEventNotifier::EVENTS as $event => $recipients) {
            DB::table('notification_rules')->insert([
                'code' => 'SPEC_'.strtoupper(str_replace('.', '_', $event)), 'version' => 1,
                'event_key' => $event, 'channels' => json_encode(['in_app', 'email']),
                'recipient_rules' => json_encode($recipients),
                'conditions' => json_encode(['after_minutes' => 60, 'repeat_minutes' => 1440]),
                'delay_minutes' => 0, 'enabled' => true, 'status' => 'active',
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
        }
    }

    private function seedRolesAndPeople(): void
    {
        $own = ['salary.records.view.own', 'assets.view.own', 'performance.records.view.own',
            'performance.records.acknowledge-own', 'performance.view.own', 'performance.kpi.update-own',
            'employees.profile.view-own', 'employees.profile.manage-own'];
        $rolePermissions = [
            'Admin' => [...$own, 'system.configuration.manage', 'performance.records.manage.all',
                'performance.review.all', 'assets.manage', 'assets.view.all', 'salary.records.view.all',
                'employees.documents.salary.manage', 'employees.documents.upload.all', 'employee-exits.manage',
                'incentives.approve', 'incentives.review', 'employees.onboarding.review',
                'employees.directory.view', 'employees.provision'],
            'HR' => [...$own, 'performance.records.manage.all', 'performance.review.all', 'assets.manage',
                'assets.view.all', 'salary.records.view.all', 'employees.documents.salary.manage',
                'employees.documents.upload.all', 'employee-exits.manage', 'incentives.review',
                'employees.onboarding.review', 'employees.directory.view', 'employees.provision'],
            'Manager' => [...$own, 'performance.review.team', 'incentives.request.team', 'employees.reporting.view'],
            'Team Leader' => [...$own, 'performance.review.team', 'performance.records.manage.team',
                'incentives.request.team', 'employees.reporting.view'],
            'Employee' => $own,
        ];
        foreach ($rolePermissions as $roleName => $permissions) {
            foreach ($permissions as $permission) {
                Permission::findOrCreate($permission, 'web');
            }
            Role::findOrCreate($roleName, 'web')->syncPermissions($permissions);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->person('admin', 'Admin');
        $this->person('hr', 'HR');
        $this->person('tl', 'Team Leader');
        $this->person('emp', 'Employee');
        $this->person('emp2', 'Employee');
    }

    private function person(string $key, string $role): void
    {
        $user = User::factory()->create([
            'name' => ucfirst($key), 'email' => $key.'@example.test',
            'account_status' => 'active', 'must_change_password' => false,
            'email_verified_at' => now(),
        ]);
        $user->assignRole(Role::findByName($role, 'web'));
        $employeeId = (int) DB::table('employees')->insertGetId([
            'user_id' => $user->id, 'employee_number' => 'EEV-'.strtoupper($key),
            'status' => 'active', 'designation_id' => null,
            'employment_started_at' => CarbonImmutable::now('UTC')->subYear()->toDateString(),
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        DB::table('employee_onboarding_records')->insert([
            'employee_id' => $employeeId, 'status' => 'approved', 'submission_version' => 1,
        ]);
        $this->people[$key] = ['user' => $user, 'employee_id' => $employeeId, 'role' => $role];
    }

    /** Service-level actor: workspace request attributes only. */
    private function actAs(string $key): void
    {
        $person = $this->people[$key];
        $role = Role::findByName($person['role'], 'web');
        $request = app('request');
        $request->attributes->set('workspace.user_id', (int) $person['user']->id);
        $request->attributes->set('workspace.role_id', (int) $role->id);
        $request->attributes->set('workspace.role_name', $person['role']);
        $request->attributes->set('workspace.invalidated', false);
        foreach (array_keys($request->attributes->all()) as $attribute) {
            if (str_starts_with((string) $attribute, 'workspace.assigned.')
                || str_starts_with((string) $attribute, 'workspace.locked_assigned.')) {
                $request->attributes->remove((string) $attribute);
            }
        }
    }

    private function authenticateAs(string $key): void
    {
        Auth::forgetGuards();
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
        return (int) $this->people[$key]['user']->id;
    }

    private function notificationCount(string $recipientKey, string $eventKey): int
    {
        return DB::table('notifications')
            ->where('notifiable_id', $this->userId($recipientKey))
            ->where('channel', 'in_app')
            ->where('data', 'like', '%"event_key":"'.$eventKey.'"%')
            ->count();
    }

    private function createWorker2Schema(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('temporary_password_expires_at')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('password_changed_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
        });
        Schema::table('employees', function (Blueprint $table): void {
            $table->date('employment_started_at')->nullable();
            $table->date('pre_onboarding_date')->nullable();
            $table->string('employment_type')->nullable();
        });
        Schema::table('employee_onboarding_records', function (Blueprint $table): void {
            $table->integer('submission_version')->default(1);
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
            $table->uuid('id')->primary();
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
            $table->timestamp('delivered_at_utc')->nullable();
            $table->timestamp('next_attempt_at_utc')->nullable();
            $table->string('last_error_code')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
        Schema::create('notification_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->integer('version');
            $table->string('event_key');
            $table->text('channels');
            $table->text('recipient_rules');
            $table->text('conditions')->nullable();
            $table->integer('delay_minutes')->default(0);
            $table->boolean('enabled')->default(false);
            $table->string('status')->default('draft');
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();
            $table->unique(['code', 'version']);
        });
        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('event_key');
            $table->string('channel');
            $table->boolean('enabled')->default(true);
            $table->string('timezone')->nullable();
            $table->time('quiet_hours_start')->nullable();
            $table->time('quiet_hours_end')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_action_plans', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('issued_by_user_id');
            $table->unsignedBigInteger('supporting_document_id')->nullable();
            $table->string('plan_type');
            $table->date('issued_on');
            $table->text('description');
            $table->timestamp('acknowledged_at_utc')->nullable();
            $table->date('review_on')->nullable();
            $table->string('status')->default('issued');
            $table->text('closure_remarks')->nullable();
            $table->timestamp('closed_at_utc')->nullable();
            $table->boolean('released_to_employee')->default(true);
            $table->timestamps();
        });
        Schema::create('employee_documents', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('document_type')->nullable();
            $table->string('verification_status')->default('pending');
            $table->string('storage_disk')->nullable();
            $table->string('storage_key')->nullable();
            $table->string('original_filename')->nullable();
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('sha256')->nullable();
            $table->timestamp('uploaded_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('incentive_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('requested_by_user_id');
            $table->unsignedBigInteger('supporting_document_id')->nullable();
            $table->decimal('requested_amount', 14, 2);
            $table->string('currency', 3);
            $table->string('achievement');
            $table->text('justification');
            $table->text('performance_metrics')->nullable();
            $table->string('status')->default('submitted');
            $table->unsignedBigInteger('reviewed_by_user_id')->nullable();
            $table->unsignedBigInteger('approved_by_user_id')->nullable();
            $table->timestamp('reviewed_at_utc')->nullable();
            $table->timestamp('decided_at_utc')->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('approval_records', function (Blueprint $table): void {
            $table->id();
            $table->string('request_type');
            $table->unsignedBigInteger('request_id');
            $table->integer('step_number')->default(1);
            $table->unsignedBigInteger('requested_by_user_id');
            $table->unsignedBigInteger('assigned_to_user_id')->nullable();
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->string('decision')->default('pending');
            $table->text('reason')->nullable();
            $table->timestamp('requested_at_utc');
            $table->timestamp('decided_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('approval_record_history', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('approval_record_id');
            $table->integer('event_number');
            $table->unsignedBigInteger('acted_by_user_id')->nullable();
            $table->string('event_type');
            $table->string('from_decision')->nullable();
            $table->string('to_decision');
            $table->text('reason')->nullable();
            $table->timestamp('occurred_at_utc');
            $table->timestamps();
        });
        Schema::create('employee_salary_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('salary_slips', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('employee_salary_record_id')->nullable();
            $table->unsignedBigInteger('uploaded_by_user_id');
            $table->integer('period_year');
            $table->integer('period_month');
            $table->string('storage_disk');
            $table->string('storage_key');
            $table->string('original_filename');
            $table->string('mime_type');
            $table->unsignedBigInteger('size_bytes');
            $table->string('sha256');
            $table->string('status')->default('available');
            $table->timestamp('uploaded_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('assets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->unsignedBigInteger('created_by_user_id');
            $table->string('asset_tag')->unique();
            $table->string('asset_type');
            $table->string('name');
            $table->string('manufacturer')->nullable();
            $table->string('model')->nullable();
            $table->string('serial_number')->nullable();
            $table->date('purchased_on')->nullable();
            $table->string('status')->default('in_stock');
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('asset_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('employee_exit_record_id')->nullable();
            $table->unsignedBigInteger('issued_by_user_id');
            $table->date('issued_on');
            $table->string('condition_at_issue')->nullable();
            $table->date('returned_on')->nullable();
            $table->string('condition_at_return')->nullable();
            $table->string('status')->default('issued');
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('asset_documents', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->unsignedBigInteger('uploaded_by_user_id');
            $table->string('title');
            $table->string('document_kind')->default('supporting');
            $table->string('original_filename');
            $table->string('mime_type');
            $table->unsignedBigInteger('size_bytes');
            $table->string('sha256');
            $table->string('status')->default('available');
            $table->timestamp('uploaded_at_utc');
            $table->timestamps();
        });
        Schema::create('asset_document_media_chunks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('asset_document_id');
            $table->integer('chunk_index');
            $table->longText('payload_base64');
            $table->unique(['asset_document_id', 'chunk_index']);
        });
        Schema::create('employee_exit_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('initiated_by_user_id');
            $table->unsignedBigInteger('completed_by_user_id')->nullable();
            $table->string('exit_type');
            $table->string('status')->default('draft');
            $table->date('notice_given_on')->nullable();
            $table->date('last_working_day')->nullable();
            $table->string('asset_clearance_status')->default('pending');
            $table->text('reason')->nullable();
            $table->timestamp('completed_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('project_tasks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('assigned_employee_id')->nullable();
            $table->string('status')->default('not_started');
            $table->timestamps();
        });
        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity');
        });
        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->string('tokenable_type');
            $table->unsignedBigInteger('tokenable_id');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('company_profiles', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('legal_name');
            $table->string('display_name')->nullable();
            $table->string('registration_number')->nullable();
            $table->string('support_email')->nullable();
            $table->string('support_phone')->nullable();
            $table->string('address')->nullable();
            $table->string('business_timezone')->default('Asia/Kolkata');
            $table->string('default_currency', 3)->default('INR');
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('incentive_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->integer('version');
            $table->string('name');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->text('eligibility_and_calculation_rules');
            $table->string('status')->default('draft');
            $table->unsignedBigInteger('approved_by_user_id')->nullable();
            $table->timestamps();
            $table->unique(['code', 'version']);
        });
        Schema::create('location_notice_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('user_id');
            $table->string('notice_version');
            $table->string('notice_text_sha256');
            $table->timestamp('accepted_at_utc');
            $table->text('evidence')->nullable();
            $table->timestamps();
            $table->unique(['employee_id', 'notice_version']);
        });
        Schema::create('policy_documents', function (Blueprint $table): void {
            $table->id();
            $table->string('policy_type');
            $table->string('version');
            $table->string('title')->nullable();
            $table->string('media_type')->default('pdf');
            $table->string('storage_disk')->nullable();
            $table->string('storage_key')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('sha256')->nullable();
            $table->boolean('mandatory')->default(true);
            $table->string('status')->default('published');
            $table->timestamp('effective_from_utc')->nullable();
            $table->timestamp('retired_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('policy_media_chunks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('policy_document_id');
            $table->integer('chunk_index');
            $table->longText('payload_base64');
        });
        Schema::create('employee_policy_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('policy_document_id');
            $table->timestamp('scrolled_to_end_at_utc')->nullable();
            $table->timestamp('accepted_at_utc');
            $table->text('evidence')->nullable();
            $table->timestamps();
        });
        Schema::create('onboarding_orientation_configs', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('version');
            $table->string('provider');
            $table->string('storage_disk')->nullable();
            $table->string('storage_key')->nullable();
            $table->string('sha256')->nullable();
            $table->string('youtube_video_id')->nullable();
            $table->integer('duration_seconds');
            $table->decimal('max_playback_rate', 4, 2)->default(1);
            $table->string('status')->default('published');
            $table->unsignedBigInteger('uploaded_by_user_id')->nullable();
            $table->timestamp('published_at_utc')->nullable();
            $table->timestamp('retired_at_utc')->nullable();
            $table->text('captions_json')->nullable();
            $table->timestamps();
        });
        Schema::create('orientation_completion_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('content_version');
            $table->timestamp('completed_at_utc');
            $table->decimal('coverage_pct', 6, 2)->default(0);
            $table->integer('total_wall_seconds')->default(0);
            $table->decimal('max_rate_used', 4, 2)->default(1);
            $table->integer('sessions_count')->default(0);
            $table->string('evidence_hash');
            $table->boolean('is_override')->default(false);
            $table->unsignedBigInteger('override_by_user_id')->nullable();
            $table->text('override_reason')->nullable();
            $table->boolean('accessibility_accommodation')->default(false);
            $table->timestamp('acknowledged_at_utc')->nullable();
            $table->unsignedBigInteger('acknowledged_by_user_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('orientation_watched_segments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('content_version');
            $table->text('segments_json')->nullable();
            $table->integer('last_position_seconds')->default(0);
            $table->integer('verified_up_to_seconds')->default(0);
            $table->integer('total_wall_seconds')->default(0);
            $table->integer('muted_seconds')->default(0);
            $table->integer('hidden_seconds')->default(0);
            $table->decimal('max_rate_used', 4, 2)->default(1);
            $table->integer('sessions_count')->default(0);
            $table->integer('last_seq')->default(0);
            $table->text('flags_json')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_orientation_video_progress', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('content_version')->nullable();
            $table->integer('duration_seconds')->nullable();
            $table->string('tracking_state')->nullable();
            $table->string('playback_session_id')->nullable();
            $table->string('last_event_id')->nullable();
            $table->integer('last_event_sequence')->default(0);
            $table->integer('last_position_seconds')->default(0);
            $table->integer('watched_seconds')->default(0);
            $table->timestamp('last_watched_at_utc')->nullable();
            $table->timestamp('completed_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('performance_cycles', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->string('status')->default('draft');
            $table->timestamps();
        });
        Schema::create('kpi_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->string('measurement_type');
            $table->string('unit')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('employee_kpi_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('performance_cycle_id');
            $table->unsignedBigInteger('kpi_template_id');
            $table->decimal('target_value', 14, 3)->nullable();
            $table->decimal('actual_value', 14, 3)->nullable();
            $table->decimal('achievement_score', 8, 3)->nullable();
            $table->decimal('weight_percent', 8, 3);
            $table->decimal('weighted_score', 8, 3)->nullable();
            $table->unsignedBigInteger('reviewer_employee_id')->nullable();
            $table->text('reviewer_comments')->nullable();
            $table->string('status')->default('draft');
            $table->timestamp('reviewed_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('work_tasks', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('assigner_employee_id');
            $table->unsignedBigInteger('assignee_employee_id');
            $table->unsignedBigInteger('project_id')->nullable();
            $table->date('due_date');
            $table->date('original_due_date');
            $table->string('priority')->default('medium');
            $table->string('status')->default('not_started');
            $table->integer('progress_percent')->default(0);
            $table->boolean('can_decline')->default(false);
            $table->text('decline_reason')->nullable();
            $table->timestamp('declined_at_utc')->nullable();
            $table->timestamp('completed_at_utc')->nullable();
            $table->timestamps();
        });
    }
}
