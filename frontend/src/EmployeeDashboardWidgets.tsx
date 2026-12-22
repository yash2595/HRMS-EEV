import { useMemo, type CSSProperties } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { api } from './api';
import { formatEnumText } from './format';

/**
 * Employee dashboard widgets (spec-compliance worker 3):
 * - Own PIP/DAP/CAP/TAP records from GET /api/v1/performance/records
 *   (self view server-side: released, non-draft records only), with the
 *   acknowledge action for issued records. The KPI widget elsewhere on
 *   the dashboard stays as-is (pending Director approval banner).
 * - Upcoming meetings + calendar events from GET /api/v1/meetings and
 *   GET /api/v1/calendar (custom + holiday sources; meetings come from
 *   the meetings endpoint so nothing is double-listed).
 */

export type PerformanceRecordWidget = {
  id: number;
  planType: 'pip' | 'dap' | 'cap' | 'tap' | string;
  status: string;
  issuedOn: string | null;
  reviewOn: string | null;
  description: string;
  acknowledgedAtUtc: string | null;
};

export const PLAN_TYPE_LABELS: Record<string, string> = {
  pip: 'PIP · Performance Improvement Plan',
  dap: 'DAP · Development Action Plan',
  cap: 'CAP · Corrective Action Plan',
  tap: 'TAP · Training Action Plan',
};

function asRecord(value: unknown): Record<string, unknown> {
  return value && typeof value === 'object' && !Array.isArray(value) ? (value as Record<string, unknown>) : {};
}

function asString(value: unknown): string | null {
  return typeof value === 'string' && value.trim() !== '' ? value : null;
}

export function performanceRecordsFromResponse(payload: unknown): PerformanceRecordWidget[] {
  const data = asRecord(payload).data;
  if (!Array.isArray(data)) return [];
  return data.flatMap((entry) => {
    const record = asRecord(entry);
    const id = typeof record.id === 'number' ? record.id : Number(record.id);
    const planType = asString(record.plan_type)?.toLowerCase();
    if (!Number.isInteger(id) || id <= 0 || !planType) return [];
    return [{
      id,
      planType,
      status: asString(record.status) ?? 'issued',
      issuedOn: asString(record.issued_on),
      reviewOn: asString(record.review_on),
      description: asString(record.description) ?? '',
      acknowledgedAtUtc: asString(record.acknowledged_at_utc),
    }];
  });
}

export function isOpenPerformanceRecord(record: PerformanceRecordWidget): boolean {
  return !['closed', 'cancelled'].includes(record.status);
}

export type UpcomingItem = {
  key: string;
  kind: 'meeting' | 'event' | 'holiday';
  title: string;
  startsAtUtc: string;
  endsAtUtc: string | null;
  detail: string | null;
};

function parseInstant(value: unknown): string | null {
  const raw = asString(value);
  if (!raw) return null;
  const iso = raw.includes('T') ? raw : `${raw.replace(' ', 'T')}Z`;
  return Number.isFinite(Date.parse(iso)) ? iso : null;
}

export function upcomingMeetingsFromResponse(payload: unknown, now = new Date()): UpcomingItem[] {
  const data = asRecord(payload).data;
  if (!Array.isArray(data)) return [];
  return data.flatMap((entry) => {
    const record = asRecord(entry);
    const startsAtUtc = parseInstant(record.start_at_utc ?? record.starts_at_utc);
    const endsAtUtc = parseInstant(record.end_at_utc ?? record.ends_at_utc);
    const title = asString(record.subject ?? record.title);
    if (!startsAtUtc || !title) return [];
    if (record.status === 'cancelled') return [];
    if (Date.parse(endsAtUtc ?? startsAtUtc) <= now.getTime()) return [];
    return [{
      key: `meeting-${record.id ?? startsAtUtc}`,
      kind: 'meeting' as const,
      title,
      startsAtUtc,
      endsAtUtc,
      detail: asString(record.location) ?? asString(record.meeting_type),
    }];
  });
}

