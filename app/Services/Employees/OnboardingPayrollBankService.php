<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\EmployeePayrollBankDetail;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class OnboardingPayrollBankService
{
    public function __construct(
        private readonly OnboardingPersonalInformation $onboarding,
        private readonly EmployeeScopedAuthorization $authorization,
        private readonly WorkspaceContext $workspace,
        private readonly OrganizationAudit $audit,
    ) {}

    public function show(User $actor): array
    {
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);

        return $this->representation($employee->payrollBankDetail()->first());
    }

    public function reviewDetails(User $actor, int $employeeId): array
    {
        return DB::transaction(function () use ($actor, $employeeId): array {
            $reviewer = User::query()->findOrFail($actor->id);
            abort_unless(in_array($this->workspace->activeRoleName($reviewer), ['HR', 'Admin'], true), 403);
            $employee = $this->authorization->employees($reviewer, 'employees.documents.salary.manage', ['organization'])
                ->whereKey($employeeId)->firstOrFail();
            abort_if((int) $employee->user_id === (int) $reviewer->id, 403);
            $detail = $employee->payrollBankDetail()->firstOrFail();
            if ($detail->verification_status !== 'pending') {
                throw new ConflictHttpException('Only pending bank details can be opened for review.');
            }
            $proof = $employee->documents()->whereKey($detail->proof_document_id)->firstOrFail();
            abort_unless($proof->document_type === 'bank_account_proof', 404);
            if ($proof->verification_status !== 'verified') {
                throw new ConflictHttpException('Verify the bank proof document before reviewing account details.');
            }
            $this->audit->record($reviewer, 'onboarding.payroll_bank_details_viewed', 'employee', $employeeId, null, [
                'fields_viewed' => ['account_holder_name', 'bank_name', 'account_number', 'ifsc_code', 'proof_document_id'],
                'proof_document_id' => (int) $proof->id,
            ]);

            return [
                'employee_id' => (int) $employee->id,
                'account_holder_name' => $detail->account_holder_name,
                'bank_name' => $detail->bank_name,
                'account_number' => $detail->account_number,
                'ifsc_code' => $detail->ifsc_code,
                'proof_document_id' => (int) $proof->id,
                'verification_status' => $detail->verification_status,
            ];
        }, 3);
    }

    /** @param array<string, mixed> $input */
    public function save(User $actor, array $input): array
    {
        $allowed = ['account_holder_name', 'bank_name', 'account_number', 'account_number_confirmation', 'ifsc_code', 'proof_document_id'];
        if ($input === [] || array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages(['bank_details' => 'Provide only the approved bank account fields.']);
        }
        if (isset($input['ifsc_code']) && is_string($input['ifsc_code'])) {
            $input['ifsc_code'] = strtoupper(trim($input['ifsc_code']));
        }
        $data = Validator::make($input, [
            'account_holder_name' => ['required', 'string', 'max:160'],
            'bank_name' => ['required', 'string', 'max:120'],
            'account_number' => ['required', 'string', 'regex:/^[0-9]{6,34}$/D'],
            'account_number_confirmation' => ['required', 'same:account_number'],
            'ifsc_code' => ['required', 'string', 'size:11', 'regex:/^[A-Z]{4}0[A-Z0-9]{6}$/D'],
            'proof_document_id' => ['required', 'integer', 'min:1'],
        ])->validate();
        unset($data['account_number_confirmation']);

        return DB::transaction(function () use ($actor, $data): array {
            $employee = Employee::query()->where('user_id', $actor->id)->lockForUpdate()->firstOrFail();
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->onboarding->assertEditable($user, $employee);
            $proof = $employee->documents()->whereKey($data['proof_document_id'])
                ->where('document_type', 'bank_account_proof')
                ->whereIn('verification_status', ['pending', 'verified'])
                ->lockForUpdate()->first();
            if ($proof === null) {
                throw ValidationException::withMessages(['proof_document_id' => 'Choose an available bank proof uploaded for this employee.']);
            }
            app(EmployeeDocumentService::class)->assertAvailableForLink($user, $employee, $proof);

            $detail = $employee->payrollBankDetail()->lockForUpdate()->first();
            $before = $detail === null ? null : [
                'verification_status' => $detail->verification_status,
                'proof_document_id' => $detail->proof_document_id,
            ];
            $detail ??= new EmployeePayrollBankDetail(['employee_id' => $employee->id]);
            $detail->fill([
                'account_holder_name' => trim($data['account_holder_name']),
                'bank_name' => trim($data['bank_name']),
                'account_number' => $data['account_number'],
                'ifsc_code' => $data['ifsc_code'],
                'proof_document_id' => (int) $proof->id,
                'verification_status' => 'pending',
                'reviewed_by_user_id' => null,
                'reviewed_at_utc' => null,
            ])->save();
            $this->audit->record($user, 'onboarding.payroll_bank_details_saved', 'employee', (int) $employee->id, $before, [
                'verification_status' => 'pending', 'proof_document_id' => (int) $proof->id,
                'fields_updated' => ['account_holder_name', 'bank_name', 'account_number', 'ifsc_code', 'proof_document_id'],
            ]);

            return $this->representation($detail->refresh());
        }, 3);
    }

    /** @param array<string, mixed> $input */
    public function review(User $actor, int $employeeId, array $input): array
    {
        if (array_diff(array_keys($input), ['verification_status', 'decision_reason_code']) !== []) {
            throw ValidationException::withMessages(['bank_details' => 'Provide only the review status and approved reason code.']);
        }
        $data = Validator::make($input, [
            'verification_status' => ['required', Rule::in(['verified', 'rejected'])],
            'decision_reason_code' => ['required', Rule::in(['verified_against_proof', 'proof_mismatch', 'proof_unavailable'])],
        ])->validate();

        return DB::transaction(function () use ($actor, $employeeId, $data): array {
            $reviewer = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $role = $this->workspace->activeRoleName($reviewer);
            abort_unless(in_array($role, ['HR', 'Admin'], true), 403);
            $employee = $this->authorization->employees($reviewer, 'employees.documents.salary.manage', ['organization'])
                ->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            abort_if((int) $employee->user_id === (int) $reviewer->id, 403);
            $detail = $employee->payrollBankDetail()->lockForUpdate()->firstOrFail();
            $proof = $employee->documents()->whereKey($detail->proof_document_id)->lockForUpdate()->firstOrFail();
            abort_unless($proof->document_type === 'bank_account_proof', 422);
            $decisionMatchesEvidence = $data['verification_status'] === 'verified'
                ? $data['decision_reason_code'] === 'verified_against_proof' && $proof->verification_status === 'verified'
                : $data['decision_reason_code'] === 'proof_mismatch'
                    || ($data['decision_reason_code'] === 'proof_unavailable' && $proof->verification_status === 'rejected');
            abort_unless($decisionMatchesEvidence, 422);
            $before = ['verification_status' => $detail->verification_status];
            $detail->forceFill([
                'verification_status' => $data['verification_status'],
                'reviewed_by_user_id' => $reviewer->id,
                'reviewed_at_utc' => now('UTC'),
            ])->save();
            $this->audit->record($reviewer, 'onboarding.payroll_bank_details_'.$data['verification_status'], 'employee', $employeeId,
                $before, ['verification_status' => $data['verification_status'], 'decision_reason_code' => $data['decision_reason_code']]);

            return $this->representation($detail->refresh());
        }, 3);
    }

    private function representation(?EmployeePayrollBankDetail $detail): array
    {
        if ($detail === null) {
            return ['configured' => false];
        }
        $account = $detail->account_number;

        return [
            'configured' => true,
            'account_holder_name' => $detail->account_holder_name,
            'bank_name' => $detail->bank_name,
            'account_number_masked' => '••••'.substr($account, -4),
            'ifsc_code' => $detail->ifsc_code,
            'proof_document_id' => (int) $detail->proof_document_id,
            'verification_status' => $detail->verification_status,
            'reviewed_at_utc' => $detail->reviewed_at_utc,
        ];
    }
}
