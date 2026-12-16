<?php

namespace App\Services\Employees;

use App\Models\User;
use App\Support\RequestMemo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class LeaveBalanceService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly OrganizationAudit $audit,
    ) {}

    /** @return list<array<string, mixed>> */
    public function types(User $actor): array
    {
        $manage = $this->scope->hasPermission($actor, 'leave.policies.manage');

        return DB::table('leave_types')->when(! $manage, fn ($query) => $query->where('status', 'active'))
            ->orderBy('name')->get(['id', 'code', 'name', 'description', 'is_paid', 'requires_supporting_document', 'status'])
            ->map(fn (object $type): array => (array) $type)->all();
    }

    /** @return list<array<string, mixed>> */
    public function policies(User $actor): array
    {
        $manage = $this->scope->hasPermission($actor, 'leave.policies.manage');
        $today = CarbonImmutable::now('UTC')->toDateString();
        $query = DB::table('leave_policies')->when(! $manage, fn ($query) => $query->where('status', 'active')
            ->where('effective_from', '<=', $today)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today)));

        return $query->orderBy('effective_from')->orderBy('code')->orderByDesc('version')
            ->limit(100)->get(['id', 'code', 'version', 'name', 'effective_from', 'effective_to', 'status', 'approved_by_user_id', 'approved_at_utc'])
            ->map(fn (object $policy): array => $this->policy((int) $policy->id))->all();
    }

    /** @return array<string, mixed> */
    public function createType(User $actor, array $data): array
    {
        $this->requirePermission($actor, 'leave.policies.manage');

        return DB::transaction(function () use ($actor, $data): array {
            $id = DB::table('leave_types')->insertGetId([
                'code' => strtoupper($data['code']), 'name' => $data['name'],
                'description' => $data['description'] ?? null, 'is_paid' => $data['is_paid'] ?? true,
                'requires_supporting_document' => $data['requires_supporting_document'] ?? false,
                'status' => 'active', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'leave.type.created', 'leave_type', $id, null, [
                'code' => strtoupper($data['code']), 'status' => 'active',
            ]);

            return (array) DB::table('leave_types')->where('id', $id)->first();
        }, 3);
    }

    /** @return array<string, mixed> */
    public function createPolicyDraft(User $actor, array $data): array
    {
        $this->requirePermission($actor, 'leave.policies.manage');

        return DB::transaction(function () use ($actor, $data): array {
            DB::table('leave_types')->where('status', 'active')->orderBy('id')->lockForUpdate()->get(['id']);
            $typeIds = collect($data['leave_types'])->pluck('leave_type_id')->map(fn ($id): int => (int) $id)->unique();
            $types = DB::table('leave_types')->whereIn('id', $typeIds)->where('status', 'active')
                ->lockForUpdate()->get(['id']);
            if ($types->count() !== $typeIds->count()) {
                throw ValidationException::withMessages(['leave_types' => 'Select only active leave types.']);
            }

            $code = strtoupper($data['code']);
            $version = ((int) DB::table('leave_policies')->where('code', $code)->max('version')) + 1;
            $now = CarbonImmutable::now('UTC');
            $policyRow = [
                'code' => $code, 'version' => $version, 'name' => $data['name'],
                'effective_from' => $data['effective_from'], 'effective_to' => $data['effective_to'] ?? null,
                'status' => 'draft', 'created_at' => $now, 'updated_at' => $now,
            ];
            // A-3 (2026-12-16 hardening): record the creator on the row so
            // activation can enforce draft/activate separation (the audit
            // log alone was not consulted). Guarded for partial schemas.
            if (RequestMemo::hasColumn('leave_policies', 'created_by_user_id')) {
                $policyRow['created_by_user_id'] = $actor->getKey();
            }
            $policyId = DB::table('leave_policies')->insertGetId($policyRow);

            DB::table('system_settings')->insert([
                'setting_key' => 'leave.policy.'.$policyId.'.application_rules',
                'category' => 'leave_policy',
                'setting_value' => json_encode($data['application_rules'], JSON_THROW_ON_ERROR),
                'external_secret_reference' => null,
                'description' => 'Application calculation and eligibility settings for leave policy '.$code.' v'.$version,
                'updated_by_user_id' => $actor->getKey(), 'created_at' => $now, 'updated_at' => $now,
            ]);

            foreach ($data['leave_types'] as $rule) {
                DB::table('leave_policy_leave_types')->insert([
                    'leave_policy_id' => $policyId, 'leave_type_id' => (int) $rule['leave_type_id'],
                    'minimum_service_months' => (int) $rule['minimum_service_months'],
                    'annual_entitlement_days' => $rule['annual_entitlement_days'],
                    'monthly_accrual_days' => $rule['monthly_accrual_days'],
                    'maximum_carry_forward_days' => $rule['maximum_carry_forward_days'],
                    'allow_half_day' => (bool) $rule['allow_half_day'],
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $this->audit->record($actor, 'leave.policy.draft_created', 'leave_policy', $policyId, null, [
                'code' => $code, 'version' => $version, 'effective_from' => $data['effective_from'],
                'leave_type_count' => $typeIds->count(), 'status' => 'draft',
            ]);

            return $this->policy($policyId);
        }, 3);
    }

    /** @return array<string, mixed> */
    public function activatePolicy(User $actor, int $policyId, string $approvalReason): array
    {
        $this->requirePermission($actor, 'leave.policies.manage');

        return DB::transaction(function () use ($actor, $policyId, $approvalReason): array {
            $policy = DB::table('leave_policies')->where('id', $policyId)->lockForUpdate()->first();
            abort_if($policy === null, 404);
            if ($policy->status !== 'draft') {
                throw new ConflictHttpException('Only a draft leave policy can be activated.');
            }
            // A-3: no single-actor create->activate (same separation as
            // salary draft/activate). Legacy drafts predating the creator
            // column fall back to the draft_created audit actor; a draft
            // with no recorded creator at all (seeded) may be activated.
            $creatorId = isset($policy->created_by_user_id) ? (int) $policy->created_by_user_id : null;
            if ($creatorId === null && RequestMemo::hasTable('audit_logs')) {
                $creatorId = DB::table('audit_logs')->where('entity_type', 'leave_policy')
                    ->where('entity_id', $policyId)->where('action', 'leave.policy.draft_created')
                    ->orderBy('id')->value('actor_user_id');
                $creatorId = $creatorId === null ? null : (int) $creatorId;
            }
            abort_if($creatorId !== null && $creatorId === (int) $actor->getKey(), 403,
                'The leave policy creator cannot activate their own policy. Another HR/Admin must approve it.');
            $rules = DB::table('leave_policy_leave_types')->where('leave_policy_id', $policyId)->get();
            if ($rules->isEmpty()) {
                throw ValidationException::withMessages(['leave_types' => 'A leave policy must contain at least one leave type.']);
            }
            $applicationSettings = DB::table('system_settings')->where('setting_key', 'leave.policy.'.$policyId.'.application_rules')->first();
            $applicationRules = $applicationSettings === null ? null : json_decode((string) $applicationSettings->setting_value, true);
            if (! is_array($applicationRules)
                || array_diff(['advance_notice_days', 'exclude_weekly_offs', 'exclude_holidays', 'allow_unpaid', 'sandwich_review'], array_keys($applicationRules)) !== []) {
                throw ValidationException::withMessages(['application_rules' => 'Complete the leave application settings before policy approval.']);
            }
            DB::table('leave_types')->whereIn('id', $rules->pluck('leave_type_id'))->orderBy('id')->lockForUpdate()->get();
            $overlap = DB::table('leave_policy_leave_types as current_rules')
                ->join('leave_policies as current_policies', 'current_policies.id', '=', 'current_rules.leave_policy_id')
                ->whereIn('current_rules.leave_type_id', $rules->pluck('leave_type_id'))
                ->where('current_policies.status', 'active')
                ->where('current_policies.effective_from', '<=', $policy->effective_to ?? '9999-12-31')
                ->where(fn ($query) => $query->whereNull('current_policies.effective_to')
                    ->orWhere('current_policies.effective_to', '>=', $policy->effective_from))
                ->where('current_policies.id', '<>', $policyId)->exists();
            if ($overlap) {
                throw new ConflictHttpException('An active policy already covers one of these leave types and dates.');
            }
            $effectiveYear = (int) substr($policy->effective_from, 0, 4);
            $hasCurrentYearBalances = DB::table('leave_balances')->whereIn('leave_type_id', $rules->pluck('leave_type_id'))
                ->where('period_year', $effectiveYear)->exists();
            if ($hasCurrentYearBalances) {
                throw new ConflictHttpException('This database cannot represent a policy change within a leave-balance year. Set the effective date to a year with no existing balances.');
            }

            $now = CarbonImmutable::now('UTC');
            DB::table('leave_policies')->where('id', $policyId)->update([
                'status' => 'active', 'approved_by_user_id' => $actor->getKey(),
                'approved_at_utc' => $now, 'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'leave.policy.activated', 'leave_policy', $policyId, [
                'status' => 'draft',
            ], [
                'status' => 'active', 'approval_reason' => $approvalReason,
                'effective_from' => $policy->effective_from, 'version' => $policy->version,
                'application_rules' => $applicationRules,
            ]);

            return $this->policy($policyId);
        }, 3);
    }

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    public function balances(User $actor, ?int $employeeId, int $year): array
    {
        if ($employeeId === null) {
            $this->requirePermission($actor, 'leave.balances.view.own');
            $employeeId = $this->scope->activeEmployeeId($actor);
            abort_if($employeeId === null, 403);
        } else {
            abort_unless($this->scope->containsEmployee($actor, 'leave.balances.view.all', $employeeId, ['organization']), 403);
        }

        $balances = DB::table('leave_balances as balances')
            ->join('leave_types as types', 'types.id', '=', 'balances.leave_type_id')
            ->join('leave_policies as policies', 'policies.id', '=', 'balances.leave_policy_id')
            ->where('balances.employee_id', $employeeId)->where('balances.period_year', $year)
            ->orderBy('types.name')->get([
                'types.code as leave_type_code', 'types.name as leave_type_name', 'policies.code as policy_code',
                'policies.version as policy_version', 'balances.period_year', 'balances.opening_days',
                'balances.accrued_days', 'balances.used_days', 'balances.pending_days', 'balances.adjusted_days',
            ])->map(function (object $balance): array {
                $available = (float) $balance->opening_days + (float) $balance->accrued_days
                    + (float) $balance->adjusted_days - (float) $balance->used_days - (float) $balance->pending_days;

                return [...(array) $balance, 'available_days' => number_format(max(0, $available), 3, '.', '')];
            })->all();

        return ['data' => $balances, 'meta' => ['total' => count($balances)]];
    }

    /**
     * Monthly accrual (C7, 2026-12-16 hardening):
     * - Future months are rejected (CLI typo guard).
     * - A policy overlapping part of the month accrues pro-rata for the
     *   overlap instead of nothing.
     * - Joining/leaving mid-month accrues pro-rata by employed days in
     *   the month (a last-day joiner no longer gets a full month), and
     *   employees who exited after the period still get their final
     *   month when a late run accrues it.
     * - Minimum-service tenure uses calendar months
     *   (addMonthsNoOverflow): 2026-01-31 + 1 month = 2026-02-28 is
     *   eligible in February; 2024-02-29 + 12 = 2025-02-28 likewise.
     *   Float diffInMonths (0.903 / 11.968) wrongly deferred both.
     * - Carry-forward is evaluated in EVERY month of the year until it
     *   lands, but a January run that happens before December's accrual
     *   defers it (the February run then carries from the complete
     *   previous year) instead of consuming the idempotency key on an
     *   incomplete balance. Employees becoming eligible after January
     *   therefore still receive carry-forward that year.
     */
    public function accrueMonth(string $month): int
    {
        $periodStart = CarbonImmutable::createFromFormat('!Y-m', $month, 'UTC');
        if ($periodStart === false || $periodStart->format('Y-m') !== $month) {
            throw ValidationException::withMessages(['month' => 'Use a valid YYYY-MM month.']);
        }
        if ($periodStart->greaterThan(CarbonImmutable::now('UTC')->startOfMonth())) {
            throw ValidationException::withMessages(['month' => 'Leave cannot be accrued for a future month.']);
        }
        $periodEnd = $periodStart->endOfMonth();
        $rules = DB::table('leave_policy_leave_types as rules')
            ->join('leave_policies as policies', 'policies.id', '=', 'rules.leave_policy_id')
            ->where('policies.status', 'active')->where('policies.effective_from', '<=', $periodEnd->toDateString())
            ->where(fn ($query) => $query->whereNull('policies.effective_to')->orWhere('policies.effective_to', '>=', $periodStart->toDateString()))
            ->orderBy('rules.leave_policy_id')->orderBy('rules.leave_type_id')
            ->get(['rules.*', 'policies.code', 'policies.version', 'policies.effective_from', 'policies.effective_to']);

        $created = 0;
        foreach ($rules as $rule) {
            $employeesQuery = DB::table('employees')
                ->where('employment_started_at', '<=', $periodEnd->toDateString());
            if (RequestMemo::hasColumn('employees', 'employment_ended_at')) {
                $employeesQuery->where(fn ($query) => $query->whereNull('employment_ended_at')
                    ->orWhere('employment_ended_at', '>=', $periodStart->toDateString()));
            }
            if (RequestMemo::hasColumn('employees', 'archived_at')) {
                $employeesQuery->where(fn ($query) => $query->whereNull('archived_at')
                    ->orWhere('archived_at', '>=', $periodStart->format('Y-m-d H:i:s')));
            }
            $employees = $employeesQuery->orderBy('id')
                ->select(['id', 'employment_started_at', 'employment_ended_at'])->cursor();
            foreach ($employees as $employee) {
                $employmentStart = CarbonImmutable::parse($employee->employment_started_at, 'UTC')->startOfDay();
                $eligibleFrom = $employmentStart->addMonthsNoOverflow((int) $rule->minimum_service_months);
                if ($eligibleFrom->greaterThan($periodEnd)) {
                    continue;
                }
                $windowStart = $periodStart
                    ->max(CarbonImmutable::parse($rule->effective_from, 'UTC')->startOfDay())
                    ->max($employmentStart)
                    ->max($eligibleFrom);
                $windowEnd = $periodEnd;
                if ($rule->effective_to !== null) {
                    $windowEnd = $windowEnd->min(CarbonImmutable::parse($rule->effective_to, 'UTC')->startOfDay());
                }
                if (($employee->employment_ended_at ?? null) !== null) {
                    $windowEnd = $windowEnd->min(CarbonImmutable::parse($employee->employment_ended_at, 'UTC')->startOfDay());
                }
                $eligibleDays = $windowEnd->greaterThanOrEqualTo($windowStart)
                    ? (int) $windowStart->diffInDays($windowEnd) + 1
                    : 0;
                if ($eligibleDays <= 0) {
                    continue;
                }
                $proRataAmount = round(
                    (float) $rule->monthly_accrual_days * $eligibleDays / $periodStart->daysInMonth,
                    3,
                );
                $created += DB::transaction(function () use ($rule, $employee, $month, $periodStart, $periodEnd, $proRataAmount): int {
                    DB::table('leave_balances')->insertOrIgnore([
                        'employee_id' => $employee->id, 'leave_type_id' => $rule->leave_type_id,
                        'leave_policy_id' => $rule->leave_policy_id, 'period_year' => (int) substr($month, 0, 4),
                        'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                    ]);
                    $balance = DB::table('leave_balances')->where('employee_id', $employee->id)
                        ->where('leave_type_id', $rule->leave_type_id)->where('period_year', (int) substr($month, 0, 4))
                        ->lockForUpdate()->first();
                    if ($balance === null) {
                        throw new ConflictHttpException('The leave balance could not be initialized.');
                    }
                    if ((int) $balance->leave_policy_id !== (int) $rule->leave_policy_id) {
                        throw new ConflictHttpException('A balance cannot mix leave policy versions in one year.');
                    }

                    $carryKey = hash('sha256', implode('|', ['leave-carry-forward', $rule->leave_policy_id,
                        $rule->leave_type_id, $employee->id, $periodStart->year]));
                    if (! DB::table('leave_balance_transactions')->where('idempotency_key', $carryKey)->exists()
                        && $this->carryForwardReady($rule, $employee, $periodStart)) {
                        $previous = DB::table('leave_balances')->where('employee_id', $employee->id)
                            ->where('leave_type_id', $rule->leave_type_id)->where('period_year', $periodStart->year - 1)
                            ->lockForUpdate()->first();
                        $previousAvailable = $previous === null ? 0.0 : max(0.0,
                            (float) $previous->opening_days + (float) $previous->accrued_days + (float) $previous->adjusted_days
                                - (float) $previous->used_days - (float) $previous->pending_days);
                        $carry = min($previousAvailable, (float) $rule->maximum_carry_forward_days);
                        $expiry = max(0.0, $previousAvailable - $carry);
                        $yearStart = $periodStart->startOfYear();
                        if ($carry > 0) {
                            $opening = (float) $balance->opening_days + $carry;
                            $available = $opening + (float) $balance->accrued_days + (float) $balance->adjusted_days
                                - (float) $balance->used_days - (float) $balance->pending_days;
                            DB::table('leave_balances')->where('id', $balance->id)->update([
                                'opening_days' => number_format($opening, 3, '.', ''), 'updated_at' => now('UTC'),
                            ]);
                            $balance->opening_days = number_format($opening, 3, '.', '');
                            DB::table('leave_balance_transactions')->insert([
                                'leave_balance_id' => $balance->id, 'employee_id' => $employee->id,
                                'transaction_type' => 'adjustment', 'days_delta' => number_format($carry, 3, '.', ''),
                                'balance_after_days' => number_format(max(0, $available), 3, '.', ''),
                                'idempotency_key' => $carryKey,
                                'reason' => 'Policy carry-forward from '.($periodStart->year - 1),
                                'effective_date' => $yearStart->toDateString(), 'created_at_utc' => now('UTC'),
                            ]);
                        }
                        if ($previous !== null && $expiry > 0) {
                            $expiryKey = hash('sha256', implode('|', ['leave-expiry', $rule->leave_policy_id,
                                $rule->leave_type_id, $employee->id, $periodStart->year]));
                            if (! DB::table('leave_balance_transactions')->where('idempotency_key', $expiryKey)->exists()) {
                                $newAdjusted = (float) $previous->adjusted_days - $expiry;
                                DB::table('leave_balances')->where('id', $previous->id)->update([
                                    'adjusted_days' => number_format($newAdjusted, 3, '.', ''), 'updated_at' => now('UTC'),
                                ]);
                                DB::table('leave_balance_transactions')->insert([
                                    'leave_balance_id' => $previous->id, 'employee_id' => $employee->id,
                                    'transaction_type' => 'expiry', 'days_delta' => number_format(-$expiry, 3, '.', ''),
                                    'balance_after_days' => number_format($carry, 3, '.', ''), 'idempotency_key' => $expiryKey,
                                    'reason' => 'Policy carry-forward limit applied for '.$periodStart->year,
                                    'effective_date' => $yearStart->subDay()->toDateString(), 'created_at_utc' => now('UTC'),
                                ]);
                            }
                        }
                    }
                    $key = hash('sha256', implode('|', ['leave-accrual', $rule->leave_policy_id,
                        $rule->leave_type_id, $employee->id, $month]));
                    if (DB::table('leave_balance_transactions')->where('idempotency_key', $key)->exists()) {
                        return 0;
                    }
                    $remaining = max(0, (float) $rule->annual_entitlement_days - (float) $balance->accrued_days);
                    $amount = min($proRataAmount, $remaining);
                    if ($amount <= 0) {
                        return 0;
                    }
                    $accrued = (float) $balance->accrued_days + $amount;
                    $after = (float) $balance->opening_days + $accrued + (float) $balance->adjusted_days
                        - (float) $balance->used_days - (float) $balance->pending_days;
                    DB::table('leave_balances')->where('id', $balance->id)->update([
                        'accrued_days' => number_format($accrued, 3, '.', ''), 'updated_at' => now('UTC'),
                    ]);
                    DB::table('leave_balance_transactions')->insert([
                        'leave_balance_id' => $balance->id, 'employee_id' => $employee->id,
                        'transaction_type' => 'accrual', 'days_delta' => number_format($amount, 3, '.', ''),
                        'balance_after_days' => number_format(max(0, $after), 3, '.', ''), 'idempotency_key' => $key,
                        'reason' => 'Monthly accrual under approved leave policy '.$rule->code.' v'.$rule->version,
                        'effective_date' => $periodEnd->toDateString(), 'created_at_utc' => now('UTC'),
                    ]);

                    return 1;
                }, 3);
            }
        }

        return $created;
    }

    /**
     * Carry-forward may run in any month of the year, except that a
     * January run before December's accrual must wait: December's
     * accrual transaction (any policy version) proves the previous
     * year is complete. From February on, carry proceeds regardless
     * (December should have run; never lose carry forever). Employees
     * who joined in the current year have no December to wait for.
     */
    private function carryForwardReady(object $rule, object $employee, CarbonImmutable $periodStart): bool
    {
        if ($periodStart->month > 1) {
            return true;
        }
        $decemberStart = $periodStart->subYear()->setMonth(12)->startOfMonth();
        if (CarbonImmutable::parse($employee->employment_started_at, 'UTC')->greaterThan($decemberStart->endOfMonth())) {
            return true;
        }

        return DB::table('leave_balance_transactions as transactions')
            ->join('leave_balances as balances', 'balances.id', '=', 'transactions.leave_balance_id')
            ->where('transactions.employee_id', $employee->id)
            ->where('balances.leave_type_id', $rule->leave_type_id)
            ->where('transactions.transaction_type', 'accrual')
            ->whereBetween('transactions.effective_date', [
                $decemberStart->toDateString(), $decemberStart->endOfMonth()->toDateString(),
            ])->exists();
    }

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    public function adjustOpeningBalance(
        User $actor,
        int $employeeId,
        int $leaveTypeId,
        int $year,
        string $days,
        string $reason,
        string $idempotencyKey,
    ): array {
        $this->requirePermission($actor, 'leave.balances.adjust');
        // A-1: no self-benefit — an HR/Admin cannot raise their own
        // opening balance; another authorized actor must do it.
        abort_if($employeeId === $this->scope->activeEmployeeId($actor), 403,
            'You cannot adjust your own leave opening balance.');
        abort_unless($this->scope->containsEmployee($actor, 'leave.balances.view.all', $employeeId, ['organization']), 403);
        $amount = (float) $days;
        if ($amount <= 0) {
            throw ValidationException::withMessages(['days' => 'Opening balance must be greater than zero.']);
        }

        DB::transaction(function () use ($actor, $employeeId, $leaveTypeId, $year, $amount, $reason, $idempotencyKey): void {
            $rule = DB::table('leave_policy_leave_types as rules')
                ->join('leave_policies as policies', 'policies.id', '=', 'rules.leave_policy_id')
                ->where('rules.leave_type_id', $leaveTypeId)->where('policies.status', 'active')
                ->where('policies.effective_from', '<=', $year.'-12-31')
                ->where(fn ($query) => $query->whereNull('policies.effective_to')->orWhere('policies.effective_to', '>=', $year.'-01-01'))
                ->orderByDesc('policies.effective_from')->first(['rules.leave_policy_id']);
            if ($rule === null) {
                throw ValidationException::withMessages(['leave_type_id' => 'No approved policy covers this leave type and year.']);
            }
            DB::table('leave_balances')->insertOrIgnore([
                'employee_id' => $employeeId, 'leave_type_id' => $leaveTypeId,
                'leave_policy_id' => $rule->leave_policy_id, 'period_year' => $year,
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $balance = DB::table('leave_balances')->where('employee_id', $employeeId)
                ->where('leave_type_id', $leaveTypeId)->where('period_year', $year)->lockForUpdate()->first();
            abort_if($balance === null, 404);
            $key = hash('sha256', implode('|', ['leave-opening-adjustment', $actor->getKey(), $balance->id, $idempotencyKey]));
            if (DB::table('leave_balance_transactions')->where('idempotency_key', $key)->exists()) {
                throw new ConflictHttpException('This opening-balance adjustment has already been recorded.');
            }
            $updatedOpening = (float) $balance->opening_days + $amount;
            $available = $updatedOpening + (float) $balance->accrued_days + (float) $balance->adjusted_days
                - (float) $balance->used_days - (float) $balance->pending_days;
            if ($available < 0) {
                throw new ConflictHttpException('The opening balance cannot be lower than existing reservations.');
            }
            DB::table('leave_balances')->where('id', $balance->id)->update([
                'opening_days' => number_format($updatedOpening, 3, '.', ''), 'updated_at' => now('UTC'),
            ]);
            DB::table('leave_balance_transactions')->insert([
                'leave_balance_id' => $balance->id, 'employee_id' => $employeeId,
                'created_by_user_id' => $actor->getKey(), 'transaction_type' => 'adjustment',
                'days_delta' => number_format($amount, 3, '.', ''), 'balance_after_days' => number_format($available, 3, '.', ''),
                'idempotency_key' => $key, 'reason' => $reason, 'effective_date' => $year.'-01-01',
                'created_at_utc' => now('UTC'),
            ]);
            $this->audit->record($actor, 'leave.balance.opening_adjusted', 'leave_balance', (int) $balance->id,
                ['opening_days' => $balance->opening_days], ['opening_days' => number_format($updatedOpening, 3, '.', ''), 'reason' => $reason]);
        }, 3);

        return $this->balances($actor, $employeeId, $year);
    }

    /** @return array<string, mixed> */
    private function policy(int $id): array
    {
        $policy = DB::table('leave_policies')->where('id', $id)->first();
        abort_if($policy === null, 404);
        $policy->leave_types = DB::table('leave_policy_leave_types as rules')
            ->join('leave_types as types', 'types.id', '=', 'rules.leave_type_id')
            ->where('rules.leave_policy_id', $id)->orderBy('types.name')->get([
                'types.id as leave_type_id', 'types.code', 'types.name', 'rules.minimum_service_months',
                'rules.annual_entitlement_days', 'rules.monthly_accrual_days',
                'rules.maximum_carry_forward_days', 'rules.allow_half_day',
            ])->all();
        $settings = DB::table('system_settings')->where('setting_key', 'leave.policy.'.$id.'.application_rules')->value('setting_value');
        $policy->application_rules = is_string($settings) ? json_decode($settings, true) : null;

        return (array) $policy;
    }

    private function requirePermission(User $actor, string $permission): void
    {
        abort_unless($this->scope->hasPermission($actor, $permission), 403);
    }
}
