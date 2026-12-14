<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Attendance\TcrMonthlyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * TCR monthly flow endpoints (Yash spec 2026-12-14). Contract:
 *  GET  /tcr/monthly/{yyyy-mm}                          own month
 *  POST /tcr/monthly/{yyyy-mm}/submit                   lock + notify TL/Manager/Admin
 *  GET  /tcr/monthly/{yyyy-mm}/export?format=xlsx|pdf   own, or reviewer via employee_id
 *  GET  /tcr/monthly/review?month=yyyy-mm               reviewer list (scoped)
 *  GET  /tcr/monthly/review/{employeeId}/{yyyy-mm}      reviewer detail
 *  POST /tcr/monthly/{yyyy-mm}/correction-requests      raise correction (post-submit)
 *  GET  /tcr/monthly/{yyyy-mm}/correction-requests      own correction list
 *  GET  /tcr/monthly/correction-requests?scope=pending_for_me
 *       reviewer queue: pending corrections the actor can decide
 *       (employee's TL; Manager/Admin fallback only when no TL)
 *  POST /tcr/monthly/correction-requests/{id}/approve|reject
 */
class TcrMonthlyController extends Controller
{
    public function show(Request $request, string $month, TcrMonthlyService $monthly): JsonResponse
    {
        return response()->json(['data' => $monthly->ownMonth($this->actor($request), $month)]);
    }

    public function submit(Request $request, string $month, TcrMonthlyService $monthly): JsonResponse
    {
        return response()->json(['data' => $monthly->submitMonth($this->actor($request), $month)]);
    }

    public function export(Request $request, string $month, TcrMonthlyService $monthly): Response
    {
        $data = $request->validate([
            'format' => ['required', 'in:xlsx,pdf'],
            'employee_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $file = $monthly->export($this->actor($request), $month, $data['format'],
            isset($data['employee_id']) ? (int) $data['employee_id'] : null);

        return response($file['contents'], 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"',
        ]);
    }

    public function reviewIndex(Request $request, TcrMonthlyService $monthly): JsonResponse
    {
        $data = $request->validate(['month' => ['required', 'date_format:Y-m']]);

        return response()->json($monthly->reviewList($this->actor($request), $data['month']));
    }

    public function reviewShow(Request $request, string $employeeId, string $month, TcrMonthlyService $monthly): JsonResponse
    {
        return response()->json(['data' => $monthly->reviewDetail($this->actor($request), (int) $employeeId, $month)]);
    }

    public function storeCorrection(Request $request, string $month, TcrMonthlyService $monthly): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'changes' => ['required', 'array', 'min:1', 'max:31'],
            'changes.*.date' => ['required', 'date_format:Y-m-d'],
            'changes.*.entries' => ['required', 'array', 'min:1', 'max:50'],
            'changes.*.entries.*.work_description' => ['required', 'string', 'max:1000'],
            'changes.*.entries.*.work_completed' => ['nullable', 'string', 'max:10000'],
            'changes.*.entries.*.duration_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'changes.*.entries.*.hours' => ['nullable', 'integer', 'min:0', 'max:24'],
            'changes.*.entries.*.minutes' => ['nullable', 'integer', 'min:0', 'max:59'],
            'changes.*.entries.*.project_id' => ['nullable', 'integer', 'min:1'],
            'changes.*.entries.*.project_task_id' => ['nullable', 'integer', 'min:1'],
            'changes.*.entries.*.work_task_id' => ['nullable', 'integer', 'min:1'],
            'changes.*.entries.*.remarks' => ['nullable', 'string', 'max:5000'],
        ]);

        return response()->json(['data' => $monthly->createCorrectionRequest(
            $this->actor($request), $month, $data['reason'], $data['changes'])], 201);
    }

    public function correctionIndex(Request $request, string $month, TcrMonthlyService $monthly): JsonResponse
    {
        return response()->json($monthly->ownCorrectionRequests($this->actor($request), $month));
    }

    public function pendingCorrections(Request $request, TcrMonthlyService $monthly): JsonResponse
    {
        $request->validate([
            'scope' => ['required', 'in:pending_for_me'],
        ]);

        return response()->json($monthly->pendingCorrectionRequestsForReviewer($this->actor($request)));
    }

    public function approveCorrection(Request $request, string $id, TcrMonthlyService $monthly): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        return response()->json(['data' => $monthly->decideCorrectionRequest(
            $this->actor($request), (int) $id, true, $data['reason'] ?? null)]);
    }

    public function rejectCorrection(Request $request, string $id, TcrMonthlyService $monthly): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:2000']]);

        return response()->json(['data' => $monthly->decideCorrectionRequest(
            $this->actor($request), (int) $id, false, $data['reason'])]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
