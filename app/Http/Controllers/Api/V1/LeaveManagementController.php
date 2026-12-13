<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\LeaveApplicationService;
use App\Services\Employees\LeaveBalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaveManagementController extends Controller
{
    public function applications(Request $request, LeaveApplicationService $applications): JsonResponse
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return response()->json($applications->ownHistory($this->actor($request), (int) ($data['per_page'] ?? 20)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function showApplication(Request $request, string $application, LeaveApplicationService $applications): JsonResponse
    {
        return response()->json(['data' => $applications->showOwn($this->actor($request), (int) $application)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function apply(Request $request, LeaveApplicationService $applications): JsonResponse
    {
        if (array_diff(array_keys($request->all()), [
            'leave_type_id', 'starts_on', 'ends_on', 'half_day', 'half_day_period', 'pay_classification', 'reason', 'supporting_document_id', '_token',
        ]) !== []) {
            return response()->json(['message' => 'Provide only leave application fields.'], 422);
        }
        $data = $request->validate([
            'leave_type_id' => ['required', 'integer', 'min:1'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'half_day' => ['sometimes', 'boolean'],
            'half_day_period' => ['nullable', 'in:first_half,second_half'],
            'pay_classification' => ['sometimes', 'in:paid,unpaid'],
            'reason' => ['required', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail): void {
                if (mb_strlen(trim((string) $value)) < 5) {
                    $fail('Enter a reason with at least five non-space characters.');
                }
            }],
            'supporting_document_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json(['data' => $applications->apply($this->actor($request), $data)], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function updateApplication(Request $request, string $application, LeaveApplicationService $applications): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            ...$this->applicationFields(),
        ]);

        return response()->json(['data' => $applications->updatePending(
            $this->actor($request), (int) $application, $data, (int) $data['expected_version'],
        )])->header('Cache-Control', 'private, no-store');
    }

    public function approveApplication(Request $request, string $application, LeaveApplicationService $applications): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        return response()->json(['data' => $applications->decide($this->actor($request), (int) $application, 'approved', trim((string) ($data['reason'] ?? '')))])
            ->header('Cache-Control', 'private, no-store');
    }

    public function rejectApplication(Request $request, string $application, LeaveApplicationService $applications): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail): void {
            if (mb_strlen(trim((string) $value)) < 3) {
                $fail('Enter a rejection reason with at least three non-space characters.');
            }
        }]]);

        return response()->json(['data' => $applications->decide($this->actor($request), (int) $application, 'rejected', trim($data['reason']))])
            ->header('Cache-Control', 'private, no-store');
    }

    public function requestModification(Request $request, string $application, LeaveApplicationService $applications): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail): void {
            if (mb_strlen(trim((string) $value)) < 3) {
                $fail('Enter a modification request with at least three non-space characters.');
            }
        }]]);

        return response()->json(['data' => $applications->decide($this->actor($request), (int) $application, 'clarification_requested', trim($data['reason']))])
            ->header('Cache-Control', 'private, no-store');
    }

    public function cancelApplication(Request $request, string $application, LeaveApplicationService $applications): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail): void {
            if (mb_strlen(trim((string) $value)) < 3) {
                $fail('Enter a cancellation reason with at least three non-space characters.');
            }
        }]]);

        return response()->json(['data' => $applications->cancel(
            $this->actor($request), (int) $application, $data['reason'],
        )])->header('Cache-Control', 'private, no-store');
    }

    public function respondToClarification(Request $request, string $application, LeaveApplicationService $applications): JsonResponse
    {
        $data = $request->validate([
            'response' => ['required', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail): void {
                if (mb_strlen(trim((string) $value)) < 5) {
                    $fail('Enter a response with at least five non-space characters.');
                }
            }],
            'expected_version' => ['required', 'integer', 'min:1'],
            ...$this->applicationFields(),
        ]);

        return response()->json(['data' => $applications->respondToClarification(
            $this->actor($request), (int) $application, trim($data['response']), $data, (int) $data['expected_version'],
        )])->header('Cache-Control', 'private, no-store');
    }

    /** @return array<string, array<int, mixed>> */
    private function applicationFields(): array
    {
        return [
            'leave_type_id' => ['required', 'integer', 'min:1'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'half_day' => ['sometimes', 'boolean'],
            'half_day_period' => ['nullable', 'in:first_half,second_half'],
            'pay_classification' => ['required', 'in:paid,unpaid'],
            'reason' => ['required', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail): void {
                if (mb_strlen(trim((string) $value)) < 5) {
                    $fail('Enter a reason with at least five non-space characters.');
                }
            }],
            'supporting_document_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function types(Request $request, LeaveBalanceService $leaves): JsonResponse
    {
        return response()->json(['data' => $leaves->types($this->actor($request))]);
    }

    public function storeType(Request $request, LeaveBalanceService $leaves): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/', 'unique:leave_types,code'],
            'name' => ['required', 'string', 'max:120', 'unique:leave_types,name'], 'description' => ['nullable', 'string', 'max:2000'],
            'is_paid' => ['sometimes', 'boolean'], 'requires_supporting_document' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => $leaves->createType($this->actor($request), $data)], 201);
    }

    public function policies(Request $request, LeaveBalanceService $leaves): JsonResponse
    {
        return response()->json(['data' => $leaves->policies($this->actor($request))]);
    }

    public function storePolicy(Request $request, LeaveBalanceService $leaves): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:48', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:160'], 'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'leave_types' => ['required', 'array', 'min:1', 'max:50'],
            'leave_types.*' => ['required', 'array:leave_type_id,minimum_service_months,annual_entitlement_days,monthly_accrual_days,maximum_carry_forward_days,allow_half_day'],
            'leave_types.*.leave_type_id' => ['required', 'integer', 'min:1', 'distinct'],
            'leave_types.*.minimum_service_months' => ['required', 'integer', 'min:0', 'max:1200'],
            'leave_types.*.annual_entitlement_days' => ['required', 'numeric', 'min:0', 'max:366', 'decimal:0,3'],
            'leave_types.*.monthly_accrual_days' => ['required', 'numeric', 'min:0', 'max:31', 'decimal:0,3'],
            'leave_types.*.maximum_carry_forward_days' => ['required', 'numeric', 'min:0', 'max:366', 'decimal:0,3'],
            'leave_types.*.allow_half_day' => ['required', 'boolean'],
            'application_rules' => ['required', 'array:advance_notice_days,advance_exempt_type_codes,exclude_weekly_offs,exclude_holidays,allow_unpaid,sandwich_review,balance_shortfall_behavior,required_document_types'],
            'application_rules.advance_notice_days' => ['required', 'integer', 'min:0', 'max:90'],
            'application_rules.advance_exempt_type_codes' => ['sometimes', 'array', 'max:50'],
            'application_rules.advance_exempt_type_codes.*' => ['required', 'string', 'max:32', 'distinct', 'exists:leave_types,code'],
            'application_rules.exclude_weekly_offs' => ['required', 'boolean'],
            'application_rules.exclude_holidays' => ['required', 'boolean'],
            'application_rules.allow_unpaid' => ['required', 'boolean'],
            'application_rules.sandwich_review' => ['required', 'boolean'],
            'application_rules.balance_shortfall_behavior' => ['sometimes', 'in:block,split_paid_unpaid'],
            'application_rules.required_document_types' => ['sometimes', 'array', 'max:50'],
            'application_rules.required_document_types.*' => ['required', 'array', 'max:20'],
            'application_rules.required_document_types.*.*' => ['required', 'string', \Illuminate\Validation\Rule::in(config('employee-documents.types'))],
            'status' => ['prohibited'], 'approved_by_user_id' => ['prohibited'], 'approved_at_utc' => ['prohibited'],
        ]);

        return response()->json(['data' => $leaves->createPolicyDraft($this->actor($request), $data)], 201);
    }

    public function activatePolicy(Request $request, string $policy, LeaveBalanceService $leaves): JsonResponse
    {
        $data = $request->validate([
            'approval_reason' => ['required', 'string', 'min:20', 'max:2000'],
            'status' => ['prohibited'], 'approved_by_user_id' => ['prohibited'], 'approved_at_utc' => ['prohibited'],
        ]);

        return response()->json(['data' => $leaves->activatePolicy($this->actor($request), (int) $policy, $data['approval_reason'])]);
    }

    public function importPolicy(Request $request, \App\Services\Employees\CalendarAndPolicyImportService $importer): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,csv,txt', 'max:10240'],
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2200'],
            'activate' => ['sometimes', 'boolean'],
        ]);

        return response()->json([
            'data' => $importer->importLeavePolicy(
                $this->actor($request),
                $request->file('file'),
                isset($data['year']) ? (int) $data['year'] : null,
                $request->boolean('activate', true),
            ),
        ], 201);
    }

    public function balances(Request $request, LeaveBalanceService $leaves): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2200'],
        ]);

        return response()->json($leaves->balances(
            $this->actor($request), isset($data['employee_id']) ? (int) $data['employee_id'] : null,
            (int) ($data['year'] ?? now('UTC')->year),
        ));
    }

    public function adjustOpeningBalance(Request $request, LeaveBalanceService $leaves): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'], 'leave_type_id' => ['required', 'integer', 'min:1'],
            'year' => ['required', 'integer', 'min:2000', 'max:2200'], 'days' => ['required', 'numeric', 'gt:0', 'max:366', 'decimal:0,3'],
            'reason' => ['required', 'string', 'min:10', 'max:255'],
        ]);
        $key = $request->header('Idempotency-Key');
        validator(['key' => $key], ['key' => ['required', 'string', 'min:16', 'max:128']])->validate();

        return response()->json($leaves->adjustOpeningBalance(
            $this->actor($request), (int) $data['employee_id'], (int) $data['leave_type_id'],
            (int) $data['year'], (string) $data['days'], $data['reason'], $key,
        ));
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
