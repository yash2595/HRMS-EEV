<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\ConsumeDesktopEnrollmentRequest;
use App\Http\Requests\CreateDesktopEnrollmentRequest;
use App\Http\Requests\DesktopHeartbeatRequest;
use App\Models\DesktopDevice;
use App\Models\User;
use App\Services\Desktop\DesktopDeviceService;
use App\Support\BrowserIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DesktopDeviceController
{
    public function enroll(CreateDesktopEnrollmentRequest $request, DesktopDeviceService $devices): JsonResponse
    {
        return response()->json(['data' => $devices->createEnrollment($request->user(), [
            ...$request->validated(),
            'browser_fingerprint_hash' => BrowserIdentity::hashFromRequest($request),
        ])], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Auto-pair on portal login (Dec 2026): the portal creates an enrollment
     * with a server-generated device UUID and returns the eevworkforce://
     * launch URL, so the desktop can pair itself with no manual code entry.
     * Contract: POST /api/v1/desktop/enrollments/auto-pair
     *   {device_name?, platform?} -> 201 {data: {device_id, pairing_code,
     *   client_device_uuid, expires_at_utc, launch_url}}; 409 when this
     *   account/computer already has an active or pending pairing.
     */
    public function autoPair(Request $request, DesktopDeviceService $devices): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $data = $request->validate([
            'device_name' => ['sometimes', 'string', 'min:1', 'max:120'],
            'platform' => ['sometimes', 'in:windows,macos,linux'],
            'app_version' => ['sometimes', 'nullable', 'string', 'max:32'],
            // Portal sends true after an explicit Connect click while not
            // connected: force-replace a fresh-heartbeating ghost device.
            // Absent/false keeps the backward-compatible 409.
            'replace_existing' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => $devices->autoPairEnrollment($actor, [
            ...$data,
            'browser_fingerprint_hash' => BrowserIdentity::hashFromRequest($request),
        ])], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function consume(ConsumeDesktopEnrollmentRequest $request, DesktopDeviceService $devices): JsonResponse
    {
        return response()->json(['data' => $devices->consumeEnrollment(
            $request->validated('pairing_code'),
            $request->validated('client_device_uuid'),
        )], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function index(Request $request, DesktopDeviceService $devices): JsonResponse
    {
        return response()->json(['data' => $devices->ownDevices($request->user())]);
    }

    public function revoke(Request $request, string $device, DesktopDeviceService $devices): Response
    {
        $devices->revokeManagedDevice($request->user(), (int) $device);

        return response()->noContent();
    }

    public function status(Request $request): JsonResponse
    {
        /** @var DesktopDevice $device */
        $device = $request->attributes->get('desktop.device');

        return response()->json(['data' => [
            'device_id' => (int) $device->getKey(),
            'status' => $device->status,
            'credential_expires_at_utc' => $device->credential_expires_at_utc?->format('Y-m-d\TH:i:s.u\Z'),
        ]]);
    }

    public function heartbeat(DesktopHeartbeatRequest $request, DesktopDeviceService $devices): JsonResponse
    {
        /** @var DesktopDevice $device */
        $device = $request->attributes->get('desktop.device');

        return response()->json(['data' => $devices->heartbeat(
            $request->user(),
            $device,
            $request->validated(),
            $request->user()->currentAccessToken()?->getKey(),
        )])->header('Cache-Control', 'no-store, private');
    }

    public function rotate(Request $request, DesktopDeviceService $devices): JsonResponse
    {
        /** @var DesktopDevice $device */
        $device = $request->attributes->get('desktop.device');

        return response()->json(['data' => $devices->rotateCurrentCredential(
            $request->user(),
            $device,
            $request->user()->currentAccessToken()?->getKey(),
        )])->header('Cache-Control', 'no-store, private');
    }

    public function revokeCurrent(Request $request, DesktopDeviceService $devices): Response
    {
        /** @var DesktopDevice $device */
        $device = $request->attributes->get('desktop.device');
        $devices->revokeCurrentDevice(
            $request->user(),
            $device,
            $request->user()->currentAccessToken()?->getKey(),
        );

        return response()->noContent();
    }
}
