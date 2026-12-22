<!DOCTYPE html>
<html>
<body>
<p>Hello {{ $recipientName }},</p>
<p>Your E2V Workforce account activation code is:</p>
<p style="font-size: 28px; letter-spacing: 6px;"><strong>{{ $code }}</strong></p>
<p>Enter this code on the activation page to set your password. The code expires at {{ $expiresAt->setTimezone(config('app.business_timezone', 'Asia/Kolkata'))->format('j M Y, g:i A T') }} (10 minutes after it was sent) and can be used only once.</p>
<p>If you did not request this, ignore this email — your account stays inactive until the code is used.</p>
<p>E2V Workforce</p>
</body>
</html>
