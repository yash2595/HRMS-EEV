<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireDesktopTls
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isSecure() && ! $this->isExplicitLocalLoopbackReviewRequest($request)) {
            return response()->json(['message' => 'A verified HTTPS connection is required.'], 426)
                ->header('Cache-Control', 'no-store, private');
        }

        return $next($request);
    }

    /**
     * Security fix (Dec 2026 — Worker C H2): the loopback decision is made
     * ONLY from the actual socket peer (REMOTE_ADDR). The previous version
     * also trusted the client-controlled Host header, `$request->ip()` (which
     * honours X-Forwarded-For when proxies are trusted) and the raw
     * X-Forwarded-For first hop — so anyone who could reach the origin over
     * plain HTTP could send `Host: 127.0.0.1` + `X-Forwarded-For: 127.0.0.1`
     * and the TLS gate never fired. A private (RFC 1918 / ULA) peer is no
     * longer accepted either: only true loopback, or a peer explicitly
     * listed in the server-side `desktop.loopback_peers` allowlist
     * (DESKTOP_LOOPBACK_PEERS, e.g. a Docker bridge gateway for local dev).
     */
    private function isExplicitLocalLoopbackReviewRequest(Request $request): bool
    {
        if (config('app.env') !== 'local' || config('desktop.allow_loopback_http') !== true) {
            return false;
        }

        $peer = $request->server->get('REMOTE_ADDR');
        if (! is_string($peer) || $peer === '') {
            return false;
        }

        if ($this->isLoopback($peer)) {
            return true;
        }

        foreach ((array) config('desktop.loopback_peers', []) as $allowed) {
            if (! is_string($allowed) || $allowed === '') {
                continue;
            }
            if ($this->ipMatches($peer, $allowed)) {
                return true;
            }
        }

        return false;
    }

    private function isLoopback(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        return $packed === "\x7f\x00\x00\x01"
            || (strlen($packed) === 4 && ord($packed[0]) === 127)
            || $packed === str_repeat("\x00", 15)."\x01";
    }

    /** Exact IP match, or CIDR containment (e.g. 172.17.0.0/16). */
    private function ipMatches(string $ip, string $allowed): bool
    {
        if (str_contains($allowed, '/')) {
            [$network, $prefix] = explode('/', $allowed, 2);
            $prefix = (int) $prefix;
            $ipPacked = @inet_pton($ip);
            $networkPacked = @inet_pton($network);
            if ($ipPacked === false || $networkPacked === false || strlen($ipPacked) !== strlen($networkPacked)) {
                return false;
            }
            $bits = strlen($ipPacked) * 8;
            if ($prefix < 0 || $prefix > $bits) {
                return false;
            }
            $fullBytes = intdiv($prefix, 8);
            $remainingBits = $prefix % 8;
            if (substr($ipPacked, 0, $fullBytes) !== substr($networkPacked, 0, $fullBytes)) {
                return false;
            }
            if ($remainingBits === 0) {
                return true;
            }
            $mask = (0xff << (8 - $remainingBits)) & 0xff;

            return (ord($ipPacked[$fullBytes]) & $mask) === (ord($networkPacked[$fullBytes]) & $mask);
        }

        $a = @inet_pton($ip);
        $b = @inet_pton($allowed);

        return $a !== false && $b !== false && $a === $b;
    }
}
