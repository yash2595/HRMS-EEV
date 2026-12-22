<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * GET /ready — readiness probe (S2, 2026-12-17).
 *
 * /up is liveness only: it proves PHP booted and returns 200 even when
 * the database is down, so it must never be used alone to declare a
 * deploy healthy. /ready additionally proves the database answers a
 * trivial query. It returns no internals (no DSN, no exception text)
 * and is safe to expose unauthenticated, like /up.
 */
class ReadinessController extends Controller
{
    public function __invoke(): JsonResponse
    {
        try {
            DB::connection()->select('select 1');
        } catch (\Throwable) {
            return response()->json(['status' => 'not_ready'], 503)
                ->header('Cache-Control', 'no-store');
        }

        return response()->json(['status' => 'ready'])
            ->header('Cache-Control', 'no-store');
    }
}
