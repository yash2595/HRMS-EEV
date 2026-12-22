<!doctype html>
<html lang="en">
<body>
    <h1>Set up your E2V Workforce account</h1>
    <p>Your Employee ID (easy TimePro ID) is <strong>{{ $employeeNumber }}</strong>. This is the same ID in HRMS and easy TimePro.</p>
    <p>Use this secure link to create your password:</p>
    <p><a href="{{ $invitationUrl }}">Create your password</a></p>
    <p>If the link does not open, visit the activation page and enter your official email <strong>{{ $recipientEmail }}</strong> and this one-time activation code:</p>
    <p><strong>{{ $activationCode }}</strong></p>
    <p>Your employee ID is not the activation code. Choose your own permanent password on the activation page.</p>
    <p>This one-time link is valid for 24 hours and expires at {{ $expiresAt->setTimezone(config('app.business_timezone', 'Asia/Kolkata'))->format('D, M j, Y g:i A T') }}.</p>
    <p>For your security, do not share this link or code. This code works only once and is not your account password.</p>
</body>
</html>
