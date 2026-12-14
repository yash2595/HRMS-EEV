// Atomic credential rotation (2026-12-14): the new token is committed to
// memory ONLY after it has been saved to encrypted storage. Previously the
// in-memory token was swapped first, so a save failure left memory holding
// a token that was never persisted (and the old token possibly already
// invalidated server-side). On save failure the old credential stays in
// both memory and storage, the error propagates, and the caller's normal
// retry/backoff tries the rotation again on the next cycle.
async function rotateCredentialAtomic({ rotate, getCredentials, setCredentials, saveCredentials }) {
  const current = getCredentials();
  if (!current?.accessToken) throw new Error('No desktop credential is available to rotate.');
  const rotated = await rotate(current.accessToken);
  if (typeof rotated?.access_token !== 'string' || !rotated.access_token
    || typeof rotated?.expires_at_utc !== 'string' || !rotated.expires_at_utc) {
    throw new Error('The server did not return a valid rotated credential.');
  }
  const next = {
    ...current,
    accessToken: rotated.access_token,
    credentialExpiresAtUtc: rotated.expires_at_utc,
  };
  // Persist first; commit to memory only once the save has succeeded.
  saveCredentials(next);
  setCredentials(next);
  return next;
}

module.exports = { rotateCredentialAtomic };
