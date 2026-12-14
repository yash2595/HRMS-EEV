import { useEffect, useMemo, useState, type CSSProperties } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { ApiError, api } from './api';
import { captureLoginLocation, formatLocationCaptureError } from './auth';
import { attendanceDaysFromResponse } from './EmployeeWorkspacePages';
import {
  ClockOutWorkSummaryForm,
  composeOvertimeReport,
  isOvertimeSessionFor,
  type LogoutWorkSummaryEntry,
} from './ClockOutWorkSummary';
import { useLiveUpdates } from './liveUpdates';
import { presenceRowForReadiness, useDesktopReadiness, type DesktopReadiness } from './desktopReadiness';
import { shiftTargetSeconds } from './workdayTimer';
import {
  DonutChart,
  PortalIcon,
  WeeklyHoursBars,
} from './charts';
import {
  formatEnumText,
  formatMinutesCompact,
  formatSecondsClock,
  formatTimestamp,
  isSectionAvailable,
} from './format';

type SectionPayload = {
  availability?: string;
  status?: string;
  reason?: string;
  data?: unknown;
  endpoint?: string | null;
};

type DashboardData = { data?: { sections?: Record<string, SectionPayload> } };
type ProjectDashboardPayload = {
  data?: {
    projects?: { project_id?: number; name?: string; project_code?: string }[];
    pending_tasks?: { id?: number; project_id?: number; title?: string; priority?: string; effective_status?: string; due_on?: string | null }[];
  };
};
type MeetingsPayload = { data?: { title?: string; starts_at_utc?: string; ends_at_utc?: string; status?: string }[] };
type NotificationsPayload = { data?: { id?: string | number; title?: string; message?: string; body?: string; data?: Record<string, unknown>; created_at?: string; read_at?: string | null }[] };
type TaskTimerPayload = { data?: { id?: number; project_id?: number; project_task_id?: number; started_at_utc?: string; ended_at_utc?: string | null } | null };
type DailyActivityPayload = { data?: Record<string, unknown> };

const istDate = (offsetDays = 0) => {
  const d = new Date();
  d.setDate(d.getDate() + offsetDays);
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(d);
};

function formatTimeShort(iso: string | null | undefined): string {
  if (!iso) return '--:--';
  const parsed = new Date(iso.includes('T') ? iso : `${iso.replace(' ', 'T')}Z`);
  if (!Number.isFinite(parsed.getTime())) return '--:--';
  return new Intl.DateTimeFormat('en-IN', {
    hour: '2-digit',
    minute: '2-digit',
    hour12: true,
    timeZone: 'Asia/Kolkata',
  }).format(parsed);
}

function utcMilliseconds(value: string | null | undefined): number {
  const raw = typeof value === 'string' ? value.trim() : '';
  if (!raw) return Number.NaN;
  return Date.parse(raw.includes('T') ? raw : `${raw.replace(' ', 'T')}Z`);
}

function asRecord(value: unknown): Record<string, unknown> {
  return value && typeof value === 'object' && !Array.isArray(value) ? (value as Record<string, unknown>) : {};
}

function asNumber(value: unknown): number | null {
  if (typeof value === 'number' && Number.isFinite(value)) return value;
  if (typeof value === 'string' && value.trim() !== '' && Number.isFinite(Number(value))) return Number(value);
  return null;
}

function asString(value: unknown): string | null {
  return typeof value === 'string' && value.trim() !== '' ? value : null;
}

/** Human-readable clock-in block reason per server error_code (from /api/v1/desktop/status and the 409 response). */
function desktopClockInBlockHelp(code: string | null | undefined, readiness?: DesktopReadiness): { title: string; next: string } | null {
  // Client-side readiness failures first: they are the exact reason the
  // shared resolver blocked clock-in even when the server boolean said
  // connected (mismatch / stale heartbeat / stale cached status).
  switch (readiness?.reason) {
    case 'another_device':
      return { title: 'Another device is connected', next: 'This computer is not paired. Use “Pair this device” in the desktop banner to pair this computer, then clock in here.' };
    case 'device_mismatch':
      return { title: 'A different desktop is connected', next: 'The connected EEV desktop is not the one bound to this browser. Use “Connect EEV Desktop” in the desktop banner to link this device, then clock in.' };
    case 'heartbeat_stale':
      return { title: 'Desktop heartbeat is stale', next: 'Keep EEV Workforce Desktop open and wait a few seconds for a fresh heartbeat, then clock in.' };
    case 'stale_data':
      return { title: 'Desktop status is stale', next: 'The last desktop status check is too old to trust. Wait for it to refresh (or reload the page), then clock in.' };
    case 'status_error':
      return { title: 'Desktop status could not be verified', next: 'The portal could not reach the desktop status service. Check your connection and try again — clock-in stays blocked until the desktop is verified.' };
    case 'checking':
      return { title: 'Checking desktop connection', next: 'Wait a moment while the portal verifies your EEV desktop, then clock in.' };
    default:
      break;
  }
  switch (code) {
    case 'DESKTOP_NOT_PAIRED':
      return { title: 'Desktop not paired', next: 'Install EEV Workforce Desktop and pair it once (use “Pair this desktop” in the desktop banner), then open it.' };
    case 'DESKTOP_OTHER_DEVICE_CONNECTED':
      return { title: 'Another device is connected', next: 'This computer is not paired. Use “Pair this device” in the desktop banner to pair this computer, then clock in here.' };
    case 'DESKTOP_NOT_CONNECTED':
      return { title: 'Desktop not connected', next: 'Open EEV Workforce Desktop so it can link to this signed-in portal session, then wait for it to connect.' };
    case 'DESKTOP_HEARTBEAT_STALE':
      return { title: 'Desktop heartbeat is stale', next: 'Keep EEV Workforce Desktop open and wait a few seconds for a fresh heartbeat.' };
    case 'DESKTOP_USER_MISMATCH':
      return { title: 'Desktop is paired to a different user', next: 'Re-connect the desktop with this account, or sign in to the portal as the user the desktop is paired to.' };
    default:
      return null;
  }
}

