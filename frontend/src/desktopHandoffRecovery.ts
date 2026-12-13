export const LAST_DESKTOP_DEVICE_ID_KEY = 'eev.desktop.companion.last_device_id.v1';

export function preferredLiveDesktopDeviceId(
  devices: readonly { id: number; last_heartbeat_at_utc?: string | null }[],
  rememberedId?: number,
  heartbeatMaxAgeSeconds = 90,
  nowMs = Date.now(),
): number | undefined {
  const fresh = devices.filter((device) => {
    const at = Date.parse(device.last_heartbeat_at_utc ?? '');
    return Number.isFinite(at) && at <= nowMs + 30_000
      && nowMs - at <= heartbeatMaxAgeSeconds * 1000;
  });
  if (fresh.length === 1) return fresh[0].id;
  if (rememberedId && devices.some((device) => device.id === rememberedId)) return rememberedId;
  return devices.length === 1 ? devices[0].id : undefined;
}

export function clearRememberedDesktopDeviceId(
  storage: Pick<Storage, 'getItem' | 'removeItem'>,
  staleDeviceId?: number,
): boolean {
  if (typeof staleDeviceId !== 'number' || !Number.isInteger(staleDeviceId) || staleDeviceId <= 0) return false;

  try {
    const remembered = Number(storage.getItem(LAST_DESKTOP_DEVICE_ID_KEY));
    if (remembered !== staleDeviceId) return false;
    storage.removeItem(LAST_DESKTOP_DEVICE_ID_KEY);
    return true;
  } catch {
    return false;
  }
}
