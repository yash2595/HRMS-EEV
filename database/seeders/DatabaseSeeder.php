<?php

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $roles = [];

        foreach (['Employee', 'Team Leader', 'Manager', 'HR', 'Admin'] as $name) {
            $roles[$name] = Role::query()->firstOrCreate([
                'name' => $name,
                'guard_name' => 'web',
            ]);
        }

        $permissionsByRole = [
            'Employee' => [
                'official-duty.requests.manage-own',
                'projects.view.own',
                'projects.tasks.progress.own',
                'overtime.requests.manage-own',
                'wfh.requests.manage-own',
                'employees.reporting.view',
                'attendance.sessions.manage-own',
                'attendance.work-summary.submit-own',
                'attendance.history.view-own',
                'attendance.history.export-own',
                'attendance.corrections.manage-own',
                'desktop.devices.manage-own',
                'desktop.presence.view-own',
            ],
            'Team Leader' => [
                'leave.applications.review.direct',
                'meetings.manage.team',
                'calendar.view.team',
                'performance.manage.team',
                'performance.review.team',
                'performance.records.manage.team',
                'incentives.request.team',
                'tcr.review.team',
                'official-duty.requests.manage-own',
                'official-duty.requests.assign',
                'official-duty.requests.decide',
                'finance.project.view',
                'projects.view.own',
                'projects.view.team',
                'projects.manage.team',
                'projects.members.allocate',
                'projects.tasks.progress.own',
                'projects.tasks.manage',
                'projects.tasks.review',
                'projects.dashboard.team',
                'overtime.requests.manage-own',
                'overtime.requests.review.team',
                'wfh.requests.manage-own',
                'wfh.requests.decide',
                'schedules.manage.team',
                'employees.team-members.view',
                'employees.reporting.view',
                'employees.chart.view',
                'biometric.mappings.manage.team',
                'attendance.import.team',
                'attendance.sessions.manage-own',
                'attendance.work-summary.submit-own',
                'attendance.history.view-own',
                'attendance.history.view.team',
                'attendance.history.export-own',
                'attendance.history.export.team',
                'attendance.corrections.manage-own',
                'attendance.corrections.review.team',
                'desktop.devices.manage-own',
                'desktop.devices.manage.team',
                'desktop.presence.view-own',
                'desktop.presence.view.team',
            ],
            'Manager' => [
                'leave.applications.review.direct',
                'meetings.manage.team',
                'calendar.view.team',
                'performance.manage.team',
                'performance.review.team',
                'performance.records.manage.team',
                'incentives.request.team',
                'tcr.review.direct',
                'official-duty.requests.manage-own',
                'official-duty.requests.assign',
                'official-duty.requests.decide',
                'finance.project.view',
                'finance.expenses.submit',
                'projects.view.own',
                'projects.view.assigned',
                'projects.create',
                'projects.manage.assigned',
                'projects.members.allocate',
                'projects.tasks.progress.own',
                'projects.tasks.manage',
                'projects.tasks.review',
                'projects.dashboard.team',
                'overtime.requests.manage-own',
                'overtime.requests.review.direct',
                'employees.invite',
                'wfh.requests.manage-own',
                'wfh.requests.decide',
                'schedules.manage.department',
                'employees.team-members.view',
                'employees.team-members.manage',
                'employees.reporting.view',
                'employees.chart.view',
                'biometric.devices.manage.department',
                'biometric.mappings.manage.department',
                'attendance.import.department',
                'attendance.sessions.manage-own',
                'attendance.work-summary.submit-own',
                'attendance.history.view-own',
                'attendance.history.view.department',
                'attendance.history.export-own',
                'attendance.history.export.department',
                'attendance.corrections.manage-own',
                'attendance.corrections.review.department',
                'desktop.devices.manage-own',
                'desktop.devices.manage.department',
                'desktop.presence.view-own',
                'desktop.presence.view.department',
            ],
            'HR' => [
                'leave.applications.review.all',
                'tcr.review.all',
                'overtime.requests.review.all',
                'wfh.requests.decide.all',
                'official-duty.requests.decide.all',
                'assets.manage',
                'assets.view.all',
                'employee-exits.manage',
                'employees.directory.view',
                'employees.import.confirm',
                'hr.configuration.manage',
                'hr.notices.manage',
                'meetings.manage.all',
                'calendar.view.organization',
                'calendar.events.manage',
                'performance.manage.all',
                'performance.review.all',
                'performance.records.manage.all',
                'performance.appraisals.manage',
                'salary.records.view.all',
                'salary.records.manage',
                'incentives.review',
                'leave.policies.manage',
                'leave.balances.view.all',
                'leave.balances.adjust',
                'official-duty.requests.manage-own',
                'finance.project.view',
                'finance.organization.view',
                'finance.expenses.submit',
                'projects.view.all',
                'projects.create',
                'projects.manage.all',
                'projects.archive.all',
                'projects.members.allocate',
                'projects.tasks.manage',
                'projects.tasks.review',
                'projects.dashboard.team',
                'employees.provision',
                'employees.documents.upload.all',
                'employees.documents.download.all',
                'employees.documents.salary.manage',
                'employees.documents.requirements.manage',
                'employees.documents.review.all',
                'wfh.requests.manage-own',
                'employees.reporting.view',
                'schedules.manage.all',
                'organization.departments.view',
                'organization.departments.manage',
                'organization.departments.archive',
                'organization.designations.view',
                'organization.designations.manage',
                'organization.designations.archive',
                'organization.offices.view',
                'organization.offices.manage',
                'organization.employee-offices.manage',
                'organization.offices.archive',
                'organization.teams.view',
                'organization.teams.manage',
                'organization.teams.archive',
                'organization.structure.view',
                'organization.structure.manage',
                'organization.team-leadership.manage',
                'organization.reporting.view',
                'organization.reporting.manage',
                'organization.chart.view',
                'biometric.devices.manage.all',
                'biometric.mappings.manage.all',
                'attendance.import.all',
                'attendance.sessions.manage-own',
                'attendance.work-summary.submit-own',
                'attendance.history.view-own',
                'attendance.history.view.all',
                'attendance.history.export-own',
                'attendance.history.export.all',
                'attendance.corrections.manage-own',
                'attendance.corrections.review.all',
                'attendance.reconciliation.run',
                'attendance.reconciliation.review',
                'attendance.reconciliation.rules.manage',
                'attendance.reports.view.all',
                'attendance.discrepancies.view.all',
                'attendance.exceptions.resolve',
                'attendance.override',
                'tcr.view.all',
                'desktop.devices.manage-own',
                'desktop.devices.manage.all',
                'desktop.presence.view-own',
                'desktop.presence.view.all',
            ],
            'Admin' => [
                'organization.dashboard.view',
                'leave.applications.review.all',
                'tcr.review.all',
                'overtime.requests.review.all',
                'wfh.requests.decide.all',
                'official-duty.requests.decide.all',
                'assets.manage',
                'assets.view.all',
                'employee-exits.manage',
                'employees.directory.view',
                'employees.import.confirm',
                'hr.configuration.manage',
                'hr.notices.manage',
                'meetings.manage.all',
                'calendar.view.organization',
                'calendar.events.manage',
                'performance.manage.all',
                'performance.review.all',
                'performance.records.manage.all',
                'performance.appraisals.manage',
                'salary.records.view.all',
                'salary.records.manage',
                'incentives.approve',
                'leave.policies.manage',
                'leave.balances.view.all',
                'leave.balances.adjust',
                'official-duty.requests.manage-own',
                'finance.project.view',
                'finance.organization.view',
                'finance.organization.manage',
                'finance.revenue.manage',
                'finance.invoices.manage',
                'finance.expenses.manage',
                'finance.expenses.submit',
                'finance.approvals.review',
                'finance.employee-costs.view',
                'finance.employee-costs.manage',
                'finance.expense-allocations.manage',
                'finance.policy.manage',
                'projects.view.all',
                'projects.create',
                'projects.manage.all',
                'projects.archive.all',
                'projects.members.allocate',
                'projects.tasks.manage',
                'projects.tasks.review',
                'projects.dashboard.team',
                'employees.invite',
                'employees.provision',
                'employees.lifecycle.manage',
                'system.configuration.manage',
                'employees.documents.upload.all',
                'employees.documents.download.all',
                'employees.documents.salary.manage',
                'employees.documents.requirements.manage',
                'employees.documents.review.all',
                'wfh.requests.manage-own',
                'employees.reporting.view',
                'schedules.manage.all',
                'organization.departments.view',
                'organization.departments.manage',
                'organization.departments.archive',
                'organization.designations.view',
                'organization.designations.manage',
                'organization.designations.archive',
                'organization.offices.view',
                'organization.offices.manage',
                'organization.offices.geofence.manage',
                'organization.employee-offices.manage',
                'organization.offices.archive',
                'organization.teams.view',
                'organization.teams.manage',
                'organization.teams.archive',
                'organization.structure.view',
                'organization.structure.manage',
                'organization.team-leadership.manage',
                'organization.reporting.view',
                'organization.reporting.manage',
                'organization.chart.view',
                'biometric.devices.manage.all',
                'biometric.mappings.manage.all',
                'attendance.import.all',
                'attendance.sessions.manage-own',
                'attendance.work-summary.submit-own',
                'attendance.history.view-own',
                'attendance.history.view.all',
                'attendance.history.export-own',
                'attendance.history.export.all',
                'attendance.corrections.manage-own',
                'attendance.corrections.review.all',
                'attendance.reconciliation.run',
                'attendance.reconciliation.review',
                'attendance.reconciliation.rules.manage',
                'attendance.reconciliation.unlock',
                'attendance.reports.view.all',
                'attendance.discrepancies.view.all',
                'tcr.view.all',
                'desktop.devices.manage-own',
                'desktop.devices.manage.all',
                'desktop.presence.view-own',
                'desktop.presence.view.all',
            ],
        ];

        foreach ($permissionsByRole as $roleName => $permissionNames) {
            $permissionNames = array_merge([
                'employees.documents.upload-own',
                'employees.documents.download-own',
                'employees.profile.view-own',
                'employees.profile.manage-own',
                'tcr.manage.own',
                'tcr.view.own',
                'leave.balances.view.own',
                'leave.applications.apply',
                'leave.applications.view.own',
                'leave.applications.cancel.own',
                'performance.view.own',
                'performance.records.view.own',
                'performance.records.acknowledge-own',
                'salary.records.view.own',
                'assets.view.own',
                'meetings.view.own',
                'calendar.view.own',
            ], $permissionNames);

            $allNames = array_values(array_unique($permissionNames));
            $nowPerm = CarbonImmutable::now('UTC');
            Permission::query()->insertOrIgnore(array_map(static fn (string $perm): array => [
                'name' => $perm,
                'guard_name' => 'web',
                'created_at' => $nowPerm,
                'updated_at' => $nowPerm,
            ], $allNames));
            $roles[$roleName]->syncPermissions($allNames);
        }

        foreach (['Employee', 'Team Leader', 'Manager', 'HR'] as $roleName) {
            $roles[$roleName]->revokePermissionTo('organization.offices.geofence.manage');
        }

        // Policy Videos chapter rows (Trailer + E1–E13, coming-soon until
        // Admin/HR publishes a link/upload). Idempotent firstOrCreate, so
        // re-seeding never overwrites a published chapter video.
        if (Schema::hasTable('policy_videos')) {
            $this->call(PolicyVideoSeeder::class);
        }

        // Default easy TimePro attendance device per active office, so
        // Manager/TL Excel upload works on a fresh deploy without a
        // manual device-registration step. Idempotent; existing
        // employees are auto-mapped by Employee ID (easy TimePro ID).
        if (Schema::hasTable('biometric_devices') && Schema::hasTable('offices')) {
            $adminUser = \App\Models\User::query()
                ->whereHas('roles', fn ($q) => $q->where('name', 'Admin'))
                ->orderBy('id')->first();
            if ($adminUser !== null) {
                foreach (\App\Models\Office::query()->where('status', 'active')->get() as $office) {
                    $device = \App\Models\BiometricDevice::query()->firstOrCreate(
                        ['office_id' => $office->id, 'code' => 'EASY-TIMEPRO-001'],
                        [
                            'registered_by_user_id' => $adminUser->id,
                            'name' => 'easy TimePro Attendance',
                            'manufacturer' => 'ZKTeco',
                            'model' => 'easy TimePro',
                            'source_timezone' => 'Asia/Kolkata',
                            'status' => 'active',
                        ],
                    );
                    app(\App\Services\Biometrics\BiometricMappingService::class)
                        ->autoMapDevice($adminUser, $device);
                }
            }
        }

        if (Schema::hasTable('expense_categories')) {
            $now = CarbonImmutable::now('UTC');
            $categories = [
                ['EMPLOYEE_COST', 'Employee costs', 'employee', 'direct'],
                ['FIXED_OVERHEAD', 'Fixed expenses', 'fixed', 'manual'],
                ['VENDOR_EXPENSE', 'Vendor expenses', 'vendor', 'direct'],
                ['OTHER_PROJECT', 'Other project expenses', 'other', 'direct'],
            ];
            foreach (config('project_finance.fixed_expense_categories', []) as $fixedCat) {
                $categories[] = [$fixedCat['code'], $fixedCat['name'], 'fixed', $fixedCat['allocation_method']];
            }
            foreach ($categories as [$code, $name, $class, $method]) {
                DB::table('expense_categories')->insertOrIgnore([
                    'code' => $code, 'name' => $name, 'cost_class' => $class,
                    'allocation_method' => $method, 'approval_required' => true, 'status' => 'active',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }
}
