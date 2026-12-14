<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\PerformanceRecordService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PerformanceRecordController extends Controller
{
    public function index(Request $request, PerformanceRecordService $records): JsonResponse
    {
        $data = $request->validate(['employee_id' => ['sometimes', 'integer', 'min:1']]);

        return response()->json($records->index(
            $this->actor($request), isset($data['employee_id']) ? (int) $data['employee_id'] : null,
        ));
    }

    public function issue(Request $request, PerformanceRecordService $records): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'], 'plan_type' => ['required', Rule::in(\App\Services\Employees\PerformanceRecordService::PLAN_TYPES)],
            'issued_on' => ['required', 'date_format:Y-m-d'], 'description' => ['required', 'string', 'min:10', 'max:10000'],
            'review_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issued_on'],
            'supporting_document_id' => ['nullable', 'integer', 'min:1'], 'status' => ['prohibited'],
        ]);

        return response()->json(['data' => $records->issue($this->actor($request), $data)], 201);
    }

    public function acknowledge(Request $request, string $record, PerformanceRecordService $records): JsonResponse
    {
        return response()->json(['data' => $records->acknowledge($this->actor($request), (int) $record)]);
    }

    public function transition(Request $request, string $record, PerformanceRecordService $records): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['in_progress', 'under_review', 'closed', 'cancelled'])],
            'closure_remarks' => ['nullable', 'string', 'max:5000'],
        ]);

        return response()->json(['data' => $records->transition(
            $this->actor($request), (int) $record, $data['status'], $data['closure_remarks'] ?? null,
        )]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
