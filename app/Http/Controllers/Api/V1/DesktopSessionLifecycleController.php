<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\ConsumeDesktopSessionHandoffRequest;
use App\Http\Requests\IssueDesktopSessionHandoffRequest;
use App\Models\DesktopDevice;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Employees\SystemAccessSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DesktopSessionLifecycleController
{
    public function status(Request $request, DesktopSessionHandoffService $handoffs): JsonResponse
    {
        return response()->json(['data' => $handoffs->desktopReadinessStatus($request->user(), $request)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function issue(IssueDesktopSessionHandoffRequest $request, DesktopSessionHandoffService $handoffs): JsonResponse
    {
        return response()->json(['data' => $handoffs->issue(
            $request->user(),
            $request,
            $request->validated('device_id') === null ? null : (int) $request->validated('device_id'),
        )])->header('Cache-Control', 'no-store, private');
    }

    public function consume(
        ConsumeDesktopSessionHandoffRequest $request,
        DesktopSessionHandoffService $handoffs,
    ): JsonResponse {
        /** @var DesktopDevice $device */
        $device = $request->attributes->get('desktop.device');

        return response()->json(['data' => $handoffs->consume(
            $request->user(),
            $device,
            $request->validated(),
            (int) $request->user()->currentAccessToken()?->getKey(),
        )])->header('Cache-Control', 'no-store, private');
    }

    public function pulse(Request $request, SystemAccessSessionService $sessions): JsonResponse|Response
    {
        $session = $sessions->touchActiveSession($request->user(), $request);
        if ($session === null) {
            return response()->json(['message' => 'The authenticated browser session is no longer active.'], 401)
                ->header('Cache-Control', 'no-store, private');
        }

        return response()->json(['data' => [
            'session_ref' => $session['session_ref'],
            'server_now_utc' => $session['server_now_utc'],
            'next_pulse_after_seconds' => (int) config('desktop.session_pulse_interval_seconds', 60),
        ]])->header('Cache-Control', 'no-store, private');
    }
}
