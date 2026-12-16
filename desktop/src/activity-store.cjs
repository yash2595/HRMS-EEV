const crypto = require('node:crypto');
const { DatabaseSync } = require('node:sqlite');

// End reasons after which retroactive idle must not continue backwards:
// tracking genuinely stopped there (break, lock, suspend, session/mode
// change, clock change, restart, a previous idle episode, logout/revoke).
// Routine splits (segment_limit, *_checkpoint, authorization_renewed, sync)
// keep the chain contiguous and are not in this set.
const RECLASSIFY_CHAIN_BREAK_REASONS = new Set([
  'break_started',
  'screen_locked',
  'system_suspend',
  'eligibility_ended',
  'authorization_expired',
  'clock_changed',
  'app_restart',
  'classification_changed',
  'browser_logout',
  'browser_session_replaced',
  'employee_revoked_tracking',
  'signed_update_install',
  'application_exit',
  'offline_authorization_expired',
  'tracking_stopped',
  'demo_stopped',
]);

// Routine split reasons whose small timestamp gaps the retroactive-idle
// continuity check may bridge (remote 52e98d0, mirrors the server's
// checkpoint list in WorkModeSummaryCalculator). A gap after one of these
// is a telemetry checkpoint, not a tracking stop — unlike the chain-break
// set above, which governs the backwards reclassify walk. Note
// 'classification_changed' is in both sets on purpose: it ends the
// reclassify walk (a mode change is a real boundary for flipping stored
// intervals) but a <=6s gap it leaves behind is still bridgeable when
// projecting the threshold window.
// Mirror of WorkModeSummaryCalculator::BACKDATED_SPLIT_REASONS: routine
// checkpoint splits proving the idle start is already the last input.
const BACKDATED_SPLIT_REASONS = new Set([
  'authorization_renewal_checkpoint',
  'authorization_renewed',
  'heartbeat_checkpoint',
  'network_checkpoint',
  'segment_limit',
  'synchronization_checkpoint',
]);

const CONTINUITY_CHECKPOINT_REASONS = new Set([
  'authorization_renewal_checkpoint',
  'authorization_renewed',
  'classification_changed',
  'heartbeat_checkpoint',
  'segment_limit',
  'synchronization_checkpoint',
]);

class ActivityStore {
  constructor(filePath) {
    this.database = new DatabaseSync(filePath);
    this.database.exec(`
      PRAGMA journal_mode = WAL;
      PRAGMA synchronous = FULL;
      PRAGMA busy_timeout = 3000;
      PRAGMA wal_autocheckpoint = 1000;
      CREATE TABLE IF NOT EXISTS activity_intervals (
        id INTEGER PRIMARY KEY,
        sync_id TEXT NOT NULL UNIQUE,
        session_ref TEXT NOT NULL,
        server_session_id TEXT,
        work_mode_interval_id TEXT,
        offline_lease_id TEXT,
        offline_lease_json TEXT,
        offline_lease_expires_at_utc TEXT,
        state TEXT NOT NULL CHECK (state IN ('active', 'idle')),
        connectivity_state TEXT NOT NULL DEFAULT 'unknown' CHECK (connectivity_state IN ('connected', 'offline', 'unknown')),
        started_at_utc TEXT NOT NULL,
        last_sampled_at_utc TEXT NOT NULL,
        ended_at_utc TEXT,
        duration_seconds INTEGER,
        end_reason TEXT,
        sync_state TEXT NOT NULL DEFAULT 'pending' CHECK (sync_state IN ('pending', 'synced')),
        sync_rejection TEXT,
        CHECK (ended_at_utc IS NULL OR ended_at_utc >= started_at_utc),
        CHECK ((ended_at_utc IS NULL AND duration_seconds IS NULL AND end_reason IS NULL)
          OR (ended_at_utc IS NOT NULL AND duration_seconds IS NOT NULL AND end_reason IS NOT NULL))
      );
      CREATE UNIQUE INDEX IF NOT EXISTS activity_one_open_interval
        ON activity_intervals(session_ref) WHERE ended_at_utc IS NULL;
      CREATE INDEX IF NOT EXISTS activity_pending_sync
        ON activity_intervals(sync_state, id);
    `);
    this.ensureColumn('server_session_id', 'TEXT');
    this.ensureColumn('work_mode_interval_id', 'TEXT');
    this.ensureColumn('offline_lease_id', 'TEXT');
    this.ensureColumn('offline_lease_json', 'TEXT');
    this.ensureColumn('offline_lease_expires_at_utc', 'TEXT');
    this.ensureColumn('connectivity_state', "TEXT NOT NULL DEFAULT 'unknown' CHECK (connectivity_state IN ('connected', 'offline', 'unknown'))");
    this.ensureColumn('sync_rejection', 'TEXT');
    // Retroactive idle (Dec 2026): an already-synced active interval that is
    // reclassified to idle keeps its sync_id and is re-sent with the new
    // state under the explicit `reclassifications` key; the server flips it
    // in place (same event UUID, no duplicate). An unflagged flip in
    // `intervals` is still a tampered replay (409).
    this.ensureColumn('reclassify_pending', 'INTEGER NOT NULL DEFAULT 0');
    this.database.exec(`CREATE INDEX IF NOT EXISTS activity_pending_lease ON activity_intervals(sync_state, offline_lease_id, id);`);
    // D3 (2026-12-16): todaySummary/pendingSummary filter on
    // started_at_utc; without this index every publish scanned the
    // whole (never-pruned) history.
    this.database.exec(`CREATE INDEX IF NOT EXISTS activity_started_at ON activity_intervals(started_at_utc, ended_at_utc);`);
    // Summary cache (D3): snapshot() runs on every publish/IPC return.
    // The summary only changes when interval rows change, so cache it
    // keyed by a mutation version bumped by every write below.
    this.dataVersion = 0;
    this.summaryCache = null;
    // Paused-collection segments (2026-12-14): every non-collecting
    // stretch is recorded locally in a named bucket with its exact
    // reason code, so companion paused totals survive a restart and
    // reconcile with the dashboard buckets instead of vanishing.
    // These rows are local accounting only — never synced as activity
    // (idle/activity counts only inside a System Work session).
    this.database.exec(`
      CREATE TABLE IF NOT EXISTS paused_segments (
        id INTEGER PRIMARY KEY,
        bucket TEXT NOT NULL,
        reason_code TEXT,
        label TEXT NOT NULL,
        dashboard_bucket TEXT,
        counts_in_session INTEGER NOT NULL DEFAULT 0,
        started_at_utc TEXT NOT NULL,
        last_seen_at_utc TEXT NOT NULL,
        ended_at_utc TEXT,
        CHECK (ended_at_utc IS NULL OR ended_at_utc >= started_at_utc)
      );
      CREATE INDEX IF NOT EXISTS paused_segments_started
        ON paused_segments(started_at_utc);
    `);
    this.recoverOpenIntervals();
    this.recoverOpenPausedSegments();
  }

