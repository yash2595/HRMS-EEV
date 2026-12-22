Set up your E2V Workforce account

Your Employee ID (easy TimePro ID) is {{ $employeeNumber }}. This is the same ID in HRMS and easy TimePro.

Use this secure link to create your password:
{{ $invitationUrl }}

If the link does not open, visit the activation page and enter your official email {{ $recipientEmail }} and one-time activation code: {{ $activationCode }}

Your employee ID is not the activation code. Choose your own permanent password on the activation page.

This one-time link is valid for 24 hours and expires at {{ $expiresAt->setTimezone(config('app.business_timezone', 'Asia/Kolkata'))->format('D, M j, Y g:i A T') }}.
For your security, do not share this link or code. This code works only once and is not your account password.
