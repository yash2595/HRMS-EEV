const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const { connectionPresentation } = require('../src/companion-display.cjs');
const { DEFAULT_BUSINESS_TIME_ZONE, businessDayBounds } = require('../src/business-day.cjs');
const { createWindowsBuildConfiguration } = require('../src/release-config.cjs');

const read = (name) => fs.readFileSync(path.join(__dirname, '..', 'src', name), 'utf8');

test('unpaired presentation shows the exact reason, not a generic prompt', () => {
  const view = connectionPresentation({
    paired: false,
    unpairedReason: 'The saved pairing credential could not be decrypted with this Windows user account.',
  });
  assert.equal(view.heading, 'Not paired');
  assert.match(view.detail, /could not be decrypted with this Windows user/);
  const generic = connectionPresentation({ paired: false });
  assert.match(generic.detail, /Open portal to pair/);
});

test('snapshot carries build mode, profile folder name and unpaired reason; UI shows portal button when unpaired', () => {
  const main = read('main.cjs');
  assert.match(main, /buildMode,/);
  assert.match(main, /profileDirectory: profileDirectoryName/);
  assert.match(main, /profileDirectoryName = path\.basename\(userData\)/);
  assert.match(main, /unpairedReason: credentials\?\.accessToken \? null : unpairedReason/);
  assert.match(main, /preReadyProfileMigration = migrateSiblingProfile\(\{ userDataPath: configuredUserDataPath \}\)/);
  assert.match(main, /importSiblingForRelaunch\(\{ userDataPath: userData \}\)/);
  assert.match(main, /recovering automatically/);
  const renderer = read('renderer.js');
  assert.match(renderer, /openPortalPair\.hidden = Boolean\(status\.paired\) \|\| !status\.portalUrl/);
  assert.match(renderer, /Build: \$\{status\.buildMode\}/);
  assert.match(renderer, /Profile: \$\{status\.profileDirectory\}/);
  const html = read('index.html');
  assert.match(html, /id="open-portal-pair"[^>]*>Open portal to pair</);
  assert.match(html, /id="build-profile"/);
  assert.match(html, /id="unpaired-reason"/);
});

test('revoked authorization never quits the app; window stays open Not paired', () => {
  const main = read('main.cjs');
  assert.equal(main.includes("requestQuit('desktop_authorization_revoked'"), false);
  assert.match(main, /function handleAuthorizationRevoked\(\) \{/);
  assert.match(main, /function handleAuthorizationRevoked\(\) \{[\s\S]*?lastRevokedWindowAtMs[\s\S]*?showWindow\(\);[\s\S]*?publish\(\{ force: true \}\);/);
  assert.ok((main.match(/handleAuthorizationRevoked\(\)/g) ?? []).length >= 5);
  assert.match(main, /click “Open portal to pair”/);
});

test('first-run business timezone defaults to Asia/Kolkata, not the system zone', () => {
  assert.equal(DEFAULT_BUSINESS_TIME_ZONE, 'Asia/Kolkata');
  assert.deepEqual(businessDayBounds(new Date('2026-12-10T00:30:00.000Z')), {
    startUtc: '2026-12-09T18:30:00.000Z',
    endUtc: '2026-12-10T18:30:00.000Z',
  });
  const main = read('main.cjs');
  assert.match(main, /let businessTimeZone = DEFAULT_BUSINESS_TIME_ZONE;/);
  assert.equal(main.includes('resolvedOptions().timeZone'), false);
  assert.match(main, /businessTimeZoneConfirmed === true/);
});

test('every build mode keeps app data on uninstall', () => {
  const production = createWindowsBuildConfiguration({
    EEV_DESKTOP_PUBLISHER_NAME: 'CN=Example Workforce Ltd',
    CSC_NAME: 'Example Workforce Ltd',
  });
  const review = createWindowsBuildConfiguration({ EEV_DESKTOP_BUILD_MODE: 'review', EEV_API_BASE_URL: 'http://127.0.0.1:8001' });
  const cloud = createWindowsBuildConfiguration({ EEV_DESKTOP_BUILD_MODE: 'cloud-review' });
  for (const config of [production, review, cloud]) {
    assert.equal(config.nsis.deleteAppDataOnUninstall, false);
  }
  assert.equal(cloud.extraMetadata.eevApiBaseUrl, 'https://hrms.e2vllp.com');
});
