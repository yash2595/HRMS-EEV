function updateInstallBlockReason({ isPackaged, downloaded, tracking, sessionBound }) {
  if (!isPackaged) return 'Updates are available only in the installed desktop application.';
  if (!downloaded) return 'No verified update is ready to install.';
  if (tracking) return 'Finish or pause the active work session before installing an update.';
  if (sessionBound) return 'Sign out of the active browser work session before installing an update.';
  return null;
}

module.exports = { updateInstallBlockReason };
