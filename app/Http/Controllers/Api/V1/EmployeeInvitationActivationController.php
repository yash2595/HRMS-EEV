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
        $data = $request->validate([
            'token' => ['required', 'string', 'max:128'],
            'email' => ['nullable', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255', 'confirmed'],
            // First-time login OTP (Group 5, Dec 2026): the 6-digit code
            // emailed to the official address must verify before the
            // account activates. Required — no activation without it.
            'otp' => ['required', 'string', 'regex:/\A\d{6}\z/'],
        ]);

        // Verify the OTP before any password is set: a failed OTP leaves
        // the invitation pending and the account inactive.
        $invitation = FirstLoginOtpController::findInvitation($data['token']);
        $otp->verify($invitation, $data['otp']);

        try {
            $invitations->accept($data['token'], $data['password'], $data['email'] ?? null);
        } catch (ValidationException $exception) {
            if (array_key_exists('invitation', $exception->errors())) {
                throw ValidationException::withMessages(['invitation' => 'Invalid or expired invitation.']);
            }

            throw $exception;
        }

        // Activation succeeded: the code is now single-use spent.
        $otp->consume($invitation);

        return response()->json(['message' => 'Account activated. Please sign in.']);
    }
}
