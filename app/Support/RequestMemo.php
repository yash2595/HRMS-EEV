<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

/**
 * Per-request memoization (Dec 2026 performance pass).
 *
 * The database is remote (Aiven) in every real deployment, so round-trip
 * COUNT dominates latency: a single analytics click was issuing 400-580
 * queries, most of them repeats of the same lookup (schema existence,
 * system_settings values, the actor's employee id, reporting-subtree BFS).
 *
 * Values are stored on the current request's attribute bag — the same
 * pattern WorkspaceContext already uses for its permission cache — so the
 * memo lives exactly one HTTP request and can never go stale across
 * requests. Writers of a memoized value must forget() its key (see
 * IdleControlSetting / PolicySettings configure paths).
 *
 * Console contexts (queue workers, scheduler, artisan, tests) bypass
 * the memo entirely: there is no per-request lifetime there — a queue
 * worker would otherwise serve one job's memoized values to the next.
 * REQUEST_MEMO_FORCE=1 re-enables it for CLI profiling of HTTP paths.
 */
final class RequestMemo
{
    private const PREFIX = 'perf.memo.';

    private static function enabled(): bool
    {
        return ! app()->runningInConsole() || (bool) env('REQUEST_MEMO_FORCE', false);
    }

    public static function remember(string $key, callable $resolve): mixed
    {
        if (! self::enabled()) {
            return $resolve();
        }
        $attributes = app('request')->attributes;
        $fullKey = self::PREFIX.$key;
        if ($attributes->has($fullKey)) {
            return $attributes->get($fullKey);
        }
        $value = $resolve();
        $attributes->set($fullKey, $value);

        return $value;
    }

    public static function has(string $key): bool
    {
        return self::enabled() && app('request')->attributes->has(self::PREFIX.$key);
    }

    public static function get(string $key): mixed
    {
        return app('request')->attributes->get(self::PREFIX.$key);
    }

    public static function put(string $key, mixed $value): void
    {
        if (self::enabled()) {
            app('request')->attributes->set(self::PREFIX.$key, $value);
        }
    }

    public static function forget(string $key): void
    {
        if (self::enabled()) {
            app('request')->attributes->remove(self::PREFIX.$key);
        }
    }

    /**
     * Schema::hasTable() is an information_schema round trip on MySQL and
     * was being paid dozens of times per request. The first check in a
     * request fetches the whole table listing in ONE query; every later
     * check is a set lookup. Table existence cannot change mid-request
     * (migrations run out of band). Same table-type filter as
     * Schema::hasTable (base tables, not views).
     */
    public static function hasTable(string $table): bool
    {
        if (! self::enabled()) {
            return Schema::hasTable($table);
        }
        $tables = self::remember('schema.tables', static function (): array {
            $names = [];
            foreach (Schema::getTableListing() as $name) {
                // Strip any schema qualifier some drivers include.
                $names[str_contains($name, '.') ? substr(strrchr($name, '.'), 1) : $name] = true;
            }

            return $names;
        });

        return isset($tables[$table]);
    }

    public static function hasColumn(string $table, string $column): bool
    {
        if (! self::enabled()) {
            return Schema::hasColumn($table, $column);
        }
        $columns = self::remember(
            'schema.columns.'.$table,
            static fn (): array => array_fill_keys(Schema::getColumnListing($table), true),
        );

        return isset($columns[$column]);
    }
}
