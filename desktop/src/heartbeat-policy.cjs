function nextHeartbeatDelayMs({ hasPortalSession, hasWorkAuthorization, heartbeatIntervalMs, pendingSessionPollMs }) {
  return !hasPortalSession || !hasWorkAuthorization ? pendingSessionPollMs : heartbeatIntervalMs;
}

module.exports = { nextHeartbeatDelayMs };
