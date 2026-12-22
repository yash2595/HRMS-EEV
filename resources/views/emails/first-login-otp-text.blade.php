Hello {{ $recipientName }},

Your E2V Workforce account activation code is: {{ $code }}

Enter this code on the activation page to set your password. The code expires at {{ $expiresAt->setTimezone(config('app.business_timezone', 'Asia/Kolkata'))->format('j M Y, g:i A T') }} (10 minutes after it was sent) and can be used only once.

If you did not request this, ignore this email — your account stays inactive until the code is used.

E2V Workforce
