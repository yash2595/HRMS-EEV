// Attendance-days response parser, alag chhoti file me hai taaki Employee
// dashboard ko sirf is function ke liye poora EmployeeWorkspacePages
// chunk (127KB / 32KB gzip) download na karna pade
// (2026-12-21 all-portal loading audit).

function records(value: unknown): unknown[] {
  if (Array.isArray(value)) return value;
  if (value && typeof value === 'object') {
    const r = value as Record<string, unknown>;
    if (r.data && typeof r.data === 'object' && !Array.isArray(r.data)) {
      const paginator = r.data as Record<string, unknown>;
      if (Array.isArray(paginator.data)) return paginator.data;
      if (Array.isArray(paginator.items)) return paginator.items;
    }
    if (Array.isArray(r.data)) return r.data;
    if (Array.isArray(r.items)) return r.items;
  }
  return value === undefined ? [] : [value];
}

export type AttendanceDayOption = {
  id: number; work_date: string; status: string;
  sessions: Array<{ id: number; check_in_at_utc: string | null; check_out_at_utc: string | null; breaks: Array<{ id: number; started_at_utc: string | null; ended_at_utc: string | null }> }>;
};

export function attendanceDaysFromResponse(value: unknown): AttendanceDayOption[] {
  return records(value).flatMap((entry) => {
    if (!entry || typeof entry !== 'object') return [];
    const row = entry as Record<string, unknown>;
    const id = Number(row.id);
    if (!Number.isSafeInteger(id) || id < 1 || typeof row.work_date !== 'string') return [];
    const sessions = Array.isArray(row.sessions) ? row.sessions.flatMap((raw) => {
      if (!raw || typeof raw !== 'object') return [];
      const session = raw as Record<string, unknown>;
      const sessionId = Number(session.id);
      if (!Number.isSafeInteger(sessionId) || sessionId < 1) return [];
      const breaks = Array.isArray(session.breaks) ? session.breaks.flatMap((rawBreak) => {
        if (!rawBreak || typeof rawBreak !== 'object') return [];
        const item = rawBreak as Record<string, unknown>;
        const breakId = Number(item.id);
        return Number.isSafeInteger(breakId) && breakId > 0
          ? [{
            id: breakId,
            started_at_utc: typeof item.started_at_utc === 'string' ? item.started_at_utc : null,
            ended_at_utc: typeof item.ended_at_utc === 'string' ? item.ended_at_utc : null,
          }]
          : [];
      }) : [];
      return [{
        id: sessionId,
        check_in_at_utc: typeof session.check_in_at_utc === 'string' ? session.check_in_at_utc : null,
        check_out_at_utc: typeof session.check_out_at_utc === 'string' ? session.check_out_at_utc : null,
        breaks,
      }];
    }) : [];
    return [{ id, work_date: row.work_date, status: String(row.status ?? ''), sessions }];
  });
}
