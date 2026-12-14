<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Auth\FirstLoginOtpService;
use App\Services\Employees\EmployeeInvitationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class EmployeeInvitationActivationController extends Controller
{
    public function store(Request $request, EmployeeInvitationService $invitations, FirstLoginOtpService $otp): JsonResponse
    {
        // Email OTP step is switchable (PolicySettings
        // `auth.activation_otp_required`, default OFF per Yash
        // 2026-12-14): while OFF, activation code + matching email +
        // password is enough and no OTP mail is ever attempted.
        $otpRequired = $otp->required();

        $data = $request->validate([
            'token' => ['required', 'string', 'max:128'],
            'email' => ['nullable', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255', 'confirmed'],
            'otp' => [$otpRequired ? 'required' : 'nullable', 'string', 'regex:/\A\d{6}\z/'],
        ]);

        $invitation = null;
        if ($otpRequired) {
            // Verify the OTP before any password is set: a failed OTP
            // leaves the invitation pending and the account inactive.
            $invitation = FirstLoginOtpController::findInvitation($data['token']);
            $otp->verify($invitation, $data['otp']);
        }

        try {
            $invitations->accept($data['token'], $data['password'], $data['email'] ?? null);
        } catch (ValidationException $exception) {
            if (array_key_exists('invitation', $exception->errors())) {
                throw ValidationException::withMessages(['invitation' => 'Invalid or expired invitation.']);
            }

            throw $exception;
        }

        if ($otpRequired && $invitation !== null) {
            // Activation succeeded: the code is now single-use spent.
            $otp->consume($invitation);
        }

        return response()->json(['message' => 'Account activated. Please sign in.']);
    }
}
