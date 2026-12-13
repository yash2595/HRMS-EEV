<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\LogoutResponse;

class AuthenticationLogoutResponse implements LogoutResponse
{
    public function toResponse($request): JsonResponse
    {
        $body = ['message' => 'Logged out.'];
        $sessionReference = $request->attributes->get('desktop.logout_session_ref');

        if (is_string($sessionReference) && preg_match('/^[a-f0-9]{64}$/', $sessionReference) === 1) {
            $body['desktop_companion'] = [
                'status' => 'shutdown_requested',
                'shutdown_url' => 'eevworkforce://session/end?session_ref='.$sessionReference,
            ];
        }

        return response()->json($body)->header('Cache-Control', 'no-store, private');
    }
}