  bumpDataVersion() {
    this.dataVersion += 1;
    this.summaryCache = null;
  }

  ensureColumn(name, type) {
    const columns = this.database.prepare('PRAGMA table_info(activity_intervals)').all();
    if (!columns.some((column) => column.name === name)) {
      this.database.exec(`ALTER TABLE activity_intervals ADD COLUMN ${name} ${type}`);
    }
  }

  start({ sessionRef, state, connectivityState = 'unknown', startedAt, authorization }) {
    this.bumpDataVersion();
    const insert = this.database.prepare(`
      INSERT INTO activity_intervals (
        sync_id, session_ref, server_session_id, work_mode_interval_id, offline_lease_id,
        offline_lease_json, offline_lease_expires_at_utc, state, connectivity_state, started_at_utc, last_sampled_at_utc
      ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    `);
    const lease = authorization?.offlineLease;
    return insert.run(
      crypto.randomUUID(), sessionRef,
      authorization?.serverSessionId ?? null,
      authorization?.workModeIntervalId ?? null,
      lease?.lease_id ?? null,
      lease ? JSON.stringify(lease) : null,
      lease?.expires_at_utc ?? null,
      state, connectivityState, startedAt, startedAt,
    ).lastInsertRowid;
  }

  touch(sessionRef, sampledAt) {
    this.bumpDataVersion();
    return this.database.prepare(`
      UPDATE activity_intervals SET last_sampled_at_utc = ?
      WHERE session_ref = ? AND ended_at_utc IS NULL
    `).run(sampledAt, sessionRef).changes;
  }

