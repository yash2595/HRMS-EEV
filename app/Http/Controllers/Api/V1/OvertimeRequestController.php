<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\OvertimeRequest;
use App\Models\User;
use App\Services\Attendance\OvertimeRequestService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OvertimeRequestController extends Controller
{
    public function store(Request $request, OvertimeRequestService $overtime): JsonResponse
    {
        $data = $request->validate([
            'attendance_day_id' => ['required', 'integer', 'min:1'],
            'attendance_session_ids' => ['required', 'array', 'min:1', 'max:32'],
            'attendance_session_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'requested_minutes' => ['required', 'integer', 'min:1', 'max:65535'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'regular_work_summary' => ['required', 'string', 'min:3', 'max:4000'],
            'overtime_work_summary' => ['required', 'string', 'min:3', 'max:4000'],
        ]);

        return response()->json(['data' => $this->payload($overtime->submit($this->actor($request), $data))], 201);
    }

    public function storeLogoutReport(Request $request, OvertimeRequestService $overtime): JsonResponse
    {
        $data = $request->validate([
            'attendance_day_id' => ['required', 'integer', 'min:1'],
            'attendance_session_ids' => ['required', 'array', 'min:1', 'max:32'],
            'attendance_session_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'work_summary' => ['required', 'string', 'min:3', 'max:4000'],
        ]);

        return response()->json(['data' => $this->payload($overtime->submitLogoutReport($this->actor($request), $data))], 201);
    }

    public function own(Request $request, OvertimeRequestService $overtime): JsonResponse
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $overtime->own($this->actor($request), (int) ($data['per_page'] ?? 20));

        return $this->page($page);
    }

    public function reviewQueue(Request $request, OvertimeRequestService $overtime): JsonResponse
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $overtime->reviewQueue($this->actor($request), (int) ($data['per_page'] ?? 20));

        return $this->page($page);
    }

    public function decide(Request $request, string $overtimeRequest, OvertimeRequestService $overtime): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'approved_minutes' => ['required_if:decision,approved', 'prohibited_if:decision,rejected', 'integer', 'min:1', 'max:65535'],
            'remarks' => ['required_if:decision,rejected', 'nullable', 'string', 'max:2000'],
        ]);

        return response()->json(['data' => $this->payload($overtime->decide(
            $this->actor($request), (int) $overtimeRequest, $data['decision'],
            $data['approved_minutes'] ?? null, $data['remarks'] ?? null,
        ))]);
    }

    public function cancel(Request $request, string $overtimeRequest, OvertimeRequestService $overtime): JsonResponse
    {
        return response()->json(['data' => $this->payload($overtime->cancel($this->actor($request), (int) $overtimeRequest))]);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    /** @return array<string, mixed> */
    private function payload(OvertimeRequest $record): array
    {
        $record->loadMissing('latestWorkReport');
        $report = $record->latestWorkReport;

        return [
            'id' => (int) $record->getKey(),
            'employee_id' => (int) $record->employee_id,
            'attendance_day_id' => (int) $record->attendance_day_id,
            'work_date' => $record->work_date->toDateString(),
            'requested_minutes' => $record->requested_minutes,
            'eligible_minutes' => $record->eligible_minutes,
            'approved_minutes' => $record->approved_minutes,
            'status' => $record->status,
            'reason' => $record->reason,
            'work_report_version' => $report?->version,
            'regular_work_summary' => $report?->regular_work_summary,
            'overtime_work_summary' => $report?->work_summary,
            'reported_minutes' => $report?->reported_minutes,
            'evidence_calculated_at_utc' => $record->evidence_calculated_at_utc?->utc()->toIso8601String(),
        ];
    }

    private function page(LengthAwarePaginator $page): JsonResponse
    {
        return response()->json([
            'data' => $page->getCollection()->map(fn (OvertimeRequest $record): array => $this->payload($record))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }
}
