<?php

namespace App\Services\Employees;

use App\Support\RequestMemo;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tamper-evident audit hash-chain (M7 — Worker C; fixed Dec 2026,
 * Worker J).
 *
 * Every `audit_logs` row written through the central audit services
 * (OrganizationAudit, AuthenticationSecurityAudit) and the four direct
 * writers (SmartCalendarService, EmployeeArchiveService,
 * EmployeeInvitationService, EmployeeWfhRequestService) carries:
 *
 *   prev_hash  — entry_hash of the previous row (id order), or the
 *                GENESIS constant for the first chained row;
 *   entry_hash — sha256(prev_hash || canonical_json(row payload)).
 *
 * The canonical payload covers every column that describes the event
 * (actor, action, entity, reason, before/after state, IP, timestamp).
 * Any edit, delete or reorder of a chained row breaks verification
 * (see `audit:verify-hash-chain`).
 *
 * Pre-migration databases (no prev_hash/entry_hash columns) keep
 * working: insertChained() falls back to a plain insert, and the
 * verifier reports those rows as UNCHAINED rather than BROKEN. Rows
 * written before the migration are therefore never misreported as
 * tampered; run `audit:verify-hash-chain --backfill` once after the
 * migration to chain the legacy rows.
 *
 * Audit-write failures stay loud for the caller: insertChained()
 * throws exactly as a plain insert would (callers that must not fail
 * on audit loss already wrap the call in try/catch themselves).
 */
class AuditHashChain
{
    /** prev_hash of the first chained row. */
    public const GENESIS_PREV_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    /** Columns covered by the chain hash, in canonical order. */
    private const COVERED_COLUMNS = [
        'actor_user_id',
        'actor_role',
        'action',
        'entity_type',
        'entity_id',
        'correlation_id',
        'reason',
        'before_state',
        'after_state',
        'ip_address',
        'occurred_at_utc',
    ];