  /**
   * Retroactive idle (Dec 2026): reclassify the contiguous active intervals
   * that ran after the last input (`idleStartMs`) to idle.
   *
   * The walk goes backwards from the current chain head (`chainHeadMs`: the
   * open interval's start, or the last sample when no interval is open) and
   * stops at the first gap >10s, at an interval that ended before the last
   * input, or at an interval ended by a tracking stop (break, screen lock,
   * suspend, eligibility end, clock change, restart, a previous idle
   * episode) — idle is never extended across a stop.
   *
   * - Fully-after-last-input intervals flip state to 'idle' in place.
   *   Unsynced rows simply sync as idle; already-synced rows get
   *   reclassify_pending=1 so the next sync re-sends them (same sync_id)
   *   for the server to flip.
   * - The single interval straddling the last input is split exactly when
   *   it has not synced yet (active part kept, idle remainder gets a fresh
   *   sync_id). When it already synced, it flips whole only if the
   *   pre-input part is <=30s (a heartbeat checkpoint slice); otherwise it
   *   is left active and counted as skipped, so idle is never overstated
   *   by more than 30s for one already-synced interval.
   *
   * @returns {{flipped: number, split: number, skipped: number}}
   */
  reclassifyActiveSince(sessionRef, idleStartMs, chainHeadMs) {
    this.bumpDataVersion();
    if (typeof sessionRef !== 'string' || !Number.isFinite(idleStartMs) || !Number.isFinite(chainHeadMs)) {
      return { flipped: 0, split: 0, skipped: 0 };
    }
    const rows = this.database.prepare(`
      SELECT * FROM activity_intervals
      WHERE session_ref = ? AND state = 'active' AND ended_at_utc IS NOT NULL
      ORDER BY started_at_utc DESC, id DESC
    `).all(sessionRef);
    const flip = this.database.prepare(`
      UPDATE activity_intervals
      SET state = 'idle',
        reclassify_pending = CASE WHEN sync_state = 'synced' THEN 1 ELSE reclassify_pending END
      WHERE sync_id = ? AND state = 'active'
    `);
    let flipped = 0;
    let split = 0;
    let skipped = 0;
    let nextStartMs = chainHeadMs;
    this.database.exec('BEGIN IMMEDIATE');
    try {
      for (const row of rows) {
        const startMs = Date.parse(row.started_at_utc);
        const endMs = Date.parse(row.ended_at_utc);
        if (!Number.isFinite(startMs) || !Number.isFinite(endMs)) continue;
        if (endMs > nextStartMs + 2000) continue;
        if (nextStartMs - endMs > 10_000) break;
        if (endMs <= idleStartMs) break;
        if (RECLASSIFY_CHAIN_BREAK_REASONS.has(row.end_reason)) break;
        nextStartMs = startMs;
        if (startMs >= idleStartMs) {
          flipped += flip.run(row.sync_id).changes;
          continue;
        }
        // Straddling interval: started before the last input, ended after it.
        if (row.sync_state !== 'synced') {
          const idleStartIso = new Date(idleStartMs).toISOString();
          const activeSeconds = Math.max(0, Math.floor((idleStartMs - startMs) / 1000));
          const idleSeconds = Math.max(0, Math.floor((endMs - idleStartMs) / 1000));
          if (idleSeconds < 1) {
            skipped += 1;
            break;
          }
          this.database.prepare(`
            UPDATE activity_intervals
            SET ended_at_utc = ?, duration_seconds = ?, last_sampled_at_utc = ?
            WHERE sync_id = ? AND state = 'active'
          `).run(idleStartIso, activeSeconds, idleStartIso, row.sync_id);
          this.database.prepare(`
            INSERT INTO activity_intervals (
              sync_id, session_ref, server_session_id, work_mode_interval_id, offline_lease_id,
              offline_lease_json, offline_lease_expires_at_utc, state, connectivity_state,
              started_at_utc, last_sampled_at_utc, ended_at_utc, duration_seconds, end_reason, sync_state
            ) VALUES (?, ?, ?, ?, ?, ?, ?, 'idle', ?, ?, ?, ?, ?, ?, 'pending')
          `).run(
            crypto.randomUUID(), row.session_ref, row.server_session_id, row.work_mode_interval_id,
            row.offline_lease_id, row.offline_lease_json, row.offline_lease_expires_at_utc,
            row.connectivity_state, idleStartIso, row.ended_at_utc, row.ended_at_utc,
            idleSeconds, row.end_reason,
          );
          split += 1;
        } else if (idleStartMs - startMs <= 30_000) {
          flipped += flip.run(row.sync_id).changes;
        } else {
          skipped += 1;
        }
        break;
      }
      this.database.exec('COMMIT');
    } catch (error) {
      this.database.exec('ROLLBACK');
      throw error;
    }
    return { flipped, split, skipped };
  }

  /** Rows the server has confirmed as reclassified to idle. */
  clearReclassifyPending(syncIds) {
    this.bumpDataVersion();
    if (!Array.isArray(syncIds) || syncIds.length === 0) return 0;
    const statement = this.database.prepare(`
      UPDATE activity_intervals SET reclassify_pending = 0
      WHERE sync_id = ? AND reclassify_pending = 1
    `);
    this.database.exec('BEGIN IMMEDIATE');
    try {
      let changed = 0;
      for (const syncId of new Set(syncIds)) changed += statement.run(syncId).changes;
      this.database.exec('COMMIT');
      return changed;
    } catch (error) {
      this.database.exec('ROLLBACK');
      throw error;
    }
  }

