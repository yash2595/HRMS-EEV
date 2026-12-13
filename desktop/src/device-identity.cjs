const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');

const DEVICE_UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;

function loadOrCreateDeviceUuid(filePath, fsImpl = fs) {
  try {
    const value = fsImpl.readFileSync(filePath, 'utf8').trim();
    if (DEVICE_UUID.test(value)) return value.toLowerCase();
  } catch {}
  const value = crypto.randomUUID();
  fsImpl.mkdirSync(require('node:path').dirname(filePath), { recursive: true });
  fsImpl.writeFileSync(filePath, `${value}\n`, { mode: 0o600 });
  return value;
}

function saveDeviceUuid(filePath, value, fsImpl = fs) {
  if (typeof value !== 'string' || !DEVICE_UUID.test(value)) throw new Error('Invalid desktop device identity.');
  fsImpl.mkdirSync(path.dirname(filePath), { recursive: true });
  fsImpl.writeFileSync(filePath, `${value.toLowerCase()}\n`, { mode: 0o600 });
  return value.toLowerCase();
}

module.exports = { DEVICE_UUID, loadOrCreateDeviceUuid, saveDeviceUuid };
