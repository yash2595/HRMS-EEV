const assert = require('node:assert/strict');
const test = require('node:test');
const { createWindowsBuildConfiguration } = require('../src/release-config.cjs');

const validEnvironment = {
  EEV_API_BASE_URL: 'https://hrms.example.com',
  EEV_DESKTOP_UPDATE_URL: 'https://downloads.example.com/eev/desktop',
  EEV_DESKTOP_PUBLISHER_NAME: 'CN=Example Workforce Ltd',
  CSC_NAME: 'Example Workforce Ltd',
};

test('release configuration embeds only a trusted API origin and branded per-user NSIS setup', () => {
  const config = createWindowsBuildConfiguration(validEnvironment);
  assert.equal(config.productName, 'E2V Workforce');
  assert.equal(config.appId, 'com.eev.workforce.companion');
  assert.equal(config.artifactName, 'E2V-Workforce-Setup.${ext}');
  assert.equal(config.extraMetadata.eevApiBaseUrl, 'https://hrms.example.com');
  assert.equal(config.nsis.oneClick, false);
  assert.equal(config.nsis.perMachine, false);
  assert.equal(config.nsis.allowElevation, false);
  assert.equal(config.nsis.deleteAppDataOnUninstall, false);
  assert.equal(config.win.verifyUpdateCodeSignature, true);
  assert.equal(config.win.publisherName, validEnvironment.EEV_DESKTOP_PUBLISHER_NAME);
  assert.equal(config.publish[0].url, `${validEnvironment.EEV_DESKTOP_UPDATE_URL}/`);
});

test('production build defaults to the live hrms.e2vllp.com API and signed GitHub release feed', () => {
  const config = createWindowsBuildConfiguration({
    EEV_DESKTOP_PUBLISHER_NAME: validEnvironment.EEV_DESKTOP_PUBLISHER_NAME,
    CSC_NAME: validEnvironment.CSC_NAME,
  });
  assert.equal(config.extraMetadata.eevApiBaseUrl, 'https://hrms.e2vllp.com');
  assert.equal(config.publish[0].url, 'https://github.com/yash2595/HRMS-EEV/releases/latest/download/');
});

test('local review build is visibly unsigned, per-user and has no update channel', () => {
  const config = createWindowsBuildConfiguration({ EEV_DESKTOP_BUILD_MODE: 'review', EEV_API_BASE_URL: 'http://127.0.0.1:8001' });
  assert.equal(config.productName, 'E2V Workforce Local Review');
  assert.equal(config.appId, 'com.eev.workforce.companion.review');
  assert.equal(config.artifactName, 'E2V-Workforce-Setup-LOCAL-REVIEW-UNSIGNED.${ext}');
  assert.deepEqual(config.extraMetadata, { eevApiBaseUrl: 'http://127.0.0.1:8001', eevBuildMode: 'review' });
  assert.equal(config.nsis.oneClick, false);
  assert.equal(config.nsis.perMachine, false);
  assert.equal(config.nsis.allowElevation, false);
  assert.equal(config.nsis.deleteAppDataOnUninstall, false);
  assert.equal(config.win.verifyUpdateCodeSignature, undefined);
  assert.equal(config.publish, undefined);
});

test('cloud review build is unsigned, isolated and pinned to the live hrms.e2vllp.com API', () => {
  const config = createWindowsBuildConfiguration({ EEV_DESKTOP_BUILD_MODE: 'cloud-review' });
  assert.equal(config.productName, 'E2V Workforce Cloud Review');
  assert.equal(config.appId, 'com.eev.workforce.companion.cloudreview');
  assert.equal(config.artifactName, 'E2V-Workforce-Setup-CLOUD-REVIEW-UNSIGNED.${ext}');
  assert.deepEqual(config.extraMetadata, {
    eevApiBaseUrl: 'https://hrms.e2vllp.com',
    eevBuildMode: 'cloud-review',
  });
  assert.equal(config.win.verifyUpdateCodeSignature, undefined);
  assert.equal(config.publish, undefined);
  assert.throws(() => createWindowsBuildConfiguration({
    EEV_DESKTOP_BUILD_MODE: 'cloud-review',
    EEV_API_BASE_URL: 'https://staging.example.com',
  }), /pinned to https:\/\/hrms\.e2vllp\.com/);
});

test('release configuration fails closed for untrusted origins, missing signing certificate or update host', () => {
  for (const environment of [
    { ...validEnvironment, EEV_API_BASE_URL: 'http://hrms.example.com' },
    { ...validEnvironment, EEV_API_BASE_URL: 'https://user:password@hrms.example.com' },
    { ...validEnvironment, EEV_DESKTOP_UPDATE_URL: 'http://downloads.example.com' },
    { ...validEnvironment, CSC_NAME: '' },
    { ...validEnvironment, EEV_DESKTOP_PUBLISHER_NAME: '' },
  ]) assert.throws(() => createWindowsBuildConfiguration(environment));
});

test('review build still rejects remote HTTP, URL credentials and non-loopback hosts', () => {
  for (const url of ['http://hrms.example.com', 'http://localhost.evil.test', 'http://user:pass@localhost:8000', 'http://127.0.0.1:8000/api']) {
    assert.throws(() => createWindowsBuildConfiguration({ EEV_DESKTOP_BUILD_MODE: 'review', EEV_API_BASE_URL: url }));
  }
});
