<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AttendanceCorrectionRequest;
use App\Models\User;
use App\Services\Attendance\AttendanceCorrectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceCorrectionController extends Controller
{
    public function index(Request $request, AttendanceCorrectionService $corrections): JsonResponse
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $corrections->ownRequests($this->actor($request), (int) ($data['per_page'] ?? 20));

        return response()->json([
            'data' => $page->getCollection()->map(fn (AttendanceCorrectionRequest $item): array => $this->payload($item))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function reviewQueue(Request $request, AttendanceCorrectionService $corrections): JsonResponse
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $corrections->reviewQueue($this->actor($request), (int) ($data['per_page'] ?? 20));

        return response()->json([
            'data' => $page->getCollection()->map(fn (AttendanceCorrectionRequest $item): array => $this->payload($item))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function store(Request $request, AttendanceCorrectionService $corrections): JsonResponse
    {
        $data = $request->validate([
            'attendance_day_id' => ['required', 'integer', 'min:1'],
            'attendance_session_id' => ['required', 'integer', 'min:1'],
            'boundary' => ['required', 'in:check_in,check_out'],
            'action' => ['required', 'in:add,change,remove'],
            'proposed_at_utc' => ['required_unless:action,remove', 'string', 'max:40'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $record = $corrections->request($this->actor($request), $data);

        return response()->json(['data' => $this->payload($record)], 201);
    }

    public function decide(Request $request, string $correction, AttendanceCorrectionService $corrections): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'resolution_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);
        $record = $corrections->review(
            $this->actor($request),
            (int) $correction,
            $data['decision'],
            $data['resolution_note'] ?? null,
        );

        return response()->json(['data' => $this->payload($record)]);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    /** @return array<string, mixed> */
    private function payload(AttendanceCorrectionRequest $record): array
    {
        return [
            'id' => (int) $record->getKey(),
            'attendance_day_id' => (int) $record->attendance_day_id,
            'attendance_session_id' => $record->attendance_session_id === null ? null : (int) $record->attendance_session_id,
            'employee_id' => (int) $record->employee_id,
            'boundary' => $record->boundary,
            'action' => $record->action,
            'original_at_utc' => $record->original_at_utc?->utc()->toIso8601String(),
            'proposed_at_utc' => $record->proposed_at_utc?->utc()->toIso8601String(),
            'reason' => $record->reason,
            'status' => $record->status,
            'reviewed_at' => $record->reviewed_at?->utc()->toIso8601String(),
            'resolution_note' => $record->resolution_note,
        ];
    }
}
