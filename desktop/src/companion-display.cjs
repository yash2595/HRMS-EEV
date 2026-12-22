function formatPausedDuration(totalSeconds) {
  const safe = Math.max(0, Math.floor(Number(totalSeconds) || 0));
  const h = Math.floor(safe / 3600);
  const m = Math.floor((safe % 3600) / 60);
  const sec = safe % 60;
  if (h > 0) return `${h}h ${String(m).padStart(2, '0')}m ${String(sec).padStart(2, '0')}s`;
  return `${m}m ${String(sec).padStart(2, '0')}s`;
}

function connectionPresentation(status = {}) {
  const paired = status.paired === true;
  const sessionBound = status.sessionBound === true;
  const tracking = status.tracking === true;
  const waitingForSignIn = paired && !sessionBound;
  // Sustained-failure truth: one heartbeat timeout is 'degraded'
  // (quiet retrying), never 'connection lost'. Legacy callers without
  // a health state keep the old offline=lost reading.
  const health = typeof status.connectionHealth === 'string' ? status.connectionHealth : null;
  const disconnected = paired && status.networkState === 'offline'
    && (health === null || health === 'lost');
  const degraded = paired && status.networkState === 'offline' && health === 'degraded';
  const lastSuccess = typeof status.lastHeartbeatSuccessAtUtc === 'string'
    && Number.isFinite(Date.parse(status.lastHeartbeatSuccessAtUtc))
    ? new Date(status.lastHeartbeatSuccessAtUtc).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' })
    : null;
  const handoffRetrying = waitingForSignIn && status.handoffRetrying === true;
  const detectedIdle = status.inputState === 'idle';
  // Exact paused reason from the server heartbeat (work_state) plus local
  // state. Every paused state names WHY collection is off and the ONE next
  // action — never a vague "server has not authorized" (2026-12-14 video:
  // employee could not tell not-clocked-in from Non-System from break).
  const workState = typeof status.serverWorkState === 'string' ? status.serverWorkState : 'unknown';
  const pausedByEmployee = paired && sessionBound && !tracking && status.collectionPaused === true;
  const onBreak = paired && sessionBound && !tracking && !pausedByEmployee && workState === 'break';
  const nonSystem = paired && sessionBound && !tracking && !pausedByEmployee && workState === 'non_system_work';
  const leaseRefused = paired && sessionBound && !tracking && !pausedByEmployee && workState === 'system_work';
  const locationBlocked = leaseRefused && status.locationSampleRequired === true;
  const notClockedIn = paired && sessionBound && !tracking && !pausedByEmployee
    && !onBreak && !nonSystem && !leaseRefused;
  // Paused-collection truth (2026-12-14 video): last input 317s ago
  // with Idle 0m 00s read as a contradiction. Idle counts ONLY inside
  // a System Work session, so while paused the exact no-input duration
  // is shown as not counted, with the paused bucket/reason — never as
  // a bare zero. status.paused.current comes from the main process
  // paused accounting (named bucket + exact reason + next action).
  const pausedCurrent = !tracking && status.paused?.current ? status.paused.current : null;
  const idleSecondsNow = typeof status.currentIdleSeconds === 'number'
    && Number.isFinite(status.currentIdleSeconds) ? Math.floor(status.currentIdleSeconds) : null;
  const idleThreshold = Number.isInteger(status.idleThresholdSeconds) && status.idleThresholdSeconds > 0
    ? status.idleThresholdSeconds : 300;
  const idleOverThreshold = idleSecondsNow !== null && idleSecondsNow > idleThreshold;
  const pausedLabel = pausedCurrent?.label
    ?? (pausedByEmployee ? 'Paused by you'
      : onBreak ? 'On break'
        : nonSystem ? 'Non-System Work'
          : leaseRefused ? 'System Work · tracking not started yet'
            : waitingForSignIn ? 'Waiting for portal session'
              : notClockedIn ? 'Not clocked in' : 'Collection paused');
  const idleNotCounted = !tracking && idleOverThreshold
    ? `Idle ${formatPausedDuration(idleSecondsNow)} — not counted, collection paused: ${pausedLabel}.`
    : null;

  const heading = tracking
    ? (status.state === 'idle' ? 'Idle · No recent input' : 'Active · Keyboard/mouse input observed')
    : idleNotCounted && paired
      ? `${idleNotCounted.replace(/\.$/, '')}`
    : degraded && !pausedByEmployee && !onBreak && !nonSystem ? 'Reconnecting · recording continues locally'
    : disconnected && !pausedByEmployee && !onBreak && !nonSystem ? 'E2V connection lost · retrying'
      : handoffRetrying ? 'Portal link retrying'
        : waitingForSignIn ? (detectedIdle ? 'Idle detected · portal session not linked' : 'Paired · waiting for portal session')
      : pausedByEmployee ? 'Collection paused by you'
      : onBreak ? 'On break · tracking paused'
      : nonSystem ? 'Non-System Work · tracking off'
      : locationBlocked ? 'System Work · office location needed'
      : leaseRefused ? 'System Work · tracking not started yet'
      : paired ? 'Portal linked · not clocked in' : 'Not paired';
  const detail = status.suspended ? 'System is suspended; activity is not classified.'
    : tracking && status.screenLocked ? 'Screen is locked. No-input time is still classified: after the idle threshold it counts as idle from the last input.'
      : status.screenLocked && !tracking ? 'Screen is locked; tracking starts after clock-in to System Work.'
      : tracking ? (status.offlineContinuation === true || status.networkState === 'offline'
          ? 'You are offline. E2V is recording on this computer and will sync automatically when the internet returns. Keep E2V open and clock out from the portal as usual.'
          : 'Tracking is on. Your time syncs to the portal automatically — the totals here match your dashboard after each sync.')
        : pausedByEmployee ? 'You paused collection on this computer, so nothing is being recorded. Next step: click “Resume collection” below — tracking restarts only if you are clocked in to System Work in the portal.'
          : onBreak ? 'You are on a recorded break in the portal, so tracking is paused on purpose. Next step: click “End Break” in the portal — tracking resumes automatically within a few seconds.'
          : nonSystem ? 'Your portal session is in Non-System Work mode, so E2V tracking is off by that mode choice; this time counts as Non-System Work. Next step to track: in the portal, switch Work Activity Mode to “System Work” — tracking starts automatically within a few seconds.'
          : degraded ? `One server check did not finish${lastSuccess ? ` (last connected ${lastSuccess})` : ''}. E2V is retrying automatically; recording continues locally and every interval stays saved on this computer until it syncs. No action needed.`
          : disconnected ? (status.eligible === true
            ? `E2V could not reach the server${lastSuccess ? `. Last connected ${lastSuccess}` : ''}. Recording continues locally, every interval stays saved on this computer, and sync resumes automatically when the connection returns.`
            : `E2V could not reach the server${lastSuccess ? `. Last connected ${lastSuccess}` : ''}. Connection checks retry automatically and saved activity stays on this computer; tracking starts once System Work is authorized.`)
          : locationBlocked ? 'You are clocked in for Office System Work, but your office location is not confirmed yet, so tracking has not started. Next step: turn on “Allow location checks” below, allow location if Windows asks, and stay inside the office area. Tracking starts on its own once location is confirmed.'
          : leaseRefused ? 'You are clocked in to System Work, but tracking has not started yet. E2V keeps checking every few seconds. If this stays over a minute: for Remote/WFH, check your WFH approval covers today; for Office, turn on location sharing below and stay inside the office area; also check this computer’s date/time is set automatically.'
          : handoffRetrying ? 'E2V is still connecting to your portal account. Keep the portal and E2V open — it retries on its own. Tracking starts after the connection finishes and you clock in to System Work.'
          : waitingForSignIn ? 'Sign in to the E2V portal with the same employee account that paired this computer. Keep the portal and companion open; they connect automatically. Then clock in and select System Work to start tracking.'
          : notClockedIn ? 'This computer is paired and linked to your portal session, but you are not clocked in to System Work, so nothing is being recorded. Next step: in the portal select System Work (and Office or Remote/WFH), then click “Clock in” — tracking starts automatically within about 15 seconds. Already clocked in? Check you are not on break or in Non-System Work, then refresh the portal.'
            : (typeof status.unpairedReason === 'string' && status.unpairedReason
              ? status.unpairedReason
              : 'This computer is not paired. Click “Open portal to pair”, sign in to the HRMS portal, and pair this desktop; tracking starts only after pairing, portal sign-in and System Work clock-in.');
  const detailWithIdle = idleNotCounted && paired && !status.suspended && !status.screenLocked
    ? `${idleNotCounted} ${pausedCurrent?.countsInSession
      ? 'This open-session time is in its named dashboard bucket (Break / Non-System Work / Unknown-Unverified), not in Idle.'
      : 'Idle is counted only inside a System Work session, so this time is not in Idle on the companion or the dashboard.'} ${detail}`
    : detail;
  const pill = status.suspended ? 'System suspended'
    : tracking ? (status.state === 'idle' ? 'Idle (No input)' : 'Active (Input observed)')
      : status.screenLocked ? 'Screen locked'
        : pausedByEmployee ? 'Paused by you'
          : onBreak ? 'On break'
            : nonSystem ? 'Non-System Work'
                : degraded || disconnected ? 'Reconnecting'
              : leaseRefused ? 'Tracking not started'
                  : handoffRetrying ? 'Link retrying'
                    : waitingForSignIn ? (detectedIdle ? 'Idle · not recorded' : 'Waiting for portal')
                  : sessionBound && status.networkState === 'offline' ? 'Offline / paused'
                    : sessionBound ? 'Not clocked in' : 'Not paired';
  const activityHint = pausedByEmployee ? 'Paused by you — resume below'
    : onBreak ? 'Paused during break'
      : nonSystem ? 'Off in Non-System Work mode'
        : leaseRefused ? 'Waiting for server permission'
          : !sessionBound ? (disconnected ? 'Waiting for HRMS connection' : handoffRetrying ? 'Waiting for secure portal link' : 'Starts after portal session connects')
            : status.eligible ? 'Input observed today' : 'Starts after portal clock-in (System Work)';
  const syncHint = !sessionBound ? (degraded ? 'Reconnecting; tracking has not started.' : disconnected ? 'No server connection; tracking has not started.' : handoffRetrying ? 'Portal link retrying; tracking has not started.' : 'Waiting for the employee portal session; tracking has not started.')
    : Number(status.stats?.rejectedCount ?? 0) > 0 ? `${status.stats.rejectedCount} record(s) were not accepted (${formatPausedDuration(status.stats?.rejectedSeconds ?? 0)} is not counted in your totals). They are kept safely on this computer — please inform your Team Lead/Admin so they can check. You do not need to re-enter anything.`
      : status.networkState === 'online' ? 'Connected to server' : 'Offline / queued safely';

  const idleHint = tracking
    ? (status.state === 'idle'
      ? 'Counted as idle inside System Work, from the last input'
      : 'No input over the threshold counts as idle from the last input')
    : idleNotCounted
      ? `${idleNotCounted} ${pausedCurrent?.nextAction ?? ''}`.trim()
      : pausedCurrent
        ? `Idle counts only inside System Work; currently paused: ${pausedLabel}`
        : sessionBound ? 'No input over the configured threshold' : 'Starts after session authorization';

  return { heading, detail: detailWithIdle, pill, activityHint, syncHint, idleHint };
}

