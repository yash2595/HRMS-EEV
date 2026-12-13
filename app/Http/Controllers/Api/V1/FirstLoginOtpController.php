<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\EmployeeInvitation;
use App\Services\Auth\FirstLoginOtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class FirstLoginOtpController extends Controller
{
    /**
     * Send (or re-send) the 6-digit first-login OTP to the invitation's
     * official email. The code itself is never in the response — it only
     * travels by email through the existing mailer.
     */
    public function request(Request $request, FirstLoginOtpService $otp): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:128'],
        ]);

        $invitation = $this->findInvitation($data['token']);

        try {
            $issued = $otp->request($invitation);
        } catch (ValidationException $exception) {
            throw $exception;
        }

        return response()->json([
            'message' => 'A 6-digit activation code was sent to your official email.',
            'expires_in_seconds' => $otp->ttlSeconds(),
            'expires_at_utc' => $issued['expires_at_utc'],
        ], 202)->header('Cache-Control', 'no-store, private');
    }

    public static function findInvitation(string $token): EmployeeInvitation
    {
        if (! preg_match('/\A[0-9a-f]{64}\z/D', $token)) {
            throw ValidationException::withMessages(['invitation' => 'Invalid or expired invitation.']);
        }

        $invitation = EmployeeInvitation::query()->where('token_hash', hash('sha256', $token))->first();
        if ($invitation === null) {
            throw ValidationException::withMessages(['invitation' => 'Invalid or expired invitation.']);
        }

        return $invitation;
    }
}
