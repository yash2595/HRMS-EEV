<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Attendance\MonthlyAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Monthly performance analytics (audit #13c) + weekly score (#13b). */
class MonthlyAnalyticsController extends Controller
{
    public function show(Request $request, MonthlyAnalyticsService $analytics): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $data = $request->validate([
            'month' => ['sometimes', 'string', 'date_format:Y-m'],
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'team_id' => ['sometimes', 'integer', 'min:1'],
            'department_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        return response()->json(['data' => $analytics->monthly(
            $actor,
            $data['month'] ?? null,
            isset($data['employee_id']) ? (int) $data['employee_id'] : null,
            isset($data['team_id']) ? (int) $data['team_id'] : null,
            isset($data['department_id']) ? (int) $data['department_id'] : null,
        )])->header('Cache-Control', 'private, no-store');
    }

    /** Daily / weekly / monthly switcher (Dec 2026, spec-gaps Group 4). */
    public function range(Request $request, MonthlyAnalyticsService $analytics): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $data = $request->validate([
            'range' => ['sometimes', 'string', 'in:daily,weekly,monthly'],
            'date' => ['sometimes', 'string', 'date_format:Y-m-d'],
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'team_id' => ['sometimes', 'integer', 'min:1'],
            'department_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        return response()->json(['data' => $analytics->range(
            $actor,
            $data['range'] ?? 'monthly',
            $data['date'] ?? null,
            isset($data['employee_id']) ? (int) $data['employee_id'] : null,
            isset($data['team_id']) ? (int) $data['team_id'] : null,
            isset($data['department_id']) ? (int) $data['department_id'] : null,
        )])->header('Cache-Control', 'private, no-store');
    }

    /** Department performance scores (Dec 2026, spec-gaps Group 4). */
    public function departments(Request $request, MonthlyAnalyticsService $analytics): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $data = $request->validate([
            'month' => ['sometimes', 'string', 'date_format:Y-m'],
        ]);

        return response()->json(['data' => $analytics->departmentScores($actor, $data['month'] ?? null)])
            ->header('Cache-Control', 'private, no-store');
    }

    /** Team ranking (Dec 2026, spec-gaps Group 4). */
    public function teams(Request $request, MonthlyAnalyticsService $analytics): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $data = $request->validate([
            'month' => ['sometimes', 'string', 'date_format:Y-m'],
        ]);

        return response()->json(['data' => $analytics->teamRanking($actor, $data['month'] ?? null)])
            ->header('Cache-Control', 'private, no-store');
    }
}
