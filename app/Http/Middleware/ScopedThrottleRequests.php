<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;

class ScopedThrottleRequests extends ThrottleRequests
{
    /**
     * Scope numeric route limiters by endpoint (or shared password recovery flow)
     * so unrelated endpoints cannot exhaust the same rate-limit counter.
     */
    protected function resolveRequestSignature($request)
    {
        $scope = $this->resolveEndpointScope($request);

        if ($user = $request->user()) {
            return $this->formatScopedIdentifier($scope.'|'.$user->getAuthIdentifier());
        }

        if ($route = $request->route()) {
            return $this->formatScopedIdentifier($scope.'|'.$route->getDomain().'|'.$request->ip());
        }

        return parent::resolveRequestSignature($request);
    }

    private function formatScopedIdentifier(string $value): string
    {
        return static::$shouldHashKeys ? sha1($value) : $value;
    }

    private function resolveEndpointScope(Request $request): string
    {
        $route = $request->route();
        if ($route instanceof Route) {
            $uri = ltrim($route->uri(), '/');
            if ($uri === 'forgot-password' || $uri === 'reset-password') {
                return 'password-recovery';
            }

            $name = $route->getName();

            return is_string($name) && $name !== ''
                ? $name
                : $request->method().'|'.$uri;
        }

        return $request->method().'|'.ltrim($request->path(), '/');
    }
}
