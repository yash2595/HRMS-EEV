<?php

namespace Tests\Feature;

use App\Models\EmployeeProjectCostAllocation;
use App\Models\Project;
use App\Models\ProjectInvoice;
use App\Models\ProjectInvoicePayment;
use App\Models\User;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use App\Services\Projects\EmployeeProjectCostingService;
use App\Services\Projects\FinanceSettingsService;
use App\Services\Projects\ProjectFinanceAuthorization;
use App\Services\Projects\ProjectFinanceService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PDO;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProjectFinanceMySqlTest extends TestCase
{
    private const CONNECTION = 'project_finance_isolated_mysql';

    private array $created = [
        'users' => [], 'projects' => [], 'invoices' => [], 'expenses' => [], 'categories' => [], 'departments' => [],
        'designations' => [], 'employees' => [], 'salary_components' => [], 'salary_records' => [], 'tcr_reports' => [],
        'tcr_entries' => [], 'tcr_approvals' => [], 'cost_allocations' => [],
    ];

    private ?User $actor = null;

    private ?string $previousConnection = null;

    private bool $mysqlConfigured = false;

    private array $createdRolePermissions = [];

    private array $createdPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();
        $settings = [];
        foreach (['HOST', 'PORT', 'DATABASE', 'USERNAME', 'PASSWORD', 'SSL_CA'] as $name) {
            $settings[$name] = getenv('ORG_TEST_DB_'.$name) ?: null;
        }
        if (in_array(null, $settings, true)) {
            $this->markTestSkipped('The verified isolated MySQL 8.4.13 test connection is not configured.');
        }
        self::assertSame('127.0.0.1', $settings['HOST']);
        self::assertSame('13318', $settings['PORT']);
        self::assertSame('eev_workforce_test', $settings['DATABASE']);
        self::assertSame('eev_test_runner', $settings['USERNAME']);

        $this->previousConnection = config('database.default');
        config(['database.connections.'.self::CONNECTION => [
            'driver' => 'mysql', 'url' => null, 'host' => $settings['HOST'], 'port' => $settings['PORT'],
            'database' => $settings['DATABASE'], 'username' => $settings['USERNAME'], 'password' => $settings['PASSWORD'],
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
            'strict' => true, 'engine' => 'InnoDB', 'timezone' => '+00:00',
            'options' => [PDO::MYSQL_ATTR_SSL_CA => $settings['SSL_CA'], PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
        ]]);
        DB::purge(self::CONNECTION);
        DB::setDefaultConnection(self::CONNECTION);
        $this->mysqlConfigured = true;
        $db = DB::connection(self::CONNECTION);
        $identity = $db->selectOne('SELECT VERSION() AS version, DATABASE() AS schema_name, CURRENT_USER() AS account_name, @@port AS port');
        self::assertStringStartsWith('8.4.13', $identity->version);
        self::assertSame('eev_workforce_test', $identity->schema_name);
        self::assertSame('eev_test_runner@127.0.0.1', $identity->account_name);
        self::assertSame(13318, (int) $identity->port);
        self::assertNotSame('', (string) $db->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value);
        $grants = implode(' ', array_map(static fn (object $grant): string => (string) array_values((array) $grant)[0], $db->select('SHOW GRANTS')));
        self::assertStringContainsString('SELECT, INSERT, UPDATE, DELETE ON `eev_workforce_test`.*', $grants);
        self::assertDoesNotMatchRegularExpression('/\b(CREATE|ALTER|DROP|GRANT OPTION)\b/i', $grants);
        self::assertSame(154, (int) $db->scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"));
        self::assertSame(1, (int) $db->table('migrations')->where('migration', '2026_12_03_050635_add_traceability_to_project_finance')->count());
        self::assertTrue($db->getSchemaBuilder()->hasTable('project_expense_documents'));
    }

    protected function tearDown(): void
    {
        if ($this->mysqlConfigured) {
            foreach ($this->createdRolePermissions as [$roleId, $permissionId]) {
                DB::table('role_has_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->delete();
            }
            if ($this->createdPermissions !== []) {
                DB::table('permissions')->whereIn('id', $this->createdPermissions)->delete();
            }
            $costAllocationIds = DB::table('employee_project_cost_allocations')->whereIn('tcr_entry_id', $this->created['tcr_entries'])->pluck('id')
                ->merge($this->created['cost_allocations'])->unique()->values()->all();
            if ($costAllocationIds !== []) {
                DB::table('audit_logs')->where('entity_type', 'employee_project_cost_allocation')->whereIn('entity_id', $costAllocationIds)->delete();
                foreach (DB::table('employee_project_cost_allocations')->whereIn('id', $costAllocationIds)->orderByDesc('allocation_version')->pluck('id') as $allocationId) {
                    DB::table('employee_project_cost_allocations')->where('id', $allocationId)->delete();
                }
            }
            if ($this->created['tcr_approvals'] !== []) {
                DB::table('tcr_approvals')->whereIn('id', $this->created['tcr_approvals'])->delete();
            }
            if ($this->created['tcr_entries'] !== []) {
                DB::table('tcr_entries')->whereIn('id', $this->created['tcr_entries'])->delete();
            }
            if ($this->created['tcr_reports'] !== []) {
                DB::table('daily_tcr_reports')->whereIn('id', $this->created['tcr_reports'])->delete();
            }
            if ($this->created['salary_records'] !== []) {
                DB::table('employee_salary_components')->whereIn('employee_salary_record_id', $this->created['salary_records'])->delete();
                DB::table('employee_salary_records')->whereIn('id', $this->created['salary_records'])->delete();
            }
            if ($this->created['salary_components'] !== []) {
                DB::table('salary_components')->whereIn('id', $this->created['salary_components'])->delete();
            }
            if ($this->created['employees'] !== []) {
                DB::table('employees')->whereIn('id', $this->created['employees'])->delete();
            }
            if ($this->created['designations'] !== []) {
                DB::table('designations')->whereIn('id', $this->created['designations'])->delete();
            }
            if ($this->created['departments'] !== []) {
                DB::table('departments')->whereIn('id', $this->created['departments'])->delete();
            }
            foreach ($this->created['expenses'] as $expenseId) {
                $approvalIds = DB::table('approval_records')->where('request_type', 'project_expense')->where('request_id', $expenseId)->pluck('id');
                DB::table('approval_record_history')->whereIn('approval_record_id', $approvalIds)->delete();
                DB::table('approval_records')->whereIn('id', $approvalIds)->delete();
                DB::table('project_expense_documents')->where('project_expense_id', $expenseId)->delete();
                DB::table('project_expense_allocations')->where('project_expense_id', $expenseId)->delete();
                DB::table('project_expenses')->where('id', $expenseId)->delete();
            }
            foreach ($this->created['invoices'] as $invoiceId) {
                DB::table('project_invoice_payments')->where('project_invoice_id', $invoiceId)->where('entry_type', 'reversal')->delete();
                DB::table('project_invoice_payments')->where('project_invoice_id', $invoiceId)->delete();
                $approvalIds = DB::table('approval_records')->where('request_type', 'project_invoice')->where('request_id', $invoiceId)->pluck('id');
                DB::table('approval_record_history')->whereIn('approval_record_id', $approvalIds)->delete();
                DB::table('approval_records')->whereIn('id', $approvalIds)->delete();
                DB::table('project_invoices')->where('id', $invoiceId)->delete();
            }
            if ($this->created['projects'] !== []) {
                DB::table('audit_logs')->whereIn('entity_id', $this->created['expenses'])->where('entity_type', 'project_expense')->delete();
                DB::table('audit_logs')->whereIn('entity_id', $this->created['invoices'])->where('entity_type', 'project_invoice')->delete();
                DB::table('audit_logs')->whereIn('actor_user_id', $this->created['users'])->delete();
                DB::table('audit_logs')->whereIn('entity_id', $this->created['projects'])->whereIn('entity_type', ['project', 'project_expense', 'project_invoice'])->delete();
                DB::table('project_revenue_records')->whereIn('project_id', $this->created['projects'])->delete();
                DB::table('projects')->whereIn('id', $this->created['projects'])->delete();
            }
            if ($this->created['categories'] !== []) {
                DB::table('expense_categories')->whereIn('id', $this->created['categories'])->delete();
            }
            if ($this->created['users'] !== []) {
                DB::table('model_has_roles')->whereIn('model_id', $this->created['users'])->where('model_type', (new User)->getMorphClass())->delete();
                DB::table('users')->whereIn('id', $this->created['users'])->delete();
            }
            DB::setDefaultConnection($this->previousConnection ?? 'sqlite');
            DB::purge(self::CONNECTION);
        }
        parent::tearDown();
    }

    public function test_partial_payments_are_idempotent_and_do_not_overpay(): void
    {
        $project = $this->project();
        $invoice = $this->invoice($project, '100.00');
        $service = app(ProjectFinanceService::class);
        $payload = ['amount' => '60.00', 'paid_on' => '2026-12-01', 'idempotency_key' => (string) Str::uuid()];
        $first = $service->recordPayment($this->actor(), $invoice, $payload);
        $again = $service->recordPayment($this->actor(), $invoice, $payload);
        self::assertSame($first->getKey(), $again->getKey());
        self::assertSame('partially_paid', $invoice->fresh()->status);
        try {
            $service->recordPayment($this->actor(), $invoice, ['amount' => '50.01', 'paid_on' => '2026-12-02', 'idempotency_key' => (string) Str::uuid()]);
            self::fail('An overpayment must be rejected.');
        } catch (ValidationException) {
            self::assertSame(1, ProjectInvoicePayment::query()->where('project_invoice_id', $invoice->getKey())->count());
        }
        $report = $service->report($this->actor(), $project);
        self::assertSame('100.00', $report['invoiced_revenue']);
        self::assertSame('60.00', $report['cash_received']);
        self::assertSame('40.00', $report['outstanding_receivables']);

        $reversal = $service->reversePayment($this->actor(), $invoice, (int) $first->getKey(), 'Correct duplicate receipt');
        self::assertSame('reversal', $reversal->entry_type);
        self::assertSame('issued', $invoice->fresh()->status);
        $reconciled = $service->report($this->actor(), $project);
        self::assertSame('0.00', $reconciled['cash_received']);
        self::assertSame('100.00', $reconciled['outstanding_receivables']);
        $this->expectException(ConflictHttpException::class);
        $service->reversePayment($this->actor(), $invoice, (int) $first->getKey(), 'Repeated reversal');
    }

    public function test_financial_expense_approval_uses_central_history_and_prevents_self_approval(): void
    {
        $project = $this->project();
        $categoryId = DB::table('expense_categories')->insertGetId([
            'code' => 'TEST_'.Str::upper(Str::random(10)), 'name' => 'Isolated test category '.Str::random(6),
            'cost_class' => 'other', 'allocation_method' => 'direct', 'approval_required' => true, 'status' => 'active',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->created['categories'][] = $categoryId;
        $expense = app(ProjectFinanceService::class)->submitExpense($this->actor(), (int) $project->getKey(), [
            'expense_category_id' => $categoryId, 'description' => 'Synthetic project expense', 'expense_date' => '2026-12-01',
            'amount' => '12.50',
        ]);
        $this->created['expenses'][] = (int) $expense->getKey();

        try {
            app(ProjectFinanceService::class)->decideApproval($this->actor(), 'finance_expense', (int) $expense->getKey(), 'approved', 'Self-approval attempt');
            self::fail('A submitter must not approve their own finance request.');
        } catch (ConflictHttpException) {
            self::assertSame('pending', $expense->fresh()->approval_status);
        }

        $reviewer = $this->user();
        $this->setWorkspace($reviewer);
        app(ProjectFinanceService::class)->decideApproval($reviewer, 'finance_expense', (int) $expense->getKey(), 'approved', 'Reviewed synthetic expense');
        self::assertSame('approved', $expense->fresh()->approval_status);
        self::assertSame('approved', DB::table('approval_records')->where('request_type', 'project_expense')->where('request_id', $expense->getKey())->value('decision'));
        self::assertSame(2, DB::table('approval_record_history')->whereIn('approval_record_id', DB::table('approval_records')->select('id')->where('request_type', 'project_expense')->where('request_id', $expense->getKey()))->count());
        $report = app(ProjectFinanceService::class)->report($reviewer, $project);
        self::assertSame('0.00', $report['earned_revenue']);
        self::assertSame('12.50', $report['other_expenses']);
        self::assertSame('12.50', $report['total_project_cost']);
        self::assertSame('-12.50', $report['profit']);
        self::assertSame('not_applicable_zero_earned_revenue', $report['profit_margin_status']);
    }

    public function test_failed_document_audit_rolls_back_metadata_and_removes_private_file(): void
    {
        $project = $this->project();
        $categoryId = DB::table('expense_categories')->insertGetId([
            'code' => 'TEST_'.Str::upper(Str::random(10)), 'name' => 'Isolated document category',
            'cost_class' => 'other', 'allocation_method' => 'direct', 'approval_required' => true, 'status' => 'active',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->created['categories'][] = $categoryId;
        $actor = $this->actor();
        $expense = app(ProjectFinanceService::class)->submitExpense($actor, (int) $project->getKey(), [
            'expense_category_id' => $categoryId, 'description' => 'Synthetic document expense',
            'expense_date' => '2026-12-01', 'amount' => '12.50',
        ]);
        $this->created['expenses'][] = (int) $expense->getKey();
        Storage::fake('local');
        $audit = \Mockery::mock(OrganizationAudit::class);
        $audit->shouldReceive('record')->once()->andThrow(new \RuntimeException('Synthetic audit failure'));
        $service = new ProjectFinanceService(app(ProjectFinanceAuthorization::class), $audit, app(NotificationPublisher::class));

        try {
            $service->storeExpenseDocument($actor, $expense, UploadedFile::fake()->create('receipt.pdf', 1, 'application/pdf'));
            self::fail('An audit failure must reject the document upload.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Synthetic audit failure', $exception->getMessage());
        }
        self::assertSame(0, DB::table('project_expense_documents')->where('project_expense_id', $expense->getKey())->count());
        self::assertSame([], Storage::disk('local')->allFiles('project-finance/expenses/'.(int) $expense->getKey()));
    }

    public function test_concurrent_invoice_receipts_cannot_exceed_the_invoice_total(): void
    {
        $project = $this->project();
        $invoice = $this->invoice($project, '100.00');
        $userId = (int) $this->actor()->getKey();
        $worker = <<<'PHP'
        try {
            require getcwd().'/vendor/autoload.php';
            $app = require getcwd().'/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config(['database.connections.finance_concurrency' => [
                'driver' => 'mysql', 'url' => null, 'host' => getenv('ORG_TEST_DB_HOST'), 'port' => getenv('ORG_TEST_DB_PORT'),
                'database' => getenv('ORG_TEST_DB_DATABASE'), 'username' => getenv('ORG_TEST_DB_USERNAME'),
                'password' => getenv('ORG_TEST_DB_PASSWORD'), 'unix_socket' => '', 'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true, 'engine' => 'InnoDB',
                'timezone' => '+00:00', 'options' => [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
            ]]);
            Illuminate\Support\Facades\DB::setDefaultConnection('finance_concurrency');
            $actor = App\Models\User::query()->findOrFail((int) $argv[2]);
            $role = $actor->roles()->where('name', 'Admin')->firstOrFail();
            app('request')->attributes->set('workspace.user_id', (int) $actor->getKey());
            app('request')->attributes->set('workspace.role_id', (int) $role->getKey());
            app('request')->attributes->set('workspace.role_name', 'Admin');
            app('request')->attributes->set('workspace.invalidated', false);
            $invoice = App\Models\ProjectInvoice::query()->findOrFail((int) $argv[1]);
            app(App\Services\Projects\ProjectFinanceService::class)->recordPayment($actor, $invoice, [
                'amount' => '70.00', 'paid_on' => '2026-12-02', 'idempotency_key' => 'concurrent-payment-'.$argv[3],
            ]);
            echo 'recorded';
        } catch (Illuminate\Validation\ValidationException|Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
            echo 'rejected';
        } catch (Throwable $error) {
            fwrite(STDERR, 'worker_error:'.$error::class);
            echo 'error';
            exit(2);
        }
        PHP;
        $workers = [];
        foreach ([1, 2] as $index) {
            $pipes = [];
            $environment = [
                'SystemRoot' => getenv('SystemRoot') ?: '', 'PATH' => getenv('PATH') ?: '',
                'APP_KEY' => (string) getenv('APP_KEY'),
                'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '',
                'APP_CONFIG_CACHE' => getenv('APP_CONFIG_CACHE') ?: '',
                'ORG_TEST_DB_USERNAME' => (string) getenv('ORG_TEST_DB_USERNAME'),
                'ORG_TEST_DB_HOST' => (string) getenv('ORG_TEST_DB_HOST'),
                'ORG_TEST_DB_PORT' => (string) getenv('ORG_TEST_DB_PORT'),
                'ORG_TEST_DB_DATABASE' => (string) getenv('ORG_TEST_DB_DATABASE'),
                'ORG_TEST_DB_PASSWORD' => (string) getenv('ORG_TEST_DB_PASSWORD'),
                'ORG_TEST_DB_SSL_CA' => (string) getenv('ORG_TEST_DB_SSL_CA'),
            ];
            $process = proc_open([PHP_BINARY, '-r', $worker, (string) $invoice->getKey(), (string) $userId, 'concurrent-payment-'.$index], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $environment);
            self::assertIsResource($process);
            fclose($pipes[0]);
            $workers[] = [$process, $pipes];
        }
        $results = [];
        foreach ($workers as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            self::assertSame(0, $exit, 'Concurrent worker failed without printing its connection details: '.$stderr);
            $results[] = trim((string) $stdout);
        }
        sort($results);
        self::assertSame(['recorded', 'rejected'], $results);
        self::assertSame('70.00', (string) DB::table('project_invoice_payments')->where('project_invoice_id', $invoice->getKey())->sum('amount'));
    }

    public function test_finance_tables_have_traceability_constraints_and_indexed_lookup_plans(): void
    {
        $db = DB::connection(self::CONNECTION);
        $this->assertGreaterThanOrEqual(4, (int) $db->scalar("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'employee_project_cost_allocations' AND column_name IN ('salary_record_id','monthly_employer_cost','cost_basis_hours','tcr_report_id','allocation_version','supersedes_allocation_id')"));
        self::assertTrue($db->getSchemaBuilder()->hasColumn('project_invoice_payments', 'idempotency_key'));
        self::assertTrue($db->getSchemaBuilder()->hasColumn('project_revenue_records', 'reverses_revenue_record_id'));
        self::assertTrue($db->getSchemaBuilder()->hasIndex('project_invoice_payments', 'invoice_payment_idempotency_unique'));
        self::assertTrue($db->getSchemaBuilder()->hasIndex('project_invoice_payments', 'invoice_payment_reversal_unique'));
        self::assertTrue($db->getSchemaBuilder()->hasForeignKey('project_invoice_payments', 'invoice_payment_reversal_invoice_fk'));
        self::assertTrue($db->getSchemaBuilder()->hasForeignKey('project_revenue_records', 'project_revenue_reversal_fk'));
        self::assertTrue($db->getSchemaBuilder()->hasForeignKey('employee_project_cost_allocations', 'employee_cost_salary_identity_fk'));
        self::assertTrue($db->getSchemaBuilder()->hasForeignKey('employee_project_cost_allocations', 'employee_cost_tcr_report_identity_fk'));
        self::assertSame(6, (int) $db->table('information_schema.columns')->where('table_schema', $db->getDatabaseName())
            ->where('table_name', 'project_expense_documents')->where('column_name', 'created_at')->value('datetime_precision'));
        self::assertSame('InnoDB', $db->table('information_schema.tables')->where('table_schema', $db->getDatabaseName())
            ->where('table_name', 'project_expense_documents')->value('engine'));
        self::assertSame('utf8mb4_unicode_ci', $db->table('information_schema.tables')->where('table_schema', $db->getDatabaseName())
            ->where('table_name', 'project_expense_documents')->value('table_collation'));
        self::assertTrue($db->table('information_schema.table_constraints')->where('constraint_schema', $db->getDatabaseName())
            ->where('table_name', 'employee_project_cost_allocations')->where('constraint_name', 'employee_cost_snapshot_check')->where('constraint_type', 'CHECK')->exists());
        self::assertTrue($db->table('information_schema.table_constraints')->where('constraint_schema', $db->getDatabaseName())
            ->where('table_name', 'project_expense_documents')->where('constraint_name', 'project_expense_document_size_check')->where('constraint_type', 'CHECK')->exists());
        $paymentPlan = $db->select('EXPLAIN SELECT id FROM project_invoice_payments WHERE project_invoice_id = ? AND paid_on <= ?', [1, '2026-12-31']);
        self::assertNotEmpty($paymentPlan);
        $approvalPlan = $db->select('EXPLAIN SELECT id FROM approval_records WHERE request_type = ? AND request_id = ? AND decision = ?', ['project_expense', 1, 'pending']);
        self::assertNotEmpty($approvalPlan);
    }

    public function test_finance_policy_settings_reject_direct_service_calls_without_admin_permission(): void
    {
        $actor = $this->employeeActor();
        $settings = app(FinanceSettingsService::class);
        $audit = app(OrganizationAudit::class);
        $key = 'finance.monthly_cost_basis_hours';
        $before = DB::table('system_settings')->where('setting_key', $key)->value('setting_value');

        try {
            $settings->configureMonthlyCostBasis($actor, 160, 'Unauthorized test change', $audit);
            self::fail('Direct service calls must enforce the finance policy permission.');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->getStatusCode());
        }
        self::assertSame($before, DB::table('system_settings')->where('setting_key', $key)->value('setting_value'));

        $categoryId = DB::table('expense_categories')->insertGetId([
            'code' => 'TEST_'.Str::upper(Str::random(10)), 'name' => 'Policy test category '.Str::random(6),
            'cost_class' => 'other', 'allocation_method' => 'direct', 'approval_required' => true, 'status' => 'active',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->created['categories'][] = (int) $categoryId;
        try {
            $settings->updateAllocationMethod($actor, (int) $categoryId, 'equal', 'Unauthorized test change', $audit);
            self::fail('Direct service calls must not bypass finance policy authorization.');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->getStatusCode());
        }
        self::assertSame('direct', DB::table('expense_categories')->where('id', $categoryId)->value('allocation_method'));
    }

    public function test_employee_costing_snapshots_approved_tcr_salary_and_repricing_history(): void
    {
        $actor = $this->actor();
        $project = $this->project();
        $fixture = $this->costingFixture($actor, $project);
        $settings = \Mockery::mock(FinanceSettingsService::class);
        $settings->shouldReceive('monthlyCostBasisHours')->times(3)->andReturn(160, 160, 180);
        app()->instance(FinanceSettingsService::class, $settings);
        $costing = app(EmployeeProjectCostingService::class);

        $first = $costing->allocateApprovedEntries($actor, $project, [$fixture['entry_id']]);
        self::assertCount(1, $first);
        self::assertSame('135000.00', (string) $first[0]['monthly_employer_cost']);
        self::assertSame('843.7500', (string) $first[0]['hourly_cost_rate']);
        self::assertSame('1054.69', (string) $first[0]['allocated_cost']);
        self::assertSame(160, (int) $first[0]['cost_basis_hours']);
        self::assertSame(1, (int) $first[0]['tcr_report_version']);
        self::assertSame($fixture['salary_record_id'], (int) $first[0]['salary_record_id']);

        $same = $costing->allocateApprovedEntries($actor, $project, [$fixture['entry_id']]);
        self::assertSame((int) $first[0]['id'], (int) $same[0]['id']);

        $revised = $costing->allocateApprovedEntries($actor, $project, [$fixture['entry_id']], 'Configured cost basis changed');
        self::assertCount(1, $revised);
        self::assertSame(2, (int) $revised[0]['allocation_version']);
        self::assertSame((int) $first[0]['id'], (int) $revised[0]['supersedes_allocation_id']);
        self::assertSame('937.50', (string) $revised[0]['allocated_cost']);
        self::assertSame('Configured cost basis changed', $revised[0]['adjustment_reason']);
        self::assertSame(2, EmployeeProjectCostAllocation::query()->where('tcr_entry_id', $fixture['entry_id'])->count());
        self::assertSame(0, app(ProjectFinanceService::class)->report($actor, $project)['unallocated_approved_tcr_entries']);
    }

    private function project(): Project
    {
        $actor = $this->actor();
        $id = DB::table('projects')->insertGetId([
            'project_code' => 'FINTEST_'.Str::upper(Str::random(10)), 'name' => 'Synthetic finance test',
            'created_by_user_id' => $actor->getKey(), 'currency' => 'INR', 'status' => 'active',
            'contract_value' => '0.00', 'approved_budget' => '1000.00', 'completion_percent' => 0,
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->created['projects'][] = (int) $id;

        return Project::query()->findOrFail($id);
    }

    private function invoice(Project $project, string $amount): ProjectInvoice
    {
        $id = DB::table('project_invoices')->insertGetId([
            'project_id' => $project->getKey(), 'created_by_user_id' => $this->actor()->getKey(),
            'invoice_number' => 'FINTEST-'.Str::upper(Str::random(10)), 'issued_on' => '2026-12-01',
            'amount_before_tax' => $amount, 'tax_amount' => '0.00', 'currency' => 'INR', 'status' => 'issued',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->created['invoices'][] = (int) $id;

        return ProjectInvoice::query()->findOrFail($id);
    }

    private function actor(): User
    {
        if ($this->actor !== null) {
            return $this->actor;
        }
        $this->actor = User::factory()->create();
        $this->created['users'][] = (int) $this->actor->getKey();
        DB::table('users')->where('id', $this->actor->getKey())->update(['account_status' => 'active']);
        $this->actor->refresh();
        $this->actor->assignRole('Admin');
        $this->setWorkspace($this->actor);

        return $this->actor;
    }

    private function user(): User
    {
        $user = User::factory()->create();
        $this->created['users'][] = (int) $user->getKey();
        DB::table('users')->where('id', $user->getKey())->update(['account_status' => 'active']);
        $user->refresh();
        $user->assignRole('Admin');
        $this->setWorkspace($user);

        return $user;
    }

    private function employeeActor(): User
    {
        $user = User::factory()->create();
        $this->created['users'][] = (int) $user->getKey();
        DB::table('users')->where('id', $user->getKey())->update(['account_status' => 'active']);
        $user->refresh();
        $user->assignRole('Employee');
        $role = $user->roles()->where('name', 'Employee')->firstOrFail();
        app('request')->attributes->set('workspace.user_id', (int) $user->getKey());
        app('request')->attributes->set('workspace.role_id', (int) $role->getKey());
        app('request')->attributes->set('workspace.role_name', 'Employee');
        app('request')->attributes->set('workspace.invalidated', false);

        return $user;
    }

    /** @return array{entry_id:int,salary_record_id:int} */
    private function costingFixture(User $actor, Project $project): array
    {
        $now = now('UTC');
        $departmentId = (int) DB::table('departments')->insertGetId([
            'code' => 'FINTEST_DEPT_'.Str::upper(Str::random(8)), 'name' => 'Finance test department '.Str::random(8),
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->created['departments'][] = $departmentId;
        $designationId = (int) DB::table('designations')->insertGetId([
            'department_id' => $departmentId, 'code' => 'FINTEST_ROLE_'.Str::upper(Str::random(8)),
            'name' => 'Finance test designation '.Str::random(8), 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null,
        ]);
        $this->created['designations'][] = $designationId;

        $employeeUser = User::factory()->create();
        $this->created['users'][] = (int) $employeeUser->getKey();
        DB::table('users')->where('id', $employeeUser->getKey())->update(['account_status' => 'active']);
        $employeeId = (int) DB::table('employees')->insertGetId([
            'user_id' => $employeeUser->getKey(), 'designation_id' => $designationId,
            'employee_number' => 'FINTEST_'.Str::upper(Str::random(10)), 'employment_started_at' => '2026-01-01',
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->created['employees'][] = $employeeId;

        $salaryComponentId = (int) DB::table('salary_components')->insertGetId([
            'code' => 'FINTEST_CONTRIB_'.Str::upper(Str::random(8)), 'name' => 'Finance test employer contribution '.Str::random(8),
            'component_type' => 'employer_contribution', 'taxable' => false, 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->created['salary_components'][] = $salaryComponentId;
        $salaryRecordId = (int) DB::table('employee_salary_records')->insertGetId([
            'employee_id' => $employeeId, 'created_by_user_id' => $actor->getKey(), 'effective_from' => '2026-01-01',
            'pay_frequency' => 'monthly', 'gross_amount' => '134000.00', 'currency' => 'INR', 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->created['salary_records'][] = $salaryRecordId;
        DB::table('employee_salary_components')->insert([
            'employee_salary_record_id' => $salaryRecordId, 'employee_id' => $employeeId,
            'salary_component_id' => $salaryComponentId, 'amount' => '1000.00', 'currency' => 'INR',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $reportId = (int) DB::table('daily_tcr_reports')->insertGetId([
            'employee_id' => $employeeId, 'submitted_by_user_id' => $employeeUser->getKey(), 'work_date' => '2026-12-01',
            'work_timezone' => 'Asia/Kolkata', 'version' => 1, 'status' => 'approved',
            'submitted_at_utc' => $now, 'approved_at_utc' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->created['tcr_reports'][] = $reportId;
        $entryId = (int) DB::table('tcr_entries')->insertGetId([
            'daily_tcr_report_id' => $reportId, 'employee_id' => $employeeId, 'project_id' => $project->getKey(),
            'entry_number' => 1, 'work_description' => 'Synthetic approved finance costing work', 'duration_minutes' => 75,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->created['tcr_entries'][] = $entryId;
        $approvalId = (int) DB::table('tcr_approvals')->insertGetId([
            'daily_tcr_report_id' => $reportId, 'reviewed_by_user_id' => $actor->getKey(), 'decision_number' => 1,
            'decision' => 'approved', 'reported_minutes_before' => 75, 'reported_minutes_after' => 75,
            'decided_at_utc' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->created['tcr_approvals'][] = $approvalId;

        return ['entry_id' => $entryId, 'salary_record_id' => $salaryRecordId];
    }

    private function setWorkspace(User $user): void
    {
        $role = $user->roles()->where('name', 'Admin')->firstOrFail();
        foreach (['finance.revenue.manage', 'finance.expenses.submit', 'finance.approvals.review', 'finance.organization.view', 'finance.employee-costs.manage', 'finance.policy.manage'] as $name) {
            $permission = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->first();
            if ($permission === null) {
                $permissionId = (int) DB::table('permissions')->insertGetId([
                    'name' => $name, 'guard_name' => 'web', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
                $this->createdPermissions[] = $permissionId;
            } else {
                $permissionId = (int) $permission->id;
            }
            if (! DB::table('role_has_permissions')->where('role_id', $role->getKey())->where('permission_id', $permissionId)->exists()) {
                DB::table('role_has_permissions')->insert(['role_id' => $role->getKey(), 'permission_id' => $permissionId]);
                $this->createdRolePermissions[] = [(int) $role->getKey(), $permissionId];
            }
        }
        app('request')->attributes->set('workspace.user_id', (int) $user->getKey());
        app('request')->attributes->set('workspace.role_id', (int) $role->getKey());
        app('request')->attributes->set('workspace.role_name', 'Admin');
        app('request')->attributes->set('workspace.invalidated', false);
    }
}
