<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Office;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PDO;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class WorkspaceDashboardTest extends TestCase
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
            $this->markTestSkipped('The verified isolated MySQL environment is required.');
        }
        $this->assertSame('127.0.0.1', $settings['HOST']);
        $this->assertSame('13318', $settings['PORT']);
        $this->assertSame('eev_workforce_test', $settings['DATABASE']);
        $this->assertSame('eev_test_runner', $settings['USERNAME']);
        $this->previousConnection = config('database.default');
        config(['database.connections.dashboard_test' => [
            'driver' => 'mysql', 'host' => $settings['HOST'], 'port' => $settings['PORT'],
            'database' => $settings['DATABASE'], 'username' => $settings['USERNAME'],
            'password' => $settings['PASSWORD'], 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '', 'strict' => true, 'engine' => 'InnoDB', 'timezone' => '+00:00',
            'options' => [PDO::MYSQL_ATTR_SSL_CA => $settings['SSL_CA'], PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
        ]]);
        DB::purge('dashboard_test');
        DB::setDefaultConnection('dashboard_test');
        $identity = DB::selectOne('SELECT VERSION() version, DATABASE() schema_name, CURRENT_USER() account_name');
        $this->assertStringStartsWith('8.4.13', $identity->version);
        $this->assertSame('eev_workforce_test', $identity->schema_name);
        $this->assertSame('eev_test_runner@127.0.0.1', $identity->account_name);
        $this->assertNotEmpty(DB::selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value);
        $this->seed(DatabaseSeeder::class);
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->previousConnection !== null) {
            DB::rollBack();
            DB::setDefaultConnection($this->previousConnection);
            DB::purge('dashboard_test');
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
        parent::tearDown();
    }

    public function test_all_five_workspaces_return_authoritative_or_explicitly_unavailable_sections(): void
    {
        $designation = $this->designation();
        foreach (['Employee', 'Team Leader', 'Manager', 'HR', 'Admin'] as $role) {
            $user = $this->employee($designation, $role);
            $photoDocumentId = null;
            if ($role === 'Employee') {
                $now = CarbonImmutable::now('UTC');
                $photoDocumentId = DB::table('employee_documents')->insertGetId([
                    'employee_id' => $user->employee->id,
                    'uploaded_by_user_id' => $user->id,
                    'document_type' => 'passport_photo',
                    'storage_disk' => 'private',
                    'storage_key' => 'synthetic/passport-photo.png',
                    'original_filename' => 'passport-photo.png',
                    'mime_type' => 'image/png',
                    'size_bytes' => 12,
                    'verification_status' => 'pending',
                    'uploaded_at_utc' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $this->authenticate($user, $role);
            $response = $this->getJson('/api/v1/dashboard')->assertOk()
                ->assertJsonPath('data.workspace', $role)
                ->assertJsonPath('data.sections.tcr.availability', 'available')
                ->assertJsonPath('data.sections.salary.availability', in_array($role, ['Employee', 'HR', 'Admin'], true)
                    ? 'available' : 'unavailable')
                ->assertJsonPath('data.sections.incentives.availability', $role === 'Employee' ? 'unavailable' : 'available')
                ->assertJsonPath('data.sections.employee_exits.availability', in_array($role, ['HR', 'Admin'], true)
                    ? 'available' : 'unavailable')
                ->assertJsonPath('data.sections.employee_imports.availability', in_array($role, ['HR', 'Admin'], true)
                    ? 'available' : 'unavailable');
            if ($response->json('data.sections.salary.availability') === 'available') {
                $this->assertArrayNotHasKey('gross_amount', $response->json('data.sections.salary.data'));
            }
            if ($role === 'Employee') {
                $response->assertJsonPath('data.sections.profile.data.photo_url',
                    "/api/v1/employees/{$user->employee->id}/documents/{$photoDocumentId}/download");
                $response->assertJsonPath('data.sections.attendance_today.availability', 'available');
                $response->assertJsonPath('data.sections.approved_overtime.data.minutes', 0);
                $response->assertJsonPath('data.sections.activity_summary.data.work_date', CarbonImmutable::now('Asia/Kolkata')->toDateString())
                    ->assertJsonPath('data.sections.activity_summary.data.activity.gross_recorded_seconds', 0)
                    ->assertJsonPath('data.sections.activity_summary.data.activity.verified_productivity_seconds', null)
                    ->assertJsonPath('data.sections.current_work_state.data.state', 'no_recorded_session')
                    ->assertJsonPath('data.sections.current_work_state.data.open_session', null)
                    ->assertJsonPath('data.sections.current_work_state.data.check_in_at_utc', null)
                    ->assertJsonPath('data.sections.break_summary.data.scheduled_allowance_minutes', null)
                    ->assertJsonPath('data.sections.pending_requests.data.wfh', 0);
            }
            if ($role === 'Manager') {
                $response->assertJsonPath('data.sections.project_finance.availability', 'link_only');
            }
            if ($role === 'Team Leader') {
                $response->assertJsonPath('data.sections.project_finance.availability', 'unavailable');
            }
            if ($role === 'Admin') {
                $response->assertJsonPath('data.sections.desktop_connectivity.availability', 'available');
                $response->assertJsonPath('data.sections.finance.availability', 'available')
                    ->assertJsonPath('data.sections.system_health.availability', 'unavailable');
            }
            if ($role === 'HR') {
                $response->assertJsonPath('data.sections.onboarding.availability', 'available')
                    ->assertJsonPath('data.sections.documents.availability', 'available')
                    ->assertJsonPath('data.sections.policy_compliance.availability', 'available')
                    ->assertJsonPath('data.sections.orientation_completion.availability', 'unavailable');
            }
            if (in_array($role, ['Team Leader', 'Manager', 'HR', 'Admin'], true)) {
                $response->assertJsonPath('data.sections.activity_reports.availability', 'link_only')
                    ->assertJsonPath('data.sections.activity_reports.endpoint', '/api/v1/attendance/employees/{employee}/activity-report');
            }
        }
    }

    public function test_admin_dashboard_and_export_are_permission_gated_and_expose_no_employee_identifiers(): void
    {
        $designation = $this->designation();
        foreach (['Employee', 'Team Leader', 'Manager', 'HR'] as $role) {
            $user = $this->employee($designation, $role);
            $this->authenticate($user, $role);
            $this->getJson('/api/v1/admin-dashboard')->assertForbidden();
            $this->get('/api/v1/admin-dashboard/export')->assertForbidden();
        }

        $admin = $this->employee($designation, 'Admin');
        $this->authenticate($admin, 'Admin');
        $response = $this->getJson('/api/v1/admin-dashboard')->assertOk();
        $sensitiveKeys = [];
        $inspect = function (mixed $value) use (&$inspect, &$sensitiveKeys): void {
            if (! is_array($value)) {
                return;
            }
            foreach ($value as $key => $child) {
                if (in_array((string) $key, ['employee_id', 'user_id', 'salary_record_id', 'bank_account', 'bank_ifsc', 'gross_amount'], true)) {
                    $sensitiveKeys[] = (string) $key;
                }
                $inspect($child);
            }
        };
        $inspect($response->json('data'));
        $this->assertSame([], $sensitiveKeys);

        $export = $this->get('/api/v1/admin-dashboard/export')->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csvHeader = str_getcsv(explode("\n", $export->getContent())[0]);
        $this->assertSame([
            'Project', 'Revenue (Earned)', 'Employee Cost', 'Fixed Cost', 'Vendor Cost',
            'Other Expenses', 'Total Cost', 'Profit/Loss',
        ], $csvHeader);
    }

    public function test_admin_project_finance_matches_section_nine_and_raw_sql_for_three_projects(): void
    {
        $designation = $this->designation();
        $admin = $this->employee($designation, 'Admin');
        $this->authenticate($admin, 'Admin');
        $now = CarbonImmutable::now('UTC');
        $to = $now->setTimezone('Asia/Kolkata')->toDateString();
        $from = CarbonImmutable::parse($to, 'Asia/Kolkata')->subDay()->toDateString();
        $yesterday = CarbonImmutable::parse($to, 'Asia/Kolkata')->subDay()->toDateString();
        $expectedRevenue = [];
        $expectedReceivables = [];

        foreach ([
            ['active', $yesterday, '121.10'],
            ['completed', $to, '250.25'],
            ['on_hold', $to, '99.99'],
        ] as $index => [$status, $endsOn, $amount]) {
            $projectId = (int) DB::table('projects')->insertGetId([
                'project_code' => 'ORG-DASH-'.strtoupper(bin2hex(random_bytes(5))),
                'name' => 'Dashboard finance fixture '.($index + 1),
                'project_manager_employee_id' => $admin->employee->id,
                'created_by_user_id' => $admin->id,
                'ends_on' => $endsOn,
                'currency' => 'INR',
                'status' => $status,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('project_revenue_records')->insert([
                'project_id' => $projectId,
                'recorded_by_user_id' => $admin->id,
                'revenue_type' => 'earned',
                'amount' => $amount,
                'currency' => 'INR',
                'recognized_on' => $to,
                'description' => 'Synthetic Admin dashboard finance fixture.',
                'status' => 'approved',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $expectedRevenue[$projectId] = $amount;

            if ($index < 2) {
                DB::table('project_members')->insert([
                    'project_id' => $projectId,
                    'employee_id' => $admin->employee->id,
                    'status' => 'active',
                    'effective_from_utc' => $now->subDay(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            if ($index === 0) {
                DB::table('project_invoices')->insert([
                    'project_id' => $projectId,
                    'created_by_user_id' => $admin->id,
                    'invoice_number' => 'DASH-'.strtoupper(bin2hex(random_bytes(5))),
                    'issued_on' => $to,
                    'amount_before_tax' => '250.00',
                    'tax_amount' => '0.00',
                    'currency' => 'INR',
                    'status' => 'issued',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $expectedReceivables[$projectId] = '250.00';
            }

            if ($index === 0) {
                foreach ([['in_progress', 20], ['pending_review', 40], ['cancelled', 100]] as [$taskStatus, $completion]) {
                    DB::table('project_tasks')->insert([
                        'project_id' => $projectId,
                        'assigned_employee_id' => $admin->employee->id,
                        'assigned_by_user_id' => $admin->id,
                        'title' => 'Synthetic dashboard completion fixture',
                        'status' => $taskStatus,
                        'completion_percent' => $completion,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }

        $response = $this->getJson('/api/v1/admin-dashboard?from='.$from.'&to='.$to.'&per_page=100')->assertOk();
        foreach ([
            'data.overview.headcount.availability', 'data.overview.offices.availability',
            'data.overview.notice_period.availability', 'data.overview.attendance.availability',
            'data.overview.tcr.availability', 'data.overview.leave.availability',
            'data.overview.performance.availability', 'data.overview.approvals.availability',
            'data.projects.availability', 'data.finance.availability', 'data.filter_options.availability',
        ] as $widgetPath) {
            $this->assertSame('available', $response->json($widgetPath), 'Dashboard widget unavailable: '.$widgetPath);
        }
        $financeRows = $response->json('data.finance.data.table.data');
        $this->assertIsArray($financeRows);
        $firstProjectId = (int) array_key_first($expectedRevenue);
        $projectRows = $response->json('data.projects.data.data');
        $firstProject = collect($projectRows)->first(fn (array $row): bool => (int) $row['project_id'] === $firstProjectId);
        $this->assertIsArray($firstProject);
        $this->assertSame(30, $firstProject['completion_percent']);
        $projectRowsById = collect($projectRows)->keyBy('project_id');
        $secondProjectId = (int) array_keys($expectedRevenue)[1];
        $this->assertSame(1, $projectRowsById->get($firstProjectId)['allocated_employee_count']);
        $this->assertSame(1, $projectRowsById->get($secondProjectId)['allocated_employee_count']);
        $this->assertSame(1, $response->json('data.projects.data.employees_allocated_unique'));
        $bucketCounts = $response->json('data.projects.data.status_buckets');
        $this->assertSame(
            (int) $bucketCounts['active'] + (int) $bucketCounts['completed'] + (int) $bucketCounts['delayed']
                + (int) $bucketCounts['on_hold'] + array_sum($bucketCounts['other']),
            (int) $response->json('data.projects.data.total_projects'),
        );

        $earnedTotal = '0.00';
        foreach ($expectedRevenue as $projectId => $expectedAmount) {
            $dashboardRow = collect($financeRows)->first(fn (array $row): bool => (int) $row['project']['id'] === $projectId);
            $this->assertIsArray($dashboardRow);
            $sectionNine = $this->getJson('/api/v1/projects/'.$projectId.'/finance?from='.$from.'&to='.$to)
                ->assertOk()->json('data');
            $rawSql = (string) DB::table('project_revenue_records')->where('project_id', $projectId)
                ->where('status', 'approved')->whereBetween('recognized_on', [$from, $to])
                ->selectRaw('COALESCE(SUM(amount), 0) AS total')->value('total');

            $this->assertSame($expectedAmount, $rawSql);
            $this->assertSame($rawSql, $sectionNine['earned_revenue']);
            $this->assertSame($rawSql, $dashboardRow['earned_revenue']);
            $this->assertSame($sectionNine['total_project_cost'], $dashboardRow['total_project_cost']);
            $this->assertSame($sectionNine['profit'], $dashboardRow['profit']);
            if (isset($expectedReceivables[$projectId])) {
                $this->assertSame($expectedReceivables[$projectId], $sectionNine['outstanding_receivables']);
                $this->assertSame($expectedReceivables[$projectId], $dashboardRow['outstanding_receivables']);
            }
            $earnedTotal = \App\Services\Projects\FinancialDecimal::add($earnedTotal, $rawSql);
        }

        $this->assertSame($earnedTotal, $response->json('data.finance.data.totals.earned_revenue'));
        $this->assertGreaterThanOrEqual(1, (int) $response->json('data.projects.data.status_buckets.delayed'));
        $this->assertGreaterThanOrEqual(1, (int) $response->json('data.projects.data.status_buckets.completed'));
        $this->assertGreaterThanOrEqual(1, (int) $response->json('data.projects.data.status_buckets.on_hold'));

        $export = $this->get('/api/v1/admin-dashboard/export?from='.$from.'&to='.$to.'&per_page=100')->assertOk();
        $csvRows = array_map('str_getcsv', preg_split('/\r\n|\n|\r/', trim($export->getContent())) ?: []);
        $companyTotals = collect($csvRows)->first(fn (array $row): bool => ($row[0] ?? null) === 'Company totals');
        $this->assertIsArray($companyTotals);
        $this->assertSame('INR '.$earnedTotal, $companyTotals[1]);
    }

    public function test_tcr_dashboard_uses_workspace_permission_and_effective_reporting_scope(): void
    {
        $designation = $this->designation();
        $manager = $this->employee($designation, 'Manager');
        $report = $this->employee($designation, 'Employee');
        $outsider = $this->employee($designation, 'Employee');
        $today = CarbonImmutable::now('Asia/Kolkata')->toDateString();
        $now = CarbonImmutable::now('UTC');
        DB::table('reporting_relationships')->insert([
            'employee_id' => $report->employee->id, 'reports_to_employee_id' => $manager->employee->id,
            'relationship_type' => 'primary', 'status' => 'active', 'effective_from' => $now->subDay(),
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $hr = $this->employee($designation, 'HR');
        $this->authenticate($hr, 'HR');
        $baselineResponse = $this->getJson('/api/v1/dashboard?from='.$today.'&to='.$today)->assertOk()
            ->assertJsonPath('data.sections.tcr.availability', 'available');
        $baselineReportCount = $baselineResponse->json('data.sections.tcr.data.report_count');
        $baselineSubmittedCount = $baselineResponse->json('data.sections.tcr.data.status_counts.submitted', 0);

        foreach ([$report, $outsider] as $employee) {
            DB::table('daily_tcr_reports')->insert([
                'employee_id' => $employee->employee->id, 'work_date' => $today, 'work_timezone' => 'Asia/Kolkata',
                'version' => 1, 'status' => 'submitted', 'submitted_by_user_id' => $employee->id,
                'submitted_at_utc' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $this->authenticate($manager, 'Manager');
        $this->getJson('/api/v1/dashboard?from='.$today.'&to='.$today)->assertOk()
            ->assertJsonPath('data.sections.tcr.availability', 'available')
            ->assertJsonPath('data.sections.tcr.data.report_count', 1)
            ->assertJsonPath('data.sections.tcr.data.status_counts.submitted', 1);

        $this->authenticate($hr, 'HR');
        $this->getJson('/api/v1/dashboard?from='.$today.'&to='.$today)->assertOk()
            ->assertJsonPath('data.sections.tcr.availability', 'available')
            ->assertJsonPath('data.sections.tcr.data.report_count', $baselineReportCount + 2)
            ->assertJsonPath('data.sections.tcr.data.status_counts.submitted', $baselineSubmittedCount + 2);
    }

    public function test_employee_dashboard_resolves_reporting_manager_from_user_record(): void
    {
        $designation = $this->designation();
        $manager = $this->employee($designation, 'Manager');
        $report = $this->employee($designation, 'Employee');
        $now = CarbonImmutable::now('UTC');
        DB::table('reporting_relationships')->insert([
            'employee_id' => $report->employee->id,
            'reports_to_employee_id' => $manager->employee->id,
            'relationship_type' => 'primary',
            'status' => 'active',
            'effective_from' => $now->subDay(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->authenticate($report, 'Employee');
        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.sections.profile.data.reporting_manager.name', $manager->name)
            ->assertJsonPath('data.sections.profile.data.reporting_manager.official_email', $manager->email);
    }

    public function test_salary_incentive_exit_and_import_dashboard_counts_follow_role_scope(): void
    {
        $designation = $this->designation();
        $manager = $this->employee($designation, 'Manager');
        $hr = $this->employee($designation, 'HR');
        $worker = $this->employee($designation, 'Employee');
        $outsider = $this->employee($designation, 'Employee');
        $period = CarbonImmutable::now('Asia/Kolkata');
        $now = CarbonImmutable::parse($period->toDateString().' 12:00:00', 'UTC');
        foreach ([$worker, $outsider] as $person) {
            DB::table('salary_slips')->insert([
                'employee_id' => $person->employee->id, 'uploaded_by_user_id' => $hr->id,
                'period_year' => (int) $period->format('Y'), 'period_month' => (int) $period->format('n'),
                'storage_disk' => 'private', 'storage_key' => 'synthetic/'.$person->employee->id.'.pdf',
                'original_filename' => 'synthetic.pdf', 'size_bytes' => 10, 'status' => 'available',
                'uploaded_at_utc' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        foreach ([[$worker, $manager], [$outsider, $outsider]] as [$subject, $requester]) {
            DB::table('incentive_requests')->insert([
                'employee_id' => $subject->employee->id, 'requested_by_user_id' => $requester->id,
                'requested_amount' => '100.00', 'currency' => 'INR', 'achievement' => 'Synthetic achievement',
                'justification' => 'Synthetic dashboard scope fixture.', 'status' => 'submitted',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        DB::table('employee_exit_records')->insert([
            'employee_id' => $worker->employee->id, 'initiated_by_user_id' => $hr->id,
            'exit_type' => 'contract_end', 'status' => 'notice_period', 'asset_clearance_status' => 'pending',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('employee_import_batches')->insert([
            'issued_by_user_id' => $hr->id, 'storage_disk' => 'private', 'storage_key' => 'synthetic/import.csv',
            'original_filename' => 'synthetic.csv', 'file_sha256' => hash('sha256', 'dashboard-fixture'),
            'status' => 'queued', 'total_rows' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $date = $period->toDateString();

        $this->authenticate($manager, 'Manager');
        $managerResponse = $this->getJson('/api/v1/dashboard?from='.$date.'&to='.$date)->assertOk()
            ->assertJsonPath('data.sections.salary.availability', 'unavailable')
            ->assertJsonPath('data.sections.incentives.availability', 'available')
            ->assertJsonPath('data.sections.incentives.data.status_counts.submitted', 1)
            ->assertJsonPath('data.sections.employee_exits.availability', 'unavailable');
        $this->assertArrayNotHasKey('requested_amount', $managerResponse->json('data.sections.incentives.data', []));

        $this->authenticate($hr, 'HR');
        $this->getJson('/api/v1/dashboard?from='.$date.'&to='.$date)->assertOk()
            ->assertJsonPath('data.sections.salary.data.available_slip_count', 2)
            ->assertJsonPath('data.sections.incentives.data.status_counts.submitted', 2)
            ->assertJsonPath('data.sections.employee_exits.data.status_counts.notice_period', 1)
            ->assertJsonPath('data.sections.employee_exits.data.asset_clearance_counts.pending', 1)
            ->assertJsonPath('data.sections.employee_imports.data.recent_batch_count', 1);
    }

    public function test_discrepancy_access_and_date_filters_fail_closed(): void
    {
        $designation = $this->designation();
        $worker = $this->employee($designation, 'Employee');
        $this->authenticate($worker, 'Employee');
        $this->getJson('/api/v1/attendance/discrepancies?from=2026-12-01&to=2026-12-04')->assertForbidden();
        $this->getJson('/api/v1/dashboard?from=2025-01-01&to=2026-12-04')->assertStatus(422);
        $this->getJson('/api/v1/dashboard?from=2026-11-03&to=2026-12-04')->assertStatus(422);

        $hr = $this->employee($designation, 'HR');
        $this->authenticate($hr, 'HR');
        $this->getJson('/api/v1/attendance/discrepancies?from=2026-12-01&to=2026-12-04')
            ->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/attendance/discrepancies?from=2026-12-04&to=2026-12-01')->assertStatus(422);
        $this->getJson('/api/v1/attendance/discrepancies?from=2026-12-01&to=2026-12-04&per_page=101')->assertStatus(422);
    }

    public function test_manager_project_task_metrics_are_limited_to_visible_projects(): void
    {
        $designation = $this->designation();
        $manager = $this->employee($designation, 'Manager');
        $worker = $this->employee($designation, 'Employee');
        $outsider = $this->employee($designation, 'Employee');
        $now = CarbonImmutable::now('UTC');
        $today = $now->setTimezone('Asia/Kolkata')->toDateString();
        $projectId = DB::table('projects')->insertGetId([
            'project_code' => 'DASH-'.strtoupper(bin2hex(random_bytes(5))), 'name' => 'Visible project',
            'project_manager_employee_id' => $manager->employee->id, 'created_by_user_id' => $manager->id,
            'status' => 'active', 'completion_percent' => 40, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $otherProjectId = DB::table('projects')->insertGetId([
            'project_code' => 'DASH-'.strtoupper(bin2hex(random_bytes(5))), 'name' => 'Other project',
            'project_manager_employee_id' => $outsider->employee->id, 'created_by_user_id' => $manager->id,
            'status' => 'active', 'completion_percent' => 10, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $taskIds = [];
        foreach ([
            [$projectId, $worker->employee->id, 'in_progress', $now->setTimezone('Asia/Kolkata')->subDay()->toDateString()],
            [$projectId, $worker->employee->id, 'pending_review', $now->setTimezone('Asia/Kolkata')->addDay()->toDateString()],
            [$projectId, $outsider->employee->id, 'in_progress', $now->setTimezone('Asia/Kolkata')->addDay()->toDateString()],
            [$otherProjectId, $outsider->employee->id, 'in_progress', $now->setTimezone('Asia/Kolkata')->subDay()->toDateString()],
        ] as [$targetProjectId, $assignedEmployeeId, $status, $dueOn]) {
            $taskIds[] = DB::table('project_tasks')->insertGetId([
                'project_id' => $targetProjectId, 'assigned_employee_id' => $assignedEmployeeId,
                'assigned_by_user_id' => $manager->id, 'title' => 'Dashboard task '.$status,
                'status' => $status, 'due_on' => $dueOn, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        DB::table('reporting_relationships')->insert([
            'employee_id' => $worker->employee->id, 'reports_to_employee_id' => $manager->employee->id,
            'relationship_type' => 'primary', 'status' => 'active', 'effective_from' => $now->subDay(),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $office = Office::query()->create(['code' => 'OFF-'.strtoupper(bin2hex(random_bytes(5))), 'name' => 'Task dashboard office']);
        $workStart = CarbonImmutable::now('Asia/Kolkata')->startOfDay()->addHours(9)->utc();
        $this->createClosedTaskInterval($manager, $worker, $projectId, $taskIds[0], $office, $workStart, $workStart->addMinutes(15));
        $this->createClosedTaskInterval($manager, $worker, $projectId, $taskIds[1], $office,
            $workStart->addMinutes(5), $workStart->addMinutes(10));
        $this->createClosedTaskInterval($manager, $outsider, $projectId, $taskIds[2], $office, $workStart, $workStart->addMinutes(30));

        $this->authenticate($manager, 'Manager');
        $this->getJson('/api/v1/dashboard?from='.$today.'&to='.$today)->assertOk()
            ->assertJsonPath('data.sections.project_task_workload.data.project_count', 1)
            ->assertJsonPath('data.sections.project_task_workload.data.active_task_count', 3)
            ->assertJsonPath('data.sections.project_task_workload.data.pending_review_count', 1)
            ->assertJsonPath('data.sections.project_task_workload.data.overdue_task_count', 1)
            ->assertJsonPath('data.sections.project_task_workload.data.assigned_employee_count', 2)
            ->assertJsonPath('data.sections.recorded_task_duration.availability', 'available')
            ->assertJsonPath('data.sections.recorded_task_duration.data.recorded_seconds', 900)
            ->assertJsonPath('data.sections.recorded_task_duration.data.closed_interval_count', 2)
            ->assertJsonPath('data.sections.recorded_task_duration.data.overlap_interval_count', 1)
            ->assertJsonPath('data.sections.recorded_task_duration.data.employee_count', 1)
            ->assertJsonPath('data.sections.recorded_task_duration.data.basis', 'closed_task_timer_intervals_within_current_reporting_and_project_scope');
    }

    public function test_team_leader_task_duration_uses_effective_team_and_visible_project_scope(): void
    {
        $designation = $this->designation();
        $office = Office::query()->create(['code' => 'OFF-'.strtoupper(bin2hex(random_bytes(5))), 'name' => 'Team task office']);
        $team = Team::query()->create([
            'department_id' => $designation->department_id, 'office_id' => $office->id,
            'code' => 'TEM-'.strtoupper(bin2hex(random_bytes(5))), 'name' => 'Task dashboard team',
        ]);
        $leader = $this->employee($designation, 'Team Leader');
        $worker = $this->employee($designation, 'Employee');
        $projectManager = $this->employee($designation, 'Manager');
        $now = CarbonImmutable::now('UTC');
        foreach ([$leader, $worker] as $person) {
            DB::table('team_members')->insert([
                'team_id' => $team->id, 'employee_id' => $person->employee->id,
                'membership_type' => 'primary', 'status' => 'active', 'effective_from' => $now->subDay(),
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        DB::table('team_lead_assignments')->insert([
            'team_id' => $team->id, 'employee_id' => $leader->employee->id,
            'assigned_by_user_id' => $projectManager->id, 'status' => 'active',
            'effective_from' => $now->subDay(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $projectId = DB::table('projects')->insertGetId([
            'project_code' => 'DASH-'.strtoupper(bin2hex(random_bytes(5))), 'name' => 'Team visible project',
            'project_manager_employee_id' => $projectManager->employee->id,
            'created_by_user_id' => $projectManager->id, 'status' => 'active',
            'completion_percent' => 10, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $taskId = DB::table('project_tasks')->insertGetId([
            'project_id' => $projectId, 'assigned_team_id' => $team->id,
            'assigned_by_user_id' => $projectManager->id, 'title' => 'Team assigned task',
            'status' => 'in_progress', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $workStart = CarbonImmutable::now('Asia/Kolkata')->startOfDay()->addHours(9)->utc();
        $this->createClosedTaskInterval($projectManager, $worker, $projectId, $taskId, $office,
            $workStart, $workStart->addMinutes(10), (int) $team->id);

        $this->authenticate($leader, 'Team Leader');
        $this->getJson('/api/v1/dashboard?from='.$workStart->setTimezone('Asia/Kolkata')->toDateString()
            .'&to='.$workStart->setTimezone('Asia/Kolkata')->toDateString())->assertOk()
            ->assertJsonPath('data.sections.team.data.employee_count', 1)
            ->assertJsonPath('data.sections.recorded_task_duration.data.recorded_seconds', 600)
            ->assertJsonPath('data.sections.recorded_task_duration.data.employee_count', 1);
    }

    public function test_trend_counts_multiple_sessions_without_double_counting_days(): void
    {
        $designation = $this->designation();
        $worker = $this->employee($designation, 'Employee');
        $office = Office::query()->create(['code' => 'OFF-'.strtoupper(bin2hex(random_bytes(5))), 'name' => 'Test office']);
        $today = CarbonImmutable::now('Asia/Kolkata')->toDateString();
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $worker->employee->id, 'office_id' => $office->id, 'work_date' => $today,
            'work_timezone' => 'Asia/Kolkata', 'status' => 'open', 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach ([1, 2] as $number) {
            DB::table('attendance_sessions')->insert([
                'attendance_day_id' => $dayId, 'employee_id' => $worker->employee->id,
                'session_number' => $number,
                'check_in_at_utc' => CarbonImmutable::now('UTC')->subHours($number * 2)->format('Y-m-d H:i:s.u'),
                'check_in_source' => 'manual_entry',
                'check_out_at_utc' => CarbonImmutable::now('UTC')->subHours($number * 2 - 1)->format('Y-m-d H:i:s.u'),
                'check_out_source' => 'manual_entry',
                'work_mode' => 'office', 'office_id' => $office->id,
                'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $this->authenticate($worker, 'Employee');
        $this->getJson('/api/v1/dashboard?from='.$today.'&to='.$today)->assertOk()
            ->assertJsonPath('data.sections.attendance_trend.data.0.recorded_days', 1)
            ->assertJsonPath('data.sections.attendance_trend.data.0.recorded_sessions', 2);
    }

    public function test_team_leader_scope_requires_an_effective_leadership_assignment(): void
    {
        $designation = $this->designation();
        $office = Office::query()->create(['code' => 'OFF-'.strtoupper(bin2hex(random_bytes(5))), 'name' => 'Test office']);
        $team = Team::query()->create(['department_id' => $designation->department_id, 'office_id' => $office->id,
            'code' => 'TEM-'.strtoupper(bin2hex(random_bytes(5))), 'name' => 'Test team']);
        $leader = $this->employee($designation, 'Team Leader');
        $teammate = $this->employee($designation, 'Employee');
        $outsider = $this->employee($designation, 'Employee');
        $now = CarbonImmutable::now('UTC');
        foreach ([$leader, $teammate] as $person) {
            DB::table('team_members')->insert([
                'team_id' => $team->id, 'employee_id' => $person->employee->id,
                'membership_type' => 'primary', 'status' => 'active',
                'effective_from' => $now->subDay(), 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $workDate = $now->setTimezone('Asia/Kolkata')->toDateString();
        $this->createException((int) $teammate->employee->id, $workDate);
        $this->createException((int) $outsider->employee->id, $workDate);
        $this->authenticate($leader, 'Team Leader');
        $this->getJson('/api/v1/dashboard?from='.$workDate.'&to='.$workDate)->assertOk()
            ->assertJsonPath('data.sections.team.data.employee_count', 0);
        $this->getJson('/api/v1/attendance/discrepancies?from='.$workDate.'&to='.$workDate)
            ->assertOk()->assertJsonPath('meta.total', 0);

        DB::table('team_lead_assignments')->insert([
            'team_id' => $team->id, 'employee_id' => $leader->employee->id,
            'assigned_by_user_id' => $leader->id, 'status' => 'active',
            'effective_from' => $now->subHour(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->getJson('/api/v1/dashboard?from='.$workDate.'&to='.$workDate)->assertOk()
            ->assertJsonPath('data.sections.team.data.employee_count', 1)
            ->assertJsonPath('data.sections.attendance_discrepancies.data.open_count', 1);
        $this->getJson('/api/v1/attendance/discrepancies?from='.$workDate.'&to='.$workDate)
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.employee_id', $teammate->employee->id)
            ->assertJsonPath('data.0.biometric_status', 'missing')
            ->assertJsonPath('data.0.system_session_status', 'missing')
            ->assertJsonPath('data.0.tcr_status', 'unknown');
        $this->getJson('/api/v1/attendance/discrepancies?from='.$workDate.'&to='.$workDate
            .'&type=BIOMETRIC_missing&status=open&department_id='.$designation->department_id)
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/attendance/discrepancies?from='.$workDate.'&to='.$workDate
            .'&employee_id='.$outsider->employee->id)->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_representative_discrepancy_and_trend_queries_have_candidate_indexes(): void
    {
        $discrepancy = DB::select('EXPLAIN SELECT exceptions.id FROM attendance_exceptions AS exceptions
            JOIN attendance_days AS days ON days.id = exceptions.attendance_day_id
            WHERE exceptions.employee_id = ? AND exceptions.status = ?
            AND days.work_date BETWEEN ? AND ? ORDER BY days.work_date DESC LIMIT 20',
            [1, 'open', '2026-12-01', '2026-12-04']);
        $trend = DB::select('EXPLAIN SELECT days.work_date, COUNT(DISTINCT days.id), COUNT(sessions.id)
            FROM attendance_days AS days LEFT JOIN attendance_sessions AS sessions ON sessions.attendance_day_id = days.id
            WHERE days.employee_id = ? AND days.work_date BETWEEN ? AND ? GROUP BY days.work_date',
            [1, '2026-12-01', '2026-12-04']);
        $taskTime = DB::select('EXPLAIN SELECT intervals.id FROM employee_task_time_intervals AS intervals
            WHERE intervals.attendance_day_id = ? AND intervals.employee_id = ? AND intervals.ended_at_utc IS NOT NULL', [1, 1]);
        $this->assertNotEmpty($discrepancy);
        $this->assertNotEmpty($trend);
        $this->assertNotEmpty($taskTime);
        $this->assertTrue(collect($discrepancy)->contains(fn (object $row): bool => str_contains((string) $row->possible_keys, 'attendance_exception_employee_status_index')));
        $this->assertTrue(collect($trend)->contains(fn (object $row): bool => str_contains((string) $row->possible_keys, 'attendance_employee_work_date_unique')));
        $this->assertTrue(collect($taskTime)->contains(fn (object $row): bool => str_contains((string) $row->possible_keys, 'task_time_day_employee_index')));
    }

    private function createException(int $employeeId, string $workDate): void
    {
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $employeeId, 'work_date' => $workDate, 'work_timezone' => 'Asia/Kolkata',
            'status' => 'open', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $reconciliationId = DB::table('attendance_reconciliations')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $employeeId,
            'biometric_status' => 'missing', 'system_session_status' => 'missing',
            'tcr_status' => 'unknown', 'result_status' => 'review_required',
            'reconciled_at_utc' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('attendance_exceptions')->insert([
            'attendance_reconciliation_id' => $reconciliationId, 'attendance_day_id' => $dayId,
            'employee_id' => $employeeId, 'exception_code' => 'BIOMETRIC_missing', 'source' => 'biometric',
            'severity' => 'warning', 'status' => 'open', 'raised_at_utc' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function createClosedTaskInterval(
        User $assignedBy,
        User $employee,
        int $projectId,
        int $taskId,
        Office $office,
        CarbonImmutable $start,
        CarbonImmutable $end,
        ?int $teamId = null,
    ): void {
        $employeeId = (int) $employee->employee->id;
        $now = CarbonImmutable::now('UTC');
        if (! DB::table('project_members')->where('project_id', $projectId)->where('employee_id', $employeeId)->exists()) {
            DB::table('project_members')->insert([
                'project_id' => $projectId, 'employee_id' => $employeeId, 'team_id' => $teamId,
                'status' => 'active', 'effective_from_utc' => $start->subDay(),
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $assignmentId = DB::table('project_task_assignments')->insertGetId([
            'project_task_id' => $taskId, 'employee_id' => $employeeId,
            'assigned_by_user_id' => $assignedBy->id, 'effective_from_utc' => $start->subDay(),
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $workDate = $start->setTimezone('Asia/Kolkata')->toDateString();
        $dayId = DB::table('attendance_days')->where('employee_id', $employeeId)->where('work_date', $workDate)->value('id');
        if ($dayId === null) {
            $dayId = DB::table('attendance_days')->insertGetId([
                'employee_id' => $employeeId, 'office_id' => $office->id,
                'work_date' => $workDate, 'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $sessionId = DB::table('attendance_sessions')->where('attendance_day_id', $dayId)->value('id');
        if ($sessionId === null) {
            $sessionId = DB::table('attendance_sessions')->insertGetId([
                'attendance_day_id' => $dayId, 'employee_id' => $employeeId, 'session_number' => 1,
                'check_in_at_utc' => $start->subMinutes(5), 'check_in_source' => 'manual_entry',
                'check_out_at_utc' => $end->addMinutes(5), 'check_out_source' => 'manual_entry',
                'work_mode' => 'office', 'office_id' => $office->id, 'status' => 'active',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $accessSessionId = DB::table('system_access_sessions')->where('employee_id', $employeeId)->value('id');
        if ($accessSessionId === null) {
            $accessSessionId = DB::table('system_access_sessions')->insertGetId([
                'employee_id' => $employeeId, 'session_fingerprint' => hash('sha256', random_bytes(32)),
                'logged_in_at_utc' => $start->subMinutes(10), 'status' => 'active',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        DB::table('employee_task_time_intervals')->insert([
            'employee_id' => $employeeId, 'project_id' => $projectId, 'project_task_id' => $taskId,
            'project_task_assignment_id' => $assignmentId, 'attendance_day_id' => $dayId,
            'attendance_session_id' => $sessionId, 'system_access_session_id' => $accessSessionId,
            'started_by_user_id' => $employee->id, 'ended_by_user_id' => $employee->id,
            'source' => 'browser', 'started_at_utc' => $start, 'ended_at_utc' => $end,
            'end_reason' => 'stopped', 'started_event_id' => (string) Str::uuid(),
            'started_event_hash' => hash('sha256', random_bytes(32)), 'ended_event_id' => (string) Str::uuid(),
            'ended_event_hash' => hash('sha256', random_bytes(32)),
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function designation(): Designation
    {
        $suffix = strtoupper(bin2hex(random_bytes(5)));
        $department = Department::query()->create(['code' => 'DEP-'.$suffix, 'name' => 'Dashboard test']);

        return Designation::query()->create(['department_id' => $department->id,
            'code' => 'DSG-'.$suffix, 'name' => 'Test designation']);
    }

    private function employee(Designation $designation, string $role): User
    {
        $user = User::query()->create(['name' => 'Test '.$role,
            'email' => strtolower(str_replace(' ', '-', $role)).'-'.bin2hex(random_bytes(6)).'@example.test',
            'password' => bin2hex(random_bytes(24))]);
        $user->forceFill(['account_status' => 'active', 'email_verified_at' => now('UTC'),
            'must_change_password' => false, 'password_changed_at' => now('UTC')])->save();
        $user->assignRole(Role::findByName($role, 'web'));
        Employee::query()->create(['user_id' => $user->id, 'designation_id' => $designation->id,
            'employee_number' => 'EMP-'.strtoupper(bin2hex(random_bytes(5))),
            'employment_started_at' => now()->subYear()->toDateString()]);

        return $user->load('employee');
    }

    private function authenticate(User $user, string $role): void
    {
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($user, $role);
        Sanctum::actingAs($user, [], 'web');
    }
}
