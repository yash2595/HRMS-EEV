<?php

use Laravel\Fortify\Features;

return [
    'guard' => 'web',
    'middleware' => ['web'],
    'auth_middleware' => 'auth',
    'username' => 'email',
    'email' => 'email',
    'views' => false,
    'prefix' => '',
    'domain' => null,
    'lowercase_usernames' => false,
    'limiters' => [
        'login' => 'login',
        'two-factor' => 'two-factor',
        'passkeys' => null,
    ],
    'paths' => [
        'login' => null,
        'logout' => null,
    ],
    'features' => [
        Features::twoFactorAuthentication(['confirm' => true, 'confirmPassword' => true, 'window' => 1]),
    ],
];