export function upcomingEventsFromResponse(payload: unknown, now = new Date()): UpcomingItem[] {
  const data = asRecord(payload).data;
  if (!Array.isArray(data)) return [];
  return data.flatMap((entry) => {
    const record = asRecord(entry);
    const source = asString(record.source);
    if (source !== 'custom' && source !== 'holiday') return [];
    const startsAtUtc = parseInstant(record.starts_at_utc);
    const endsAtUtc = parseInstant(record.ends_at_utc);
    const title = asString(record.title);
    if (!startsAtUtc || !title) return [];
    if (Date.parse(endsAtUtc ?? startsAtUtc) <= now.getTime()) return [];
    return [{
      key: `event-${record.id ?? startsAtUtc}`,
      kind: source === 'holiday' ? 'holiday' as const : 'event' as const,
      title,
      startsAtUtc,
      endsAtUtc,
      detail: source === 'holiday' ? 'Company holiday' : 'Calendar event',
    }];
  });
}

export function mergeUpcoming(meetings: UpcomingItem[], events: UpcomingItem[], limit = 5): UpcomingItem[] {
  return [...meetings, ...events]
    .sort((a, b) => Date.parse(a.startsAtUtc) - Date.parse(b.startsAtUtc))
    .slice(0, limit);
}

export function istDateOffset(offsetDays: number, now = new Date()): string {
  const shifted = new Date(now.getTime() + offsetDays * 86_400_000);
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(shifted);
}

export function meetingsWidgetUrl(now = new Date()): string {
  return `/api/v1/meetings?from=${istDateOffset(-1, now)}&to=${istDateOffset(14, now)}&timezone=Asia%2FKolkata&per_page=30`;
}

export function calendarWidgetUrl(now = new Date()): string {
  const sources = ['custom', 'holiday'].map((source) => `sources[]=${source}`).join('&');
  return `/api/v1/calendar?from=${istDateOffset(0, now)}&to=${istDateOffset(14, now)}&timezone=Asia%2FKolkata&visibility=personal&${sources}`;
}

function whenLabel(iso: string): string {
  const parsed = new Date(iso);
  if (!Number.isFinite(parsed.getTime())) return iso;
  return new Intl.DateTimeFormat('en-IN', {
    weekday: 'short', day: 'numeric', month: 'short',
    hour: '2-digit', minute: '2-digit', hour12: true, timeZone: 'Asia/Kolkata',
  }).format(parsed);
}

export function PerformanceRecordsWidget({ enabled = true }: { enabled?: boolean } = {}) {
  const queryClient = useQueryClient();
  const query = useQuery({
    queryKey: ['employee-dashboard-performance-records'],
    enabled,
    queryFn: () => api<{ data?: unknown[] }>('/api/v1/performance/records?per_page=5'),
    staleTime: 120_000,
    retry: false,
  });
  const acknowledge = useMutation({
    mutationFn: (recordId: number) => api(`/api/v1/performance/records/${recordId}/acknowledge`, { method: 'POST' }),
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: ['employee-dashboard-performance-records'] }),
  });
  const records = useMemo(() => performanceRecordsFromResponse(query.data), [query.data]);
  const open = records.filter(isOpenPerformanceRecord);

  return (
    <section className="c anim-card-in dashboard-widget-card" aria-label="My performance records">
      <div className="hd">
        <h3>My PIP / DAP / CAP / TAP records</h3>
        {open.length > 0 && <small>{open.length} open</small>}
      </div>
      {query.isPending && <p role="status" className="dashboard-empty">Loading your performance records…</p>}
      {query.isError && (
        <div role="alert" className="status error status-action-row">
          <span>Performance records could not be loaded.</span>
          <button type="button" className="secondary-button" onClick={() => void query.refetch()}>Retry</button>
        </div>
      )}
      {!query.isPending && !query.isError && records.length === 0 && (
        <p className="dashboard-empty">No PIP, DAP, CAP or TAP record has been issued to you.</p>
      )}
      {records.slice(0, 5).map((record) => (
        <div className="li" key={record.id} style={{ '--c': '#8b6fd1' } as CSSProperties}>
          <span className="dot"><i /></span>
          <span>
            <b>{PLAN_TYPE_LABELS[record.planType] ?? formatEnumText(record.planType)} · {formatEnumText(record.status)}</b>
            <small>
              {record.issuedOn ? `Issued ${record.issuedOn}` : ''}
              {record.reviewOn ? ` · Review ${record.reviewOn}` : ''}
              {record.description ? ` · ${record.description.slice(0, 90)}` : ''}
            </small>
          </span>
          {record.status === 'issued' && (
            <button
              type="button"
              className="secondary-button"
              disabled={acknowledge.isPending}
              onClick={() => acknowledge.mutate(record.id)}
            >
              Acknowledge
            </button>
          )}
        </div>
      ))}
      {acknowledge.isError && <p role="alert" className="status error">Acknowledgement failed. Try again.</p>}
    </section>
  );
}