function idleTelemetryPresentation(seconds, thresholdSeconds) {
  if (typeof seconds !== 'number' || !Number.isFinite(seconds) || seconds < 0) {
    return { label: 'Unavailable', color: '#aab8be' };
  }
  const threshold = Number.isInteger(thresholdSeconds) && thresholdSeconds > 0 ? thresholdSeconds : null;
  return {
    label: seconds < 2 ? 'Just now (0s)' : `${Math.floor(seconds)}s ago`,
    color: threshold !== null && seconds > threshold ? '#ffd089' : '#5ee0a0',
  };
}

function formatKpiDuration(totalSeconds) {
  if (totalSeconds === null || totalSeconds === undefined) return '—';
  return formatPausedDuration(totalSeconds);
}

function formatKpiPercent(percent) {
  if (percent === null || percent === undefined || !Number.isFinite(Number(percent))) return '—';
  const value = Math.max(0, Math.min(100, Number(percent)));
  const rounded = Math.round(value * 10) / 10;
  return `${Number.isInteger(rounded) ? rounded : rounded.toFixed(1)}%`;
}

/**
 * KPI card presentation: the server today-summary is the single source
 * of truth, so when it is present the cards show the dashboard
 * Activity Breakdown numbers EXACTLY (System Active / Idle /
 * Non-System / Break / Offline-Unverified / Productive Hours /
 * Verified productive / % Productive) and locally recorded-but-unsynced
 * time is a separate labeled pending line — never merged in, which is
 * what made companion and dashboard diverge. Only before the first
 * successful server fetch do the cards fall back to local totals,
 * clearly labeled as local-only.
 */