  end(sessionRef, endedAt, reason) {
    this.bumpDataVersion();
    this.database.exec('BEGIN IMMEDIATE');
    try {
      const row = this.database.prepare(`
        SELECT sync_id, started_at_utc, last_sampled_at_utc
        FROM activity_intervals WHERE session_ref = ? AND ended_at_utc IS NULL
      `).get(sessionRef);
      if (!row) {
        this.database.exec('COMMIT');
        return 0;
      }

      const requestedEnd = Date.parse(endedAt);
      const start = Date.parse(row.started_at_utc);
      const effectiveEnd = new Date(Math.max(start, requestedEnd)).toISOString();
      const seconds = Math.max(0, Math.floor((Date.parse(effectiveEnd) - start) / 1000));
      const changed = this.database.prepare(`
        UPDATE activity_intervals
        SET ended_at_utc = ?, duration_seconds = ?, end_reason = ?
        WHERE sync_id = ? AND ended_at_utc IS NULL
      `).run(effectiveEnd, seconds, reason, row.sync_id).changes;
      this.database.exec('COMMIT');
      return changed;
    } catch (error) {
      this.database.exec('ROLLBACK');
      throw error;
    }
  }

  recoverOpenIntervals() {
    this.bumpDataVersion();
    const open = this.database.prepare(`
      SELECT sync_id, started_at_utc, last_sampled_at_utc FROM activity_intervals WHERE ended_at_utc IS NULL
    `).all();
    const recover = this.database.prepare(`
      UPDATE activity_intervals SET ended_at_utc = ?, duration_seconds = ?, end_reason = 'app_restart'
      WHERE sync_id = ? AND ended_at_utc IS NULL
    `);
    this.database.exec('BEGIN IMMEDIATE');
    try {
      for (const row of open) {
        const end = new Date(Math.max(Date.parse(row.started_at_utc), Date.parse(row.last_sampled_at_utc))).toISOString();
        const seconds = Math.max(0, Math.floor((Date.parse(end) - Date.parse(row.started_at_utc)) / 1000));
        recover.run(end, seconds, row.sync_id);
      }
      this.database.exec('COMMIT');
    } catch (error) {
      this.database.exec('ROLLBACK');
      throw error;
    }
    return open.length;
  }

  recent(limit = 25) {
    return this.database.prepare(`
      SELECT sync_id, session_ref, state, connectivity_state, started_at_utc, ended_at_utc, duration_seconds, end_reason, sync_state, sync_rejection, reclassify_pending
      FROM activity_intervals ORDER BY id DESC LIMIT ?
    `).all(Math.max(1, Math.min(100, Math.trunc(limit))));
  }

