<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\LocationNoticeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LocationNoticeController extends Controller
{
    public function show(Request $request, LocationNoticeService $notice): JsonResponse
    {
        return response()->json(['data' => $notice->current($this->actor($request))])
            ->header('Cache-Control', 'private, no-store');
    }

    public function accept(Request $request, LocationNoticeService $notice): JsonResponse
    {
        $data = $request->validate([
            'acknowledged' => ['required', 'accepted'],
            'source' => ['sometimes', Rule::in(['portal', 'clock_in', 'first_login'])],
        ]);

        return response()->json(['data' => $notice->accept($this->actor($request), $data['source'] ?? 'portal')])
            ->header('Cache-Control', 'private, no-store');
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
