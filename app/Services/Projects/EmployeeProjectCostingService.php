<?php

namespace App\Services\Projects;

use App\Models\EmployeeProjectCostAllocation;
use App\Models\Project;
use App\Models\User;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class EmployeeProjectCostingService
{
    public function __construct(
        private readonly ProjectFinanceAuthorization $authorization,
        private readonly FinanceSettingsService $settings,
        private readonly OrganizationAudit $audit,
    ) {}

    /** @param list<int> $entryIds @return list<array<string, mixed>> */
    public function allocateApprovedEntries(User $actor, Project $project, array $entryIds, ?string $reason = null): array
    {
        abort_unless($this->authorization->has($actor, 'finance.employee-costs.manage'), 403);
        $this->authorization->assertProject($actor, (int) $project->getKey(), 'finance.employee-costs.manage');
        if ($entryIds === [] || count($entryIds) > 100 || count(array_unique($entryIds)) !== count($entryIds)) {
            throw ValidationException::withMessages(['tcr_entry_ids' => 'Supply between one and one hundred distinct approved entries.']);
        }
        $reason = $reason === null ? null : trim($reason);
        if ($reason !== null && (mb_strlen($reason) < 3 || mb_strlen($reason) > 1000)) {
            throw ValidationException::withMessages(['reason' => 'Costing adjustment reasons must be between 3 and 1000 characters.']);
        }

        return DB::transaction(function () use ($actor, $project, $entryIds, $reason): array {
            $lockedProject = Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            $basisHours = $this->settings->monthlyCostBasisHours();
            $entries = DB::table('tcr_entries')->whereIn('id', $entryIds)->orderBy('employee_id')
                ->orderBy('daily_tcr_report_id')->orderBy('id')->lockForUpdate()->get();
            if ($entries->count() !== count($entryIds) || $entries->contains(fn (object $entry): bool => (int) $entry->project_id !== (int) $lockedProject->getKey())) {
                abort(404);
            }

            $reportIds = $entries->pluck('daily_tcr_report_id')->unique()->sort()->values();
            $reports = DB::table('daily_tcr_reports')->whereIn('id', $reportIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($reports as $report) {
                if ($report->status !== 'approved'
                    || DB::table('daily_tcr_reports')->where('supersedes_report_id', $report->id)->where('status', 'approved')->exists()) {
                    throw new ConflictHttpException('Only the latest approved TCR revision can be costed.');
                }
            }

            $employeeIds = $entries->pluck('employee_id')->unique()->sort()->values();
            DB::table('employees')->whereIn('id', $employeeIds)->orderBy('id')->lockForUpdate()->get();
            foreach ($reportIds as $reportId) {
                $approval = DB::table('tcr_approvals')->where('daily_tcr_report_id', $reportId)->orderByDesc('decision_number')->first();
                $reportMinutes = (int) DB::table('tcr_entries')->where('daily_tcr_report_id', $reportId)->sum('duration_minutes');
                if ($approval !== null && $approval->decision === 'approved' && $approval->reported_minutes_after !== null
                    && $reportMinutes !== (int) $approval->reported_minutes_after) {
                    throw new ConflictHttpException('Approved TCR totals do not reconcile to the project-entry durations.');
                }
            }

            $results = [];
            foreach ($entries as $entry) {
                $report = $reports[$entry->daily_tcr_report_id];
                $workDate = CarbonImmutable::parse($report->work_date, 'UTC')->toDateString();
                $salary = $this->salaryRecord((int) $entry->employee_id, $workDate);
                if ($salary->currency !== $lockedProject->currency) {
                    throw ValidationException::withMessages(['salary_record' => 'Currency conversion policy is not configured for this project.']);
                }
                $monthlyEmployerCost = $this->monthlyEmployerCost($salary, $basisHours);
                ['hourly_cost_rate' => $hourlyRate, 'allocated_cost' => $allocatedCost] = self::calculateCost(
                    $monthlyEmployerCost, $basisHours, (int) $entry->duration_minutes,
                );

                $previous = EmployeeProjectCostAllocation::query()->where('tcr_entry_id', $entry->id)
                    ->orderByDesc('allocation_version')->lockForUpdate()->first();
                $supersedesId = null;
                $version = 1;
                if ($previous !== null) {
                    if ((int) $previous->salary_record_id === (int) $salary->id
                        && (int) $previous->cost_basis_hours === $basisHours
                        && (int) $previous->approved_minutes === (int) $entry->duration_minutes
                        && bccomp((string) $previous->allocated_cost, $allocatedCost, 2) === 0) {
                        $results[] = $previous->toArray();

                        continue;
                    }
                    if ($reason === null) {
                        throw new ConflictHttpException('A reason is required before recalculating a recorded cost snapshot.');
                    }
                    $supersedesId = $previous->getKey();
                    $version = (int) $previous->allocation_version + 1;
                } elseif (($prior = $this->priorRevisionAllocation($entry, $report)) !== null) {
                    if ($reason === null) {
                        throw new ConflictHttpException('A reason is required before replacing a cost snapshot from a superseded TCR revision.');
                    }
                    $supersedesId = (int) $prior->id;
                    $version = (int) $prior->allocation_version + 1;
                }

                $allocation = EmployeeProjectCostAllocation::query()->create([
                    'tcr_entry_id' => $entry->id, 'employee_id' => $entry->employee_id, 'project_id' => $entry->project_id,
                    'approved_minutes' => $entry->duration_minutes, 'hourly_cost_rate' => $hourlyRate,
                    'allocated_cost' => $allocatedCost, 'currency' => $lockedProject->currency, 'calculation_version' => 1,
                    'calculated_at_utc' => CarbonImmutable::now('UTC'), 'allocation_version' => $version,
                    'supersedes_allocation_id' => $supersedesId, 'salary_record_id' => $salary->id,
                    'monthly_employer_cost' => $monthlyEmployerCost, 'cost_basis_hours' => $basisHours,
                    'tcr_report_id' => $report->id, 'tcr_report_version' => $report->version,
                    'adjustment_reason' => $version > 1 ? $reason : null,
                ]);
                $this->audit->record($actor, $version === 1 ? 'finance.employee_cost.allocated' : 'finance.employee_cost.recalculated',
                    'employee_project_cost_allocation', (int) $allocation->getKey(),
                    $supersedesId === null ? null : ['supersedes_allocation_id' => $supersedesId],
                    ['project_id' => (int) $lockedProject->getKey(), 'employee_id' => (int) $entry->employee_id,
                        'tcr_entry_id' => (int) $entry->id, 'tcr_report_id' => (int) $report->id,
                        'tcr_report_version' => (int) $report->version, 'salary_record_id' => (int) $salary->id,
                        'approved_minutes' => (int) $entry->duration_minutes, 'hourly_cost_rate' => $hourlyRate,
                        'allocated_cost' => $allocatedCost, 'reason' => $reason]);
                $results[] = $allocation->toArray();
            }

            return $results;
        }, 3);
    }

    /** @return array{hourly_cost_rate:string,allocated_cost:string} */
    public static function calculateCost(string $monthlyEmployerCost, int $basisHours, int $approvedMinutes): array
    {
        $monthlyEmployerCost = FinancialDecimal::amount($monthlyEmployerCost, true);
        if ($basisHours < 1 || $basisHours > 744 || $approvedMinutes < 1 || $approvedMinutes > 1440) {
            throw ValidationException::withMessages(['approved_minutes' => 'The approved work duration and configured cost basis are invalid.']);
        }
        $hourlyRate = FinancialDecimal::round(FinancialDecimal::divide($monthlyEmployerCost, (string) $basisHours, 12), 4);
        $allocatedCost = FinancialDecimal::round(
            FinancialDecimal::divide(FinancialDecimal::multiply($monthlyEmployerCost, (string) $approvedMinutes, 12), (string) ($basisHours * 60), 10),
            2,
        );

        return ['hourly_cost_rate' => $hourlyRate, 'allocated_cost' => $allocatedCost];
    }

    private function salaryRecord(int $employeeId, string $workDate): object
    {
        $records = DB::table('employee_salary_records')->where('employee_id', $employeeId)
            ->whereIn('status', ['active', 'superseded'])->where('effective_from', '<=', $workDate)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $workDate))
            ->orderByDesc('effective_from')->orderByDesc('id')->lockForUpdate()->get();
        if ($records->count() !== 1) {
            throw ValidationException::withMessages(['salary_record' => 'Exactly one effective salary record is required for the TCR work date.']);
        }

        return $records->first();
    }

    private function monthlyEmployerCost(object $salary, int $basisHours): string
    {
        $base = (string) $salary->gross_amount;
        $base = match ($salary->pay_frequency) {
            'monthly' => FinancialDecimal::amount($base, true),
            'annual' => FinancialDecimal::round(FinancialDecimal::divide($base, '12', 8), 2),
            'hourly' => FinancialDecimal::round(FinancialDecimal::multiply($base, (string) $basisHours, 8), 2),
            default => throw new ConflictHttpException('The salary frequency cannot be used for project costing.'),
        };
        $contributions = (string) DB::table('employee_salary_components as components')
            ->join('salary_components as definitions', 'definitions.id', '=', 'components.salary_component_id')
            ->where('components.employee_salary_record_id', $salary->id)
            ->where('components.employee_id', $salary->employee_id)
            ->where('definitions.component_type', 'employer_contribution')
            ->selectRaw('COALESCE(SUM(components.amount), 0) AS total')->value('total');

        return FinancialDecimal::add($base, FinancialDecimal::amount($contributions, true));
    }

    private function priorRevisionAllocation(object $entry, object $report): ?object
    {
        if ($report->supersedes_report_id === null) {
            return null;
        }
        $priorEntry = DB::table('tcr_entries')->where('daily_tcr_report_id', $report->supersedes_report_id)
            ->where('employee_id', $entry->employee_id)->where('project_id', $entry->project_id)
            ->where('entry_number', $entry->entry_number)->first();
        if ($priorEntry === null) {
            return null;
        }

        return DB::table('employee_project_cost_allocations as allocations')
            ->where('allocations.tcr_entry_id', $priorEntry->id)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('employee_project_cost_allocations as child')->whereColumn('child.supersedes_allocation_id', 'allocations.id'))
            ->orderByDesc('allocations.allocation_version')->lockForUpdate()->first();
    }
}
