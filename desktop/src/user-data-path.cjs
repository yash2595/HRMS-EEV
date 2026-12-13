const path = require('node:path');
const fs = require('node:fs');

const PROFILE_DIRECTORIES = Object.freeze({
  production: 'EEV Workforce',
  review: 'EEV Workforce Local Review',
  'cloud-review': 'EEV Workforce Cloud Review',
});

function configureUserDataPath(app, buildMode, { fsImpl = fs } = {}) {
  if (app?.isPackaged !== true) return null;
  const profileDirectory = PROFILE_DIRECTORIES[buildMode];
  if (!profileDirectory) throw new Error('Packaged desktop build mode is missing or invalid.');

  const userDataPath = path.join(app.getPath('appData'), profileDirectory);
  fsImpl.mkdirSync(userDataPath, { recursive: true });
  app.setPath('userData', userDataPath);
  return userDataPath;
}

module.exports = { configureUserDataPath };
