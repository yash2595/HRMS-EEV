// Paused-collection accounting (2026-12-14 Yash video): the companion
// showed Active 7m 20s, Idle 0m 00s and "last input 317s ago" while
// collection was paused. The 317s no-input episode was neither counted
// as idle (correct — idle counts only inside a System Work session)
// nor shown anywhere with a reason, so companion and dashboard figures
// silently diverged.
//
// Every moment the companion is NOT collecting now lands in a NAMED
// bucket with the exact reason and next action, using the same bucket
// names the server/dashboard summary uses for time inside an open
// session (break / declared non-system / unknown-or-unverified).
// Paused time outside any session is explicitly NOT counted, with the
// reason, instead of vanishing.
//
// Bucket -> dashboard mapping (WorkModeSummaryCalculator):
//   break              -> break_seconds
//   non_system_work    -> declared_non_system_seconds
//   lease_not_issued   -> unknown_or_unverified_seconds (session open,
//                         System Work, but no collection lease: WFH /
//                         location / clock skew / mode not set / ...)
//   paused_by_employee -> unknown_or_unverified_seconds when a session
//                         is open, otherwise not counted
//   screen_locked      -> only when there is no eligible lease; with a
//                         lease, locked no-input time is classified
//                         active/idle by OS idle age (auto-lock fix)
//   system_suspended   -> unknown_or_unverified_seconds (session open)
//   connection_lost    -> declared_non_system_seconds disconnect gap
//                         when a session is open (Yash rule: mid-session
//                         disconnect = Non-System Work, never idle),
//                         otherwise not counted
//   not_clocked_in / no_portal_session / not_paired /
//   checking_authorization -> not counted (tracking is tied to
//                         clock-in/clock-out only)

const LEASE_REFUSED_CODES = new Set([
  'WFH_APPROVAL_MISSING',
  'LOCATION_VERIFICATION_REQUIRED',
  'LOCATION_OUTSIDE_GEOFENCE',
  'CLIENT_CLOCK_SKEW',
  'WORK_MODE_NOT_SET',
  'SESSION_NOT_OPEN',
  'MULTIPLE_ACTIVE_SESSIONS',
]);

function pausedState(bucket, {
  reasonCode = null,
  label,
  dashboardBucket = null,
  countsInSession = false,
  reason,
  nextAction,
}) {
  return { bucket, reasonCode, label, dashboardBucket, countsInSession, reason, nextAction };
}

/**
 * Resolve the current paused state, or null when collection is running
 * (eligible System Work lease, not paused by the employee, not
 * suspended; screen lock alone does not pause idle classification).
 * Offline continuation under a lapsed lease
 * is still collecting, so it is not paused.
 */
