<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\AuthenticatedUserResource;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function __invoke(Request $request): AuthenticatedUserResource
    {
        $user = $request->user();
        $user->loadMissing(['employee.designation.department']);

        return AuthenticatedUserResource::make($user);
    }
}