function kpiPresentation(status = {}) {
  const summary = status.serverSummary && typeof status.serverSummary === 'object'
    ? status.serverSummary : null;
  const stats = status.stats ?? {};
  const pending = status.pendingDelta ?? {};
  const pendingActive = Math.max(0, Math.floor(Number(pending.activeSeconds) || 0));
  const pendingIdle = Math.max(0, Math.floor(Number(pending.idleSeconds) || 0));
  const pendingUnverified = Math.max(0, Math.floor(Number(pending.unverifiedSeconds) || 0));
  const pendingTotal = pendingActive + pendingIdle + pendingUnverified;

  const card = (seconds, sub) => ({
    seconds: seconds === null || seconds === undefined ? null : Math.max(0, Math.floor(Number(seconds) || 0)),
    text: formatKpiDuration(seconds),
    sub,
  });

  if (!summary) {
    return {
      source: 'local',
      stale: true,
      sourceLabel: 'Local only — waiting for first server sync; dashboard may differ until then',
      // Local totals already include unsynced time; a pending line
      // here would double-count it visually.
      pendingLine: null,
      cards: {
        systemActive: card(stats.activeSeconds ?? 0, 'Input observed on this computer today'),
        idle: card(stats.idleSeconds ?? 0, 'No input over the threshold, from last input'),
        nonSystem: card(null, 'Available after first server sync'),
        break: card(null, 'Available after first server sync'),
        offlineUnverified: card(stats.unverifiedSeconds ?? 0, 'Recorded offline on this computer'),
        productive: card(null, 'Available after first server sync'),
        verifiedProductive: card(null, 'Available after first server sync'),
        productivity: {
          percent: stats.productivityPercent ?? null,
          text: formatKpiPercent(stats.productivityPercent),
          sub: 'Local estimate: active ÷ active + idle',
        },
      },
    };
  }

  const stale = status.serverSummaryStale === true;
  const fetchedAt = typeof status.serverSummaryFetchedAtUtc === 'string'
    && Number.isFinite(Date.parse(status.serverSummaryFetchedAtUtc))
    ? new Date(status.serverSummaryFetchedAtUtc).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' })
    : null;
  const sourceLabel = stale
    ? (fetchedAt
      ? `Last synced with server ${fetchedAt} — showing server totals; they refresh automatically when the connection returns.`
      : 'Showing last server totals; they refresh automatically when the connection returns.')
    : (fetchedAt
      ? `Same totals as your dashboard · updated ${fetchedAt}`
      : 'Same totals as your dashboard');

  const pendingParts = [
    pendingActive > 0 ? `active ${formatPausedDuration(pendingActive)}` : null,
    pendingIdle > 0 ? `idle ${formatPausedDuration(pendingIdle)}` : null,
    pendingUnverified > 0 ? `offline/unverified ${formatPausedDuration(pendingUnverified)}` : null,
  ].filter(Boolean);
  const pendingLine = pendingTotal > 0
    ? `+${formatPausedDuration(pendingTotal)} recorded on this computer, not yet synced${pendingParts.length > 1 ? ` (${pendingParts.join(' · ')})` : ''} — will appear in both totals after sync`
    : null;

  const countedActive = Math.max(0, Math.floor(Number(summary.counted_active_seconds) || 0));
  const countedIdle = Math.max(0, Math.floor(Number(summary.counted_idle_seconds) || 0));
  const excludedIdle = Math.max(0, Math.floor(Number(summary.excluded_idle_seconds) || 0));
  const productivitySub = `Counted active ${formatPausedDuration(countedActive)} · counted idle ${formatPausedDuration(countedIdle)}${excludedIdle > 0 ? ` · ${formatPausedDuration(excludedIdle)} idle excluded` : ''}`;

  return {
    source: 'server',
    stale,
    sourceLabel,
    pendingLine,
    cards: {
      systemActive: card(summary.system_active_seconds, 'Keyboard/mouse input in System Work'),
      idle: card(summary.idle_seconds, 'No input over the threshold, from last input'),
      nonSystem: card(summary.non_system_seconds, 'Declared Non-System Work'),
      break: card(summary.break_seconds, 'Recorded breaks'),
      offlineUnverified: card(summary.offline_unverified_seconds, 'Offline / unknown time, not verified'),
      productive: card(summary.productive_seconds, 'Login − Idle − Break'),
      verifiedProductive: card(summary.verified_productive_seconds, 'Server-verified productive time'),
      productivity: {
        percent: summary.productivity_percent ?? null,
        text: formatKpiPercent(summary.productivity_percent),
        sub: productivitySub,
      },
    },
  };
}

if (typeof module !== 'undefined' && module.exports) {
  module.exports = { connectionPresentation, idleTelemetryPresentation, formatPausedDuration, kpiPresentation };
}
