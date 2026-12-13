<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Attendance\ProductivityComparisonService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Team-wise and department-wise productivity comparison (spec-gaps G1). */
class ProductivityComparisonController extends Controller
{
    public function teams(Request $request, ProductivityComparisonService $comparison): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $data = $request->validate([
            'month' => ['sometimes', 'string', 'date_format:Y-m'],
        ]);

        // Integration (G1+G4): G4's admin panels/tests read `data.teams`; the
        // rows are the same ranked rows G1 returns under `rows`, so expose
        // both keys from the single /analytics/teams registration.
        $result = $comparison->teams($actor, $data['month'] ?? null);
        $result['teams'] = $result['rows'];

        return response()->json(['data' => $result])
            ->header('Cache-Control', 'private, no-store');
    }

    public function departments(Request $request, ProductivityComparisonService $comparison): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $data = $request->validate([
            'month' => ['sometimes', 'string', 'date_format:Y-m'],
        ]);

        // Integration (G1+G4): G4's admin panels/tests read
        // `data.departments`; same ranked rows as G1's `rows`.
        $result = $comparison->departments($actor, $data['month'] ?? null);
        $result['departments'] = $result['rows'];

        return response()->json(['data' => $result])
            ->header('Cache-Control', 'private, no-store');
    }
}
