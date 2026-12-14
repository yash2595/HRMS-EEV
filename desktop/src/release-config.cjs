const path = require('node:path');

const packageJson = require('../package.json');
const PRODUCTION_API_ORIGIN = 'https://hrms-eev.onrender.com';
const DEFAULT_DESKTOP_UPDATE_URL = 'https://github.com/yash2595/HRMS-EEV/releases/latest/download';

function httpsUrl(value, label, originOnly = false) {
  if (typeof value !== 'string' || value.trim() === '') throw new Error(`${label} is required for a Windows release build.`);
  let parsed;
  try { parsed = new URL(value); } catch { throw new Error(`${label} must be an HTTPS origin.`); }
  if (parsed.protocol !== 'https:' || !parsed.hostname || parsed.username || parsed.password
    || parsed.search || parsed.hash || (originOnly && !['', '/'].includes(parsed.pathname))) {
    throw new Error(`${label} must be an HTTPS ${originOnly ? 'origin without credentials, paths, queries or fragments' : 'URL without credentials, queries or fragments'}.`);
  }
  const pathSuffix = originOnly || parsed.pathname === '/' ? '' : `/${parsed.pathname.replace(/^\/+|\/+$/g, '')}`;
  return `${parsed.origin}${pathSuffix}${originOnly || pathSuffix === '' ? '' : '/'}`;
}

function createWindowsBuildConfiguration(env = process.env) {
  const mode = env.EEV_DESKTOP_BUILD_MODE || 'production';
  if (!['production', 'review', 'cloud-review'].includes(mode)) throw new Error('EEV_DESKTOP_BUILD_MODE must be production, review or cloud-review.');
  const configuredApiOrigin = env.EEV_API_BASE_URL || (mode === 'review' ? undefined : PRODUCTION_API_ORIGIN);
  const apiOrigin = trustedApiOrigin(configuredApiOrigin, mode === 'review');
  if (mode === 'cloud-review' && apiOrigin !== PRODUCTION_API_ORIGIN) {
    throw new Error(`Cloud review builds are pinned to ${PRODUCTION_API_ORIGIN}.`);
  }
  const productName = mode === 'review' ? 'EEV Workforce Local Review'
    : mode === 'cloud-review' ? 'EEV Workforce Cloud Review' : 'EEV Workforce';
  const appId = mode === 'review' ? 'com.eev.workforce.companion.review'
    : mode === 'cloud-review' ? 'com.eev.workforce.companion.cloudreview' : 'com.eev.workforce.companion';
  const artifactName = mode === 'review' ? 'EEV-Workforce-Setup-LOCAL-REVIEW-UNSIGNED.${ext}'
    : mode === 'cloud-review' ? 'EEV-Workforce-Setup-CLOUD-REVIEW-UNSIGNED.${ext}'
      : 'EEV-Workforce-Setup.${ext}';
  const base = {
    ...packageJson.build,
    appId,
    productName,
    artifactName,
    extraMetadata: { eevApiBaseUrl: apiOrigin, eevBuildMode: mode },
    directories: { output: path.join(__dirname, '..', 'dist') },
    win: { ...packageJson.build.win, target: [{ target: 'nsis', arch: ['x64'] }] },
    nsis: {
      ...packageJson.build.nsis,
      oneClick: false,
      perMachine: false,
      allowElevation: false,
      createDesktopShortcut: true,
      createStartMenuShortcut: true,
      // Uninstalling must never delete the pairing credential, device
      // identity or local activity history in the profile folder.
      deleteAppDataOnUninstall: false,
    },
  };

  if (mode !== 'production') return base;

  const updateUrl = httpsUrl(env.EEV_DESKTOP_UPDATE_URL || DEFAULT_DESKTOP_UPDATE_URL, 'EEV_DESKTOP_UPDATE_URL');
  const publisherName = typeof env.EEV_DESKTOP_PUBLISHER_NAME === 'string' ? env.EEV_DESKTOP_PUBLISHER_NAME.trim() : '';
  if (!publisherName || publisherName.length > 256) throw new Error('EEV_DESKTOP_PUBLISHER_NAME must match the Windows code-signing certificate subject.');
  if (!(env.CSC_LINK || env.CSC_NAME)) throw new Error('A trusted Windows signing certificate is required; unsigned release installers are blocked.');

  return {
    ...base,
    productName: 'EEV Workforce',
    win: { ...base.win, publisherName, verifyUpdateCodeSignature: true },
    publish: [{ provider: 'generic', url: updateUrl, channel: 'latest' }],
  };
}

function trustedApiOrigin(value, allowLoopbackHttp) {
  if (allowLoopbackHttp && typeof value === 'string') {
    let parsed;
    try { parsed = new URL(value); } catch { parsed = null; }
    const loopback = parsed && ['localhost', '127.0.0.1', '[::1]'].includes(parsed.hostname);
    if (loopback && parsed.protocol === 'http:' && !parsed.username && !parsed.password
      && !parsed.search && !parsed.hash && ['', '/'].includes(parsed.pathname)) return parsed.origin;
  }
  return httpsUrl(value, 'EEV_API_BASE_URL', true);
}

function validateWindowsBuild(env = process.env) {
  createWindowsBuildConfiguration(env);
  return true;
}

if (require.main === module && process.argv.includes('--check')) {
  try {
    validateWindowsBuild();
    process.stdout.write('Release configuration verified.\n');
  } catch (error) {
    process.stderr.write(`${error.message}\n`);
    process.exitCode = 1;
  }
}

module.exports = { createWindowsBuildConfiguration, validateWindowsBuild };
