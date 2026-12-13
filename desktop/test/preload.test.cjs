const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

function loadPreload() {
  let exposedApi;
  const invocations = [];
  const electron = {
    contextBridge: {
      exposeInMainWorld(name, api) {
        assert.equal(name, 'workModeDesktop');
        exposedApi = api;
      },
    },
    ipcRenderer: {
      invoke: (...args) => {
        invocations.push(args);
        return Promise.resolve();
      },
      on() {},
      send() {},
      removeListener() {},
    },
  };
  const source = fs.readFileSync(path.join(__dirname, '../src/preload.js'), 'utf8');

  vm.runInNewContext(source, {
    require: (name) => {
      assert.equal(name, 'electron');
      return electron;
    },
  }, { filename: 'desktop/src/preload.js' });

  return { api: exposedApi, invocations };
}

test('preload exposes and routes every portal and office-location action used by the renderer', async () => {
  const { api, invocations } = loadPreload();
  const rendererSource = fs.readFileSync(path.join(__dirname, '../src/renderer.js'), 'utf8');
  const rendererMethods = [...rendererSource.matchAll(/window\.workModeDesktop\.([A-Za-z0-9_]+)/g)]
    .map((match) => match[1]);
  const missingMethods = [...new Set(rendererMethods)].filter((method) => typeof api[method] !== 'function');
  const locationSample = {
    latitude: 12.9,
    longitude: 77.6,
    accuracy_meters: 25,
    captured_at_utc: '2026-12-11T09:00:00.000Z',
  };

  assert.equal(typeof api.openPortal, 'function');
  assert.equal(typeof api.setLocationSharing, 'function');
  assert.equal(typeof api.submitLocationSample, 'function');
  assert.deepEqual(missingMethods, []);

  await api.openPortal();
  await api.setLocationSharing(true);
  await api.submitLocationSample(locationSample);

  assert.deepEqual(invocations, [
    ['desktop:open-portal'],
    ['desktop:set-location-sharing', true],
    ['desktop:submit-location-sample', locationSample],
  ]);
});
