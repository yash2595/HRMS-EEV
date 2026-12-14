<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\RequestMemo;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LegacyAttendanceSessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->can('attendance.history.view.all'), 403);
        abort_unless(RequestMemo::hasTable('legacy_attendance_session_flags'), 503, 'Legacy attendance review is not available until the safe pairing migration is applied.');

        $page = DB::table('legacy_attendance_session_flags as flags')
            ->leftJoin('employees', 'employees.id', '=', 'flags.employee_id')
            ->leftJoin('users', 'users.id', '=', 'employees.user_id')
            ->select([
                'flags.employee_id', 'flags.attendance_session_id', 'flags.check_in_at_utc',
                'flags.work_mode', 'users.name as employee_name',
            ])
            ->orderByDesc('flags.flagged_at_utc')->orderByDesc('flags.id')
            ->paginate(min(100, max(1, (int) $request->query('per_page', 50))))
            ->through(static fn (object $row): array => [
                'employee_id' => (int) $row->employee_id,
                'employee' => $row->employee_name ?? 'Unknown employee',
                'attendance_session_id' => (int) $row->attendance_session_id,
                'check_in_at_utc' => $row->check_in_at_utc,
                'mode' => $row->work_mode,
                'reason' => 'no paired device',
            ]);

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total(),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }
}
