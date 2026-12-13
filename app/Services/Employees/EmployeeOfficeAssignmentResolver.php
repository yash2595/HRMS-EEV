<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\Office;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Resolves dated office history; employees.office_id is only a legacy fallback. */
class EmployeeOfficeAssignmentResolver
{
    public function officeIdAt(Employee $employee, CarbonImmutable $at): ?int
    {
        $instant = $at->utc()->format('Y-m-d H:i:s.u');
        $resolved = $this->resolvedOfficeQuery($employee, $instant)->first();

        if ($resolved !== null && $resolved->active_office_id !== null) {
            return (int) $resolved->active_office_id;
        }

        return ($resolved?->has_history !== null || $employee->office_id === null)
            ? null
            : (int) $employee->office_id;
    }

    public function officeAt(Employee $employee, CarbonImmutable $at): ?Office
    {
        $instant = $at->utc()->format('Y-m-d H:i:s.u');
        $legacyOfficeId = $employee->office_id === null ? null : (int) $employee->office_id;
        $row = DB::query()
            ->fromSub($this->resolvedOfficeQuery($employee, $instant), 'resolved')
            ->leftJoin('offices', function ($join) use ($legacyOfficeId): void {
                if ($legacyOfficeId === null) {
                    $join->on('offices.id', '=', 'resolved.active_office_id');
                } else {
                    $join->whereRaw(
                        'offices.id = COALESCE(resolved.active_office_id, CASE WHEN resolved.has_history IS NOT NULL THEN NULL ELSE ? END)',
                        [$legacyOfficeId],
                    );
                }
                $join->where('offices.status', '=', 'active')->whereNull('offices.deleted_at');
            })
            ->select('offices.*')
            ->first();

        if ($row === null || $row->id === null) {
            return null;
        }

        return Office::hydrate([(array) $row])->first();
    }

    private function resolvedOfficeQuery(Employee $employee, string $instant): Builder
    {
        $activeSub = DB::table('employee_office_assignments')
            ->where('employee_id', $employee->getKey())
            ->whereIn('status', ['active', 'scheduled'])
            ->where('effective_from_utc', '<=', $instant)
            ->where(fn (Builder $query) => $query->whereNull('effective_to_utc')->orWhere('effective_to_utc', '>', $instant))
            ->orderByDesc('effective_from_utc')
            ->limit(1)
            ->select('office_id');

        $query = DB::query()->selectSub($activeSub, 'active_office_id');

        if ($employee->office_id === null) {
            return $query->selectRaw('NULL AS has_history');
        }

        $historySub = DB::table('employee_office_assignments')
            ->where('employee_id', $employee->getKey())
            ->whereIn('status', ['active', 'scheduled'])
            ->where('effective_from_utc', '<=', $instant)
            ->limit(1)
            ->selectRaw('1');

        return $query->selectSub($historySub, 'has_history');
    }

    /** SQL expression for correlated office scopes in reports and authorization queries. */
    public function officeIdSql(string $employeeAlias, string $instantExpression): string
    {
        if (! preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $employeeAlias)
            || ! preg_match('/\A(?:[A-Za-z_][A-Za-z0-9_]*\.)?[A-Za-z_][A-Za-z0-9_]*\z|\AUTC_TIMESTAMP\(6\)\z/', $instantExpression)) {
            throw new \InvalidArgumentException('Invalid office lookup SQL identifier.');
        }

        return 'COALESCE((SELECT office_assignments.office_id FROM employee_office_assignments AS office_assignments'
            ." WHERE office_assignments.employee_id = {$employeeAlias}.id"
            ." AND office_assignments.status IN ('active', 'scheduled')"
            ." AND office_assignments.effective_from_utc <= {$instantExpression}"
            ." AND (office_assignments.effective_to_utc IS NULL OR office_assignments.effective_to_utc > {$instantExpression})"
            .' ORDER BY office_assignments.effective_from_utc DESC LIMIT 1), '
            .'CASE WHEN EXISTS (SELECT 1 FROM employee_office_assignments AS office_history'
            ." WHERE office_history.employee_id = {$employeeAlias}.id"
            ." AND office_history.status IN ('active', 'scheduled')"
            ." AND office_history.effective_from_utc <= {$instantExpression}) THEN NULL ELSE {$employeeAlias}.office_id END)";
    }
}
