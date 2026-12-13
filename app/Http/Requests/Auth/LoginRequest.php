<?php

namespace App\Http\Requests\Auth;

use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\LoginRequest as FortifyLoginRequest;

class LoginRequest extends FortifyLoginRequest
{
    public function rules(): array
    {
        return [
            Fortify::username() => ['required', 'string', 'max:254'],
            'password' => ['required', 'string', 'max:1024'],
            'remember' => ['prohibited'],
            'wfh_exempt' => ['prohibited'],
            'location_exempt' => ['prohibited'],
        ];
    }
}
