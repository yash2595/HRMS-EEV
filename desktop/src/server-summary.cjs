// Server today-summary handling for the companion KPI cards.
//
// The dashboard Activity Breakdown is the single source of truth: the
// companion fetches GET /api/v1/desktop/today-summary and displays
// those numbers exactly, with locally recorded-but-unsynced time as a
// separate labeled pending delta. This module is the pure part —
// payload sanitizing, business work-date, fetch throttling and
// staleness — so it is unit-testable without Electron.

const SERVER_SUMMARY_MIN_FETCH_INTERVAL_MS = 30_000;
const SERVER_SUMMARY_STALE_AFTER_MS = 90_000;

// Numeric second fields of the today-summary contract. Anything else
// the server sends is dropped before caching/persisting, so a malformed
// or future payload can never put junk on the KPI cards.
const SECOND_FIELDS = [
  'gross_seconds',
  'system_active_seconds',
  'idle_seconds',
  'non_system_seconds',
  'break_seconds',
  'offline_unverified_seconds',
  'unknown_seconds',
  'productive_seconds',
  'verified_productive_seconds',
  'counted_active_seconds',
  'counted_idle_seconds',
  'excluded_idle_seconds',
];

const WORK_DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;

function finiteNonNegative(value) {
  const number = Number(value);
  return Number.isFinite(number) && number >= 0 ? number : null;
}

/**
 * Validate + normalize a today-summary payload (the `data` object).
 * Returns null when the payload cannot be trusted as today's totals:
 * not an object, missing/invalid work_date, or any second field
 * missing/non-numeric/negative. productivity_percent may be null
 * (no counted time yet) and is clamped to 0–100.
 */
function sanitizeServerSummary(raw) {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return null;
  if (typeof raw.work_date !== 'string' || !WORK_DATE_PATTERN.test(raw.work_date)) return null;
  const summary = { work_date: raw.work_date };
  for (const field of SECOND_FIELDS) {
    const value = finiteNonNegative(raw[field]);
    if (value === null) return null;
    summary[field] = Math.floor(value);
  }
  if (raw.productivity_percent === null || raw.productivity_percent === undefined) {
    summary.productivity_percent = null;
  } else {
    const percent = finiteNonNegative(raw.productivity_percent);
    if (percent === null) return null;
    summary.productivity_percent = Math.min(100, percent);
  }
  const syncedCount = finiteNonNegative(raw.synced_interval_count);
  summary.synced_interval_count = syncedCount === null ? 0 : Math.floor(syncedCount);
  summary.active_session_open = raw.active_session_open === true;
  summary.business_timezone = typeof raw.business_timezone === 'string' ? raw.business_timezone : null;
  summary.generated_at_utc = typeof raw.generated_at_utc === 'string'
    && Number.isFinite(Date.parse(raw.generated_at_utc)) ? raw.generated_at_utc : null;
  return summary;
}

/** Business work date (YYYY-MM-DD) for `now` in the given timezone. */
function businessWorkDate(now = new Date(), timeZone) {
  const date = now instanceof Date ? now : new Date(now);
  if (!Number.isFinite(date.getTime())) return null;
  try {
    const parts = Object.fromEntries(new Intl.DateTimeFormat('en-CA', {
      timeZone, year: 'numeric', month: '2-digit', day: '2-digit',
    }).formatToParts(date)
      .filter(({ type }) => type !== 'literal')
      .map(({ type, value }) => [type, value]));
    return `${parts.year}-${parts.month}-${parts.day}`;
  } catch {
    return null;
  }
}

/**
 * A cached summary is only today's totals while its work_date is the
 * current business day. Yesterday's persisted summary must never be
 * shown as today's after a restart or a midnight rollover.
 */
function serverSummaryIsForToday(summary, now = new Date(), timeZone) {
  if (!summary || typeof summary.work_date !== 'string') return false;
  const today = businessWorkDate(now, timeZone);
  return today !== null && summary.work_date === today;
}

/** Stale = never fetched, last fetch failed, or fetched >90s ago. */
function serverSummaryIsStale({ fetchedAtUtc, fetchFailed, nowMs = Date.now() } = {}) {
  if (fetchFailed === true) return true;
  const fetchedMs = Date.parse(fetchedAtUtc ?? '');
  if (!Number.isFinite(fetchedMs)) return true;
  return nowMs - fetchedMs > SERVER_SUMMARY_STALE_AFTER_MS;
}

/**
 * Heartbeat runs every 5–15s; the summary fetch is throttled to at
 * most once per 30s (attempt-based, so a failing endpoint is not
 * hammered). A successful pending-sync flush forces an immediate
 * refresh so the cards and dashboard converge right after sync.
 */
function shouldFetchServerSummary({ lastAttemptMs, nowMs = Date.now(), force = false } = {}) {
  if (force === true) return true;
  if (!Number.isFinite(lastAttemptMs) || lastAttemptMs <= 0) return true;
  return nowMs - lastAttemptMs >= SERVER_SUMMARY_MIN_FETCH_INTERVAL_MS;
}

module.exports = {
  SERVER_SUMMARY_MIN_FETCH_INTERVAL_MS,
  SERVER_SUMMARY_STALE_AFTER_MS,
  sanitizeServerSummary,
  businessWorkDate,
  serverSummaryIsForToday,
  serverSummaryIsStale,
  shouldFetchServerSummary,
};
