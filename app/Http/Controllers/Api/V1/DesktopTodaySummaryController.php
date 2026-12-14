<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\DesktopDevice;
use App\Services\Desktop\DesktopTodaySummaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DesktopTodaySummaryController
{
    public function show(Request $request, DesktopTodaySummaryService $summaries): JsonResponse
    {
        /** @var DesktopDevice $device */
        $device = $request->attributes->get('desktop.device');

        return response()->json(['data' => $summaries->forDevice($device)])
            ->header('Cache-Control', 'no-store, private');
    }
}
