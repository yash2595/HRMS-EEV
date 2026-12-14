// Workday Timer target = common shift duration, which equals the
// Admin-configured office hours. It must never derive from
// eligible_work_seconds: that is task-time accounting evidence that grows
// through the day (it read 12:13:37 at 15:11 IST on 2026-12-14 while the
// 09:00-18:00 shift target is 09:00:00).

export const DEFAULT_SHIFT_TARGET_SECONDS = 9 * 60 * 60;

function parseClockSeconds(value: string | undefined): number | null {
  if (!value) return null;
  const match = /^(\d{1,2}):(\d{2})(?::(\d{2}))?$/.exec(value.trim());
  if (!match) return null;
  const hours = Number(match[1]);
  const minutes = Number(match[2]);
  const seconds = Number(match[3] ?? 0);
  if (hours > 23 || minutes > 59 || seconds > 59) return null;
  return hours * 3600 + minutes * 60 + seconds;
}

export function shiftTargetSeconds(
  officeHours: { start?: string; end?: string } | null | undefined,
): number {
  const start = parseClockSeconds(officeHours?.start);
  const end = parseClockSeconds(officeHours?.end);
  if (start === null || end === null) return DEFAULT_SHIFT_TARGET_SECONDS;
  const duration = end > start ? end - start : end + 24 * 3600 - start;
  if (duration <= 0 || duration >= 24 * 3600) return DEFAULT_SHIFT_TARGET_SECONDS;
  return duration;
}
