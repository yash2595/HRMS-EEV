// Applying a sync-batch response to the local store (D4, 2026-12-16).
//
// A reclassify row whose flip committed on the server but whose
// response was lost comes back as a DUPLICATE on resend, not as
// reclassified. The reclassify flag must clear for every confirmed id
// (accepted + duplicate + reclassified) and progress must count every
// confirmed row — otherwise the flag is never cleared, the row is
// resent first on every flush, markSynced returns 0 for it, the flush
// breaks as "no progress", and every fresh pending batch behind it is
// starved permanently.
function applySyncConfirmation(store, rows, result) {
  const confirmed = new Set([
    ...(Array.isArray(result?.accepted_event_uuids) ? result.accepted_event_uuids : []),
    ...(Array.isArray(result?.duplicate_event_uuids) ? result.duplicate_event_uuids : []),
    ...(Array.isArray(result?.reclassified_event_uuids) ? result.reclassified_event_uuids : []),
  ]);
  const known = rows.filter((row) => confirmed.has(row.sync_id)).map((row) => row.sync_id);
  const synced = known.length > 0 ? store.markSynced(known) : 0;
  const reclassifyCleared = known.length > 0 ? store.clearReclassifyPending(known) : 0;
  return { confirmedIds: known, synced, reclassifyCleared, progress: known.length };
}

module.exports = { applySyncConfirmation };