function resolvePausedState(input = {}) {
  const {
    paired = false,
    sessionBound = false,
    eligible = false,
    collectionPaused = false,
    networkState = 'unknown',
    serverWorkState = 'unknown',
    authorizationReasonCode = null,
    authorizationMessage = null,
    authorizationNextAction = null,
    attendanceSessionId = null,
    screenLocked = false,
    suspended = false,
  } = input;
  const sessionOpen = Number.isInteger(attendanceSessionId) && attendanceSessionId > 0;
  const serverReason = typeof authorizationMessage === 'string' && authorizationMessage ? authorizationMessage : null;
  const serverNext = typeof authorizationNextAction === 'string' && authorizationNextAction ? authorizationNextAction : null;

  if (!paired) {
    return pausedState('not_paired', {
      reasonCode: 'NOT_PAIRED',
      label: 'Not paired',
      reason: 'This computer is not paired, so nothing is being recorded and no idle time is counted.',
      nextAction: 'Click “Open portal to pair”, sign in to the HRMS portal, and pair this desktop.',
    });
  }
  if (collectionPaused) {
    return pausedState('paused_by_employee', {
      reasonCode: 'PAUSED_BY_EMPLOYEE',
      label: 'Paused by you',
      dashboardBucket: sessionOpen ? 'unknown_or_unverified_seconds' : null,
      countsInSession: sessionOpen,
      reason: sessionOpen
        ? 'You paused collection on this computer while clocked in, so this time is not recorded as active or idle; on the dashboard it falls in Unknown/Unverified for the open session.'
        : 'You paused collection on this computer, so nothing is being recorded and no idle time is counted.',
      nextAction: 'Click “Resume collection” — tracking restarts only if you are clocked in to System Work in the portal.',
    });
  }
  if (eligible && !suspended) return null;
  if (suspended && (eligible || sessionOpen)) {
    return pausedState('system_suspended', {
      reasonCode: 'SYSTEM_SUSPENDED',
      label: 'System suspended',
      dashboardBucket: 'unknown_or_unverified_seconds',
      countsInSession: true,
      reason: 'The computer is suspended, so activity is not classified; this session time falls in Unknown/Unverified on the dashboard, not idle.',
      nextAction: 'Wake the computer; tracking resumes automatically if you are still clocked in to System Work.',
    });
  }
  if (screenLocked && (eligible || sessionOpen)) {
    return pausedState('screen_locked', {
      reasonCode: 'SCREEN_LOCKED',
      label: 'Screen locked',
      dashboardBucket: 'unknown_or_unverified_seconds',
      countsInSession: true,
      reason: 'The screen is locked, so activity is not classified; this session time falls in Unknown/Unverified on the dashboard, not idle.',
      nextAction: 'Unlock the screen; tracking resumes automatically if you are still clocked in to System Work.',
    });
  }
  if (!sessionBound) {
    return pausedState('no_portal_session', {
      reasonCode: authorizationReasonCode ?? 'NO_PORTAL_SESSION',
      label: 'Waiting for portal session',
      reason: serverReason ?? 'No portal session is linked to this computer yet, so nothing is being recorded and no idle time is counted.',
      nextAction: serverNext ?? 'Sign in to the E2V portal on this computer with the same employee account; it connects automatically, then clock in and select System Work.',
    });
  }
  if (networkState === 'offline') {
    return pausedState('connection_lost', {
      reasonCode: 'CONNECTION_LOST',
      label: 'Connection lost',
      dashboardBucket: sessionOpen ? 'declared_non_system_seconds' : null,
      countsInSession: sessionOpen,
      reason: sessionOpen
        ? 'E2V cannot reach the HRMS and has no collection lease, so this open-session time is a disconnect gap: on the dashboard it counts as Non-System Work, never idle or unproductive.'
        : 'E2V cannot reach the HRMS, so nothing is being recorded and no idle time is counted.',
      nextAction: 'Check this computer’s internet connection; E2V retries automatically and tracking resumes once System Work is authorized.',
    });
  }
  if (serverWorkState === 'break' || authorizationReasonCode === 'ON_BREAK') {
    return pausedState('break', {
      reasonCode: 'ON_BREAK',
      label: 'On break',
      dashboardBucket: 'break_seconds',
      countsInSession: true,
      reason: serverReason ?? 'Tracking is paused during your recorded break; this time counts as Break on the dashboard, not idle.',
      nextAction: serverNext ?? 'Click “End Break” in the portal; tracking resumes automatically.',
    });
  }
  if (serverWorkState === 'non_system_work' || authorizationReasonCode === 'NON_SYSTEM_WORK') {
    return pausedState('non_system_work', {
      reasonCode: 'NON_SYSTEM_WORK',
      label: 'Non-System Work',
      dashboardBucket: 'declared_non_system_seconds',
      countsInSession: true,
      reason: serverReason ?? 'Your portal session is in Non-System Work mode, so E2V tracking is off by that mode choice; this time counts as Non-System Work on the dashboard, not idle.',
      nextAction: serverNext ?? 'Switch Work Activity Mode to “System Work” in the portal to start tracking.',
    });
  }
  if (authorizationReasonCode === 'NO_ACTIVE_SESSION'
    || (serverWorkState === 'unknown' && !sessionOpen && authorizationReasonCode !== null
      && !LEASE_REFUSED_CODES.has(authorizationReasonCode))) {
    return pausedState('not_clocked_in', {
      reasonCode: authorizationReasonCode ?? 'NO_ACTIVE_SESSION',
      label: 'Not clocked in',
      reason: serverReason ?? 'You are not clocked in, so nothing is being recorded and no idle time is counted.',
      nextAction: serverNext ?? 'In the portal select System Work (and Office or Remote/WFH), then click “Clock in”; tracking starts within about 15 seconds.',
    });
  }
  if (sessionOpen || serverWorkState === 'system_work' || LEASE_REFUSED_CODES.has(authorizationReasonCode)) {
    return pausedState('lease_not_issued', {
      reasonCode: authorizationReasonCode ?? 'LEASE_NOT_ISSUED',
      label: 'System Work · no collection lease',
      dashboardBucket: 'unknown_or_unverified_seconds',
      countsInSession: true,
      reason: serverReason
        ? `${serverReason} Until the lease is issued this open-session time falls in Unknown/Unverified on the dashboard, not idle.`
        : 'You are clocked in to System Work, but the server has not issued tracking permission yet; this open-session time falls in Unknown/Unverified on the dashboard, not idle.',
      nextAction: serverNext ?? 'E2V retries every 15 seconds. If this stays over a minute: for Remote/WFH check your WFH approval covers right now; for Office enable location sharing; also check this computer’s clock is correct.',
    });
  }
  return pausedState('checking_authorization', {
    reasonCode: authorizationReasonCode ?? 'CHECKING_AUTHORIZATION',
    label: 'Checking authorization',
    reason: 'E2V is checking the current server authorization, so nothing is being recorded yet.',
    nextAction: 'Keep the portal and companion open; this resolves within a few seconds.',
  });
}

