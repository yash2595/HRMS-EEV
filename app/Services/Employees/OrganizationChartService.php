<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\ReportingRelationship;
use App\Models\User;
use App\Support\VersionedCache;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class OrganizationChartService
{
    private const MAX_VISIBLE_EMPLOYEES = 5000;

    public function __construct(private readonly EmployeeScopedAuthorization $scope) {}

    /** @return array{data: list<array{employee_id: int, employee_name: string, designation_name: string, reports_to_employee_id: int|null, reports_to_employee_name: string|null}>, meta: array<string, int|string>} */
    public function page(User $actor, int $perPage): array
    {
        Gate::forUser($actor)->authorize('viewOrganizationChart', Employee::class);

        if ($this->scope->hasPermission($actor, 'organization.chart.view')) {
            $permission = 'organization.chart.view';
            $scopes = ['organization'];
            $scopeName = 'organization';
        } else {
            $permission = 'employees.chart.view';
            $scopes = ['self', 'direct_reports', 'indirect_reports'];
            $scopeName = 'reporting_line';
        }

        $pageNumber = max(1, Paginator::resolveCurrentPage());
        $canUseCache = ! app()->environment('testing');
        $cacheKey = 'org_chart:'.$actor->getKey().':'.$scopeName.':p'.$pageNumber.':pp'.$perPage;
        $cacheVersion = 0;
        if ($canUseCache) {
            $hit = VersionedCache::get('chart_ver', $cacheKey);
            $cacheVersion = $hit['version'];
            if ($hit['hit'] && is_array($hit['payload'])) {
                return $hit['payload'];
            }
        }

        $employees = $this->scope->employees($actor, $permission, $scopes)
            ->select('employees.id')
            ->orderBy('employees.id');
        $page = $employees->paginate($perPage, ['employees.id'], 'page', $pageNumber);
        $total = $page->total();

        if ($total > self::MAX_VISIBLE_EMPLOYEES) {
            abort(413, 'The organization chart exceeds the configured safe result limit.');
        }

        $employeeIds = array_map('intval', $page->getCollection()->modelKeys());
        $parentByEmployee = collect();

        if ($employeeIds !== []) {
            $now = CarbonImmutable::now('UTC');
            $relQuery = ReportingRelationship::query()
                ->whereIn('employee_id', $employeeIds)
                ->where('relationship_type', 'primary')
                ->whereIn('status', ['active', 'scheduled'])
                ->where('effective_from', '<=', $now)
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $now))
                ->orderBy('employee_id');

            if ($scopeName === 'organization') {
                $relQuery->whereIn('reports_to_employee_id', DB::table('employees')
                    ->where('status', 'active')
                    ->whereNull('archived_at')
                    ->whereNull('employment_ended_at')
                    ->select('id'));
            } elseif ($pageNumber === 1 && $total <= $perPage) {
                $relQuery->whereIn('reports_to_employee_id', $employeeIds);
            } else {
                $visibleIds = (clone $employees)->pluck('employees.id')->map(static fn ($id): int => (int) $id)->all();
                $relQuery->whereIn('reports_to_employee_id', $visibleIds);
            }

            $parentByEmployee = $relQuery
                ->get(['employee_id', 'reports_to_employee_id'])
                ->mapWithKeys(static fn (ReportingRelationship $relationship): array => [
                    (int) $relationship->employee_id => (int) $relationship->reports_to_employee_id,
                ]);
        }

        $neededIds = array_values(array_unique(array_merge($employeeIds, $parentByEmployee->values()->all())));
        $visibleEmployees = $neededIds === []
            ? collect()
            : DB::table('employees')
                ->join('users', 'users.id', '=', 'employees.user_id')
                ->join('designations', 'designations.id', '=', 'employees.designation_id')
                ->whereIn('employees.id', $neededIds)
                ->get(['employees.id', 'users.name', 'designations.name as designation_name'])
                ->keyBy(static fn (object $employee): int => (int) $employee->id);

        $data = collect($employeeIds)->map(static function (int $employeeId) use ($visibleEmployees, $parentByEmployee): array {
            $employee = $visibleEmployees->get($employeeId);
            $managerId = $parentByEmployee->get($employeeId);

            return [
                'employee_id' => $employeeId,
                'employee_name' => (string) ($employee->name ?? ''),
                'designation_name' => (string) ($employee->designation_name ?? ''),
                'reports_to_employee_id' => $managerId,
                'reports_to_employee_name' => $managerId === null ? null : $visibleEmployees->get($managerId)?->name,
            ];
        })->all();

        $payload = [
            'data' => $data,
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $total,
                'scope' => $scopeName,
            ],
        ];
        if ($canUseCache) {
            VersionedCache::put($cacheKey, $cacheVersion, $payload, app()->isProduction() ? 60 : 20);
        }

        return $payload;
    }
}
