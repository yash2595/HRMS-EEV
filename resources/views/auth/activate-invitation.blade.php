<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Activate your account — E2V Workforce</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; background: #f4f5f7; color: #1b1b18; }
        .card { max-width: 460px; margin: 8vh auto; background: #fff; border: 1px solid #e2e2de; border-radius: 10px; padding: 28px; box-shadow: 0 2px 12px rgba(0,0,0,.06); }
        h1 { font-size: 1.35rem; margin: 0 0 6px; }
        p { color: #555; font-size: .95rem; line-height: 1.5; }
        label { display: block; font-size: .85rem; font-weight: 600; margin: 14px 0 4px; }
        input { width: 100%; padding: 10px 12px; font-size: 1rem; border: 1px solid #c9c9c4; border-radius: 6px; }
        input:focus { outline: 2px solid #2563eb; outline-offset: 1px; }
        button { width: 100%; margin-top: 20px; padding: 12px; font-size: 1rem; font-weight: 600; color: #fff; background: #1d4ed8; border: 0; border-radius: 6px; cursor: pointer; }
        button:disabled { opacity: .6; cursor: default; }
        .error { display: none; margin-top: 14px; color: #b91c1c; background: #fef2f2; border: 1px solid #fecaca; padding: 10px 12px; border-radius: 6px; font-size: .9rem; }
        .success { display: none; margin-top: 14px; color: #166534; background: #f0fdf4; border: 1px solid #bbf7d0; padding: 10px 12px; border-radius: 6px; font-size: .9rem; }
        .hint { font-size: .82rem; color: #777; }
        a { color: #1d4ed8; }
    </style>
</head>
<body>
<div class="card">
    <h1>Create your password</h1>
    <p>Open the invitation email link, or enter the official email and one-time activation code from that email. Your employee ID is not the code.</p>
    <form id="activate-form">
        <label for="invite-email">Official email</label>
        <input id="invite-email" name="email" type="email" autocomplete="email" value="{{ e(request()->query('email', '')) }}">
        <label for="invite-token">One-time activation code from email</label>
        <input id="invite-token" name="token" type="text" autocomplete="off" spellcheck="false" required value="{{ e(request()->query('token', '')) }}">
        @if ($otpRequired ?? false)
        <label for="invite-otp">6-digit code sent to your official email</label>
        <input id="invite-otp" name="otp" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>
        <button type="button" id="send-otp-btn" style="background:#fff;color:#1d4ed8;border:1px solid #1d4ed8;margin-top:10px;padding:9px">Email me the 6-digit code</button>
        <p class="hint" id="otp-hint">First tap "Email me the 6-digit code", then enter the code from your official inbox. It expires in 10 minutes.</p>
        @endif
        <label for="new-password">New password</label>
        <input id="new-password" name="password" type="password" autocomplete="new-password" minlength="12" required>
        <label for="confirm-password">Confirm password</label>
        <input id="confirm-password" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" required>
        <p class="hint">Password must be at least 12 characters.</p>
        <p class="error" id="form-error" role="alert"></p>
        <p class="success" id="form-success" role="status">Account activated. Please sign in using your official email or employee ID.</p>
        <button type="submit" id="submit-btn">Activate account</button>
    </form>
    <p><a href="/">Back to sign in</a></p>
</div>
<script>
(function () {
    var form = document.getElementById('activate-form');
    var errorBox = document.getElementById('form-error');
    var successBox = document.getElementById('form-success');
    var button = document.getElementById('submit-btn');
    var sendOtpButton = document.getElementById('send-otp-btn');
    if (sendOtpButton) sendOtpButton.addEventListener('click', function () {
        var token = document.getElementById('invite-token').value.trim();
        errorBox.style.display = 'none';
        if (!token) {
            errorBox.textContent = 'Enter the one-time activation code from your invitation email first.';
            errorBox.style.display = 'block';
            return;
        }
        sendOtpButton.disabled = true;
        sendOtpButton.textContent = 'Sending…';
        fetch('/api/v1/invitations/otp/request', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({ token: token }),
        }).then(function (response) {
            return response.json().then(function (data) {
                return { status: response.status, data: data };
            }).catch(function () {
                return { status: response.status, data: {} };
            });
        }).then(function (result) {
            sendOtpButton.disabled = false;
            sendOtpButton.textContent = 'Email me the 6-digit code';
            if (result.status === 202) {
                document.getElementById('otp-hint').textContent = 'Code sent to your official email. Enter it above, then activate.';
                document.getElementById('invite-otp').focus();
                return;
            }
            var message = 'The code could not be sent. Check the activation code and try again.';
            if (result.data && result.data.message) { message = result.data.message; }
            if (result.status >= 500) { message = 'The code could not be sent right now. Try again later.'; }
            errorBox.textContent = message;
            errorBox.style.display = 'block';
        }).catch(function () {
            sendOtpButton.disabled = false;
            sendOtpButton.textContent = 'Email me the 6-digit code';
            errorBox.textContent = 'The code could not be sent right now. Try again later.';
            errorBox.style.display = 'block';
        });
    });
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        errorBox.style.display = 'none';
        successBox.style.display = 'none';
        button.disabled = true;
        button.textContent = 'Activating…';
        var payload = {
            token: document.getElementById('invite-token').value.trim(),
            password: document.getElementById('new-password').value,
            password_confirmation: document.getElementById('confirm-password').value,
        };
        var otpInput = document.getElementById('invite-otp');
        if (otpInput) { payload.otp = otpInput.value.trim(); }
        var email = document.getElementById('invite-email').value.trim();
        if (email) { payload.email = email; }
        fetch('/api/v1/invitations/activate', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(payload),
        }).then(function (response) {
            return response.json().then(function (data) {
                return { status: response.status, data: data };
            }).catch(function () {
                return { status: response.status, data: {} };
            });
        }).then(function (result) {
            button.disabled = false;
            button.textContent = 'Activate account';
            if (result.status === 200) {
                form.style.display = 'none';
                successBox.style.display = 'block';
                return;
            }
            var message = 'Activation could not be completed.';
            if (result.data && result.data.message) { message = result.data.message; }
            if (result.data && result.data.errors) {
                var first = Object.values(result.data.errors)[0];
                if (Array.isArray(first) && first[0]) { message = first[0]; }
            }
            if (result.status >= 500) { message = 'Activation is temporarily unavailable. Try again later.'; }
            errorBox.textContent = message;
            errorBox.style.display = 'block';
        }).catch(function () {
            button.disabled = false;
            button.textContent = 'Activate account';
            errorBox.textContent = 'Activation is temporarily unavailable. Try again later.';
            errorBox.style.display = 'block';
        });
    });
})();
</script>
</body>
</html>
