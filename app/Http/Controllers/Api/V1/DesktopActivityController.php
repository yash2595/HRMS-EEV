<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\SyncDesktopActivityRequest;
use App\Models\DesktopDevice;
use App\Services\Desktop\DesktopActivitySyncService;
use Illuminate\Http\JsonResponse;

class DesktopActivityController
{
    public function sync(SyncDesktopActivityRequest $request, DesktopActivitySyncService $activity): JsonResponse
    {
        if (strlen($request->getContent()) > (int) config('desktop.maximum_batch_bytes', 65536)) {
            return response()->json(['message' => 'The activity batch exceeds the allowed payload size.'], 413);
        }

        /** @var DesktopDevice $device */
        $device = $request->attributes->get('desktop.device');

        return response()->json(['data' => $activity->sync(
            $request->user(),
            $device,
            $request->validated(),
            (int) $request->user()->currentAccessToken()?->getKey(),
        )]);
    }
}
