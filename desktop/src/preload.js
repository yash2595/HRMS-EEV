const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('workModeDesktop', Object.freeze({
  getStatus: () => ipcRenderer.invoke('desktop:get-status'),
  checkForUpdates: () => ipcRenderer.invoke('desktop:update-check'),
  downloadUpdate: () => ipcRenderer.invoke('desktop:update-download'),
  installUpdate: () => ipcRenderer.invoke('desktop:update-install'),
  applyLink: (link) => ipcRenderer.invoke('desktop:apply-link', link),
  openPortal: () => ipcRenderer.invoke('desktop:open-portal'),
  syncNow: () => ipcRenderer.invoke('desktop:sync-now'),
  revoke: () => ipcRenderer.invoke('desktop:revoke'),
  setPaused: (paused) => ipcRenderer.invoke('desktop:set-paused', paused),
  setLocationSharing: (enabled) => ipcRenderer.invoke('desktop:set-location-sharing', enabled),
  submitLocationSample: (sample) => ipcRenderer.invoke('desktop:submit-location-sample', sample),
  setSettings: (settings) => ipcRenderer.invoke('desktop:set-settings', settings),
  subscribe: (callback) => {
    if (typeof callback !== 'function') return () => {};
    const listener = (_event, status) => callback(status);
    ipcRenderer.on('desktop:status', listener);
    ipcRenderer.send('desktop:subscribe');
    return () => ipcRenderer.removeListener('desktop:status', listener);
  },
}));
