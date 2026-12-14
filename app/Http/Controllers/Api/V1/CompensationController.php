<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\CompensationManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class CompensationController extends Controller
{
    public function salaryHistory(Request $request, CompensationManagementService $compensation): JsonResponse
    {
        $data = $request->validate(['employee_id' => ['sometimes', 'integer', 'min:1']]);

        return response()->json($compensation->salaryHistory(
            $this->actor($request), isset($data['employee_id']) ? (int) $data['employee_id'] : null,
        ))->header('Cache-Control', 'private, no-store');
    }

    public function createSalaryDraft(Request $request, CompensationManagementService $compensation): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'employee_id' => ['required', 'integer', 'min:1'], 'effective_from' => ['required', 'date_format:Y-m-d'],
            'pay_frequency' => ['required', 'in:monthly,annual,hourly'],
            'gross_amount' => ['required', 'numeric', 'min:0', 'max:99999999999999.99', 'decimal:0,2'],
            'currency' => ['required', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'components' => ['required', 'array', 'min:1', 'max:30'],
            'components.*' => ['required', 'array:salary_component_id,amount'],
            'components.*.salary_component_id' => ['required', 'integer', 'min:1', 'distinct'],
            'components.*.amount' => ['required', 'numeric', 'min:0', 'max:99999999999999.99', 'decimal:0,2'],
            'status' => ['prohibited'],
        ]);
        $data = $validator->validate();

        return response()->json(['data' => $compensation->createSalaryDraft($this->actor($request), $data)], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function activateSalary(Request $request, string $record, CompensationManagementService $compensation): JsonResponse
    {
        $data = $request->validate(['approval_reason' => ['required', 'string', 'min:20', 'max:2000']]);

        return response()->json(['data' => $compensation->activateSalaryRecord(
            $this->actor($request), (int) $record, $data['approval_reason'],
        )])->header('Cache-Control', 'private, no-store');
    }

    public function ownIncentives(Request $request, CompensationManagementService $compensation): JsonResponse
    {
        return response()->json($compensation->ownApprovedIncentives($this->actor($request)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function requestIncentive(Request $request, CompensationManagementService $compensation): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'], 'project_id' => ['nullable', 'integer', 'min:1'],
            'requested_amount' => ['required', 'numeric', 'gt:0', 'max:999999999999.99', 'decimal:0,2'],
            'currency' => ['required', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'achievement' => ['required', 'string', 'min:8', 'max:500'], 'justification' => ['required', 'string', 'min:20', 'max:10000'],
            'performance_metrics' => ['nullable', 'array', 'max:32'], 'supporting_document_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['prohibited'], 'requested_by_user_id' => ['prohibited'], 'approved_by_user_id' => ['prohibited'],
        ]);

        return response()->json(['data' => $compensation->requestIncentive($this->actor($request), $data)], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
