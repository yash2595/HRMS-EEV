function nextHeartbeatDelayMs({ hasPortalSession, hasWorkAuthorization, heartbeatIntervalMs, pendingSessionPollMs }) {
  return !hasPortalSession || !hasWorkAuthorization ? pendingSessionPollMs : heartbeatIntervalMs;
}

function shouldClearBoundSession({ browserSessionActive, sentSessionId, currentSessionId, handoffRetrying, handoffLinkFailed }) {
  // Only unlink when the server rejected the very session we still hold.
  // A response to a heartbeat sent BEFORE linking (stale, in flight while
  // the link was established) must never tear that link down
  // (2026-12-13: connected, then clock-in disconnected again).
  return browserSessionActive === false
    && Number.isInteger(currentSessionId)
    && sentSessionId === currentSessionId
    && !handoffRetrying
    && !handoffLinkFailed;
}

function sessionIdToAdopt(responseSessionId, currentSessionId) {
  // The server binding is the authority: adopt its session id when it
  // reports one different from ours (restart, raced link, stale copy).
  return Number.isInteger(responseSessionId) && responseSessionId > 0
    && responseSessionId !== currentSessionId
    ? responseSessionId
    : null;
}

module.exports = { nextHeartbeatDelayMs, shouldClearBoundSession, sessionIdToAdopt };
