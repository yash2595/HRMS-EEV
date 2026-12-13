<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProjectFinanceComplianceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
    }

    private function createSchema(): void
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
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('employee_number')->unique();
            $table->string('full_name');
            $table->string('official_email')->unique();
            $table->string('status')->default('active');
            $table->timestamp('employment_ended_at')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_onboarding_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedInteger('submission_version')->default(1);
            $table->string('status')->default('approved');
            $table->timestamps();
        });
        Schema::create('system_access_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('session_fingerprint')->nullable();
            $table->timestamp('logged_in_at_utc')->nullable();
            $table->timestamp('logged_out_at_utc')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('teams', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('status')->default('active');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('team_members', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('active');
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->string('project_code', 48)->unique();
            $table->string('name', 190);
            $table->string('client_or_partner', 190)->default('Client');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('project_manager_employee_id');
            $table->unsignedBigInteger('created_by_user_id')->default(1);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->string('status', 24)->default('active');
            $table->string('priority', 24)->default('normal');
            $table->unsignedTinyInteger('completion_percent')->default(40);
            $table->decimal('contract_value', 16, 2)->nullable();
            $table->decimal('approved_budget', 16, 2)->nullable();
            $table->decimal('expected_revenue', 16, 2)->nullable();
            $table->string('currency', 8)->default('INR');
            $table->timestamps();
        });
        Schema::create('project_members', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('team_id');
            $table->string('project_role', 80)->default('Member');
            $table->string('status', 24)->default('active');
            $table->timestamp('effective_from_utc');
            $table->timestamp('effective_to_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('vendors', function (Blueprint $table): void {
            $table->id();
            $table->string('vendor_code', 48)->unique();
            $table->string('name', 190);
            $table->string('contact_name', 160)->nullable();
            $table->string('email', 254)->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('project_revenue_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('recorded_by_user_id');
            $table->string('revenue_type');
            $table->decimal('amount', 16, 2);
            $table->string('currency', 3)->default('INR');
            $table->date('recognized_on');
            $table->string('reference', 120)->nullable();
            $table->text('description')->nullable();
            $table->string('status')->default('pending');
            $table->string('financial_bucket')->nullable();
            $table->string('amount_direction')->default('credit');
            $table->unsignedBigInteger('reverses_revenue_record_id')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('project_invoices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('created_by_user_id');
            $table->string('invoice_number', 80);
            $table->date('issued_on');
            $table->date('due_on')->nullable();
            $table->decimal('amount_before_tax', 16, 2);
            $table->decimal('tax_amount', 16, 2)->default(0);
            $table->string('currency', 3)->default('INR');
            $table->string('status')->default('pending_approval');
            $table->string('storage_key', 512)->nullable();
            $table->softDeletes();
            $table->timestamps();
            $table->unique(['project_id', 'invoice_number']);
        });
        Schema::create('project_invoice_payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_invoice_id');
            $table->unsignedBigInteger('recorded_by_user_id');
            $table->date('paid_on');
            $table->decimal('amount', 16, 2);
            $table->string('currency', 3)->default('INR');
            $table->string('payment_reference', 120)->nullable();
            $table->text('notes')->nullable();
            $table->string('idempotency_key')->unique();
            $table->string('entry_type')->default('receipt');
            $table->unsignedBigInteger('reverses_payment_id')->nullable();
            $table->timestamps();
        });
        Schema::create('expense_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 48)->unique();
            $table->string('name', 120)->unique();
            $table->string('cost_class');
            $table->string('allocation_method')->default('direct');
            $table->boolean('approval_required')->default(true);
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('project_expenses', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('expense_category_id');
            $table->unsignedBigInteger('vendor_id')->nullable();
            $table->unsignedBigInteger('requested_by_user_id');
            $table->unsignedBigInteger('approved_by_user_id')->nullable();
            $table->string('description', 500);
            $table->string('vendor_invoice_number', 100)->nullable();
            $table->date('expense_date');
            $table->date('paid_on')->nullable();
            $table->decimal('amount', 16, 2);
            $table->string('currency', 3)->default('INR');
            $table->string('approval_status')->default('pending');
            $table->string('payment_status')->default('unpaid');
            $table->string('storage_key', 512)->nullable();
            $table->softDeletes();
            $table->timestamps();
            $table->unique(['vendor_id', 'vendor_invoice_number']);
        });
        Schema::create('project_expense_allocations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_expense_id');
            $table->unsignedBigInteger('project_id');
            $table->decimal('allocated_amount', 16, 2);
            $table->string('currency', 3)->default('INR');
            $table->string('allocation_method');
            $table->unsignedBigInteger('allocated_by_user_id');
            $table->timestamp('allocated_at_utc');
            $table->timestamps();
        });
        Schema::create('finance_period_locks', function (Blueprint $table): void {
            $table->id();
            $table->string('period_month', 7)->unique();
            $table->unsignedBigInteger('locked_by_user_id');
            $table->string('reason', 1000);
            $table->timestamp('locked_at_utc');
            $table->timestamps();
        });
        Schema::create('daily_tcr_reports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->date('work_date');
            $table->string('status')->default('approved');
            $table->unsignedInteger('version')->default(1);
            $table->unsignedBigInteger('supersedes_report_id')->nullable();
            $table->timestamps();
        });
        Schema::create('tcr_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('daily_tcr_report_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('project_id');
            $table->unsignedInteger('entry_number')->default(1);
            $table->unsignedInteger('duration_minutes');
            $table->timestamps();
        });
        Schema::create('employee_project_cost_allocations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tcr_entry_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('project_id');
            $table->unsignedInteger('approved_minutes');
            $table->decimal('hourly_cost_rate', 16, 4);
            $table->decimal('allocated_cost', 16, 2);
            $table->string('currency', 3)->default('INR');
            $table->unsignedInteger('calculation_version')->default(1);
            $table->timestamp('calculated_at_utc');
            $table->unsignedInteger('allocation_version')->default(1);
            $table->unsignedBigInteger('supersedes_allocation_id')->nullable();
            $table->unsignedBigInteger('salary_record_id')->nullable();
            $table->decimal('monthly_employer_cost', 16, 2)->nullable();
            $table->unsignedInteger('cost_basis_hours')->nullable();
            $table->unsignedBigInteger('tcr_report_id')->nullable();
            $table->unsignedInteger('tcr_report_version')->nullable();
            $table->string('adjustment_reason')->nullable();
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
            $table->json('decision_metadata')->nullable();
            $table->timestamp('requested_at_utc');
            $table->timestamp('decided_at_utc')->nullable();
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
            $table->string('to_decision');
            $table->text('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at_utc');
            $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_role')->nullable();
            $table->string('action');
            $table->string('entity_type');
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('occurred_at_utc')->nullable();
            $table->timestamps();
        });
        Schema::create('notification_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key');
            $table->string('status')->default('active');
            $table->unsignedInteger('version')->default(1);
            $table->boolean('enabled')->default(true);
            $table->json('channels')->nullable();
            $table->timestamps();
        });
        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('event_key');
            $table->string('channel')->default('in_app');
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->string('notifiable_type');
            $table->unsignedBigInteger('notifiable_id');
            $table->text('data');
            $table->string('idempotency_key')->unique();
            $table->string('category')->nullable();
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('channel')->default('in_app');
            $table->string('delivery_status')->default('delivered');
            $table->timestamp('delivered_at_utc')->nullable();
            $table->timestamp('next_attempt_at_utc')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
        Schema::create('company_profiles', function (Blueprint $table): void {
            $table->id();
            $table->string('default_currency', 3)->default('INR');
            $table->string('status')->default('active');
            $table->timestamps();
        });
    }

    private function actAs(User $user, string $role): void
    {
        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($user, $role);
        Sanctum::actingAs($user->fresh(), [], 'web');
    }

    public function test_section_9_authorization_revenue_tax_vendors_fixed_allocation_drilldown_export_and_locks(): void
    {
        $adminPerms = [
            'finance.organization.view', 'finance.organization.manage', 'finance.project.view',
            'finance.revenue.manage', 'finance.invoices.manage', 'finance.expenses.submit',
            'finance.expenses.manage', 'finance.expense-allocations.manage', 'finance.approvals.review',
            'finance.employee-costs.view', 'finance.policy.manage',
        ];
        $mgrPerms = [
            'finance.project.view', 'finance.revenue.manage', 'finance.invoices.manage',
            'finance.expenses.submit', 'finance.expenses.manage', 'finance.employee-costs.view',
        ];
        foreach (array_unique($adminPerms) as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $adminRole = Role::findOrCreate('Admin', 'web');
        $adminRole->syncPermissions($adminPerms);
        $mgrRole = Role::findOrCreate('Manager', 'web');
        $mgrRole->syncPermissions($mgrPerms);
        $empRole = Role::findOrCreate('Employee', 'web');
        $empRole->syncPermissions([]);
        Role::findOrCreate('Team Leader', 'web');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $adminUser = User::factory()->create(['email' => 'finadmin@example.com', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $adminUser->assignRole($adminRole);
        $adminEmp = DB::table('employees')->insertGetId(['user_id' => $adminUser->id, 'employee_number' => 'EMP-A1', 'full_name' => 'Finance Admin', 'official_email' => 'finadmin@example.com']);

        $mgrUser = User::factory()->create(['email' => 'finmgr@example.com', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $mgrUser->assignRole($mgrRole);
        $mgrEmp = DB::table('employees')->insertGetId(['user_id' => $mgrUser->id, 'employee_number' => 'EMP-M1', 'full_name' => 'Proj Mgr', 'official_email' => 'finmgr@example.com']);

        $otherMgrUser = User::factory()->create(['email' => 'other@example.com', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $otherMgrUser->assignRole($mgrRole);
        $otherMgrEmp = DB::table('employees')->insertGetId(['user_id' => $otherMgrUser->id, 'employee_number' => 'EMP-M2', 'full_name' => 'Other Mgr', 'official_email' => 'other@example.com']);

        $empUser = User::factory()->create(['email' => 'emp@example.com', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $empUser->assignRole($empRole);
        $empId = DB::table('employees')->insertGetId(['user_id' => $empUser->id, 'employee_number' => 'EMP-E1', 'full_name' => 'Team Member', 'official_email' => 'emp@example.com']);

        foreach ([$adminEmp, $mgrEmp, $otherMgrEmp, $empId] as $eid) {
            DB::table('employee_onboarding_records')->insert(['employee_id' => $eid, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        }

        $p1 = DB::table('projects')->insertGetId([
            'project_code' => 'FIN-01', 'name' => 'Finance Project 1', 'project_manager_employee_id' => $mgrEmp,
            'contract_value' => '100000.00', 'approved_budget' => '40000.00', 'completion_percent' => 45,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $p2 = DB::table('projects')->insertGetId([
            'project_code' => 'FIN-02', 'name' => 'Finance Project 2', 'project_manager_employee_id' => $otherMgrEmp,
            'contract_value' => '50000.00', 'approved_budget' => '20000.00', 'completion_percent' => 10,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Even if empId is a member of p1, they cannot view project financials (403)
        DB::table('project_members')->insert([
            'project_id' => $p1, 'employee_id' => $empId, 'team_id' => 1, 'status' => 'active',
            'effective_from_utc' => CarbonImmutable::now('UTC')->subDay(),
        ]);
        $this->actAs($empUser, 'Employee');
        $this->getJson("/api/v1/projects/{$p1}/finance")->assertStatus(403);

        // Non-owner manager receives 403 on p1
        $this->actAs($otherMgrUser, 'Manager');
        $this->getJson("/api/v1/projects/{$p1}/finance")->assertStatus(403);

        // Seed 6 fixed categories + vendor category
        $now = CarbonImmutable::now('UTC');
        $rentCatId = DB::table('expense_categories')->insertGetId([
            'code' => 'FIXED_OFFICE_RENT', 'name' => 'Office Rent', 'cost_class' => 'fixed',
            'allocation_method' => 'by_revenue_share', 'approval_required' => true, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $vendorCatId = DB::table('expense_categories')->insertGetId([
            'code' => 'VENDOR_EXPENSE', 'name' => 'Vendor expenses', 'cost_class' => 'vendor',
            'allocation_method' => 'direct', 'approval_required' => true, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);

        // Manager creates vendor, submits earned revenue & auto-taxed invoice
        $this->actAs($mgrUser, 'Manager');
        $vendorId = $this->postJson('/api/v1/finance/vendors', [
            'vendor_code' => 'VND-01', 'name' => 'Cloud Host Ltd',
        ])->assertStatus(201)->json('data.id');

        $revId = $this->postJson("/api/v1/projects/{$p1}/finance/revenue-records", [
            'revenue_type' => 'earned', 'amount' => '60000.00', 'recognized_on' => '2026-11-10', 'description' => 'Milestone 1',
        ])->assertStatus(201)->json('data.id');

        $invId = $this->postJson("/api/v1/projects/{$p1}/finance/invoices", [
            'invoice_number' => 'INV-1001', 'issued_on' => '2026-11-12', 'amount_before_tax' => '50000.00',
        ])->assertStatus(201)->assertJsonPath('data.tax_amount', '9000.00')->json('data.id');

        // Vendor bill & duplicate invoice check
        $expId = $this->postJson('/api/v1/finance/expenses', [
            'project_id' => $p1, 'expense_category_id' => $vendorCatId, 'vendor_id' => $vendorId,
            'vendor_invoice_number' => 'V-900', 'expense_date' => '2026-11-15', 'amount' => '15000.00',
            'description' => 'Cloud hosting',
        ])->assertStatus(201)->json('data.id');

        $this->postJson('/api/v1/finance/expenses', [
            'project_id' => $p1, 'expense_category_id' => $vendorCatId, 'vendor_id' => $vendorId,
            'vendor_invoice_number' => 'V-900', 'expense_date' => '2026-11-16', 'amount' => '1000.00',
            'description' => 'Duplicate',
        ])->assertStatus(409);

        // Admin approves revenue, invoice, vendor bill & submits/allocates shared fixed expense (by_revenue_share: 100k vs 50k => 2/3 & 1/3)
        $this->actAs($adminUser, 'Admin');
        $this->postJson("/api/v1/approvals/finance_revenue/{$revId}/decision", ['decision' => 'approved', 'reason' => 'Verified'])->assertStatus(200);
        $this->postJson("/api/v1/approvals/finance_invoice/{$invId}/decision", ['decision' => 'approved', 'reason' => 'Verified'])->assertStatus(200);
        $this->postJson("/api/v1/approvals/finance_expense/{$expId}/decision", ['decision' => 'approved', 'reason' => 'Verified'])->assertStatus(200);

        // Vendor bill payment update
        $this->patchJson("/api/v1/finance/expenses/{$expId}/payment", [
            'payment_status' => 'paid', 'paid_on' => '2026-11-20', 'reason' => 'NEFT settled',
        ])->assertStatus(200)->assertJsonPath('data.payment_status', 'paid');

        // Partial invoice payment (30,000 of 59,000)
        $this->postJson("/api/v1/projects/{$p1}/finance/invoices/{$invId}/payments", [
            'amount' => '30000.00', 'paid_on' => '2026-11-22', 'idempotency_key' => 'pay-test-key-0000001',
        ])->assertStatus(201);

        // Shared fixed expense 10,000.00 allocated by_revenue_share (p1=100k, p2=50k => 6666.66 + 3333.34 = 10000.00)
        $sharedId = $this->postJson('/api/v1/finance/expenses', [
            'project_id' => null, 'expense_category_id' => $rentCatId,
            'expense_date' => '2026-11-25', 'amount' => '10000.00', 'description' => 'Nov Office Rent',
        ])->assertStatus(201)->json('data.id');
        // Second Finance Admin approves (self-approval blocked)
        $reviewerUser = User::factory()->create(['email' => 'finreviewer@example.com', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $reviewerUser->assignRole($adminRole);
        $revEmp = DB::table('employees')->insertGetId(['user_id' => $reviewerUser->id, 'employee_number' => 'EMP-A2', 'full_name' => 'Finance Reviewer', 'official_email' => 'finreviewer@example.com']);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $revEmp, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        $this->actAs($reviewerUser, 'Admin');
        $this->postJson("/api/v1/approvals/finance_expense/{$sharedId}/decision", ['decision' => 'approved', 'reason' => 'Approved rent'])->assertStatus(200);
        $this->actAs($adminUser, 'Admin');
        $allocs = $this->postJson("/api/v1/finance/expenses/{$sharedId}/allocations", [
            'allocations' => [['project_id' => $p1], ['project_id' => $p2]],
        ])->assertStatus(201)->json('data');
        $this->assertSame('6666.66', $allocs[0]['allocated_amount']);
        $this->assertSame('3333.34', $allocs[1]['allocated_amount']);

        // Verify report, drilldown, and CSV export consistency
        $rep = $this->getJson("/api/v1/projects/{$p1}/finance")->assertStatus(200)->json('data');
        $this->assertSame(45, $rep['work_completed_percent']);
        $this->assertSame('60000.00', $rep['earned_revenue']);
        $this->assertSame('59000.00', $rep['invoiced_revenue']);
        $this->assertSame('30000.00', $rep['cash_received']);
        $this->assertSame('29000.00', $rep['outstanding_receivables']);
        $this->assertSame('15000.00', $rep['vendor_expenses']);
        $this->assertSame('6666.66', $rep['fixed_expenses']);
        $this->assertSame('21666.66', $rep['total_project_cost']);
        $this->assertSame('38333.34', $rep['profit']);

        $det = $this->getJson("/api/v1/projects/{$p1}/finance/details")->assertStatus(200)->json('data');
        $this->assertCount(1, $det['invoices']);
        $this->assertCount(1, $det['payments']);
        $this->assertCount(1, $det['expenses']);

        $csv = $this->get("/api/v1/projects/{$p1}/finance/export")->assertStatus(200)->getContent();
        $this->assertStringContainsString('"Profit / Loss","38333.34"', $csv);
        $this->assertStringContainsString('"Outstanding Receivables","29000.00"', $csv);

        // Regression check for BUG-02: organization-wide finance report returns 200 with receivables totals
        $orgFin = $this->getJson('/api/v1/finance/reports')->assertStatus(200)->json('data');
        $this->assertCount(2, $orgFin);
        $this->assertSame('29000.00', collect($orgFin)->firstWhere('project.id', $p1)['outstanding_receivables']);
        $this->assertSame('0.00', collect($orgFin)->firstWhere('project.id', $p2)['outstanding_receivables']);

        // Lock period 2026-11 and verify new entries in 2026-11 are blocked (409)
        $this->postJson('/api/v1/finance/periods/lock', ['period_month' => '2026-11', 'reason' => 'Month-end close'])->assertStatus(201);
        $this->postJson("/api/v1/projects/{$p1}/finance/invoices", [
            'invoice_number' => 'INV-1002', 'issued_on' => '2026-11-28', 'amount_before_tax' => '1000.00',
        ])->assertStatus(409);
    }
}
