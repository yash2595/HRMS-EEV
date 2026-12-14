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
  const disconnected = paired && status.networkState === 'offline';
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
          : leaseRefused ? 'System Work · no collection lease'
            : waitingForSignIn ? 'Waiting for portal session'
              : notClockedIn ? 'Not clocked in' : 'Collection paused');
  const idleNotCounted = !tracking && idleOverThreshold
    ? `Idle ${formatPausedDuration(idleSecondsNow)} — not counted, collection paused: ${pausedLabel}.`
    : null;

  const heading = tracking
    ? (status.state === 'idle' ? 'Idle · No recent input' : 'Active · Keyboard/mouse input observed')
    : idleNotCounted && paired
      ? `${idleNotCounted.replace(/\.$/, '')}`
    : disconnected && !pausedByEmployee && !onBreak && !nonSystem ? 'EEV connection lost · retrying'
      : handoffRetrying ? 'Portal link retrying'
        : waitingForSignIn ? (detectedIdle ? 'Idle detected · portal session not linked' : 'Paired · waiting for portal session')
      : pausedByEmployee ? 'Collection paused by you'
      : onBreak ? 'On break · tracking paused'
      : nonSystem ? 'Non-System Work · tracking off'
      : locationBlocked ? 'System Work · office location needed'
      : leaseRefused ? 'System Work · waiting for server permission'
      : paired ? 'Portal linked · not clocked in' : 'Not paired';
  const detail = status.suspended ? 'System is suspended; activity is not classified.'
    : status.screenLocked ? 'Screen is locked; activity is not classified.'
      : tracking ? (status.offlineContinuation === true || status.networkState === 'offline'
          ? 'Offline — recording locally; will sync automatically when the connection returns.'
          : `Server ${status.networkState}; authorization window expires ${status.authorizedUntilUtc ?? 'soon'}.`)
        : pausedByEmployee ? 'You paused collection on this computer, so nothing is being recorded. Next step: click “Resume collection” below — tracking restarts only if you are clocked in to System Work in the portal.'
          : onBreak ? 'You are on a recorded break in the portal, so tracking is paused on purpose. Next step: click “End Break” in the portal — tracking resumes automatically within a few seconds.'
          : nonSystem ? 'Your portal session is in Non-System Work mode, so EEV tracking is off by that mode choice; this time counts as Non-System Work. Next step to track: in the portal, switch Work Activity Mode to “System Work” — tracking starts automatically within a few seconds.'
          : locationBlocked ? 'You are clocked in to System Work (Office), but the server needs a verified office location before tracking can start. Next step: enable “Allow location checks” below and stay inside the office geofence; tracking starts automatically once location verifies.'
          : leaseRefused ? 'You are clocked in to System Work, but the server has not issued tracking permission yet. EEV retries every 5 seconds. If this stays over a minute: for Remote/WFH check your WFH approval covers right now; for Office enable location sharing below; also check this computer’s clock is correct.'
          : disconnected ? (status.eligible === true
            ? 'EEV could not reach the server. Recording continues locally and will sync automatically when the connection returns.'
            : 'EEV could not reach the server. Connection checks will retry automatically; tracking starts once System Work is authorized.')
          : handoffRetrying ? 'The HRMS is reachable, but the secure portal link did not finish. Keep the portal and EEV open; EEV will retry automatically. Work time starts only after the link and System Work authorization are confirmed.'
          : waitingForSignIn ? 'Sign in to the EEV portal with the same employee account that paired this computer. Keep the portal and companion open; they connect automatically. Then clock in and select System Work to start tracking.'
          : notClockedIn ? 'This computer is paired and linked to your portal session, but you are not clocked in to System Work, so nothing is being recorded. Next step: in the portal select System Work (and Office or Remote/WFH), then click “Clock in” — tracking starts automatically within about 10 seconds. Already clocked in? Check you are not on break or in Non-System Work, then refresh the portal.'
            : (typeof status.unpairedReason === 'string' && status.unpairedReason
              ? status.unpairedReason
              : 'This computer is not paired. Click “Open portal to pair”, sign in to the HRMS portal, and pair this desktop; tracking starts only after pairing, portal sign-in and System Work clock-in.');
  const detailWithIdle = idleNotCounted && paired && !status.suspended && !status.screenLocked
    ? `${idleNotCounted} ${pausedCurrent?.countsInSession
      ? 'This open-session time is in its named dashboard bucket (Break / Non-System Work / Unknown-Unverified), not in Idle.'
      : 'Idle is counted only inside a System Work session, so this time is not in Idle on the companion or the dashboard.'} ${detail}`
    : detail;
  const pill = status.suspended ? 'System suspended'
    : status.screenLocked ? 'Screen locked'
      : tracking ? (status.state === 'idle' ? 'Idle (No input)' : 'Active (Input observed)')
        : pausedByEmployee ? 'Paused by you'
          : onBreak ? 'On break'
            : nonSystem ? 'Non-System Work'
              : leaseRefused ? 'Waiting for permission'
                : disconnected ? 'Reconnecting'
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
  const syncHint = !sessionBound ? (disconnected ? 'No server connection; tracking has not started.' : handoffRetrying ? 'Portal link retrying; tracking has not started.' : 'Waiting for the employee portal session; tracking has not started.')
    : Number(status.stats?.rejectedCount ?? 0) > 0 ? `${status.stats.rejectedCount} rejected by server (${formatPausedDuration(status.stats?.rejectedSeconds ?? 0)} excluded from companion and dashboard totals; reasons in the interval list below, retained locally for review)`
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

if (typeof module !== 'undefined' && module.exports) {
  module.exports = { connectionPresentation, idleTelemetryPresentation, formatPausedDuration };
}
