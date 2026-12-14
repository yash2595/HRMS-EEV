<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\ActivityTimelineService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Per-employee day activity timeline (Gantt segments + exact bucket
 * totals). Self via /attendance/me/activity-timeline; hierarchy via
 * /attendance/employees/{employee}/activity-timeline — the same
 * visibility rule as the activity report.
 */
class ActivityTimelineController extends Controller
{
    public function own(Request $request, ActivityTimelineService $timeline): JsonResponse
    {
        $actor = $this->actor($request);
        $employee = Employee::query()->where('user_id', $actor->getKey())->firstOrFail();

        return $this->respond($actor, (int) $employee->getKey(), $this->date($request), $timeline);
    }

    public function employee(Request $request, string $employee, ActivityTimelineService $timeline): JsonResponse
    {
        return $this->respond($this->actor($request), (int) $employee, $this->date($request), $timeline);
    }

    private function respond(User $actor, int $employeeId, string $date, ActivityTimelineService $timeline): JsonResponse
    {
        return response()->json(['data' => $timeline->timeline($actor, $employeeId, $date)])
            ->header('Cache-Control', 'private, no-store');
    }

    private function date(Request $request): string
    {
        $data = $request->validate(['date' => ['sometimes', 'string', 'date_format:Y-m-d']]);
        if (isset($data['date'])) {
            return $data['date'];
        }
        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');

        return CarbonImmutable::now($timezone)->toDateString();
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