    public static function columnsExist(): bool
    {
        try {
            return RequestMemo::hasColumn('audit_logs', 'prev_hash')
                && RequestMemo::hasColumn('audit_logs', 'entry_hash');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Canonical JSON for a row payload (sorted keys, stable encoding). */
    public static function canonicalPayload(array $row): string
    {
        $payload = [];
        foreach (self::COVERED_COLUMNS as $column) {
            $payload[$column] = self::normalizeValue($row[$column] ?? null);
        }

        return (string) json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function computeEntryHash(?string $prevHash, array $row): string
    {
        return hash('sha256', ($prevHash ?? self::GENESIS_PREV_HASH).'|'.self::canonicalPayload($row));
    }

    /**
     * Insert an audit row with its chain hashes. Returns the new row id.
     * Falls back to a plain insert when the hash columns do not exist
     * yet (pre-migration database). Runs inside the caller's transaction
     * when one is open; otherwise in its own transaction so the
     * read-last-row + insert pair is atomic.
     */
    public static function insertChained(array $row): int
    {
        if (! self::columnsExist()) {
            return (int) DB::table('audit_logs')->insertGetId($row);
        }

        return DB::transaction(function () use ($row): int {
            $last = DB::table('audit_logs')->orderByDesc('id')->lockForUpdate()->first(['entry_hash']);
            $prevHash = $last !== null && is_string($last->entry_hash) && $last->entry_hash !== ''
                ? $last->entry_hash
                : self::GENESIS_PREV_HASH;

            $row['prev_hash'] = $prevHash;
            $row['entry_hash'] = self::computeEntryHash($prevHash, $row);

            return (int) DB::table('audit_logs')->insertGetId($row);
        }, 3);
    }

    /**
     * Verify the chain in id order.
     *
     * @return array{checked: int, chained: int, unchained: int, broken: list<int>, missing_columns: bool}
     */
    public static function verify(?int $limit = null): array
    {
        if (! RequestMemo::hasTable('audit_logs')) {
            return ['checked' => 0, 'chained' => 0, 'unchained' => 0, 'broken' => [], 'missing_columns' => true];
        }
        if (! self::columnsExist()) {
            $checked = (int) DB::table('audit_logs')->count();

            return ['checked' => $checked, 'chained' => 0, 'unchained' => $checked, 'broken' => [], 'missing_columns' => true];
        }

        $query = DB::table('audit_logs')->orderBy('id');
        if ($limit !== null && $limit > 0) {
            $query->limit($limit);
        }
        $rows = $query->get();

        $checked = 0;
        $chained = 0;
        $unchained = 0;
        $broken = [];
        $expectedPrev = self::GENESIS_PREV_HASH;

        foreach ($rows as $row) {
            $checked++;
            if (! is_string($row->entry_hash) || $row->entry_hash === '') {
                $unchained++;
                // An unchained (legacy) row does not advance the chain:
                // the next chained row's prev_hash still points at the
                // last chained entry_hash, so legacy gaps never read as
                // tampering.
                continue;
            }

            $rowArray = (array) $row;
            $recomputed = self::computeEntryHash($row->prev_hash, $rowArray);
            if (! hash_equals($recomputed, (string) $row->entry_hash)
                || (string) $row->prev_hash !== $expectedPrev) {
                $broken[] = (int) $row->id;
            } else {
                $chained++;
            }
            $expectedPrev = (string) $row->entry_hash;
        }

        return ['checked' => $checked, 'chained' => $chained, 'unchained' => $unchained, 'broken' => $broken, 'missing_columns' => false];
    }

    /**
     * Chain every row, oldest first, recomputing prev/entry hashes for
     * the whole table. One-time migration aid: run once right after the
     * hash-chain migration, before the table is relied on for evidence.
     * Returns the number of rows (re)chained.
     */
    public static function backfill(): int
    {
        if (! self::columnsExist()) {
            return 0;
        }

        $count = 0;
        DB::transaction(function () use (&$count): void {
            $rows = DB::table('audit_logs')->orderBy('id')->lockForUpdate()->get();
            $prevHash = self::GENESIS_PREV_HASH;
            foreach ($rows as $row) {
                $rowArray = (array) $row;
                $entryHash = self::computeEntryHash($prevHash, $rowArray);
                DB::table('audit_logs')->where('id', (int) $row->id)->update([
                    'prev_hash' => $prevHash,
                    'entry_hash' => $entryHash,
                ]);
                $prevHash = $entryHash;
                $count++;
            }
        }, 3);

        return $count;
    }

    private static function normalizeValue(mixed $value): mixed
    {
        // L-final-integration (MySQL JSON-column fix): before_state /
        // after_state are MySQL JSON columns, and MySQL NORMALIZES the
        // stored document (object keys sorted alphabetically, spaces after
        // ':' and ','). A hash computed over the writer's compact string
        // therefore never matches the read-back string, so EVERY row
        // carrying JSON state verified BROKEN on MySQL (SQLite TEXT columns
        // don't normalize, which is why this passed there). Canonicalize
        // any JSON-looking value — decode it, sort object keys recursively,
        // re-encode compactly — so insert-time and verify-time payloads
        // are identical on every driver. Plain strings are untouched.
        if (is_array($value)) {
            return self::canonicalizeJsonValue($value);
        }
        if (is_string($value)) {
            $trimmed = ltrim($value);
            if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
                $decoded = json_decode($value, true);
                if (is_array($decoded)) {
                    return self::canonicalizeJsonValue($decoded);
                }
            }
        }
        // Timestamps are normalized to SECOND precision: MySQL/SQLite
        // may truncate microseconds when the row is stored, so hashing
        // microseconds would make every row fail verification on
        // read-back. The chain still stays unique per row because
        // prev_hash differs for every entry.
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}/', $value) === 1) {
            try {
                return CarbonImmutable::parse($value, 'UTC')->utc()->format('Y-m-d H:i:s');
            } catch (\Throwable) {
                return $value;
            }
        }
        if (is_object($value)) {
            return (string) json_encode($value, JSON_THROW_ON_ERROR);
        }

        return $value;
    }

    /** Recursively sort object keys of a decoded JSON value (lists keep order). */
    private static function canonicalizeJsonValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::canonicalizeJsonValue($item);
        }

        return $value;
    }
}
