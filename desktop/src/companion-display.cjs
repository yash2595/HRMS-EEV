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

  const heading = tracking
    ? (status.state === 'idle' ? 'Idle · No recent input' : 'Active · Keyboard/mouse input observed')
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
    : Number(status.stats?.rejectedCount ?? 0) > 0 ? `${status.stats.rejectedCount} rejected by server; excluded from today totals, retained locally for review`
      : status.networkState === 'online' ? 'Connected to server' : 'Offline / queued safely';

  return { heading, detail, pill, activityHint, syncHint };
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
  module.exports = { connectionPresentation, idleTelemetryPresentation };
}
