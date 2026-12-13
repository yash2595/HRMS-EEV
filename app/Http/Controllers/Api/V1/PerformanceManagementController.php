<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\PerformanceManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class PerformanceManagementController extends Controller
{
    public function templates(Request $request, PerformanceManagementService $performance): JsonResponse
    {
        return response()->json(['data' => $performance->templates($this->actor($request))]);
    }

    public function storeTemplate(Request $request, PerformanceManagementService $performance): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:48', 'regex:/^[A-Za-z0-9_-]+$/', 'unique:kpi_templates,code'],
            'name' => ['required', 'string', 'max:160'], 'description' => ['nullable', 'string', 'max:5000'],
            'measurement_type' => ['required', 'in:numeric,boolean,percentage'], 'unit' => ['nullable', 'string', 'max:48'],
            'default_target' => ['nullable', 'numeric', 'min:0', 'max:9999999999.9999', 'decimal:0,4'],
            'status' => ['prohibited'], 'version' => ['prohibited'],
        ]);

        return response()->json(['data' => $performance->createTemplate($this->actor($request), $data)], 201);
    }

    public function activateTemplate(Request $request, string $template, PerformanceManagementService $performance): JsonResponse
    {
        $data = $request->validate(['approval_reason' => ['required', 'string', 'min:20', 'max:2000']]);

        return response()->json(['data' => $performance->activateTemplate(
            $this->actor($request), (int) $template, $data['approval_reason'],
        )]);
    }

    public function cycles(Request $request, PerformanceManagementService $performance): JsonResponse
    {
        return response()->json(['data' => $performance->cycles($this->actor($request))]);
    }

    public function storeCycle(Request $request, PerformanceManagementService $performance): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'code' => ['required', 'string', 'max:48', 'regex:/^[A-Za-z0-9_-]+$/', 'unique:performance_cycles,code'],
            'name' => ['required', 'string', 'max:160'], 'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'appraisal_window_starts_on' => ['nullable', 'date_format:Y-m-d'],
            'appraisal_window_ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:appraisal_window_starts_on'],
            'score_component_weights' => ['sometimes', 'array', 'min:1', 'max:32'],
            'score_component_weights.*' => ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,3'],
            'status' => ['prohibited'],
        ]);
        $validator->after(function ($validator): void {
            $data = $validator->getData();
            foreach (array_keys((array) ($data['score_component_weights'] ?? [])) as $key) {
                if (! is_string($key) || ! preg_match('/^[a-z][a-z0-9_]{1,47}$/D', $key)) {
                    $validator->errors()->add('score_component_weights', 'Use stable lowercase names for approved components.');

                    return;
                }
            }
            $weights = $data['score_component_weights'] ?? null;
            if (is_array($weights) && $weights !== []
                && count(array_filter($weights, 'is_numeric')) === count($weights)
                && abs(array_sum($weights) - 100) > 0.0005) {
                $validator->errors()->add('score_component_weights', 'Approved component weights must total exactly 100%.');
            }
        });
        $data = $validator->validate();

        return response()->json(['data' => $performance->createCycle(
            $this->actor($request), $data, $data['score_component_weights'] ?? [],
        )], 201);
    }

    public function openCycle(Request $request, string $cycle, PerformanceManagementService $performance): JsonResponse
    {
        $data = $request->validate(['approval_reason' => ['required', 'string', 'min:20', 'max:2000']]);

        return response()->json(['data' => $performance->openCycle(
            $this->actor($request), (int) $cycle, $data['approval_reason'],
        )]);
    }

    public function assignKpi(Request $request, PerformanceManagementService $performance): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'], 'performance_cycle_id' => ['required', 'integer', 'min:1'],
            'kpi_template_id' => ['required', 'integer', 'min:1'], 'target_value' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            'weight_percent' => ['required', 'numeric', 'gt:0', 'max:100', 'decimal:0,3'],
        ]);

        return response()->json(['data' => $performance->assignKpi($this->actor($request), $data)], 201);
    }

    public function records(Request $request, string $cycle, PerformanceManagementService $performance): JsonResponse
    {
        $data = $request->validate(['employee_id' => ['sometimes', 'integer', 'min:1']]);

        return response()->json($performance->records(
            $this->actor($request), (int) $cycle, isset($data['employee_id']) ? (int) $data['employee_id'] : null,
        ));
    }

    public function submitActual(Request $request, string $record, PerformanceManagementService $performance): JsonResponse
    {
        $data = $request->validate(['actual_value' => ['required', 'numeric', 'min:0', 'max:9999999999.9999', 'decimal:0,4']]);

        return response()->json(['data' => $performance->submitActual($this->actor($request), (int) $record, $data['actual_value'])]);
    }

    public function submitCycle(Request $request, string $cycle, PerformanceManagementService $performance): JsonResponse
    {
        return response()->json(['data' => $performance->submitCycleKpis($this->actor($request), (int) $cycle)]);
    }

    public function reviewKpi(Request $request, string $record, PerformanceManagementService $performance): JsonResponse
    {
        $data = $request->validate(['reviewer_comments' => ['nullable', 'string', 'max:5000']]);

        return response()->json(['data' => $performance->reviewKpi(
            $this->actor($request), (int) $record, $data['reviewer_comments'] ?? null,
        )]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
