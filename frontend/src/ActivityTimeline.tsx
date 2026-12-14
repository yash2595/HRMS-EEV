import { useMemo, useState, type CSSProperties } from 'react';
import { useQuery } from '@tanstack/react-query';
import { ApiError, api } from './api';
import { formatSecondsClock } from './format';

/**
 * Per-employee day activity timeline (spec-compliance worker 3):
 * Gantt-style segments (active / idle / break / non-system / lock /
 * offline / unknown) from GET /api/v1/attendance/me/activity-timeline
 * or /attendance/employees/{id}/activity-timeline. Legend totals are
 * the server activity-report buckets verbatim — segments never invent
 * their own totals.
 */

export type TimelineSegmentType = 'active' | 'idle' | 'break' | 'non_system' | 'lock' | 'offline' | 'unknown';

export type TimelineSegment = {
  type: TimelineSegmentType;
  started_at_utc: string;
  ended_at_utc: string;
  seconds: number;
};

export type ActivityTimelineData = {
  employeeId: number | null;
  fullName: string;
  workDate: string;
  workTimezone: string;
  hasAttendanceDay: boolean;
  segments: TimelineSegment[];
  totals: Record<string, number | null>;
  reconciliation: Record<string, number>;
};

export const TIMELINE_LEGEND: { type: TimelineSegmentType; label: string; color: string; totalKey: string }[] = [
  { type: 'active', label: 'Active', color: '#1f9d63', totalKey: 'active_seconds' },
  { type: 'idle', label: 'Idle', color: '#d98a1f', totalKey: 'idle_seconds' },
  { type: 'break', label: 'Break', color: '#2f80c4', totalKey: 'break_seconds' },
  { type: 'non_system', label: 'Non-system work', color: '#8b6fd1', totalKey: 'non_system_seconds' },
  { type: 'lock', label: 'System lock', color: '#64748b', totalKey: 'lock_seconds' },
  { type: 'offline', label: 'Offline (buffered)', color: '#0e7490', totalKey: 'offline_seconds' },
  { type: 'unknown', label: 'Unknown / unverified', color: '#c0392b', totalKey: 'unknown_seconds' },
];

const SEGMENT_TYPES = new Set<string>(TIMELINE_LEGEND.map((entry) => entry.type));

function asRecord(value: unknown): Record<string, unknown> {
  return value && typeof value === 'object' && !Array.isArray(value) ? (value as Record<string, unknown>) : {};
}

function asNumber(value: unknown): number | null {
  if (typeof value === 'number' && Number.isFinite(value)) return value;
  if (typeof value === 'string' && value.trim() !== '' && Number.isFinite(Number(value))) return Number(value);
  return null;
}

export function activityTimelineFromResponse(payload: unknown): ActivityTimelineData | null {
  const data = asRecord(asRecord(payload).data ?? payload);
  if (Object.keys(data).length === 0) return null;
  const segmentsRaw = Array.isArray(data.segments) ? data.segments : [];
  const totalsRaw = asRecord(data.totals);
  const reconciliationRaw = asRecord(data.reconciliation);
  const totals: Record<string, number | null> = {};
  for (const [key, value] of Object.entries(totalsRaw)) totals[key] = asNumber(value);
  const reconciliation: Record<string, number> = {};
  for (const [key, value] of Object.entries(reconciliationRaw)) reconciliation[key] = asNumber(value) ?? 0;
  return {
    employeeId: asNumber(data.employee_id),
    fullName: typeof data.full_name === 'string' ? data.full_name : '',
    workDate: typeof data.work_date === 'string' ? data.work_date : '',
    workTimezone: typeof data.work_timezone === 'string' ? data.work_timezone : 'Asia/Kolkata',
    hasAttendanceDay: data.has_attendance_day === true,
    segments: segmentsRaw.flatMap((entry) => {
      const record = asRecord(entry);
      const type = typeof record.type === 'string' ? record.type : '';
      const started = typeof record.started_at_utc === 'string' ? record.started_at_utc : '';
      const ended = typeof record.ended_at_utc === 'string' ? record.ended_at_utc : '';
      const seconds = asNumber(record.seconds);
      if (!SEGMENT_TYPES.has(type) || started === '' || ended === '' || seconds === null || seconds <= 0) return [];
      return [{ type: type as TimelineSegmentType, started_at_utc: started, ended_at_utc: ended, seconds }];
    }),
    totals,
    reconciliation,
  };
}

export function activityTimelineUrl(date: string, employeeId?: number | null): string {
  const base = typeof employeeId === 'number' && Number.isInteger(employeeId) && employeeId > 0
    ? `/api/v1/attendance/employees/${employeeId}/activity-timeline`
    : '/api/v1/attendance/me/activity-timeline';
  return `${base}?date=${encodeURIComponent(date)}`;
}

/** Left/width percentages for each segment inside the day's span. */
export function segmentLayout(segments: TimelineSegment[]): { segment: TimelineSegment; leftPct: number; widthPct: number }[] {
  if (segments.length === 0) return [];
  const startMs = Math.min(...segments.map((s) => Date.parse(s.started_at_utc)));
  const endMs = Math.max(...segments.map((s) => Date.parse(s.ended_at_utc)));
  const span = Math.max(1, endMs - startMs);
  return segments.map((segment) => ({
    segment,
    leftPct: ((Date.parse(segment.started_at_utc) - startMs) / span) * 100,
    widthPct: Math.max(0.4, ((Date.parse(segment.ended_at_utc) - Date.parse(segment.started_at_utc)) / span) * 100),
  }));
}

