<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\OfficeHoursSetting;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Read-only office-hours view for any signed-in user (login gate + overtime flag). */
class OfficeHoursController extends Controller
{
    public function show(Request $request, OfficeHoursSetting $officeHours): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $setting = $officeHours->get();
        $now = CarbonImmutable::now('UTC');

        return response()->json(['data' => [
            'configured' => $setting !== null,
            'start' => $setting['start'] ?? OfficeHoursSetting::DEFAULT_START,
            'end' => $setting['end'] ?? OfficeHoursSetting::DEFAULT_END,
            'timezone' => $setting['timezone'] ?? OfficeHoursSetting::DEFAULT_TIMEZONE,
            // Without a configured setting there is no org-wide after-hours
            // window, so no session is flagged as overtime.
            'is_after_hours' => $setting === null ? false : $officeHours->isAfterHours($now, $setting),
            'server_now_utc' => $now->toIso8601String(),
        ]])->header('Cache-Control', 'private, no-store');
    }
}
