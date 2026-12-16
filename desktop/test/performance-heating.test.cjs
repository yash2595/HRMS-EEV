const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const read = (f) => fs.readFileSync(path.join(__dirname, '..', 'src', f), 'utf8');

test('heating fix: publish coalesced, waiting heartbeat gentle, failure backoff long', () => {
  const main = read('main.cjs');
  assert.match(main, /WAITING_FOR_WORK_HEARTBEAT_MS = 15000/);
  assert.match(main, /MAX_HEARTBEAT_RETRY_MS = 300000/);
  assert.match(main, /visible \? 5000 : 30000/);
  // Sampler rebuild dedupe lives in SamplerController (D5): ensure()
  // no-ops when the interval is unchanged, restarts after stop().
  assert.match(read('sampler-controller.cjs'), /this\.intervalSeconds === intervalSeconds/);
  assert.match(main, /sampler\.ensure\(sampleIntervalSeconds\)/);
  assert.match(main, /lastTraySignature/);
  assert.doesNotMatch(main, /onSessionEnded: \(\) => requestQuit/);
});

test('heating fix: DB touches throttled, location watch gentle', () => {
  assert.match(read('paused-accounting.cjs'), /lastPersistTouchMs[\s\S]*60000/);
  assert.match(read('activity-engine.cjs'), /lastTouchPersistMs[\s\S]*15000/);
  assert.match(read('renderer.js'), /enableHighAccuracy: false, maximumAge: 60_000/);
});