export function UpcomingMeetingsWidget({ enabled = true }: { enabled?: boolean } = {}) {
  const meetingsQuery = useQuery({
    queryKey: ['employee-dashboard-meetings', istDateOffset(0)],
    enabled,
    queryFn: () => api<{ data?: unknown[] }>(meetingsWidgetUrl()),
    staleTime: 120_000,
    retry: false,
  });
  const calendarQuery = useQuery({
    queryKey: ['employee-dashboard-calendar-events', istDateOffset(0)],
    enabled,
    queryFn: () => api<{ data?: unknown[] }>(calendarWidgetUrl()),
    staleTime: 120_000,
    retry: false,
  });
  const items = useMemo(
    () => mergeUpcoming(
      upcomingMeetingsFromResponse(meetingsQuery.data),
      upcomingEventsFromResponse(calendarQuery.data),
    ),
    [meetingsQuery.data, calendarQuery.data],
  );
  const loading = meetingsQuery.isPending || calendarQuery.isPending;
  // A partial failure is still a failure: if only meetings (or only
  // calendar events) failed, the merged list is incomplete, so showing
  // "No meetings or events" — or silently listing just one source —
  // would be false. Surface the error with a retry for the failed source.
  const failed = meetingsQuery.isError || calendarQuery.isError;
  const bothLoaded = !loading && !failed;

  return (
    <section className="c anim-card-in dashboard-widget-card" aria-label="Upcoming meetings and events">
      <div className="hd">
        <h3>Upcoming meetings &amp; events</h3>
        <Link className="vd-link" to="/meetings">Meetings →</Link>
      </div>
      {loading && items.length === 0 && <p role="status" className="dashboard-empty">Loading upcoming meetings and events…</p>}
      {failed && (
        <div role="alert" className="status error status-action-row">
          <span>
            {meetingsQuery.isError && calendarQuery.isError
              ? 'Upcoming meetings and events could not be loaded.'
              : meetingsQuery.isError
                ? 'Upcoming meetings could not be loaded — this list may be incomplete.'
                : 'Upcoming calendar events could not be loaded — this list may be incomplete.'}
          </span>
          <button
            type="button"
            className="secondary-button"
            onClick={() => {
              if (meetingsQuery.isError) void meetingsQuery.refetch();
              if (calendarQuery.isError) void calendarQuery.refetch();
            }}
          >
            Retry
          </button>
        </div>
      )}
      {bothLoaded && items.length === 0 && (
        <p className="dashboard-empty">No meetings or events in the next 14 days.</p>
      )}
      {items.map((item) => (
        <div
          className="li"
          key={item.key}
          style={{ '--c': item.kind === 'meeting' ? '#2f80c4' : item.kind === 'holiday' ? '#1f9d63' : '#d98a1f' } as CSSProperties}
        >
          <span className="dot"><i /></span>
          <span>
            <b>{item.title}</b>
            <small>{whenLabel(item.startsAtUtc)}{item.detail ? ` · ${formatEnumText(item.detail)}` : ''}</small>
          </span>
          <span className="chp">{item.kind === 'meeting' ? 'Meeting' : item.kind === 'holiday' ? 'Holiday' : 'Event'}</span>
        </div>
      ))}
    </section>
  );
}