export function EmployeeWorkspaceDashboard({
  name = 'Employee', unread = 0, officeId = null, userId, workspaceId = null,
}: { name?: string; unread?: number; officeId?: number | null; userId: number; workspaceId?: number | null }) {
  const queryClient = useQueryClient();
  const todayStr = istDate(0);
  const weekFrom = istDate(-6);

  const [workModeChoice, setWorkModeChoice] = useState<'office' | 'remote'>(() => (officeId ? 'office' : 'remote'));
  // True once the employee picks Office/WFH themselves — the WFH-approval
  // auto-default below must never override an explicit choice.
  const [workModeTouched, setWorkModeTouched] = useState(false);
  const chooseWorkMode = (mode: 'office' | 'remote') => { setWorkModeTouched(true); setWorkModeChoice(mode); };
  const effectiveWorkMode: 'office' | 'remote' = workModeChoice === 'office' && !officeId ? 'remote' : workModeChoice;
  const [activityModeOverride, setActivityModeOverride] = useState<'SYSTEM_WORK' | 'NON_SYSTEM_WORK' | null>(null);
  const [queueTab, setQueueTab] = useState<'meetings' | 'tasks'>('meetings');
  const [summaryDraft, setSummaryDraft] = useState<string | null>(null);
  const [summaryVersionOverride, setSummaryVersionOverride] = useState<number | null>(null);
  const [actionNotice, setActionNotice] = useState<{ text: string; error?: boolean } | null>(null);
  const [nowMs, setNowMs] = useState(() => Date.now());
  // Mandatory logout work summary: clock-out always opens the task-wise
  // summary form first; the server rejects clock-out without it and flows
  // the entries into the day's TCR draft. For an after-hours (overtime)
  // session the same form also collects the overtime report text sent to
  // the Team Lead after the session closes.
  const [clockOutSummaryOpen, setClockOutSummaryOpen] = useState(false);
  const [clockOutServerError, setClockOutServerError] = useState<string | null>(null);
  const [clockOutFieldErrors, setClockOutFieldErrors] = useState<Record<string, string[]> | null>(null);
  const [pendingOvertimeReport, setPendingOvertimeReport] = useState<{ dayId: number; sessionId: number; workSummary: string } | null>(null);

  const dashboardQuery = useQuery({
    queryKey: ['workspace-dashboard', 'Employee'],
    // Render's free instance can take a while to wake up. Bound the wait so a
    // stalled dashboard request eventually shows its Retry state instead of
    // leaving the workspace in a permanent loading state.
    queryFn: () => api<DashboardData>('/api/v1/dashboard', { signal: AbortSignal.timeout(60_000) }),
    staleTime: 120_000,
    refetchInterval: 120_000,
    refetchIntervalInBackground: false,
    retry: false,
  });

  const daysQuery = useQuery({
    queryKey: ['employee-dashboard-days', weekFrom, todayStr],
    queryFn: () => api<{ data?: unknown }>(`/api/v1/attendance/me/days?from=${weekFrom}&to=${todayStr}&per_page=31`),
    staleTime: 60_000,
    refetchInterval: (query) => {
      const response = query.state.data as { data?: unknown } | undefined;
      // Any day, not just today: an open session that crossed midnight
      // belongs to yesterday's attendance day.
      const hasOpenSession = attendanceDaysFromResponse(response?.data)
        .some((day) => day.sessions.some((session) => session.check_in_at_utc !== null && session.check_out_at_utc === null));
      return hasOpenSession ? 30_000 : 120_000;
    },
    refetchIntervalInBackground: false,
  });

  const timerQuery = useQuery({
    queryKey: ['employee-task-timer'],
    queryFn: () => api<TaskTimerPayload>('/api/v1/attendance/me/task-time/current'),
    staleTime: 30_000,
    refetchInterval: 45_000,
    refetchIntervalInBackground: false,
  });

  const projectsQuery = useQuery({
    queryKey: ['employee-dashboard-projects'],
    queryFn: () => api<ProjectDashboardPayload>('/api/v1/project-dashboard/employee'),
    staleTime: 120_000,
  });

  const meetingsQuery = useQuery({
    queryKey: ['employee-dashboard-meetings', todayStr],
    queryFn: () => api<MeetingsPayload>(`/api/v1/meetings?from=${istDate(-1)}&to=${istDate(14)}&timezone=Asia%2FKolkata`),
    staleTime: 120_000,
  });

  const notificationsQuery = useQuery({
    queryKey: ['employee-dashboard-notifications'],
    queryFn: () => api<NotificationsPayload>('/api/v1/notifications?per_page=8'),
    // Poll so a near-real-time idle alert appears on the dashboard
    // without a manual refresh (2026-12-14: idle alert never showed).
    staleTime: 10_000,
    refetchInterval: 15_000,
    refetchIntervalInBackground: false,
  });

  const leaveBalancesQuery = useQuery({
    queryKey: ['employee-dashboard-leave-balances'],
    queryFn: () => api<{ data?: Record<string, unknown>[] }>('/api/v1/leave/balances'),
    staleTime: 120_000,
    retry: false,
  });

  const holidaysQuery = useQuery({
    queryKey: ['employee-dashboard-holidays'],
    queryFn: () => api<{ data?: Record<string, unknown>[] }>('/api/v1/hr/holidays?per_page=10'),
    staleTime: 300_000,
    retry: false,
  });

  const noticesQuery = useQuery({
    queryKey: ['employee-dashboard-notices'],
    queryFn: () => api<{ data?: Record<string, unknown>[] }>('/api/v1/notices?per_page=5'),
    staleTime: 120_000,
    retry: false,
  });

  const performanceRecordsQuery = useQuery({
    queryKey: ['employee-dashboard-performance-records'],
    queryFn: () => api<{ data?: Record<string, unknown>[] }>('/api/v1/performance/records?per_page=5'),
    staleTime: 120_000,
    retry: false,
  });

  // Shared readiness truth — identical resolver to the App banner/topbar
  // and the TaskTimer, so the clock-in gate can never disagree with them.
  const { readiness: desktopReadiness, refetchReadiness } = useDesktopReadiness();
  const desktopReady = desktopReadiness.connected;
  const desktopReadinessCode = desktopReadiness.code ?? null;
  const desktopBlock = desktopReady ? null : desktopClockInBlockHelp(desktopReadinessCode, desktopReadiness);
  const desktopReadinessMessage = desktopBlock
    ? `${desktopBlock.title}. ${desktopBlock.next}`
    : desktopReadiness.message ?? 'EEV Workforce Desktop must be installed, paired, open, and connected before you can clock in.';

  // Org-wide office hours: after hours, an open session is overtime work.
  const officeHoursQuery = useQuery({
    queryKey: ['office-hours'],
    queryFn: () => api<{ data?: { configured?: boolean; start?: string; end?: string; timezone?: string; is_after_hours?: boolean } }>('/api/v1/office-hours'),
    staleTime: 60_000,
    refetchInterval: 60_000,
    retry: false,
  });
  const officeHours = officeHoursQuery.data?.data;

  const sections = dashboardQuery.data?.data?.sections ?? {};
  const dashboardOverviewUnavailable = asRecord(sections.workspace_overview).availability === 'unavailable';
  const profile = asRecord(isSectionAvailable(sections.profile) ? sections.profile?.data : null);
  const attendanceToday = asRecord(isSectionAvailable(sections.attendance_today) ? sections.attendance_today?.data : null);
  const workState = asRecord(isSectionAvailable(sections.current_work_state) ? sections.current_work_state?.data : null);
  const breakSummary = asRecord(isSectionAvailable(sections.break_summary) ? sections.break_summary?.data : null);
  const taskTimeDay = asRecord(isSectionAvailable(sections.task_time_day) ? sections.task_time_day?.data : null);
  const tcrData = asRecord(isSectionAvailable(sections.tcr) ? sections.tcr?.data : null);
  const pendingReqData = asRecord(isSectionAvailable(sections.pending_requests) ? sections.pending_requests?.data : null);

  const days = useMemo(() => attendanceDaysFromResponse(daysQuery.data?.data), [daysQuery.data?.data]);
  const todayRecord = useMemo(() => days.find((d) => d.work_date === todayStr) ?? null, [days, todayStr]);
  const activeSession = useMemo(
    () => days.flatMap((d) => d.sessions).find((s) => s.check_in_at_utc !== null && s.check_out_at_utc === null) ?? null,
    [days],
  );
  const latestSession = activeSession ?? todayRecord?.sessions[todayRecord.sessions.length - 1] ?? null;
  // Outside office hours an open session is overtime work — on BOTH sides
  // of the shift. The session counts as overtime when it STARTED outside
  // office hours (e.g. 01:00 pre-shift, or 21:00 crossing midnight) even
  // if clock-out happens after the shift begins, or when it is still open
  // after hours. No office.hours setting is required: the server falls
  // back to the employee/common schedule for is_after_hours, and the
  // check-in comparison uses the effective start/end window it returns.
  const isOvertimeSession = isOvertimeSessionFor(activeSession?.check_in_at_utc, officeHours);
  // The session's own attendance day (yesterday when it crossed midnight),
  // not necessarily today — the summary pre-fill must use this date.
  const activeSessionDay = useMemo(
    () => (activeSession ? days.find((d) => d.sessions.some((session) => session.id === activeSession.id)) ?? null : null),
    [days, activeSession],
  );
  const activeBreak = useMemo(
    () => activeSession?.breaks.find((b) => b.ended_at_utc === null) ?? null,
    [activeSession],
  );

  const dailyActivityQuery = useQuery({
    queryKey: ['employee-daily-activity', userId, todayStr],
    queryFn: () => api<DailyActivityPayload>(`/api/v1/attendance/me/days/${todayStr}/work-mode-summary`),
    staleTime: activeSession ? 5_000 : 20_000,
    refetchInterval: activeSession ? 10_000 : 120_000,
    refetchIntervalInBackground: false,
    retry: false,
  });

  const presenceQuery = useQuery({
    queryKey: ['employee-dashboard-desktop-presence', userId, workspaceId],
    queryFn: () => api<{ data?: { device_id?: number | null; device_name?: string; connection_state?: string; work_state?: string; today_active_seconds?: number; today_idle_seconds?: number; today_productivity_percent?: number | null; last_heartbeat_at_utc?: string | null; current_idle_seconds?: number | null; current_idle_since_utc?: string | null }[] }>('/api/v1/desktop/presence?per_page=5'),
    // 10s, aligned with the daily-activity poll, so the live idle
    // banner appears within seconds of the threshold crossing.
    refetchInterval: 10_000,
    refetchIntervalInBackground: false,
    retry: false,
  });

  const currentWorkModeQuery = useQuery({
    queryKey: ['employee-current-work-mode', activeSession?.id ?? null],
    enabled: Boolean(activeSession?.id),
    queryFn: () => api<{ data?: { mode?: 'SYSTEM_WORK' | 'NON_SYSTEM_WORK' } | null }>(`/api/v1/attendance/work-sessions/${activeSession!.id}/work-mode`),
    staleTime: 15_000,
    refetchInterval: activeSession ? 30_000 : false,
    refetchIntervalInBackground: false,
    retry: false,
  });
  const activityMode = activityModeOverride ?? currentWorkModeQuery.data?.data?.mode ?? 'SYSTEM_WORK';

  // Clock-in location default: an approved WFH period covering right now
  // means Remote/WFH is pre-selected (defaulting to Office at home traps
  // the employee in the geofence block). After-hours alone does NOT default
  // to Remote: a remote session's tracking lease requires WFH approval, so
  // after-hours overtime without approval must stay Office-mode (no location
  // is demanded after hours) or tracking would never start.
  const wfhRequestsQuery = useQuery({
    queryKey: ['employee-wfh-requests-clockin'],
    queryFn: () => api<{ data?: { status?: string; starts_at_utc?: string; ends_at_utc?: string }[] }>('/api/v1/wfh-requests?per_page=30'),
    staleTime: 60_000,
    retry: false,
  });
  const wfhApprovedNow = (Array.isArray(wfhRequestsQuery.data?.data) ? wfhRequestsQuery.data.data : [])
    .some((r) => r.status === 'approved'
      && Date.parse(r.starts_at_utc ?? '') <= Date.now()
      && Date.parse(r.ends_at_utc ?? '') > Date.now());
  useEffect(() => {
    if (!activeSession && !workModeTouched && wfhApprovedNow) setWorkModeChoice('remote');
  }, [activeSession, workModeTouched, wfhApprovedNow]);

  // Live updates (SSE) + polling fallback: the SSE stream only triggers early
  // refetches of the queries below. Every refetchInterval above stays exactly
  // as it was — if the stream is down, polling carries the dashboard alone.
  const liveStatus = useLiveUpdates(queryClient, [
    ['employee-daily-activity'],
    ['employee-dashboard-days'],
    ['workspace-dashboard'],
    ['desktop-readiness-status'],
    ['employee-dashboard-desktop-presence'],
    ['employee-dashboard-notifications'],
  ]);

  // Monthly analytics for the weekly productivity score (audit #13b). The
  // endpoint is new; retry:false so a not-yet-deployed backend fails quietly.
  const monthlyQuery = useQuery({
    queryKey: ['monthly-analytics', todayStr.slice(0, 7)],
    queryFn: () => api<{ data?: unknown }>(`/api/v1/analytics/monthly?month=${todayStr.slice(0, 7)}`),
    staleTime: 120_000,
    refetchInterval: 120_000,
    refetchIntervalInBackground: false,
    retry: false,
  });
  // Weekly productivity score (spec-gaps G1): dedicated per-employee
  // endpoint with a per-day breakdown and previous-week comparison. Falls
  // back to the monthly analytics weekly score when the endpoint is not
  // available yet (older backend); retry:false so that fails quietly.
  const weeklyScoreQuery = useQuery({
    queryKey: ['employee-weekly-score', todayStr],
    queryFn: () => api<{ data?: unknown }>('/api/v1/attendance/me/weekly-score'),
    staleTime: 120_000,
    refetchInterval: 120_000,
    refetchIntervalInBackground: false,
    retry: false,
  });
  const weeklyScore = (() => {
    const data = asRecord(weeklyScoreQuery.data?.data);
    const score = asNumber(data.score);
    if (score !== null) {
      return {
        score,
        productiveSeconds: asNumber(data.productive_seconds),
        idleSeconds: asNumber(data.idle_seconds),
        activeSeconds: asNumber(data.active_seconds),
        workedDays: asNumber(data.worked_days),
        weekStart: asString(data.week_start),
        weekEnd: asString(data.week_end),
        previousScore: asNumber(asRecord(data.previous_week).score),
      };
    }
    const weekly = asRecord(asRecord(monthlyQuery.data?.data).weekly);
    const fallback = asNumber(weekly.score ?? weekly.score_pct);
    if (fallback === null) return null;
    return {
      score: fallback,
      productiveSeconds: asNumber(weekly.productive_seconds),
      idleSeconds: asNumber(weekly.idle_seconds),
      activeSeconds: asNumber(weekly.active_seconds),
      workedDays: asNumber(weekly.worked_days),
      weekStart: asString(weekly.week_start),
      weekEnd: asString(weekly.week_end),
      previousScore: null,
    };
  })();

  const freshActivitySummary = asRecord(dailyActivityQuery.data?.data);
  const activitySummary = freshActivitySummary.work_date === todayStr
    ? freshActivitySummary
    : asRecord(isSectionAvailable(sections.activity_summary) ? sections.activity_summary?.data : null);

  const workSummaryQuery = useQuery({
    queryKey: ['employee-work-summary-draft', latestSession?.id ?? null],
    enabled: Boolean(latestSession?.id),
    queryFn: async () => {
      try {
        const res = await api<{ data?: { completed_work?: string; version?: number } }>(
          `/api/v1/attendance/me/work-sessions/${latestSession!.id}/work-summary`,
        );
        return res.data ?? {};
      } catch {
        return {};
      }
    },
  });

  const summaryText = summaryDraft ?? String(workSummaryQuery.data?.completed_work ?? '');
  const summaryVersion = summaryVersionOverride ?? Number(workSummaryQuery.data?.version ?? 0);

  // The workday timer follows the server-recorded attendance session. Task time
  // remains a separate, task-specific record and starts only after a task is selected.
  const activeTimer = timerQuery.data?.data ?? null;
  const taskTimerStartedAtMs = utcMilliseconds(activeTimer?.started_at_utc);
  const isTaskTimerRunning = Boolean(activeTimer && !activeTimer.ended_at_utc && Number.isFinite(taskTimerStartedAtMs));

  useEffect(() => {
    if (!activeSession) return;
    const id = window.setInterval(() => setNowMs(Date.now()), 1000);
    return () => window.clearInterval(id);
  }, [activeSession]);

  const recordedTaskSeconds = Number(taskTimeDay.recorded_task_seconds ?? 0);
  const workdaySessions = useMemo(() => {
    const sessions = [...(todayRecord?.sessions ?? [])];
    if (activeSession && !sessions.some((session) => session.id === activeSession.id)) sessions.push(activeSession);
    return sessions;
  }, [todayRecord, activeSession]);
  // The daily timer is a per-day timer: it starts fresh every business day.
  // A session that crossed midnight (e.g. after-hours overtime from 23:45)
  // only counts from 00:00 today, never yesterday's elapsed time.
  const dayStartMs = Date.parse(`${todayStr}T00:00:00+05:30`);
  const dayEndMs = dayStartMs + 24 * 60 * 60 * 1000;
  const workdayElapsedSeconds = useMemo(() => workdaySessions.reduce((total, session) => {
    const startMs = Math.max(utcMilliseconds(session.check_in_at_utc), dayStartMs);
    const recordedEndMs = utcMilliseconds(session.check_out_at_utc);
    const endMs = Math.min(Number.isFinite(recordedEndMs) ? Math.min(recordedEndMs, nowMs) : nowMs, dayEndMs);
    if (!Number.isFinite(startMs) || !Number.isFinite(endMs) || endMs <= startMs) return total;

    const breakSeconds = session.breaks.reduce((seconds, item) => {
      const breakStartMs = utcMilliseconds(item.started_at_utc);
      const recordedBreakEndMs = utcMilliseconds(item.ended_at_utc);
      const breakEndMs = Number.isFinite(recordedBreakEndMs) ? Math.min(recordedBreakEndMs, nowMs) : nowMs;
      if (!Number.isFinite(breakStartMs) || breakEndMs <= breakStartMs) return seconds;
      const clippedStart = Math.max(startMs, breakStartMs);
      const clippedEnd = Math.min(endMs, breakEndMs);
      return seconds + Math.max(0, Math.floor((clippedEnd - clippedStart) / 1000));
    }, 0);

    return total + Math.max(0, Math.floor((endMs - startMs) / 1000) - breakSeconds);
  }, 0), [workdaySessions, nowMs, dayStartMs, dayEndMs]);
  const workdayBreakSeconds = useMemo(() => workdaySessions.reduce((total, session) => {
    const startMs = Math.max(utcMilliseconds(session.check_in_at_utc), dayStartMs);
    const recordedEndMs = utcMilliseconds(session.check_out_at_utc);
    const endMs = Math.min(Number.isFinite(recordedEndMs) ? Math.min(recordedEndMs, nowMs) : nowMs, dayEndMs);
    if (!Number.isFinite(startMs) || !Number.isFinite(endMs) || endMs <= startMs) return total;

    return total + session.breaks.reduce((seconds, item) => {
      const breakStartMs = utcMilliseconds(item.started_at_utc);
      const recordedBreakEndMs = utcMilliseconds(item.ended_at_utc);
      const breakEndMs = Number.isFinite(recordedBreakEndMs) ? Math.min(recordedBreakEndMs, nowMs) : nowMs;
      if (!Number.isFinite(breakStartMs) || breakEndMs <= breakStartMs) return seconds;
      const clippedStart = Math.max(startMs, breakStartMs);
      const clippedEnd = Math.min(endMs, breakEndMs);
      return seconds + Math.max(0, Math.floor((clippedEnd - clippedStart) / 1000));
    }, 0);
  }, 0), [workdaySessions, nowMs, dayStartMs, dayEndMs]);
  // Timer target is the common shift duration (= Admin office hours,
  // default 09:00-18:00 = 9h). Never eligible_work_seconds: that task-time
  // evidence figure grows through the day and inflated the target to
  // 12:13:37 by 15:11 IST on 2026-12-14.
  const targetWorkdaySeconds = shiftTargetSeconds(officeHours);
  const timerProgressRatio = Math.min(1, workdayElapsedSeconds / targetWorkdaySeconds);
  const workdayTimerStatus = activeSession ? (activeBreak ? 'On break' : 'Working') : (workdayElapsedSeconds > 0 ? 'Clocked out' : 'Not started');
  const workdayTimerColor = activeSession && !activeBreak ? '#1f9d63' : activeBreak ? '#d98a1f' : '#73818a';
  const ringCircumference = 326.7;

  const projectMap = useMemo(() => {
    const list = projectsQuery.data?.data?.projects ?? [];
    return new Map(list.map((p) => [Number(p.project_id ?? 0), p.name ?? p.project_code ?? 'Assigned Project']));
  }, [projectsQuery.data]);
  const pendingTasks = useMemo(() => projectsQuery.data?.data?.pending_tasks ?? [], [projectsQuery.data]);
  const activeTaskObj = pendingTasks.find((t) => Number(t.id ?? 0) === Number(activeTimer?.project_task_id ?? 0));
  const activeProjectName = activeTimer?.project_id
    ? projectMap.get(Number(activeTimer.project_id)) ?? `Project #${activeTimer.project_id}`
    : pendingTasks[0]?.project_id
      ? projectMap.get(Number(pendingTasks[0].project_id)) ?? 'Assigned Project'
      : 'No active project';
  const activeTaskName = activeTaskObj?.title ?? (activeTimer?.project_task_id ? `Task #${activeTimer.project_task_id}` : pendingTasks[0]?.title ?? 'Select a task in Tasks');

  const refreshAll = async () => {
    const results = await Promise.allSettled([
      dashboardQuery.refetch(),
      daysQuery.refetch(),
      timerQuery.refetch(),
      dailyActivityQuery.refetch(),
      presenceQuery.refetch(),
      activeSession ? currentWorkModeQuery.refetch() : Promise.resolve(null),
    ]);
    await queryClient.invalidateQueries({ queryKey: ['employee-attendance-option-days'] }).catch(() => undefined);
    const attendanceResult = results[1];
    return attendanceResult.status === 'fulfilled' && !attendanceResult.value.isError;
  };

  const getGeoLocation = async () => {
    try {
      return await captureLoginLocation();
    } catch (error) {
      throw new Error(formatLocationCaptureError(error), { cause: error });
    }
  };

  const checkForSavedClockIn = async () => {
    const response = await api<{ data?: unknown }>(
      `/api/v1/attendance/me/days?from=${weekFrom}&to=${todayStr}&per_page=31`,
      { signal: AbortSignal.timeout(8_000) },
    );
    queryClient.setQueryData(['employee-dashboard-days', weekFrom, todayStr], response);
    return attendanceDaysFromResponse(response.data)
      .find((day) => day.work_date === todayStr)?.sessions
      .find((session) => session.check_in_at_utc !== null && session.check_out_at_utc === null) ?? null;
  };

  const isTransientServerFailure = (error: unknown) => error instanceof ApiError && [502, 503, 504].includes(error.status);

  // The server decides whether a location is needed (inside office hours it
  // is; after office hours it is not). A 422 carrying a `location`
  // validation error is the only signal that asks the browser for a fresh
  // location — never capture one speculatively, so after-hours clock-in/out
  // from home triggers no geolocation prompt at all.
  const isLocationValidationError = (error: unknown) =>
    error instanceof ApiError && error.status === 422
    && Array.isArray(error.errors?.location) && error.errors.location.length > 0;

  const sessionActionMutation = useMutation({
    mutationFn: async ({ kind, workSummary }: {
      kind: 'checkin' | 'checkout' | 'break-start' | 'break-end';
      workSummary?: LogoutWorkSummaryEntry[];
    }) => {
      if (kind === 'checkin') {
        // Fresh readiness recheck immediately before POST: the cached
        // status that enabled the button may already be stale, and a
        // mismatch/stale heartbeat must block with a clear reason
        // instead of a server 409 (or worse, a wrong-device clock-in).
        const freshReadiness = await refetchReadiness();
        if (!freshReadiness.connected) {
          const block = desktopClockInBlockHelp(freshReadiness.code, freshReadiness);
          throw new Error(block
            ? `Clock-in blocked — ${block.title}. ${block.next}`
            : 'Clock-in blocked — EEV Workforce Desktop is not connected. Connect it from the desktop banner, then clock in.');
        }
        let cachedLocation: Awaited<ReturnType<typeof getGeoLocation>> | undefined;
        const submitClockIn = async () => {
          const postClockIn = (loc?: Awaited<ReturnType<typeof getGeoLocation>>) =>
            api<{ data?: { id?: number; policy_outcome?: { count_reason?: string | null; countable?: boolean } } }>('/api/v1/attendance/work-sessions', {
              method: 'POST',
              body: JSON.stringify({
                work_mode: effectiveWorkMode,
                activity_mode: activityMode,
                ...(activityMode === 'NON_SYSTEM_WORK' ? { non_system_category: 'meeting', description: 'Workday activity logged from the employee dashboard' } : {}),
                ...(effectiveWorkMode === 'office' && officeId ? { office_id: officeId } : {}),
                ...(loc ? { location: loc } : {}),
              }),
            });
          // First try without any location: after office hours the server
          // accepts the clock-in as-is and the browser is never asked for
          // geolocation. Only when the server answers with a location
          // validation error (inside office hours) capture one and retry.
          try {
            return await postClockIn(cachedLocation);
          } catch (error) {
            if (!isLocationValidationError(error)) throw error;
            cachedLocation ??= await getGeoLocation();
            return await postClockIn(cachedLocation);
          }
        };
        const asConfirmed = (id: number, recovered: boolean) => ({
          payload: { data: { id } },
          activityStarted: true,
          activityError: null,
          recovered,
        });

        try {
          const attendance = await submitClockIn();
          const sessionId = Number(attendance.data?.id ?? 0);
          if (!Number.isSafeInteger(sessionId) || sessionId < 1) {
            return { payload: attendance, activityStarted: false, activityError: 'The server did not return the new work session. Refresh before continuing.', recovered: false };
          }
          return { payload: attendance, activityStarted: true, activityError: null, recovered: false };
        } catch (error) {
          if (!isTransientServerFailure(error)) throw error;

          setActionNotice({ text: 'The portal is restarting. I’m checking whether your clock-in was saved before retrying.' });
          let serviceReady = false;
          let savedSession: Awaited<ReturnType<typeof checkForSavedClockIn>> = null;
          const waits = [0, 1_000, 2_000, 4_000, 8_000, 12_000, 12_000, 12_000];
          for (const delay of waits) {
            if (delay > 0) await new Promise((resolve) => setTimeout(resolve, delay));
            try {
              savedSession = await checkForSavedClockIn();
              serviceReady = true;
              break;
            } catch (statusError) {
              if (!isTransientServerFailure(statusError)) throw statusError;
            }
          }

          if (savedSession) return asConfirmed(savedSession.id, true);
          if (!serviceReady) {
            throw new ApiError(502, 'The portal is still restarting. Your clock-in was not confirmed; try again once the dashboard reconnects.');
          }

          try {
            const retried = await submitClockIn();
            const retriedId = Number(retried.data?.id ?? 0);
            if (!Number.isSafeInteger(retriedId) || retriedId < 1) {
              return { payload: retried, activityStarted: false, activityError: 'The server did not return the new work session. Refresh before continuing.', recovered: false };
            }
            return { payload: retried, activityStarted: true, activityError: null, recovered: true };
          } catch (retryError) {
            if (retryError instanceof ApiError && retryError.status === 409) {
              try {
                const savedAfterRetry = await checkForSavedClockIn();
                if (savedAfterRetry) return asConfirmed(savedAfterRetry.id, true);
              } catch {
                // Keep the original retry error when the status check also fails.
              }
            }
            throw retryError;
          }
        }
      }
      if (!activeSession) throw new Error('No active session is open right now.');
      if (kind === 'checkout') {
        // The task-wise work summary is mandatory: the server 422s
        // (WORK_SUMMARY_REQUIRED) without it and adds the entries to the
        // day's TCR draft on success.
        // Clock-out NEVER requires location (whoever clocked in can
        // always clock out) — no location capture or retry here.
        return {
          payload: await api(`/api/v1/attendance/work-sessions/${activeSession.id}/end`, {
            method: 'POST',
            body: JSON.stringify({ work_summary: workSummary ?? [] }),
          }),
          activityStarted: null,
          activityError: null,
        };
      }
      if (kind === 'break-start') {
        return { payload: await api(`/api/v1/attendance/work-sessions/${activeSession.id}/breaks`, {
          method: 'POST',
          body: JSON.stringify({ break_type: 'unscheduled' }),
        }), activityStarted: null, activityError: null };
      }
      if (!activeBreak) throw new Error('No active break is open.');
      return { payload: await api<{ data?: { resumed_work_mode?: 'SYSTEM_WORK' | 'NON_SYSTEM_WORK' | null } }>(`/api/v1/attendance/work-sessions/${activeSession.id}/breaks/${activeBreak.id}/end`, {
        method: 'POST',
        body: '{}',
      }), activityStarted: null, activityError: null };
    },
    onSuccess: async (response, variables) => {
      const kind = variables.kind;
      const payload = asRecord(response.payload);
      const label = kind === 'checkin'
        ? ('recovered' in response && response.recovered === true)
          ? 'Clock-in confirmed after the portal restarted. Your attendance status is syncing.'
          : response.activityStarted === true
          ? 'Checked in. Your workday timer and selected activity mode have started.'
          : 'Checked in; your workday timer is running, but activity tracking did not start.'
        : kind === 'checkout'
          ? activeBreak ? 'Checked out successfully. Your active break was closed at clock-out.' : 'Checked out successfully. Your workday timer has stopped.'
          : kind === 'break-start'
            ? 'Break started. Your workday timer is paused.'
            : asRecord(payload.data).resumed_work_mode
              ? 'Break ended. Your workday timer and previous activity mode have resumed.'
              : 'Break ended. Your workday timer has resumed; select a work mode to restart activity tracking.';
      if (kind === 'break-end') {
        const resumedMode = asRecord(payload.data).resumed_work_mode;
        if (resumedMode === 'SYSTEM_WORK' || resumedMode === 'NON_SYSTEM_WORK') setActivityModeOverride(resumedMode);
      }
      if (kind === 'checkin') setActivityModeOverride(activityMode);
      if (kind === 'checkout') {
        setActivityModeOverride(null);
        setClockOutSummaryOpen(false);
        setClockOutServerError(null);
        setClockOutFieldErrors(null);
      }
      if (kind === 'checkin' && response.activityStarted !== true && typeof response.activityError === 'string') {
        setActionNotice({ text: `${label} ${response.activityError}`, error: true });
      }
      const locationOutcome = asRecord(asRecord(payload.data).location_outcome);
      const policyOutcome = asRecord(asRecord(payload.data).policy_outcome);
      const summaryOutcome = asRecord(asRecord(payload.data).work_summary_outcome);
      const summaryNote = kind === 'checkout' && typeof summaryOutcome.note === 'string' && summaryOutcome.note
        ? ` ${summaryOutcome.note}`
        : '';
      const notice = kind === 'checkin' && policyOutcome.count_reason === 'NO_SHIFT_ASSIGNED'
        ? `${label} Today's attendance is saved pending review and won't count toward common-shift time yet. Please contact HR.`
        : locationOutcome.geofence_test_bypassed === true
          ? `${label} Temporary geofence test mode was used; this location is pending review.`
          : `${label}${summaryNote}`;
      if (!(kind === 'checkin' && response.activityStarted !== true && typeof response.activityError === 'string')) {
        setActionNotice({ text: notice });
      }
      setNowMs(Date.now());
      const attendanceRefreshed = await refreshAll();
      if (!attendanceRefreshed) {
        setActionNotice({ text: `${notice} The server saved the action, but attendance could not refresh. Reload the page to sync the latest status.` });
      }
      // After-hours overtime logout: the session just closed, so the work
      // description collected at clock-out becomes the overtime request
      // sent to the Team Lead (fallback: direct manager).
      if (kind === 'checkout' && pendingOvertimeReport) {
        const report = pendingOvertimeReport;
        setPendingOvertimeReport(null);
        try {
          await api('/api/v1/overtime/requests/logout-report', {
            method: 'POST',
            body: JSON.stringify({
              attendance_day_id: report.dayId,
              attendance_session_ids: [report.sessionId],
              work_summary: report.workSummary,
            }),
          });
          setActionNotice({ text: 'Checked out. Your overtime report was sent to your Team Lead for approval — it counts as overtime once approved.' });
        } catch (reportError) {
          setActionNotice({ text: `Checked out, but the overtime report could not be sent (${reportError instanceof ApiError ? reportError.message : 'unknown error'}). Submit it from the Overtime page.`, error: true });
        }
      }
    },
    onError: (err, variables) => {
      const kind = variables.kind;
      // A 409 clock-in failure carries the same server error_code as
      // /api/v1/desktop/status; show its human-readable reason, not just the
      // generic message. (ApiError.code only carries `code`, so fall back to
      // the polled readiness code for the same reason.)
      if (kind === 'checkin' && err instanceof ApiError && err.status === 409 && desktopBlock) {
        setActionNotice({ text: `Clock-in blocked — ${desktopBlock.title}. ${desktopBlock.next}`, error: true });
        return;
      }
      const message = err instanceof ApiError ? err.message : err instanceof Error ? err.message : 'Action could not be completed.';
      // A rejected clock-out (e.g. 422 work-summary validation) keeps the
      // summary form open with the server's message inside it, so the
      // employee can correct the entries and retry — the session is still
      // open on the server.
      if (kind === 'checkout') {
        setClockOutServerError(message);
        // Row-level server errors (work_summary.N.*) map onto the form rows.
        setClockOutFieldErrors(err instanceof ApiError ? err.errors ?? null : null);
        // The session is still open; a stale overtime report must never be
        // sent for a later, unrelated clock-out.
        setPendingOvertimeReport(null);
      }
      setActionNotice({ text: message, error: true });
    },
  });

  // Clock-out always opens the mandatory task-wise work summary first —
  // nobody logs out until the whole day's work is filled in. For an
  // after-hours (overtime) session the same form collects the overtime
  // report text (typed, or composed from the entries) which is sent to the
  // Team Lead after the session closes (see onSuccess).
  const requestClockOut = () => {
    setClockOutServerError(null);
    setClockOutFieldErrors(null);
    setClockOutSummaryOpen(true);
  };

  const submitClockOut = (entries: LogoutWorkSummaryEntry[], overtimeNote: string) => {
    if (!activeSession) return;
    // The session's own attendance day (yesterday when it crossed
    // midnight), not necessarily today's record.
    const sessionDay = activeSessionDay ?? todayRecord;
    if (isOvertimeSession && sessionDay) {
      setPendingOvertimeReport({
        dayId: sessionDay.id,
        sessionId: activeSession.id,
        // Typed note wins; composed report capped at 4000 chars.
        workSummary: composeOvertimeReport(entries, overtimeNote),
      });
    } else {
      setPendingOvertimeReport(null);
    }
    setClockOutServerError(null);
    setClockOutFieldErrors(null);
    sessionActionMutation.mutate({ kind: 'checkout', workSummary: entries });
  };

  const timerMutation = useMutation({
    mutationFn: async (action: 'pause' | 'stop') => {
      if (!activeTimer?.project_id || !activeTimer?.project_task_id) {
        throw new Error('No running task timer found. Start one from the Tasks page.');
      }
      return api(`/api/v1/projects/${activeTimer.project_id}/tasks/${activeTimer.project_task_id}/task-time/${action}`, {
        method: 'POST',
        body: JSON.stringify({ event_id: crypto.randomUUID() }),
      });
    },
    onSuccess: async (_, action) => {
      setActionNotice({ text: action === 'pause' ? 'Task timer paused.' : 'Task timer stopped.' });
      await refreshAll();
    },
    onError: (err) => {
      setActionNotice({ text: err instanceof ApiError ? err.message : err instanceof Error ? err.message : 'Timer update failed.', error: true });
    },
  });

  const workModeMutation = useMutation({
    mutationFn: async (nextMode: 'SYSTEM_WORK' | 'NON_SYSTEM_WORK') => {
      if (!activeSession) return null;
      return api(`/api/v1/attendance/work-sessions/${activeSession.id}/work-mode`, {
        method: 'POST',
        body: JSON.stringify({
          mode: nextMode,
          ...(nextMode === 'NON_SYSTEM_WORK' ? { non_system_category: 'meeting', description: 'Non-system work logged from the employee dashboard' } : {}),
        }),
      });
    },
    onSuccess: async (res, nextMode) => {
      setActivityModeOverride(nextMode);
      if (res) {
        setActionNotice({ text: `Work activity mode switched to ${nextMode === 'SYSTEM_WORK' ? 'System Work' : 'Non-System Work'}.` });
        await refreshAll();
      } else {
        setActionNotice({ text: nextMode === 'SYSTEM_WORK'
          ? 'System Work selected for clock-in — EEV tracking will run after you click “Clock in”.'
          : 'Non-System Work selected for clock-in — no EEV tracking will run; time will be manual Non-System Work.' });
      }
    },
    onError: (err) => {
      setActionNotice({ text: err instanceof ApiError ? err.message : 'Work mode switch failed.', error: true });
    },
  });

  const workSummaryMutation = useMutation({
    mutationFn: async (submit: boolean) => {
      const sid = latestSession?.id;
      if (!sid) throw new Error('No attendance session found today for saving a work summary.');
      return api(`/api/v1/attendance/me/work-sessions/${sid}/work-summary${submit ? '/submit' : ''}`, {
        method: submit ? 'POST' : 'PUT',
        body: JSON.stringify({
          version: summaryVersion,
          completed_work: summaryText,
          pending_work: '',
          progress_outcome: '',
          challenges: '',
          remarks: '',
          regular_minutes: 0,
          after_hours_minutes: 0,
        }),
      });
    },
    onSuccess: async (_, submit) => {
      setSummaryVersionOverride((v) => (v ?? Number(workSummaryQuery.data?.version ?? 0)) + 1);
      setActionNotice({ text: submit ? 'Work summary submitted.' : 'Work summary draft saved.' });
      await workSummaryQuery.refetch();
      await refreshAll();
    },
    onError: (err) => {
      setActionNotice({ text: err instanceof ApiError ? err.message : err instanceof Error ? err.message : 'Summary could not be saved.', error: true });
    },
  });

  // Derive greeting + status
  const hour = new Date().getHours();
  const greeting = hour < 12 ? 'Good Morning' : hour < 17 ? 'Good Afternoon' : 'Good Evening';
  const firstName = name.trim().split(/\s+/)[0] || 'Employee';
  const formattedTodayLabel = new Intl.DateTimeFormat('en-US', {
    weekday: 'short', month: 'short', day: 'numeric', year: 'numeric',
  }).format(new Date());

  const workStateCode = String(workState.state ?? 'no_recorded_session');
  const statusPill = activeBreak || workStateCode === 'on_break'
    ? { label: 'On Break', color: '#2f80c4' }
    : activeSession || workStateCode === 'in_session'
      ? { label: 'Present', color: '#1f9d63' }
      : { label: 'Offline', color: '#7d8f89' };

  const reconciliation = asRecord(attendanceToday.reconciliation);
  const biometricStatus = reconciliation.biometric_status ? formatEnumText(String(reconciliation.biometric_status)) : 'Pending / Portal';

  // Live & completed activity breakdown (prefer real-time live_activity so mid-shift Electron input/idle reflects immediately)
  const classification = asRecord(activitySummary.classification);
  const completedAct = asRecord(activitySummary.activity);
  const liveAct = asRecord(activitySummary.live_activity);
  const actSource = Object.keys(liveAct).length > 0 ? liveAct : completedAct;
  const liveBreakSeconds = Number(actSource.break_seconds);
  const displayBreakSeconds = workdayBreakSeconds > 0
    ? workdayBreakSeconds
    : Number.isFinite(liveBreakSeconds) && liveBreakSeconds > 0
      ? liveBreakSeconds
      : Number(breakSummary.recorded_minutes ?? 0) * 60;
  const breakRecorded = Math.round(displayBreakSeconds / 60);
  const breakAllowed = Number(breakSummary.scheduled_allowance_minutes ?? 45) || 45;
  const breakPercent = Math.min(100, Math.round((displayBreakSeconds / (breakAllowed * 60)) * 100));

  // Electron-observed time is evidence, while system_active/idle_seconds are
  // policy-countable work. Showing the latter as device activity hid all valid
  // telemetry whenever a shift or office-location policy still needed review.
  const sysSec = Number(actSource.observed_system_active_seconds
    ?? actSource.system_active_seconds ?? (Number(actSource.active_minutes ?? 0) * 60));
  const idleSec = Number(actSource.observed_system_idle_seconds
    ?? actSource.system_idle_seconds ?? (Number(actSource.idle_minutes ?? 0) * 60));
  const nonSysSec = Number(actSource.declared_non_system_seconds ?? (Number(classification.non_system_work_minutes ?? 0) * 60));
  const brkSec = Number(actSource.break_seconds ?? (Number(classification.break_minutes ?? breakRecorded ?? 0) * 60));
  const observedOffline = actSource.observed_offline_seconds;
  const observedUnclassified = actSource.observed_unclassified_seconds;
  const offSec = observedOffline !== undefined && observedUnclassified !== undefined
    ? Number(observedOffline) + Number(observedUnclassified)
    : Number(actSource.offline_seconds ?? 0) + Number(actSource.unknown_or_unverified_seconds ?? 0);
  const policyUnverifiedSec = Number(actSource.policy_unverified_seconds ?? 0);
  const policyExclusionReasons = asRecord(actSource.policy_exclusion_reasons);
  const policyExclusionReasonLabels = Object.entries(policyExclusionReasons)
    .filter(([, seconds]) => Number(seconds) > 0)
    .map(([reason]) => reason === 'NO_SHIFT_ASSIGNED' ? 'Common shift unresolved' : formatEnumText(reason.toLowerCase()));
  const totalBreakDownSec = sysSec + idleSec + nonSysSec + brkSec + offSec;
  const pctOf = (v: number) => (totalBreakDownSec > 0 ? Math.round((v / totalBreakDownSec) * 100) : 0);
  const fmtSecOrMin = (s: number) => formatSecondsClock(Math.floor(Math.max(0, s)));
  const liveProductivityPct = (sysSec + idleSec) > 0
    ? Math.round((sysSec / (sysSec + idleSec)) * 100)
    : null;
  // Counted productivity (Dec 2026, data-accuracy audit): the server's
  // activity.productivity_percent is policy-counted time after approved
  // exclusions (99% on the audited day), while the observed active-input
  // ratio above is raw Electron telemetry (37%). The Activity Breakdown
  // header shows the counted figure so the dashboard never contradicts
  // the API; the donut underneath still shows observed input.
  const countedProductivityPct = (() => {
    const fromCompleted = Number(completedAct.productivity_percent);
    if (Number.isFinite(fromCompleted)) return Math.round(fromCompleted);
    const fromLive = Number(actSource.productivity_percent);
    return Number.isFinite(fromLive) ? Math.round(fromLive) : null;
  })();
  const breakdownProductivityPct = countedProductivityPct ?? liveProductivityPct;
  // Only the presence row for the verified readiness device may be
  // shown; never a raw first-row fallback (Online/System active while
  // the status says disconnected was the Dec 2026 contradiction).
  const presenceDevice = presenceRowForReadiness(presenceQuery.data?.data, desktopReadiness);
  // Live idle state (2026-12-14): presence reports work_state
  // system_idle with the exact current-episode duration/since from the
  // server's aggregated idle slices. Tick it locally every second from
  // idle-since so the banner duration is exact between 10s polls;
  // never show less than the server's own episode seconds.
  const currentIdleSeconds = (() => {
    if (presenceDevice?.work_state !== 'system_idle') return null;
    const serverSeconds = typeof presenceDevice.current_idle_seconds === 'number'
      && Number.isFinite(presenceDevice.current_idle_seconds)
      ? Math.max(0, Math.floor(presenceDevice.current_idle_seconds))
      : 0;
    const sinceMs = utcMilliseconds(presenceDevice.current_idle_since_utc);
    const tickingSeconds = Number.isFinite(sinceMs)
      ? Math.max(0, Math.floor((nowMs - sinceMs) / 1000))
      : 0;
    const seconds = Math.max(serverSeconds, tickingSeconds);
    return seconds > 0 ? seconds : null;
  })();

  // Productive Hours (audit #12): Login − Counted idle − Break. The donut's
  // Idle bucket is OBSERVED idle (idleSec), but the server computes
  // productive_hours_seconds from COUNTED idle (system_idle_seconds, after
  // the policy gate/exclusions/adjustment), so the formula line must use
  // counted idle or the displayed arithmetic does not reconcile whenever
  // observed ≠ counted. Prefer the server's named fields when present;
  // otherwise compute from the same buckets, so the card never disappears
  // on a backend that has not shipped them yet. Unverified seconds are
  // always shown separately — never hidden.
  const firstNumber = (...values: unknown[]): number | null => {
    for (const value of values) {
      if (typeof value === 'number' && Number.isFinite(value)) return value;
      if (typeof value === 'string' && value.trim() !== '' && Number.isFinite(Number(value))) return Number(value);
    }
    return null;
  };
  const grossSec = Number(actSource.gross_recorded_seconds ?? 0);
  const formulaBreakSec = Number(actSource.break_seconds ?? 0);
  const unknownSec = Number(actSource.unknown_or_unverified_seconds ?? 0);
  // Counted idle for the formula line (see above); falls back to observed
  // idle only when the server sent no counted figure at all.
  const countedIdleSec = firstNumber(actSource.system_idle_seconds, completedAct.system_idle_seconds) ?? idleSec;
  const countedIdleDiffersFromObserved = Math.floor(countedIdleSec) !== Math.floor(idleSec);
  const serverProductiveSec = firstNumber(activitySummary.productive_hours_seconds, actSource.productive_hours_seconds, completedAct.productive_hours_seconds);
  const productiveSec = serverProductiveSec ?? Math.max(0, grossSec - countedIdleSec - formulaBreakSec);
  const productiveHoursLabel = (() => {
    const serverLabel = [activitySummary.productive_hours, actSource.productive_hours, completedAct.productive_hours]
      .find((value) => typeof value === 'string' && value.trim() !== '');
    return typeof serverLabel === 'string' ? serverLabel : formatSecondsClock(productiveSec);
  })();
  const serverVerifiedSec = firstNumber(activitySummary.verified_productive_seconds, actSource.verified_productive_seconds, completedAct.verified_productive_seconds);
  // Verified = gross − counted idle − break − unverified (server field).
  const verifiedProductiveSec = serverVerifiedSec ?? Math.max(0, grossSec - countedIdleSec - formulaBreakSec - unknownSec);
  const systemLockSec = firstNumber(activitySummary.system_lock_seconds, actSource.system_lock_seconds, completedAct.system_lock_seconds);
  const idleAdjustmentSec = firstNumber(activitySummary.idle_adjustment_seconds, actSource.idle_adjustment_seconds, completedAct.idle_adjustment_seconds);

  // Weekly attendance bar data from real /api/v1/attendance/me/days
  const weeklyBars = useMemo(() => {
    const dayMap = new Map<string, number>();
    days.forEach((d) => {
      // Clip every session to its IST business day: a session crossing
      // midnight must not keep growing yesterday's bar today, and the
      // daily timer resets each day (same clipping as the workday timer).
      const dayStart = Date.parse(`${d.work_date}T00:00:00+05:30`);
      const dayEnd = dayStart + 24 * 60 * 60 * 1000;
      const totalMins = d.sessions.reduce((acc, s) => {
        if (!s.check_in_at_utc) return acc;
        const start = Math.max(Date.parse(s.check_in_at_utc), dayStart);
        const rawEnd = s.check_out_at_utc ? Date.parse(s.check_out_at_utc) : Date.now();
        const end = Math.min(rawEnd, dayEnd);
        if (!Number.isFinite(start) || !Number.isFinite(end) || end <= start) return acc;
        return acc + (end - start) / 60_000;
      }, 0);
      dayMap.set(d.work_date, Math.round(totalMins));
    });
    const list: { label: string; hours: number; caption: string; active: boolean }[] = [];
    for (let i = -4; i <= 0; i++) {
      const iso = istDate(i);
      const dt = new Date(`${iso}T12:00:00Z`);
      const label = dt.toLocaleDateString('en-US', { weekday: 'short' });
      const mins = dayMap.get(iso) ?? 0;
      list.push({
        label,
        hours: Math.round((mins / 60) * 100) / 100,
        caption: mins > 0 ? formatMinutesCompact(mins) : '0h 00m',
        active: i === 0,
      });
    }
    return list;
  }, [days]);
  const weeklyTotalMins = weeklyBars.reduce((acc, b) => acc + Math.round(b.hours * 60), 0);

  const allocatedMin = Math.round(recordedTaskSeconds / 60);
  const unallocatedMin = Math.round(Number(taskTimeDay.unallocated_work_seconds ?? 0) / 60);
  const tcrStatusCounts = asRecord(tcrData.status_counts);
  const tcrStatusLabel = Object.keys(tcrStatusCounts)[0] ? formatEnumText(Object.keys(tcrStatusCounts)[0]) : 'Not Filed';
  const meetingsList = meetingsQuery.data?.data ?? [];
  const notificationsList = notificationsQuery.data?.data ?? [];
  const leaveBalancesList = Array.isArray(leaveBalancesQuery.data?.data) ? leaveBalancesQuery.data.data : [];
  const holidaysList = (Array.isArray(holidaysQuery.data?.data) ? holidaysQuery.data.data : [])
    .filter((h) => String(h.holiday_date ?? h.date ?? '') >= todayStr)
    .slice(0, 4);
  const noticesList = Array.isArray(noticesQuery.data?.data) ? noticesQuery.data.data : [];
  const performanceRecordsList = Array.isArray(performanceRecordsQuery.data?.data) ? performanceRecordsQuery.data.data : [];
  const assignedProjectsList = projectsQuery.data?.data?.projects ?? [];
  const pendingReqItems = [
    { label: 'WFH requests pending', count: Number(pendingReqData.wfh ?? 0), color: '#2f80c4' },
    { label: 'Overtime requests pending', count: Number(pendingReqData.overtime ?? 0), color: '#d98a1f' },
    { label: 'Official duty requests pending', count: Number(pendingReqData.official_duty ?? 0), color: '#8b6fd1' },
    { label: 'Attendance corrections pending', count: Number(pendingReqData.attendance_corrections ?? 0), color: '#c0392b' },
  ].filter((x) => x.count > 0);

  return (
    <div>
      {/* Greeting Row */}
      <div className="gr">
        <div>
          <span className="lv" style={{ '--c': statusPill.color } as CSSProperties}>
            <i />
            <span>{statusPill.label}</span>
            {profile.designation ? <span>· {String(profile.designation)}</span> : null}
          </span>
          <h1>
            {greeting}, <span style={{ color: 'var(--a)' }}>{firstName}</span>
          </h1>
          <small style={{ display: 'flex', flexWrap: 'wrap', gap: 8, alignItems: 'center' }}>
            <span>
              {[
                profile.employee_number ? `ID: ${String(profile.employee_number)}` : null,
                profile.department ? `Dept: ${String(profile.department)}` : null,
                `Manager: ${
                  profile.reporting_manager && typeof profile.reporting_manager === 'object'
                    ? String((profile.reporting_manager as Record<string, unknown>).name ?? 'Not assigned')
                    : (profile.reporting_manager ? String(profile.reporting_manager) : 'Not assigned')
                }`,
                profile.joining_date ? `DOJ: ${String(profile.joining_date)}` : null,
                profile.probation_status
                  ? `Probation: ${formatEnumText(String(profile.probation_status))}${profile.probation_days_left !== null && profile.probation_days_left !== undefined && String(profile.probation_status) !== 'Confirmed' ? ` (${String(profile.probation_days_left)}d left)` : ''}`
                  : null,
              ].filter(Boolean).join(' · ')}
            </span>
            {profile.employee_number ? (
              <button
                type="button"
                className="text-button"
                style={{ fontSize: '0.78rem', minHeight: 28, padding: '2px 8px' }}
                onClick={() => void navigator.clipboard?.writeText(String(profile.employee_number))}
              >
                Copy ID
              </button>
            ) : null}
            {dashboardQuery.dataUpdatedAt > 0 && (
              <span style={{ opacity: 0.72 }}>
                · Last updated {formatTimeShort(new Date(dashboardQuery.dataUpdatedAt).toISOString())}
              </span>
            )}
          </small>
        </div>
        <div className="bt">
          <span className="gh">
            <PortalIcon name="cal" size={16} />
            <span>{formattedTodayLabel}</span>
          </span>
          {activeSession ? (
            <button
              type="button"
              className="bk"
              disabled={sessionActionMutation.isPending}
              onClick={requestClockOut}
            >
              Clock out
            </button>
          ) : (
            <button
              type="button"
              className="bk"
              disabled={sessionActionMutation.isPending || !desktopReady}
              title={!desktopReady ? desktopReadinessMessage : undefined}
              onClick={() => sessionActionMutation.mutate({ kind: 'checkin' })}
            >
              Clock in
            </button>
          )}
        </div>
      </div>

      {dashboardQuery.isPending && <p role="status" className="dashboard-empty">Loading your workspace metrics…</p>}
      {(dashboardQuery.isError || dashboardOverviewUnavailable) && (
        <section className="c" role="status" aria-label="Workspace overview status" style={{ borderColor: '#c0392b' }}>
          <h3>Workspace overview is temporarily unavailable</h3>
          <span>
            {dashboardQuery.error instanceof ApiError && dashboardQuery.error.status === 403
              ? 'Your account is not authorized for the Employee dashboard.'
              : 'The overview metrics could not be loaded. Attendance, timer, and other live cards continue to use their own data sources.'}
          </span>
          <div className="employee-actions"><button type="button" className="gh" onClick={() => void dashboardQuery.refetch()}>Retry</button></div>
        </section>
      )}
      {actionNotice && (
        <div className="bn2" role={actionNotice.error ? 'alert' : 'status'} style={actionNotice.error ? { borderColor: '#e8735a', padding: '12px 18px' } : { padding: '12px 18px' }}>
          <span className="f1">{actionNotice.text}</span>
          <button type="button" className="chp" onClick={() => setActionNotice(null)}>Dismiss</button>
        </div>
      )}

      {/* Clock-in block reason as visible text (not only a hover tooltip). */}
      {!desktopReady && !activeSession && (
        <div className="bn2" role="alert" style={{ borderColor: '#e8735a', padding: '12px 18px' }}>
          <span className="f1">
            <strong>Clock-in is blocked — {desktopBlock?.title ?? 'Desktop not ready'}.</strong>{' '}
            {desktopBlock?.next ?? desktopReadinessMessage}
            {desktopReadinessCode ? <span> (Server code: {desktopReadinessCode})</span> : null}
          </span>
        </div>
      )}

      {/* Companion + selection state BEFORE clock-in, so the employee knows
          exactly what will happen when they click Clock in. */}
      {desktopReady && !activeSession && (
        <div className="bn2" role="status" style={{ padding: '12px 18px' }}>
          <span className="f1">
            <strong>EEV Desktop connected ✓ — ready to clock in.</strong>{' '}
            Selected: <strong>{activityMode === 'SYSTEM_WORK' ? 'System Work (EEV tracking will run)' : 'Non-System Work (no tracking)'}</strong>
            {' · '}<strong>{effectiveWorkMode === 'office' ? 'Office' : 'Remote / WFH'}</strong>.
            {activityMode === 'SYSTEM_WORK'
              ? ' Click “Clock in” and tracking starts automatically within about 10 seconds.'
              : ' Click “Clock in” to start manual Non-System Work time; switch to System Work first if you want tracking.'}
          </span>
        </div>
      )}

      {/* After-hours overtime: this open session counts as overtime once the Team Lead approves it. */}
      {isOvertimeSession && (
        <div className="bn2" role="status" style={{ padding: '12px 18px' }}>
          <span className="f1">
            <strong>After-hours session — overtime.</strong>{' '}
            You are working outside office hours ({officeHours?.start}–{officeHours?.end} {officeHours?.timezone}).
            At clock-out you will fill the task-wise work summary; it also goes to your Team Lead as the overtime report for approval.
          </span>
        </div>
      )}

      {clockOutSummaryOpen && activeSession && (
        <section className="c" aria-label="Clock-out work summary">
          <ClockOutWorkSummaryForm
            key={activeSession.id}
            title={isOvertimeSession ? 'Overtime logout — work summary' : 'Clock out — work summary'}
            workDate={activeSessionDay?.work_date ?? todayStr}
            sessionId={activeSession.id}
            sessionStartedAtUtc={activeSession.check_in_at_utc}
            employeeId={asNumber(profile.employee_id)}
            overtime={isOvertimeSession}
            submitLabel={isOvertimeSession ? 'Clock out & send overtime report' : 'Clock out'}
            submitting={sessionActionMutation.isPending}
            serverError={clockOutServerError}
            serverFieldErrors={clockOutFieldErrors}
            onClearServerError={() => setClockOutServerError(null)}
            onSubmit={submitClockOut}
            onCancel={() => { setClockOutSummaryOpen(false); setClockOutServerError(null); setClockOutFieldErrors(null); }}
          />
        </section>
      )}

      {/* Row 1: Attendance Status | Active Task Timer | Break | Work Activity Mode */}
      <div className="e4">
        <section className="c">
          <div className="hd">
            <h3>
              <span style={{ display: 'inline-flex', gap: 9, alignItems: 'center' }}>
                <span style={{ color: 'var(--a)', display: 'inline-flex' }}><PortalIcon name="cal" size={20} /></span>
                Attendance Status
              </span>
            </h3>
            <span className="pill" style={{ '--c': statusPill.color } as CSSProperties}><i />{statusPill.label}</span>
          </div>
          <div className="er">
            <span className="kt2" style={{ width: 34, height: 34 }}><PortalIcon name="ok" size={17} /></span>
            <span className="f1"><b>Check-in</b><small>{profile.current_office ? String(profile.current_office) : 'Portal'}</small></span>
            <b>{formatTimeShort(latestSession?.check_in_at_utc)}</b>
          </div>
          <div className="er">
            <span className="kt2" style={{ width: 34, height: 34 }}><PortalIcon name="clock" size={17} /></span>
            <span className="f1"><b>Check-out</b></span>
            <b>{formatTimeShort(latestSession?.check_out_at_utc)}</b>
          </div>
          <div className="er">
            <span className="kt2" style={{ width: 34, height: 34 }}><PortalIcon name="shield" size={17} /></span>
            <span className="f1"><b>Biometric Status</b></span>
            <b style={{ color: '#5ee0a0' }}>{biometricStatus}</b>
          </div>
          <div className="er">
            <span className="kt2" style={{ width: 34, height: 34 }}><PortalIcon name="mon" size={17} /></span>
            <span className="f1"><b>Portal Status</b></span>
            <b style={{ color: activeSession ? '#5ee0a0' : 'var(--mu)' }}>{activeSession ? 'Active ✓' : 'Idle'}</b>
          </div>
          <div className="er" style={{ borderTop: '1px solid var(--ln)', flexWrap: 'wrap', gap: 8 }}>
            <b style={{ marginRight: 'auto', whiteSpace: 'nowrap' }}>Work Mode:</b>
            <button type="button" disabled={!officeId} title={!officeId ? 'No office geofence assigned — using WFH' : undefined} className={`chp ${effectiveWorkMode === 'office' ? 'on' : ''}`} onClick={() => chooseWorkMode('office')}>
              <PortalIcon name="brief" size={14} /> Office
            </button>
            <button type="button" className={`chp ${effectiveWorkMode === 'remote' ? 'on' : ''}`} onClick={() => chooseWorkMode('remote')}>
              <PortalIcon name="home" size={14} /> Remote / WFH
            </button>
            {!activeSession && (
              <small style={{ flexBasis: '100%' }}>
                {effectiveWorkMode === 'office'
                  ? 'Office: inside office hours your location must be inside the office geofence to clock in and track.'
                  : wfhApprovedNow
                    ? 'Remote / WFH: your WFH approval covers right now, so Remote/WFH is selected — no office location needed.'
                    : 'Remote / WFH: inside office hours this needs an approved WFH request covering right now, otherwise clock-in/tracking is blocked. After office hours, work from anywhere counts as overtime.'}
              </small>
            )}
          </div>
        </section>

        <section className="c">
          <div className="hd">
            <h3>
              <span style={{ display: 'inline-flex', gap: 9, alignItems: 'center' }}>
                <span style={{ color: 'var(--a)', display: 'inline-flex' }}><PortalIcon name="clock" size={20} /></span>
                Workday Timer
              </span>
            </h3>
            <span className="pill" style={{ '--c': workdayTimerColor } as CSSProperties}>
              <i />{workdayTimerStatus}
            </span>
          </div>
          <div style={{ display: 'flex', gap: 14, alignItems: 'center', flexWrap: 'wrap' }}>
            <div className="dn" style={{ margin: 0, width: 124, height: 124, flex: 'none' }}>
              <svg viewBox="0 0 120 120" width="100%" height="100%">
                <circle cx="60" cy="60" r="52" fill="none" stroke="var(--tk)" strokeWidth="9" />
                <circle
                  cx="60"
                  cy="60"
                  r="52"
                  fill="none"
                  stroke="var(--a)"
                  strokeWidth="9"
                  strokeLinecap="round"
                  strokeDasharray={`${(ringCircumference * timerProgressRatio).toFixed(1)} ${ringCircumference}`}
                />
              </svg>
              <div className="dc">
                <small>Elapsed Time</small>
                <b style={{ fontSize: 17 }}>{formatSecondsClock(workdayElapsedSeconds)}</b>
                <small>of {formatSecondsClock(targetWorkdaySeconds)} shift</small>
              </div>
            </div>
            <div className="f1" style={{ minWidth: 118 }}>
              <small>Task tracking</small>
              <b style={{ display: 'block', marginBottom: 8 }}>{activeProjectName}</b>
              <small>Current Task</small>
              <b style={{ display: 'block' }}>{activeTaskName}</b>
            </div>
          </div>
          <div className="etb">
            <button
              type="button"
              className="xb"
              disabled={!isTaskTimerRunning || timerMutation.isPending}
              onClick={() => timerMutation.mutate('pause')}
            >
              Pause task
            </button>
            <Link className="xb" to="/tasks">Switch Task</Link>
            <button
              type="button"
              className="xb"
              disabled={!isTaskTimerRunning || timerMutation.isPending}
              onClick={() => timerMutation.mutate('stop')}
            >
              Stop task
            </button>
            <button
              type="button"
              className="xb d"
              disabled={!activeSession || sessionActionMutation.isPending}
              onClick={requestClockOut}
            >
              <PortalIcon name="ok" size={15} /> End Work
            </button>
          </div>
          <small style={{ display: 'block', marginTop: 10 }}>Workday time starts at clock-in and pauses during breaks. Task time is tracked separately; start or resume task tracking from Tasks when ready.</small>
        </section>

        <section className="c">
          <div className="hd">
            <h3>
              <span style={{ display: 'inline-flex', gap: 9, alignItems: 'center' }}>
                <span style={{ color: 'var(--a)', display: 'inline-flex' }}><PortalIcon name="cup" size={20} /></span>
                Break
              </span>
            </h3>
            {activeBreak && <span className="pill" style={{ '--c': '#2f80c4' } as CSSProperties}><i />Active</span>}
          </div>
          <div className="gv" style={{ margin: '10px 0 14px' }}>
            <small>Break Time</small>
            <b style={{ fontSize: 24 }}>{formatSecondsClock(displayBreakSeconds)} / {formatSecondsClock(breakAllowed * 60)}</b>
          </div>
          <span className="bar"><i style={{ width: `${breakPercent}%` }} /></span>
          <div className="etb" style={{ gridTemplateColumns: '1fr', marginTop: 18 }}>
            <button
              type="button"
              className="xb p"
              disabled={!activeSession || !desktopReady || Boolean(activeBreak) || sessionActionMutation.isPending}
              title={!desktopReady ? desktopReadinessMessage : undefined}
              onClick={() => sessionActionMutation.mutate({ kind: 'break-start' })}
            >
              Start Break
            </button>
            <button
              type="button"
              className="xb"
              disabled={!activeBreak || sessionActionMutation.isPending}
              onClick={() => sessionActionMutation.mutate({ kind: 'break-end' })}
            >
              End Break
            </button>
          </div>
          {activeBreak && <small style={{ display: 'block', marginTop: 10 }}>Clocking out now will close this break and end the work session together.</small>}
        </section>

        <section className="c">
          <div className="hd">
            <h3>
              <span style={{ display: 'inline-flex', gap: 9, alignItems: 'center' }}>
                <span style={{ color: 'var(--a)', display: 'inline-flex' }}><PortalIcon name="cal" size={20} /></span>
                Work Activity Mode
              </span>
            </h3>
          </div>
          <div className="etb" style={{ marginTop: 0 }}>
            <button
              type="button"
              className={`xt ${activityMode === 'SYSTEM_WORK' ? 'on' : ''}`}
              disabled={!desktopReady || workModeMutation.isPending || Boolean(activeBreak) || (Boolean(activeSession) && currentWorkModeQuery.data?.data?.mode === 'SYSTEM_WORK')}
              title={!desktopReady ? desktopReadinessMessage : undefined}
              onClick={() => workModeMutation.mutate('SYSTEM_WORK')}
            >
              <PortalIcon name="mon" size={22} />
              <div>System Work</div>
              <small>EEV tracking will run</small>
            </button>
            <button
              type="button"
              className={`xt ${activityMode === 'NON_SYSTEM_WORK' ? 'on' : ''}`}
              disabled={!desktopReady || workModeMutation.isPending || Boolean(activeBreak) || (Boolean(activeSession) && currentWorkModeQuery.data?.data?.mode === 'NON_SYSTEM_WORK')}
              title={!desktopReady ? desktopReadinessMessage : undefined}
              onClick={() => workModeMutation.mutate('NON_SYSTEM_WORK')}
            >
              <PortalIcon name="clip" size={22} />
              <div>Non-System Work</div>
              <small>No tracking — manual time</small>
            </button>
          </div>
          <small style={{ display: 'block', marginTop: 10 }}>
            {activityMode === 'SYSTEM_WORK'
              ? 'System Work selected: after clock-in, EEV Desktop tracking (active/idle) will run automatically.'
              : 'Non-System Work selected: EEV tracking will NOT run; this time is recorded as manual Non-System Work. Switch to System Work to track.'}
          </small>
          <div className="ch" style={{ marginTop: 12, fontSize: 12, borderRadius: 14 }}>
            {desktopReady ? (
              <div>
                <b>Desktop ({presenceDevice?.device_name ?? 'EEV Workforce Desktop'})</b>: Connected · {activeSession ? formatEnumText(activityMode.toLowerCase()) : 'Ready to clock in'}
                {presenceDevice?.work_state ? <> · {formatEnumText(presenceDevice.work_state)}</> : null}
                {liveProductivityPct !== null ? <span style={{ color: '#5ee0a0', fontWeight: 700 }}> · {liveProductivityPct}% observed input</span> : null}
              </div>
            ) : (
              <div>
                <b>Desktop not connected</b>: {desktopBlock ? `${desktopBlock.title}. ${desktopBlock.next}` : 'EEV Workforce Desktop must be installed, paired, open, and connected before either work mode can clock in.'}
              </div>
            )}
            <small style={{ display: 'block', marginTop: 6 }}>Both tracked and manual activity require an active paired EEV desktop with a fresh server heartbeat.</small>
          </div>
        </section>
      </div>

      {/* Row 2: Work Summary | TCR | Activity Breakdown | Weekly Hours */}
      <div className="e4">
        <section className="c">
          <div className="hd">
            <h3>
              <span style={{ display: 'inline-flex', gap: 9, alignItems: 'center' }}>
                <span style={{ color: 'var(--a)', display: 'inline-flex' }}><PortalIcon name="doc" size={20} /></span>
                Work Summary <small>(End of Day)</small>
              </span>
            </h3>
          </div>
          <textarea
            className="esum"
            maxLength={1000}
            placeholder="Summarize completed work, pending tasks, and blockers for today…"
            value={summaryText}
            onChange={(e) => setSummaryDraft(e.target.value)}
          />
          <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginTop: 10, gap: 8, flexWrap: 'wrap' }}>
            <small>{summaryText.length} / 1,000</small>
            <span style={{ display: 'flex', gap: 8 }}>
              <button
                type="button"
                className="xb"
                disabled={!latestSession || workSummaryMutation.isPending}
                onClick={() => workSummaryMutation.mutate(false)}
              >
                <PortalIcon name="doc" size={14} /> Save Draft
              </button>
              <button
                type="button"
                className="xb p"
                disabled={!latestSession || workSummaryMutation.isPending || summaryText.trim().length === 0}
                onClick={() => workSummaryMutation.mutate(true)}
              >
                <PortalIcon name="plane" size={14} /> Submit
              </button>
            </span>
          </div>
        </section>

        <section className="c">
          <div className="hd">
            <h3>
              <span style={{ display: 'inline-flex', gap: 9, alignItems: 'center' }}>
                <span style={{ color: 'var(--a)', display: 'inline-flex' }}><PortalIcon name="doc" size={20} /></span>
                TCR – Daily Work Log
              </span>
            </h3>
          </div>
          <div className="er">
            <span className="kt2" style={{ width: 34, height: 34 }}><PortalIcon name="clock" size={17} /></span>
            <span className="f1"><b>Allocated Time</b></span>
            <b>{formatMinutesCompact(allocatedMin)}</b>
          </div>
          <div className="er">
            <span className="kt2" style={{ width: 34, height: 34 }}><PortalIcon name="clock" size={17} /></span>
            <span className="f1"><b>Unallocated Time</b></span>
            <b>{formatMinutesCompact(unallocatedMin)}</b>
          </div>
          <div className="er">
            <b className="f1">TCR Status</b>
            <span className="pill" style={{ '--c': '#d98a1f' } as CSSProperties}><i />{tcrStatusLabel}</span>
          </div>
          <div className="etb">
            <Link className="xb" to="/tcr"><PortalIcon name="doc" size={14} /> Edit TCR</Link>
            <Link className="xb p" to="/tcr"><PortalIcon name="plane" size={14} /> Open TCR</Link>
          </div>
        </section>

        <section className="c">
          <div className="hd">
            <div>
              <h3>
                <span style={{ display: 'inline-flex', gap: 9, alignItems: 'center' }}>
                  <span style={{ color: 'var(--a)', display: 'inline-flex' }}><PortalIcon name="bars" size={20} /></span>
                  <span>Activity Breakdown</span>
                </span>
              </h3>
              <small>Electron observed activity; productivity counts policy-counted time after approved exclusions — policy status is shown separately</small>
            </div>
            {breakdownProductivityPct !== null && (
              <span className="pill" style={{ '--c': breakdownProductivityPct >= 75 ? '#1f9d63' : '#d98a1f' } as CSSProperties}>
                <i />{breakdownProductivityPct}% Productive
              </span>
            )}
          </div>
          <small style={{ display: 'block', marginBottom: 8, opacity: 0.75 }}>
            {liveStatus === 'live' ? '● Live updates — numbers refresh as activity arrives' : 'Auto-refresh every 10s · live stream reconnecting'}
          </small>
          {currentIdleSeconds !== null && (
            <p
              role="alert"
              style={{
                margin: '0 0 10px', padding: '8px 10px', borderRadius: 10,
                background: 'rgba(217, 138, 31, 0.14)', border: '1px solid #d98a1f',
                color: '#a66a13', fontSize: 13, lineHeight: 1.5,
              }}
            >
              <b>Currently idle</b> — no keyboard/mouse input for {fmtSecOrMin(currentIdleSeconds)} ({currentIdleSeconds}s).
              {' '}Idle today so far: {fmtSecOrMin(Math.max(idleSec, currentIdleSeconds))}.
            </p>
          )}
          <DonutChart
            compact
            totalLabel={fmtSecOrMin(totalBreakDownSec)}
            subtitle="Total Tracked"
            segments={[
              { label: 'System Active', value: sysSec, color: '#1fb89a', displayValue: `${pctOf(sysSec)}% · ${fmtSecOrMin(sysSec)}` },
              { label: 'Idle', value: idleSec, color: '#d98a1f', displayValue: `${pctOf(idleSec)}% · ${fmtSecOrMin(idleSec)}` },
              { label: 'Non-System', value: nonSysSec, color: '#2f80c4', displayValue: `${pctOf(nonSysSec)}% · ${fmtSecOrMin(nonSysSec)}` },
              { label: 'Break', value: brkSec, color: '#e0644b', displayValue: `${pctOf(brkSec)}% · ${fmtSecOrMin(brkSec)}` },
              { label: 'Offline/Unverified', value: offSec, color: '#7d8f89', displayValue: `${pctOf(offSec)}% · ${fmtSecOrMin(offSec)}` },
            ]}
          />
          {/* Productive Hours — Login − Counted idle − Break (audit #12). Unverified time is shown, never hidden. */}
          <div style={{ marginTop: 14, paddingTop: 12, borderTop: '1px solid var(--ln)' }}>
            <div className="gv" style={{ margin: 0 }}>
              <small>Productive Hours · Login − Counted idle − Break</small>
              <b style={{ fontSize: 24 }}>{productiveHoursLabel}</b>
              <small>{formatSecondsClock(grossSec)} − {formatSecondsClock(countedIdleSec)} − {formatSecondsClock(formulaBreakSec)} = {formatSecondsClock(productiveSec)} ({productiveSec}s)</small>
              {countedIdleDiffersFromObserved && (
                <small style={{ display: 'block' }}>
                  Counted idle excludes approved/policy-excluded time; observed idle {formatSecondsClock(idleSec)}
                </small>
              )}
            </div>
            <div className="er" style={{ marginTop: 8 }}>
              <span className="f1"><b>Verified productive</b><small>Productive Hours − unverified time</small></span>
              <b>{formatSecondsClock(verifiedProductiveSec)} ({verifiedProductiveSec}s)</b>
            </div>
            <div className="er">
              <span className="f1"><b>Unverified</b><small>included in Productive Hours, excluded from Verified productive</small></span>
              <b>{formatSecondsClock(unknownSec)} ({unknownSec}s)</b>
            </div>
            {systemLockSec !== null && (
              <div className="er">
                <span className="f1"><b>System lock</b></span>
                <b>{formatSecondsClock(systemLockSec)} ({systemLockSec}s)</b>
              </div>
            )}
            {idleAdjustmentSec !== null && idleAdjustmentSec !== 0 && (
              <div className="er">
                <span className="f1"><b>Idle adjustment</b><small>manual, by Admin</small></span>
                <b>{idleAdjustmentSec > 0 ? '+' : '−'}{formatSecondsClock(Math.abs(idleAdjustmentSec))}</b>
              </div>
            )}
          </div>
          {policyUnverifiedSec > 0 && (
            <p role="status" style={{ margin: '10px 4px 0', color: '#a66a13', fontSize: 12, lineHeight: 1.5 }}>
              EEV observed {fmtSecOrMin(sysSec)} active and {fmtSecOrMin(idleSec)} idle. HRMS has not counted {fmtSecOrMin(policyUnverifiedSec)} under attendance policy
              {policyExclusionReasonLabels.length > 0 ? ` (${policyExclusionReasonLabels.join(', ')}).` : '.'}
            </p>
          )}
        </section>

        <section className="c">
          <div className="hd">
            <h3>
              <span style={{ display: 'inline-flex', gap: 9, alignItems: 'center' }}>
                <span style={{ color: 'var(--a)', display: 'inline-flex' }}><PortalIcon name="cal" size={20} /></span>
                Weekly Hours / Attendance
              </span>
            </h3>
            <small>Total: <b>{formatMinutesCompact(weeklyTotalMins)}</b></small>
          </div>
          <WeeklyHoursBars days={weeklyBars} />
          {weeklyScore !== null && (
            <p style={{ marginTop: 10 }}>Weekly productivity score: <b>{weeklyScore.score}%</b>
              {weeklyScore.weekStart && weeklyScore.weekEnd ? <small> ({weeklyScore.weekStart} – {weeklyScore.weekEnd})</small> : null}
              {weeklyScore.previousScore !== null ? <small> · last week {weeklyScore.previousScore}% ({weeklyScore.score - weeklyScore.previousScore > 0 ? '+' : ''}{weeklyScore.score - weeklyScore.previousScore} pts)</small> : null}
              <br />
              <small>
                {weeklyScore.productiveSeconds !== null ? <>Productive {formatSecondsClock(weeklyScore.productiveSeconds)}</> : null}
                {weeklyScore.idleSeconds !== null ? <> · Idle {formatSecondsClock(weeklyScore.idleSeconds)}</> : null}
                {weeklyScore.activeSeconds !== null ? <> · Active {formatSecondsClock(weeklyScore.activeSeconds)}</> : null}
                {weeklyScore.workedDays !== null ? <> · {weeklyScore.workedDays} worked {weeklyScore.workedDays === 1 ? 'day' : 'days'}</> : null}
              </small>
            </p>
          )}
          <Link className="vd-link" to="/monthly-analytics">Monthly analytics →</Link>
        </section>
      </div>

      {/* Row 3: Quick Actions | Meetings & Tasks Queue | Notifications & Approval Updates */}
      <div className="e3">
        <section className="c">
          <div className="hd">
            <h3>
              <span style={{ display: 'inline-flex', gap: 9, alignItems: 'center' }}>
                <span style={{ color: 'var(--a)', display: 'inline-flex' }}><PortalIcon name="bolt" size={20} /></span>
                Quick Actions
              </span>
            </h3>
          </div>
          <div className="r" style={{ gridTemplateColumns: 'repeat(2,minmax(0,1fr))', margin: 0 }}>
            {[
              { label: 'Leave Request', icon: 'cal' as const, to: '/leave' },
              { label: 'Overtime Request', icon: 'clock' as const, to: '/overtime' },
              { label: 'Official Duty', icon: 'brief' as const, to: '/on-duty' },
              { label: 'WFH Request', icon: 'home' as const, to: '/wfh' },
            ].map((q) => (
              <Link
                key={q.label}
                to={q.to}
                className="qa"
                style={{ flexDirection: 'column', textAlign: 'center', justifyContent: 'center', gap: 8 }}
              >
                <span className="ic"><PortalIcon name={q.icon} size={20} /></span>
                <b>{q.label}</b>
              </Link>
            ))}
          </div>
        </section>

        <section className="c">
          <div className="hd">
            <h3>
              <span style={{ display: 'inline-flex', gap: 9, alignItems: 'center' }}>
                <span style={{ color: 'var(--a)', display: 'inline-flex' }}><PortalIcon name="cal" size={20} /></span>
                Meetings &amp; Tasks Queue
              </span>
            </h3>
            <Link className="vd-link" to={queueTab === 'meetings' ? '/meetings' : '/tasks'}>View All →</Link>
          </div>
          <div className="sg" style={{ marginBottom: 10, width: '100%' }}>
            <button type="button" style={{ flex: 1 }} className={queueTab === 'meetings' ? 'on' : ''} onClick={() => setQueueTab('meetings')}>
              Meetings ({meetingsList.length})
            </button>
            <button type="button" style={{ flex: 1 }} className={queueTab === 'tasks' ? 'on' : ''} onClick={() => setQueueTab('tasks')}>
              Tasks ({pendingTasks.length})
            </button>
          </div>
          {queueTab === 'meetings' ? (
            meetingsList.length === 0 ? (
              <p className="dashboard-empty">No upcoming or recent meetings scheduled in this window.</p>
            ) : (
              meetingsList.slice(0, 4).map((m, i) => (
                <div className="li" key={`${m.title ?? 'meeting'}-${i}`} style={{ gridTemplateColumns: 'auto 1fr auto' }}>
                  <span className="kt2" style={{ width: 34, height: 34 }}><PortalIcon name="cal" size={16} /></span>
                  <span>
                    <b>{m.title ?? 'Scheduled meeting'}</b>
                    <small>{m.starts_at_utc ? formatTimestamp(m.starts_at_utc) : 'Time scheduled'}</small>
                  </span>
                  <Link className="chp" to="/meetings">Open</Link>
                </div>
              ))
            )
          ) : pendingTasks.length === 0 ? (
            <p className="dashboard-empty">No pending assigned project tasks at the moment.</p>
          ) : (
            pendingTasks.slice(0, 4).map((t, i) => (
              <div className="li" key={`${t.id ?? i}`} style={{ gridTemplateColumns: 'auto 1fr auto' }}>
                <span className="kt2" style={{ width: 34, height: 34 }}><PortalIcon name="task" size={16} /></span>
                <span>
                  <b>{t.title ?? 'Assigned task'}</b>
                  <small>{projectMap.get(Number(t.project_id ?? 0)) ?? 'Project'} · {formatEnumText(String(t.effective_status ?? 'open'))}</small>
                </span>
                <Link className="chp" to="/tasks">Open</Link>
              </div>
            ))
          )}
        </section>

        <section className="c">
          <div className="hd">
            <h3>
              <span style={{ display: 'inline-flex', gap: 9, alignItems: 'center' }}>
                <span style={{ color: 'var(--a)', display: 'inline-flex' }}><PortalIcon name="bell" size={20} /></span>
                Notifications &amp; Updates
              </span>
            </h3>
            <Link className="vd-link" to="/notifications">View All →</Link>
          </div>
          {notificationsList.length === 0 && pendingReqItems.length === 0 ? (
            <p className="dashboard-empty">
              {unread > 0 ? `${unread} unread update(s) in Notifications.` : 'You are all caught up — no pending alerts.'}
            </p>
          ) : (
            <>
              {pendingReqItems.map((req) => (
                <div className="li" key={req.label} style={{ '--c': req.color } as CSSProperties}>
                  <span className="dot"><i /></span>
                  <span><b>{req.label}</b></span>
                  <span className="cnt">{req.count}</span>
                </div>
              ))}
              {notificationsList.slice(0, 4).map((n, idx) => {
                const payloadData = asRecord(n.data);
                const msg = String(n.title ?? payloadData.title ?? n.message ?? payloadData.message ?? n.body ?? 'Workspace notification');
                return (
                  <div className="li" key={`${n.id ?? idx}`} style={{ '--c': n.read_at ? '#7d8f89' : '#1f9d63' } as CSSProperties}>
                    <span className="dot"><i /></span>
                    <span>
                      <b>{msg}</b>
                      {n.created_at ? <small>{formatTimestamp(n.created_at)}</small> : null}
                    </span>
                    <small>{n.read_at ? 'Read' : 'New'}</small>
                  </div>
                );
              })}
            </>
          )}
        </section>
      </div>

      {/* PRD Row: Leave Balance & Holidays + Assigned Projects, Notices & Performance */}
      <div className="g2" style={{ marginTop: 14 }}>
        <section className="c">
          <div className="hd">
            <h3>
              <span style={{ display: 'inline-flex', gap: 9, alignItems: 'center' }}>
                <span style={{ color: 'var(--a)', display: 'inline-flex' }}><PortalIcon name="cal" size={20} /></span>
                Leave Balance &amp; Holidays
              </span>
            </h3>
            <Link className="vd-link" to="/leave">Apply Leave →</Link>
          </div>
          {leaveBalancesQuery.isError ? (
            <div role="alert" className="status error" style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 8 }}>
              <span>Leave balances unavailable.</span>
              <button type="button" className="secondary-button" onClick={() => void leaveBalancesQuery.refetch()}>Retry</button>
            </div>
          ) : leaveBalancesList.length === 0 ? (
            <p className="dashboard-empty">No leave balance records available yet.</p>
          ) : (
            leaveBalancesList.slice(0, 5).map((b, idx) => (
              <div className="li" key={`lb-${idx}`} style={{ '--c': '#2f80c4' } as CSSProperties}>
                <span className="dot"><i /></span>
                <span>
                  <b>{String(b.leave_type_name ?? b.leave_type_code ?? b.name ?? 'Leave')}</b>
                  <small>Used: {String(b.used_days ?? 0)} · Pending: {String(b.pending_days ?? 0)}</small>
                </span>
                <span className="cnt">{String(b.available_days ?? b.closing_balance ?? 0)}d</span>
              </div>
            ))
          )}
          <div style={{ marginTop: 12, paddingTop: 10, borderTop: '1px solid var(--border-subtle, rgba(255,255,255,0.08))' }}>
            <div className="hd" style={{ marginBottom: 6 }}>
              <strong style={{ fontSize: '0.88rem' }}>Upcoming Holidays</strong>
              <Link className="vd-link" to="/leave-calendar">Calendar →</Link>
            </div>
            {holidaysList.length === 0 ? (
              <p className="dashboard-empty">No upcoming holidays scheduled.</p>
            ) : (
              holidaysList.map((h, idx) => (
                <div className="li" key={`hol-${idx}`} style={{ '--c': '#1f9d63' } as CSSProperties}>
                  <span className="dot"><i /></span>
                  <span>
                    <b>{String(h.name ?? h.title ?? 'Holiday')}</b>
                    <small>{String(h.holiday_date ?? h.date ?? '')}</small>
                  </span>
                </div>
              ))
            )}
          </div>
        </section>

        <section className="c">
          <div className="hd">
            <h3>
              <span style={{ display: 'inline-flex', gap: 9, alignItems: 'center' }}>
                <span style={{ color: 'var(--a)', display: 'inline-flex' }}><PortalIcon name="doc" size={20} /></span>
                Projects, Notices &amp; Performance
              </span>
            </h3>
            <Link className="vd-link" to="/policies">Policies &amp; Notices →</Link>
          </div>
          {assignedProjectsList.length === 0 ? (
            <p className="dashboard-empty">No active projects allocated.</p>
          ) : (
            assignedProjectsList.slice(0, 3).map((p, idx) => (
              <div className="li" key={`proj-${p.project_id ?? idx}`} style={{ '--c': '#2f80c4' } as CSSProperties}>
                <span className="dot"><i /></span>
                <span>
                  <b>{p.name ?? 'Assigned Project'}</b>
                  {p.project_code ? <small>{p.project_code}</small> : null}
                </span>
                <Link className="chp" to="/tasks">Tasks</Link>
              </div>
            ))
          )}
          {noticesList.slice(0, 2).map((n, idx) => (
            <div className="li" key={`notice-${n.id ?? idx}`} style={{ '--c': '#d98a1f' } as CSSProperties}>
              <span className="dot"><i /></span>
              <span>
                <b>Notice: {String(n.title ?? n.subject ?? 'Company Notice')}</b>
                {n.expires_on ? <small>Deadline: {String(n.expires_on)}</small> : null}
              </span>
              <Link className="chp" to="/policies">Read</Link>
            </div>
          ))}
          <div className="li" style={{ '--c': '#1f9d63' } as CSSProperties}>
            <span className="dot"><i /></span>
            <span>
              <b>KPI Performance</b>
              <small>KPI rules pending Director approval — not live scoring yet</small>
            </span>
          </div>
          {performanceRecordsList.length > 0 && performanceRecordsList.slice(0, 2).map((rec, idx) => (
            <div className="li" key={`perf-${rec.id ?? idx}`} style={{ '--c': '#8b6fd1' } as CSSProperties}>
              <span className="dot"><i /></span>
              <span>
                <b>{formatEnumText(String(rec.plan_type ?? 'Performance'))} · {formatEnumText(String(rec.status ?? 'active'))}</b>
                {rec.review_on ? <small>Review: {String(rec.review_on)}</small> : null}
              </span>
            </div>
          ))}
        </section>
      </div>
    </div>
  );
}