  todaySummary(sinceUtcIso, untilUtcIso = new Date().toISOString(), idleThresholdSeconds = 300, sampleIntervalSeconds = 2) {
    const cacheKey = [this.dataVersion, sinceUtcIso, untilUtcIso, idleThresholdSeconds, sampleIntervalSeconds].join('|');
    if (this.summaryCache?.key === cacheKey) return { ...this.summaryCache.value };
    // Lower bound keeps the started_at index range tight: no legitimate
    // interval starts more than 48h before the day it overlaps (segment
    // limit 240s, idle cap 3600s, recovered opens end at last sample).
    const scanFloorIso = new Date(Date.parse(sinceUtcIso) - 48 * 60 * 60 * 1000).toISOString();
    const rows = this.database.prepare(`
      SELECT session_ref, state, connectivity_state, started_at_utc, last_sampled_at_utc, ended_at_utc, duration_seconds, end_reason, sync_state, sync_rejection, offline_lease_id, server_session_id
      FROM activity_intervals
      WHERE started_at_utc < ? AND started_at_utc > ?
        AND COALESCE(ended_at_utc, last_sampled_at_utc) > ?
    `).all(untilUtcIso, scanFloorIso, sinceUtcIso);
    const dayStartMs = Date.parse(sinceUtcIso);
    const dayEndMs = Date.parse(untilUtcIso);
    const thresholdMs = Number.isInteger(idleThresholdSeconds) && idleThresholdSeconds > 0
      ? idleThresholdSeconds * 1000 : 300_000;
    const sampleInterval = Number.isInteger(sampleIntervalSeconds) && sampleIntervalSeconds >= 2 && sampleIntervalSeconds <= 5
      ? sampleIntervalSeconds : 5;
    // Heartbeat and lease checkpoints can leave a small timestamp gap even
    // though sampling continues in the same authorized session. Allow one
    // sample plus a second of scheduling jitter; explicit breaks, lock,
    // suspension, lost authorization, and offline intervals remain barriers.
    const continuityGapMs = sampleInterval * 1000 + 1000;
    const canBridgeGap = (gapMs, endReason) => gapMs <= 0
      || (gapMs <= continuityGapMs && CONTINUITY_CHECKPOINT_REASONS.has(endReason));
    const intervalRange = (row) => ({
      start: Date.parse(row.started_at_utc),
      end: Date.parse(row.ended_at_utc || row.last_sampled_at_utc),
      endReason: row.end_reason,
    });
    // Server-rejected intervals never reach the portal and are never
    // re-sent, so they must not inflate the companion's today totals
    // (2026-12-14: companion showed 7m 20s vs portal 4m 36s because four
    // rejected intervals were still counted). They stay visible through
    // rejectedCount and the recent list, retained locally for review.
    const countedRows = rows.filter((row) => !row.sync_rejection);
    const connectedActive = countedRows.filter((row) => row.state === 'active' && row.connectivity_state === 'connected');
    const connectedIdle = countedRows.filter((row) => row.state === 'idle' && row.connectivity_state === 'connected');
    const idleRuns = [];
    for (const sessionRef of new Set(connectedIdle.map((row) => row.session_ref))) {
      const sessionRows = rows
        .filter((row) => row.session_ref === sessionRef)
        .sort((left, right) => Date.parse(left.started_at_utc) - Date.parse(right.started_at_utc));
      let currentRun = null;
      for (const row of sessionRows) {
        if (row.sync_rejection || row.state !== 'idle' || row.connectivity_state !== 'connected') {
          currentRun = null;
          continue;
        }
        const range = intervalRange(row);
        const gapMs = currentRun ? range.start - currentRun.end : Number.POSITIVE_INFINITY;
        if (currentRun && canBridgeGap(gapMs, currentRun.endReason)) {
          currentRun.end = Math.max(currentRun.end, range.end);
          currentRun.endReason = range.endReason;
        } else {
          currentRun = { sessionRef, ...range };
          idleRuns.push(currentRun);
        }
      }
    }

    const retroactiveIdleRanges = [];
    for (const idleRun of idleRuns) {
      // Backdated-shape guards (server parity, overnight audit 2026-12-14):
      // the current engine already records idle from the last input, so an
      // idle run spanning a full threshold IS the whole episode — projecting
      // another threshold window before it double-counts (+300s idle /
      // -300s active in the companion totals). Same for a contiguous active
      // sibling ending exactly at the idle start with a checkpoint reason.
      // The projection below remains only for legacy rows whose idle start
      // is the detection moment.
      if (idleRun.end - idleRun.start >= thresholdMs) continue;
      const hasCheckpointSibling = connectedActive.some((row) => {
        if (row.session_ref !== idleRun.sessionRef) return false;
        if (!BACKDATED_SPLIT_REASONS.has(row.end_reason)) return false;
        return intervalRange(row).end === idleRun.start;
      });
      if (hasCheckpointSibling) continue;
      const idleStart = idleRun.start;
      const candidateStart = idleStart - thresholdMs;
      const hasBarrier = rows.some((row) => {
        if (row.session_ref !== idleRun.sessionRef
          || (row.state === 'active' && row.connectivity_state === 'connected')) return false;
        const range = intervalRange(row);
        return range.start < idleStart && range.end > candidateStart;
      });
      if (hasBarrier) continue;

      const priorActive = connectedActive
        .filter((row) => row.session_ref === idleRun.sessionRef)
        .map(intervalRange)
        .filter((range) => range.start < idleStart && range.end > candidateStart)
        .map((range) => ({
          start: Math.max(candidateStart, range.start),
          end: Math.min(idleStart, range.end),
          endReason: range.endReason,
        }))
        .sort((left, right) => left.start - right.start);
      let coveredUntil = candidateStart;
      let previousEndReason = null;
      for (const range of priorActive) {
        if (range.start > coveredUntil) {
          if (!canBridgeGap(range.start - coveredUntil, previousEndReason)) break;
          coveredUntil = range.start;
        }
        coveredUntil = Math.max(coveredUntil, range.end);
        previousEndReason = range.endReason;
        if (coveredUntil >= idleStart) break;
      }
      if (coveredUntil >= idleStart) retroactiveIdleRanges.push({ start: candidateStart, end: idleStart, sessionRef: idleRun.sessionRef });
    }

    retroactiveIdleRanges.sort((left, right) => left.sessionRef.localeCompare(right.sessionRef) || left.start - right.start);
    const mergedRetroactiveIdleRanges = [];
    for (const range of retroactiveIdleRanges) {
      const previous = mergedRetroactiveIdleRanges[mergedRetroactiveIdleRanges.length - 1];
      if (previous?.sessionRef === range.sessionRef && range.start <= previous.end) previous.end = Math.max(previous.end, range.end);
      else mergedRetroactiveIdleRanges.push({ ...range });
    }

    let activeMilliseconds = 0;
    let idleMilliseconds = 0;
    let unverifiedMilliseconds = 0;
    let pendingCount = 0;
    let syncedCount = 0;
    let rejectedCount = 0;
    let rejectedMilliseconds = 0;
    for (const row of rows) {
      const intervalStartMs = Date.parse(row.started_at_utc);
      const intervalEndMs = Date.parse(row.ended_at_utc || row.last_sampled_at_utc);
      if (!Number.isFinite(intervalStartMs) || !Number.isFinite(intervalEndMs)) continue;
      const durationMs = Math.max(0, Math.min(intervalEndMs, dayEndMs) - Math.max(intervalStartMs, dayStartMs));
      if (row.sync_rejection) {
        // Excluded from every today total (companion and dashboard
        // alike); tracked separately so the excluded amount and its
        // reasons stay visible instead of silently inflating Active.
        rejectedMilliseconds += durationMs;
      } else if (row.connectivity_state !== 'connected') unverifiedMilliseconds += durationMs;
      else if (row.state === 'active') {
        const retroactiveIdleMs = mergedRetroactiveIdleRanges
          .filter((range) => range.sessionRef === row.session_ref)
          .reduce((total, range) => total + Math.max(0,
            Math.min(intervalEndMs, range.end) - Math.max(intervalStartMs, range.start)), 0);
        activeMilliseconds += Math.max(0, durationMs - retroactiveIdleMs);
      }
      const endedAtMs = Date.parse(row.ended_at_utc || '');
      if (row.ended_at_utc && endedAtMs >= dayStartMs && endedAtMs <= dayEndMs) {
        // Sub-second rows are dropped locally and never sent (pendingBatches
        // marks them synced so they are not retried) — they must not inflate
        // the synced count the employee compares against the portal.
        if (row.sync_state === 'synced' && Number(row.duration_seconds) >= 1) syncedCount += 1;
        else if (row.sync_rejection && Number(row.duration_seconds) >= 1) rejectedCount += 1;
        else if (!row.sync_rejection && row.sync_state !== 'synced' && durationMs >= 1000) pendingCount += 1;
      }
    }
    for (const idleRun of idleRuns) {
      idleMilliseconds += Math.max(0,
        Math.min(idleRun.end, dayEndMs) - Math.max(idleRun.start, dayStartMs));
    }
    for (const range of mergedRetroactiveIdleRanges) {
      idleMilliseconds += Math.max(0,
        Math.min(range.end, dayEndMs) - Math.max(range.start, dayStartMs));
    }
    const activeSeconds = Math.floor(activeMilliseconds / 1000);
    const idleSeconds = Math.floor(idleMilliseconds / 1000);
    const unverifiedSeconds = Math.floor(unverifiedMilliseconds / 1000);
    const total = activeSeconds + idleSeconds;
    const productivityPercent = total > 0 ? Math.round((activeSeconds / total) * 100) : null;
    const rejectedSeconds = Math.floor(rejectedMilliseconds / 1000);
    const summary = { activeSeconds, idleSeconds, unverifiedSeconds, pendingCount, syncedCount, rejectedCount, rejectedSeconds, productivityPercent };
    this.summaryCache = { key: cacheKey, value: summary };
    return { ...summary };
  }

