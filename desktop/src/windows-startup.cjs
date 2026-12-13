const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

function enableWindowsSignInStartup(app, {
  platform = process.platform,
  isPackaged = app?.isPackaged === true,
  executablePath = process.execPath,
} = {}) {
  if (platform !== 'win32' || !isPackaged || typeof app?.setLoginItemSettings !== 'function') return false;

  app.setLoginItemSettings({ openAtLogin: true, path: executablePath });
  return true;
}

function enableSignInStartup(app, {
  platform = process.platform,
  isPackaged = app?.isPackaged === true,
  executablePath = process.execPath,
  env = process.env,
  homeDir = os.homedir(),
} = {}) {
  if (!isPackaged) return false;
  if (platform === 'win32') return enableWindowsSignInStartup(app, { platform, isPackaged, executablePath });
  if (platform === 'darwin') {
    if (typeof app?.setLoginItemSettings !== 'function') return false;
    app.setLoginItemSettings({ openAtLogin: true });
    return true;
  }
  if (platform === 'linux') {
    try {
      const configRoot = env.XDG_CONFIG_HOME && path.isAbsolute(env.XDG_CONFIG_HOME)
        ? env.XDG_CONFIG_HOME
        : path.join(homeDir, '.config');
      const autostartDir = path.join(configRoot, 'autostart');
      fs.mkdirSync(autostartDir, { recursive: true });
      const desktopEntry = [
        '[Desktop Entry]',
        'Type=Application',
        'Name=EEV Workforce',
        `Exec="${executablePath}"`,
        'Terminal=false',
        'X-GNOME-Autostart-enabled=true',
      ].join('\n');
      fs.writeFileSync(path.join(autostartDir, 'eev-workforce.desktop'), `${desktopEntry}\n`, { mode: 0o644 });
      return true;
    } catch {
      return false;
    }
  }
  return false;
}

module.exports = { enableSignInStartup, enableWindowsSignInStartup };
