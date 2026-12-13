function connectionPresentation(status = {}) {
  const paired = status.paired === true;
  const sessionBound = status.sessionBound === true;
  const tracking = status.tracking === true;
  const waitingForSignIn = paired && !sessionBound;
  const disconnected = paired && status.networkState === 'offline';
  const handoffRetrying = waitingForSignIn && status.handoffRetrying === true;
  const detectedIdle = status.inputState === 'idle';

  const heading = tracking
    ? (status.state === 'idle' ? 'Idle · No recent input' : 'Active · Keyboard/mouse input observed')
    : disconnected ? 'EEV connection lost · retrying'
      : handoffRetrying ? 'Portal link retrying'
        : waitingForSignIn ? (detectedIdle ? 'Idle detected · portal session not linked' : 'Paired · waiting for portal session')
      : paired ? 'Browser session linked; collection paused' : 'Not paired';
  const detail = status.suspended ? 'System is suspended; activity is not classified.'
    : status.screenLocked ? 'Screen is locked; activity is not classified.'
      : tracking ? (status.offlineContinuation === true || status.networkState === 'offline'
          ? 'Offline — recording locally; will sync automatically when the connection returns.'
          : `Server ${status.networkState}; authorization window expires ${status.authorizedUntilUtc ?? 'soon'}.`)
        : disconnected ? (status.eligible === true
            ? 'EEV could not reach the server. Recording continues locally and will sync automatically when the connection returns.'
            : 'EEV could not reach the server. Connection checks will retry automatically; tracking starts once System Work is authorized.')
          : handoffRetrying ? 'The HRMS is reachable, but the secure portal link did not finish. Keep the portal and EEV open; EEV will retry automatically. Work time starts only after the link and System Work authorization are confirmed.'
          : waitingForSignIn ? 'Sign in to the EEV portal with the same employee account that paired this computer. Keep the portal and companion open; they connect automatically. Then clock in and select System Work to start tracking.'
          : paired ? 'Waiting for active System Work check-in or resume from break.'
            : 'Pair this device with your HRMS portal account below.';
  const pill = status.suspended ? 'System suspended'
    : status.screenLocked ? 'Screen locked'
      : tracking ? (status.state === 'idle' ? 'Idle (No input)' : 'Active (Input observed)')
        : disconnected ? 'Reconnecting'
          : handoffRetrying ? 'Link retrying'
            : waitingForSignIn ? (detectedIdle ? 'Idle · not recorded' : 'Waiting for portal')
          : sessionBound && status.networkState === 'offline' ? 'Offline / paused'
            : sessionBound ? 'Waiting for System Work' : 'Not paired';
  const activityHint = !sessionBound ? (disconnected ? 'Waiting for HRMS connection' : handoffRetrying ? 'Waiting for secure portal link' : 'Starts after portal session connects')
    : status.eligible ? 'Input observed today' : 'Waiting for System Work authorization';
  const syncHint = !sessionBound ? (disconnected ? 'No server connection; tracking has not started.' : handoffRetrying ? 'Portal link retrying; tracking has not started.' : 'Waiting for the employee portal session; tracking has not started.')
    : Number(status.stats?.rejectedCount ?? 0) > 0 ? `${status.stats.rejectedCount} rejected; retained locally for review`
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