  /**
   * Pending delta for the companion KPI cards: time recorded on this
   * computer inside the bounds that the server has NOT confirmed yet,
   * shown as a separate labeled line next to the server totals (never
   * merged into them, so companion == dashboard exactly).
   *
   * Raw durations clipped to the bounds — no retroactive-idle
   * projection; the server applies its own rules when these sync.
   * Synced rows are already in the server totals and server-rejected
   * rows will never reach them, so both are excluded. The open
   * interval counts up to its last sample, like todaySummary.
   * Bucketing mirrors todaySummary: not-connected time is unverified
   * regardless of input state.
   */
  pendingSummary(sinceUtcIso, untilUtcIso) {
    const sinceMs = Date.parse(sinceUtcIso);
    const untilMs = Date.parse(untilUtcIso);
    const empty = { activeSeconds: 0, idleSeconds: 0, unverifiedSeconds: 0, count: 0 };
    if (!Number.isFinite(sinceMs) || !Number.isFinite(untilMs) || untilMs <= sinceMs) return empty;
    const rows = this.database.prepare(`
      SELECT state, connectivity_state, started_at_utc, last_sampled_at_utc, ended_at_utc
      FROM activity_intervals
      WHERE sync_state != 'synced' AND sync_rejection IS NULL
        AND started_at_utc < ?
        AND COALESCE(ended_at_utc, last_sampled_at_utc) > ?
    `).all(untilUtcIso, sinceUtcIso);
    let activeMilliseconds = 0;
    let idleMilliseconds = 0;
    let unverifiedMilliseconds = 0;
    let count = 0;
    for (const row of rows) {
      const startMs = Date.parse(row.started_at_utc);
      const endMs = Date.parse(row.ended_at_utc || row.last_sampled_at_utc);
      if (!Number.isFinite(startMs) || !Number.isFinite(endMs)) continue;
      const durationMs = Math.max(0, Math.min(endMs, untilMs) - Math.max(startMs, sinceMs));
      if (durationMs <= 0) continue;
      // Sub-second rows are dropped locally and never sent (see
      // pendingBatches), so they are not part of the pending delta.
      if (durationMs < 1000) continue;
      count += 1;
      if (row.connectivity_state !== 'connected') unverifiedMilliseconds += durationMs;
      else if (row.state === 'idle') idleMilliseconds += durationMs;
      else activeMilliseconds += durationMs;
    }
    return {
      activeSeconds: Math.floor(activeMilliseconds / 1000),
      idleSeconds: Math.floor(idleMilliseconds / 1000),
      unverifiedSeconds: Math.floor(unverifiedMilliseconds / 1000),
      count,
    };
  }

