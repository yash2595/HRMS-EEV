<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

class VersionedCache
{
    /**
     * Fetch a version counter and payload in one cache round-trip.
     *
     * @return array{hit: bool, version: int, payload: mixed}
     */
    public static function get(string $versionKey, string $dataKey): array
    {
        $namespacedKey = 'vc2:'.$dataKey;
        $values = Cache::many([$versionKey, $namespacedKey]);
        $version = is_numeric($values[$versionKey] ?? null) ? (int) $values[$versionKey] : 0;
        $entry = $values[$namespacedKey] ?? null;

        if (is_array($entry) && (int) ($entry['v'] ?? -1) === $version && array_key_exists('p', $entry)) {
            return ['hit' => true, 'version' => $version, 'payload' => $entry['p']];
        }

        return ['hit' => false, 'version' => $version, 'payload' => null];
    }

    public static function put(string $dataKey, int $version, mixed $payload, int $ttlSeconds): void
    {
        $normalized = json_decode(json_encode($payload, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        Cache::put('vc2:'.$dataKey, ['v' => $version, 'p' => $normalized], $ttlSeconds);
    }

    public static function bump(string $versionKey): void
    {
        $next = Cache::increment($versionKey);
        if ($next === false || (int) $next < 1) {
            Cache::forever($versionKey, 1);
        }
    }
}