/**
 * Accumulates paused segments per bucket. Segments are optionally
 * persisted through an adapter ({open, touch, close}) so today's
 * paused totals survive an app restart; restored closed segments are
 * loaded with restore(). A new segment may be backdated to the
 * server-reported state start (work_state_since_utc: break start,
 * mode-interval start) so companion break/non-system/unknown totals
 * match the dashboard exactly instead of starting at the next
 * heartbeat poll. Backdating never overlaps an earlier segment.
 */
class PausedAccounting {
  constructor({ persistence = null } = {}) {
    this.persistence = persistence;
    this.segments = []; // closed: {bucket, reasonCode, label, dashboardBucket, countsInSession, startedAtMs, endedAtMs}
    this.current = null; // open segment + reason/nextAction
  }

  restore(rows = []) {
    for (const row of rows) {
      const startedAtMs = Date.parse(row.started_at_utc ?? row.startedAtUtc ?? '');
      const endedAtMs = Date.parse(row.ended_at_utc ?? row.endedAtUtc ?? '');
      if (!Number.isFinite(startedAtMs) || !Number.isFinite(endedAtMs) || endedAtMs <= startedAtMs) continue;
      this.segments.push({
        bucket: row.bucket,
        reasonCode: row.reason_code ?? row.reasonCode ?? null,
        label: row.label ?? row.bucket,
        dashboardBucket: row.dashboard_bucket ?? row.dashboardBucket ?? null,
        countsInSession: (row.counts_in_session ?? row.countsInSession) === 1
          || (row.counts_in_session ?? row.countsInSession) === true,
        startedAtMs,
        endedAtMs,
      });
    }
    this.segments.sort((a, b) => a.startedAtMs - b.startedAtMs);
  }

  lastClosedEndMs() {
    return this.segments.reduce((max, segment) => Math.max(max, segment.endedAtMs), 0);
  }

  observe(state, nowMs, { sinceMs = null } = {}) {
    if (!Number.isFinite(nowMs)) return this.current;
    if (state === null || state === undefined) {
      this.closeCurrent(nowMs);
      return null;
    }
    if (this.current
      && this.current.bucket === state.bucket
      && this.current.reasonCode === state.reasonCode) {
      // Same paused state: refresh the exact reason text (the server
      // message can arrive after the first local observation) and the
      // persistence heartbeat, but never move the segment start.
      this.current.label = state.label;
      this.current.reason = state.reason;
      this.current.nextAction = state.nextAction;
      this.current.dashboardBucket = state.dashboardBucket;
      this.current.countsInSession = state.countsInSession;
      this.current.lastSeenAtMs = nowMs;
      // Heating fix: observe() runs on every 2s sample; a SQLite write
      // each time is pure churn. Persist at most once a minute (segment
      // start/close writes remain immediate and exact).
      if (this.current.persistedId !== null && this.persistence?.touch
        && nowMs - (this.current.lastPersistTouchMs ?? 0) >= 60000) {
        this.current.lastPersistTouchMs = nowMs;
        try { this.persistence.touch(this.current.persistedId, nowMs); } catch {}
      }
      return this.current;
    }
    // A bucket change learned at the next heartbeat actually began at
    // the server-reported state start: close the previous segment
    // there, not at observation time, or every transition leaks the
    // poll delay into the wrong bucket (break 605s vs dashboard 600s).
    const bucketChanged = this.current && this.current.bucket !== state.bucket;
    const closeAtMs = bucketChanged && Number.isFinite(sinceMs)
      && sinceMs < nowMs && sinceMs > this.current.startedAtMs
      ? sinceMs
      : nowMs;
    this.closeCurrent(closeAtMs);
    let startedAtMs = nowMs;
    if (Number.isFinite(sinceMs) && sinceMs < nowMs) {
      // Backdate to the server state start, clamped so segments never
      // overlap (e.g. break continued across an app restart: the
      // recovered segment already covers up to its last-seen time).
      startedAtMs = Math.max(sinceMs, this.lastClosedEndMs());
      if (startedAtMs > nowMs) startedAtMs = nowMs;
    }
    this.current = {
      ...state,
      startedAtMs,
      lastSeenAtMs: nowMs,
      persistedId: null,
    };
    if (this.persistence?.open) {
      try {
        this.current.persistedId = this.persistence.open({
          bucket: state.bucket,
          reasonCode: state.reasonCode,
          label: state.label,
          dashboardBucket: state.dashboardBucket,
          countsInSession: state.countsInSession,
          startedAtMs,
          lastSeenAtMs: nowMs,
        });
      } catch { this.current.persistedId = null; }
    }
    return this.current;
  }