  openPausedSegment({ bucket, reasonCode, label, dashboardBucket, countsInSession, startedAtMs, lastSeenAtMs }) {
    const result = this.database.prepare(`
      INSERT INTO paused_segments (
        bucket, reason_code, label, dashboard_bucket, counts_in_session,
        started_at_utc, last_seen_at_utc
      ) VALUES (?, ?, ?, ?, ?, ?, ?)
    `).run(
      bucket, reasonCode ?? null, label, dashboardBucket ?? null,
      countsInSession ? 1 : 0,
      new Date(startedAtMs).toISOString(),
      new Date(lastSeenAtMs ?? startedAtMs).toISOString(),
    );
    return Number(result.lastInsertRowid);
  }

  touchPausedSegment(id, seenAtMs) {
    return this.database.prepare(`
      UPDATE paused_segments SET last_seen_at_utc = ?
      WHERE id = ? AND ended_at_utc IS NULL
    `).run(new Date(seenAtMs).toISOString(), id).changes;
  }

  closePausedSegment(id, endedAtMs) {
    return this.database.prepare(`
      UPDATE paused_segments
      SET ended_at_utc = MAX(started_at_utc, ?), last_seen_at_utc = MAX(last_seen_at_utc, ?)
      WHERE id = ? AND ended_at_utc IS NULL
    `).run(new Date(endedAtMs).toISOString(), new Date(endedAtMs).toISOString(), id).changes;
  }

  pausedSegments(sinceUtcIso, untilUtcIso) {
    return this.database.prepare(`
      SELECT id, bucket, reason_code, label, dashboard_bucket, counts_in_session,
        started_at_utc, last_seen_at_utc, ended_at_utc
      FROM paused_segments
      WHERE started_at_utc < ? AND COALESCE(ended_at_utc, last_seen_at_utc) > ?
      ORDER BY started_at_utc, id
    `).all(untilUtcIso, sinceUtcIso);
  }

  recoverOpenPausedSegments() {
    // An open segment at startup means the app stopped while paused.
    // Close it at its last-seen time (the app-closed gap is not
    // claimed as observed); if the same paused state is still current,
    // the tracker reopens it backdated to the server state start,
    // clamped to this segment's end, so no second is double-counted
    // and none is lost for session buckets (break/non-system).
    const open = this.database.prepare(`
      SELECT id, started_at_utc, last_seen_at_utc FROM paused_segments WHERE ended_at_utc IS NULL
    `).all();
    const recover = this.database.prepare(`
      UPDATE paused_segments SET ended_at_utc = ? WHERE id = ? AND ended_at_utc IS NULL
    `);
    this.database.exec('BEGIN IMMEDIATE');
    try {
      for (const row of open) {
        const end = new Date(Math.max(
          Date.parse(row.started_at_utc), Date.parse(row.last_seen_at_utc),
        )).toISOString();
        recover.run(end, row.id);
      }
      this.database.exec('COMMIT');
    } catch (error) {
      this.database.exec('ROLLBACK');
      throw error;
    }
    return open.length;
  }