export function istToday(now = new Date()): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(now);
}

function timeLabel(iso: string, timezone: string): string {
  const parsed = new Date(iso);
  if (!Number.isFinite(parsed.getTime())) return iso;
  return new Intl.DateTimeFormat('en-IN', {
    hour: '2-digit', minute: '2-digit', hour12: true, timeZone: timezone,
  }).format(parsed);
}

export function ActivityTimelineView({ data }: { data: ActivityTimelineData }) {
  const layout = segmentLayout(data.segments);
  const colorFor = (type: TimelineSegmentType) =>
    TIMELINE_LEGEND.find((entry) => entry.type === type)?.color ?? '#64748b';
  const labelFor = (type: TimelineSegmentType) =>
    TIMELINE_LEGEND.find((entry) => entry.type === type)?.label ?? type;
  const hasDelta = Object.values(data.reconciliation).some((delta) => delta !== 0);

  if (!data.hasAttendanceDay || data.segments.length === 0) {
    return <p className="dashboard-empty">No attendance recorded on {data.workDate || 'this date'} — the timeline appears after clock-in.</p>;
  }

  return (
    <div className="activity-timeline">
      <div
        className="activity-timeline-track"
        role="img"
        aria-label={`Activity timeline for ${data.workDate}: ${TIMELINE_LEGEND
          .map((entry) => `${entry.label} ${formatSecondsClock(data.totals[entry.totalKey] ?? 0)}`)
          .join(', ')}`}
      >
        {layout.map(({ segment, leftPct, widthPct }, index) => (
          <span
            key={`${segment.started_at_utc}-${index}`}
            className="activity-timeline-segment"
            style={{
              left: `${leftPct}%`,
              width: `${widthPct}%`,
              background: colorFor(segment.type),
              '--anim-delay': `${Math.min(index * 40, 400)}ms`,
            } as CSSProperties}
            title={`${labelFor(segment.type)} · ${timeLabel(segment.started_at_utc, data.workTimezone)} – ${timeLabel(segment.ended_at_utc, data.workTimezone)} · ${formatSecondsClock(segment.seconds)}`}
          />
        ))}
      </div>
      <div className="activity-timeline-axis" aria-hidden="true">
        <span>{timeLabel(data.segments[0].started_at_utc, data.workTimezone)}</span>
        <span>{timeLabel(data.segments[data.segments.length - 1].ended_at_utc, data.workTimezone)}</span>
      </div>
      <ul className="activity-timeline-legend">
        {TIMELINE_LEGEND.map((entry) => (
          <li key={entry.type}>
            <i style={{ background: entry.color }} aria-hidden="true" />
            <span>{entry.label}</span>
            <b>{formatSecondsClock(data.totals[entry.totalKey] ?? 0)}</b>
          </li>
        ))}
        <li>
          <i style={{ background: 'transparent' }} aria-hidden="true" />
          <span>Productive</span>
          <b>{formatSecondsClock(data.totals.productive_seconds ?? 0)}</b>
        </li>
      </ul>
      {hasDelta && (
        <p className="status">
          Bucket totals include a retroactive-idle projection, manual idle adjustment or approved idle
          exclusion, so segment sums differ from bucket totals by the reconciled delta — totals above are
          the server buckets.
        </p>
      )}
    </div>
  );
}

export function ActivityTimelinePanel({ employeeId, title }: { employeeId?: number | null; title?: string }) {
  const [date, setDate] = useState(() => istToday());
  const query = useQuery({
    queryKey: ['activity-timeline', employeeId ?? 'me', date],
    queryFn: () => api<{ data?: unknown }>(activityTimelineUrl(date, employeeId)),
    staleTime: 30_000,
    retry: false,
  });
  const data = useMemo(() => activityTimelineFromResponse(query.data), [query.data]);

  return (
    <section className="c anim-card-in" aria-label="Activity timeline">
      <div className="hd">
        <h3>{title ?? 'Activity timeline'}</h3>
        <label>
          Date{' '}
          <input
            type="date"
            value={date}
            max={istToday()}
            onChange={(event) => {
              if (/^\d{4}-\d{2}-\d{2}$/.test(event.target.value)) setDate(event.target.value);
            }}
          />
        </label>
      </div>
      {query.isPending && <p role="status" className="dashboard-empty">Loading activity timeline…</p>}
      {query.isError && (
        <div role="alert" className="status error status-action-row">
          <span>
            {query.error instanceof ApiError && query.error.status === 404
              ? 'Activity timeline is not available for this employee.'
              : 'Activity timeline could not be loaded. Try again.'}
          </span>
          <button type="button" className="secondary-button" onClick={() => void query.refetch()}>Retry</button>
        </div>
      )}
      {!query.isPending && !query.isError && data && <ActivityTimelineView data={data} />}
    </section>
  );
}
