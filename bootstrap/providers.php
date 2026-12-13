<?php

use App\Providers\AppServiceProvider;
use App\Providers\AuthenticationServiceProvider;
use Laravel\Fortify\FortifyServiceProvider;
use Laravel\Sanctum\SanctumServiceProvider;

return [
    AppServiceProvider::class,
    SanctumServiceProvider::class,
    FortifyServiceProvider::class,
    AuthenticationServiceProvider::class,
];