  pendingBatches(limit = 50) {
    // Includes already-synced rows flagged for retroactive-idle reclassify:
    // they are re-sent with state 'idle' under their original sync_id so the
    // server can flip them in place. They are grouped separately from fresh
    // pending rows (group key suffix ':reclassify') so a rejected reclassify
    // batch cannot mark unrelated pending rows as rejected.
    const rows = this.database.prepare(`
      SELECT sync_id, server_session_id, work_mode_interval_id, offline_lease_id,
        offline_lease_json, state, connectivity_state, started_at_utc, ended_at_utc, end_reason,
        sync_state, reclassify_pending
      FROM activity_intervals
      WHERE ended_at_utc IS NOT NULL
        AND offline_lease_json IS NOT NULL AND server_session_id IS NOT NULL
        AND ((sync_state = 'pending' AND sync_rejection IS NULL) OR reclassify_pending = 1)
      ORDER BY started_at_utc, id
      LIMIT ?
    `).all(Math.max(50, Math.min(1000, Math.trunc(limit) * 10)));
    const subSecondIds = [];
    const grouped = new Map();
    for (const row of rows) {
      const startMs = Date.parse(row.started_at_utc);
      const endMs = Date.parse(row.ended_at_utc);
      if (!Number.isFinite(startMs) || !Number.isFinite(endMs) || endMs - startMs < 1000) {
        subSecondIds.push(row.sync_id);
        continue;
      }
      const key = `${row.offline_lease_id}:${row.server_session_id}:${row.reclassify_pending === 1 ? 'reclassify' : 'pending'}`;
      if (!grouped.has(key)) grouped.set(key, []);
      grouped.get(key).push(row);
    }
    // Sub-second rows can never sync (server requires >=1s); drop the
    // reclassify flag with them so a flipped sub-second slice is not
    // re-sent on every sync forever. The local state stays idle.
    if (subSecondIds.length > 0) {
      this.markSynced(subSecondIds);
      this.clearReclassifyPending(subSecondIds);
    }
    const batchLimit = Math.max(1, Math.min(50, Math.trunc(limit)));
    return [...grouped.values()].flatMap((rows) => {
      const chunks = [];
      for (let offset = 0; offset < rows.length; offset += batchLimit) chunks.push(rows.slice(offset, offset + batchLimit));
      return chunks;
    });
  }

  markSynced(syncIds) {
    this.bumpDataVersion();
    if (!Array.isArray(syncIds) || syncIds.length === 0) return 0;
    const statement = this.database.prepare(`
      UPDATE activity_intervals SET sync_state = 'synced'
      WHERE sync_id = ? AND sync_state = 'pending'
    `);
    this.database.exec('BEGIN IMMEDIATE');
    try {
      let changed = 0;
      for (const syncId of new Set(syncIds)) changed += statement.run(syncId).changes;
      this.database.exec('COMMIT');
      return changed;
    } catch (error) {
      this.database.exec('ROLLBACK');
      throw error;
    }
  }

  markRejected(syncIds, reason) {
    this.bumpDataVersion();
    if (!Array.isArray(syncIds) || syncIds.length === 0) return 0;
    const safeReason = String(reason || 'The HRMS rejected this activity batch.').replace(/[\r\n\t]+/g, ' ').slice(0, 500);
    const statement = this.database.prepare(`
      UPDATE activity_intervals SET sync_rejection = ?
      WHERE sync_id = ? AND sync_state = 'pending' AND sync_rejection IS NULL
    `);
    // A rejected retroactive-idle reclassification of an already-synced row:
    // the server keeps the original ACTIVE interval, so revert the local
    // flip and clear the retry flag. Otherwise the row re-sends on every
    // flush forever and companion idle/active totals diverge from portal.
    const revertReclassify = this.database.prepare(`
      UPDATE activity_intervals SET state = 'active', reclassify_pending = 0
      WHERE sync_id = ? AND sync_state = 'synced' AND reclassify_pending = 1
    `);
    this.database.exec('BEGIN IMMEDIATE');
    try {
      let changed = 0;
      for (const syncId of new Set(syncIds)) {
        changed += statement.run(safeReason, syncId).changes;
        changed += revertReclassify.run(syncId).changes;
      }
      this.database.exec('COMMIT');
      return changed;
    } catch (error) {
      this.database.exec('ROLLBACK');
      throw error;
    }
  }

  /**
   * Retention (D3): synced intervals and closed paused segments older
   * than the cutoff are deleted so the local DB (and every scan) stays
   * bounded. Pending and server-rejected rows are NEVER pruned here —
   * pending must still sync (24h server age bound) and rejected rows
   * are the local evidence Admin checks. Returns rows deleted.
   */
  pruneOldIntervals(cutoffUtcIso) {
    if (!Number.isFinite(Date.parse(cutoffUtcIso ?? ''))) return 0;
    this.bumpDataVersion();
    let deleted = 0;
    this.database.exec('BEGIN IMMEDIATE');
    try {
      deleted += this.database.prepare(`
        DELETE FROM activity_intervals
        WHERE sync_state = 'synced' AND reclassify_pending = 0
          AND sync_rejection IS NULL
          AND ended_at_utc IS NOT NULL AND ended_at_utc < ?
      `).run(cutoffUtcIso).changes;
      deleted += this.database.prepare(`
        DELETE FROM paused_segments
        WHERE ended_at_utc IS NOT NULL AND ended_at_utc < ?
      `).run(cutoffUtcIso).changes;
      this.database.exec('COMMIT');
    } catch (error) {
      this.database.exec('ROLLBACK');
      throw error;
    }
    return deleted;
  }

  close() {
    this.database.close();
  }
}

module.exports = { ActivityStore };
