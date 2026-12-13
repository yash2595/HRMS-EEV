<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\V1\AdminDashboardController;
use App\Models\User;
use App\Services\Employees\AdminDashboardService;
use App\Services\Employees\OrganizationAudit;
use App\Services\Employees\WorkspaceContext;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class AdminDashboardExportTest extends TestCase
{
    public function test_export_reads_wrapped_finance_widget_data_and_totals(): void
    {
        $actor = new User;
        $actor->forceFill(['id' => 1, 'name' => 'QA Admin', 'email' => 'qa-admin@example.test']);

        $request = Request::create('/api/v1/admin-dashboard/export', 'GET');
        $request->setUserResolver(static fn (): User => $actor);

        $workspaces = Mockery::mock(WorkspaceContext::class);
        $workspaces->shouldReceive('activeWorkspace')->once()->andReturn([
            'id' => 5,
            'name' => 'Admin',
            'permissions' => ['organization.dashboard.view', 'finance.organization.view'],
        ]);

        $dashboard = Mockery::mock(AdminDashboardService::class);
        $dashboard->shouldReceive('dashboard')->once()->with($actor, Mockery::type('array'), true)->andReturn([
            'generated_at_utc' => '2026-12-10T00:00:00Z',
            'filters' => ['from' => '2026-12-01', 'to' => '2026-12-31'],
            'finance' => [
                'availability' => 'available',
                'data' => [
                    'reporting_currency' => 'INR',
                    'totals' => [
                        'earned_revenue' => '1500.00',
                        'employee_cost' => '300.00',
                        'fixed_expenses' => '100.00',
                        'vendor_expenses' => '200.00',
                        'other_expenses' => '50.00',
                        'total_project_cost' => '650.00',
                        'profit' => '850.00',
                    ],
                    'table' => [
                        'data' => [[
                            'project' => ['code' => 'QA-PRJ-1', 'name' => 'QA Audit Project'],
                            'currency' => 'INR',
                            'earned_revenue' => '1500.00',
                            'employee_cost' => '300.00',
                            'fixed_expenses' => '100.00',
                            'vendor_expenses' => '200.00',
                            'other_expenses' => '50.00',
                            'total_project_cost' => '650.00',
                            'profit' => '850.00',
                        ]],
                    ],
                ],
            ],
        ]);

        $audit = Mockery::mock(OrganizationAudit::class);
        $audit->shouldReceive('record')->once()->with(
            $actor,
            'organization.dashboard.finance.exported',
            'organization_dashboard_export',
            null,
            null,
            Mockery::on(static fn (array $meta): bool => $meta['row_count'] === 1 && $meta['reporting_currency'] === 'INR'),
        );

        $response = (new AdminDashboardController)->export($request, $workspaces, $dashboard, $audit);

        $this->assertSame(200, $response->getStatusCode());
        $csv = (string) $response->getContent();
        $this->assertStringContainsString('QA-PRJ-1 · QA Audit Project', $csv);
        $this->assertStringContainsString('Company totals', $csv);
        $this->assertStringContainsString('INR 850.00', $csv);
    }
}
