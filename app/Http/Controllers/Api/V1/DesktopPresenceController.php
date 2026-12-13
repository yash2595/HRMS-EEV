<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Desktop\DesktopPresenceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DesktopPresenceController
{
    public function index(Request $request, DesktopPresenceService $presence): JsonResponse
    {
        $page = $presence->forActor($request->user(), (int) $request->query('per_page', 50));

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'server_time_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            ],
        ])->header('Cache-Control', 'no-store, private');
    }
}
