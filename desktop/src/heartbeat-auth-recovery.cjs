// Heartbeat auth recovery (tracking continuity, 2026-12-13): a single
// 401/403 must not wipe the device credentials and quit the companion —
// that turned a transient token problem into a full tracking stop. The
// companion gets exactly one credential rotation and one heartbeat retry;
// only if the rotation itself is rejected (401/403) or the retried
// heartbeat is still rejected is the device treated as genuinely revoked.
// A network failure during rotation is NOT a revocation: credentials are
// preserved and the normal heartbeat backoff retries later.
async function heartbeatWithAuthRecovery({ send, rotate, onRevoked }) {
  try {
    return await send();
  } catch (error) {
    if (error?.status !== 401 && error?.status !== 403) throw error;
    try {
      await rotate();
    } catch (rotateError) {
      if (rotateError?.status === 401 || rotateError?.status === 403) {
        await onRevoked(rotateError);
      }
      throw rotateError;
    }
    try {
      return await send();
    } catch (retryError) {
      if (retryError?.status === 401 || retryError?.status === 403) {
        await onRevoked(retryError);
      }
      throw retryError;
    }
  }
}

module.exports = { heartbeatWithAuthRecovery };
