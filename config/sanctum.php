<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;

$statefulDomains = (string) env(
    'SANCTUM_STATEFUL_DOMAINS',
    'localhost,localhost:5173,localhost:5174,localhost:5175,127.0.0.1,127.0.0.1:5173,127.0.0.1:5174,127.0.0.1:5175,127.0.0.1:8000,::1',
);

return [
    'stateful' => array_values(array_filter(array_map('trim', explode(',', $statefulDomains)))),
    'guard' => ['web'],
    // L6: backstop so a future createToken() without an explicit expiry
    // cannot create an immortal token. Every token issued today already
    // carries its own expiry (desktop 30d, biometric 90d); this only caps
    // a future omission. 43200 minutes = 30 days.
    'expiration' => 43200,
    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),
    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => ValidateCsrfToken::class,
    ],
];
