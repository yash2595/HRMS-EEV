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
        // Lazy missing-TCR-report reminder (2026-12-14): no scheduler on
        // Render free, so evaluate on login/dashboard load like idle
        // alerts. Deduped per day; never fails this request.
        if ($user instanceof \App\Models\User) {
            app(\App\Services\Attendance\TcrMonthlyService::class)
                ->evaluateMissingReportReminder($user);
        }
        $user->loadMissing(['employee.designation.department']);

        return AuthenticatedUserResource::make($user);
    }
}