  closeCurrent(nowMs) {
    if (!this.current) return null;
    const closed = {
      bucket: this.current.bucket,
      reasonCode: this.current.reasonCode,
      label: this.current.label,
      dashboardBucket: this.current.dashboardBucket,
      countsInSession: this.current.countsInSession,
      startedAtMs: this.current.startedAtMs,
      endedAtMs: Math.max(this.current.startedAtMs, nowMs),
    };
    if (this.current.persistedId !== null && this.persistence?.close) {
      try { this.persistence.close(this.current.persistedId, closed.endedAtMs); } catch {}
    }
    if (closed.endedAtMs > closed.startedAtMs) this.segments.push(closed);
    this.current = null;
    return closed;
  }

  summary(dayStartMs, dayEndMs, nowMs) {
    const clipEnd = Math.min(dayEndMs, nowMs);
    // Accumulate milliseconds and floor once per bucket, mirroring the
    // server calculator (microseconds summed, intdiv at the end), so
    // many short paused slices cannot each lose a fraction of a second.
    const bucketMs = {};
    const dashboardBucketMs = {
      break_seconds: 0,
      declared_non_system_seconds: 0,
      unknown_or_unverified_seconds: 0,
    };
    let totalPausedMs = 0;
    let countedInSessionMs = 0;
    let notCountedMs = 0;
    const add = (segment, endMs) => {
      const start = Math.max(segment.startedAtMs, dayStartMs);
      const end = Math.min(endMs, clipEnd);
      if (end <= start) return;
      const ms = end - start;
      bucketMs[segment.bucket] = (bucketMs[segment.bucket] ?? 0) + ms;
      if (segment.dashboardBucket && dashboardBucketMs[segment.dashboardBucket] !== undefined) {
        dashboardBucketMs[segment.dashboardBucket] += ms;
      }
      totalPausedMs += ms;
      if (segment.countsInSession) countedInSessionMs += ms;
      else notCountedMs += ms;
    };
    for (const segment of this.segments) add(segment, segment.endedAtMs);
    if (this.current) add(this.current, nowMs);
    const buckets = Object.fromEntries(
      Object.entries(bucketMs).map(([bucket, ms]) => [bucket, Math.floor(ms / 1000)]),
    );
    const dashboardBuckets = Object.fromEntries(
      Object.entries(dashboardBucketMs).map(([bucket, ms]) => [bucket, Math.floor(ms / 1000)]),
    );
    return {
      buckets,
      dashboardBuckets,
      totalPausedSeconds: Math.floor(totalPausedMs / 1000),
      countedInSessionSeconds: Math.floor(countedInSessionMs / 1000),
      notCountedSeconds: Math.floor(notCountedMs / 1000),
      current: this.current ? {
        bucket: this.current.bucket,
        reasonCode: this.current.reasonCode,
        label: this.current.label,
        dashboardBucket: this.current.dashboardBucket,
        countsInSession: this.current.countsInSession,
        reason: this.current.reason,
        nextAction: this.current.nextAction,
        sinceUtc: new Date(this.current.startedAtMs).toISOString(),
        elapsedSeconds: Math.max(0, Math.floor((nowMs - this.current.startedAtMs) / 1000)),
      } : null,
    };
  }
}

if (typeof module !== 'undefined' && module.exports) {
  module.exports = { resolvePausedState, PausedAccounting, LEASE_REFUSED_CODES };
}
