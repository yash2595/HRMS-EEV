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
    /**
     * Public activation-page config: whether the 6-digit email OTP step
     * is currently required. Lets the page hide the OTP field while the
     * step is disabled (default OFF per Yash, 2026-12-14).
     */
    public function config(FirstLoginOtpService $otp): JsonResponse
    {
        return response()->json(['otp_required' => $otp->required()])
            ->header('Cache-Control', 'no-store, private');
    }

    public function request(Request $request, FirstLoginOtpService $otp): JsonResponse
    {
        if (! $otp->required()) {
            // OTP step disabled: never attempt OTP mail. Candidate
            // activates with activation code + email only.
            return response()->json([
                'otp_required' => false,
                'message' => 'No email code is needed. Activate with your activation code and official email.',
            ])->header('Cache-Control', 'no-store, private');
        }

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
