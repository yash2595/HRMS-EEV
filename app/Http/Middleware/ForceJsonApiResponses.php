<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ForceJsonApiResponses
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');

        $response = $next($request);

        // Defence in depth: authenticated API JSON must never be stored by
        // a browser or shared proxy. Only JSON responses are touched —
        // file downloads/exports and SSE streams keep their own headers,
        // and a controller-set Cache-Control is never overwritten.
        $contentType = (string) $response->headers->get('Content-Type', '');
        if (str_contains($contentType, 'application/json') && ! $response->headers->has('Cache-Control')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
