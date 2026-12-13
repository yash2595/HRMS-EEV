<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Attendance\AdminDashboardLiveService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Admin dashboard live panels (Dec 2026, spec-gaps Group 4 — PDF §4/§5). */
class AdminDashboardLiveController extends Controller
{
    public function __invoke(Request $request, AdminDashboardLiveService $live): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return response()->json(['data' => $live->live($actor)])
            ->header('Cache-Control', 'private, no-store');
    }
}
