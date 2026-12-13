async function runManualSync({ heartbeat, flushPending }) {
  try {
    await heartbeat();
    return { status: 'complete', syncedCount: await flushPending() };
  } catch (error) {
    return { status: 'retrying', error };
  }
}

module.exports = { runManualSync };
