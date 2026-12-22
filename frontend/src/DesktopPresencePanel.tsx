import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ApiError, api } from './api';
import { fetchLiveWebSocketToken, realtimeTransportLabel, useRealtimeLiveUpdates } from './liveWebSocket';
import { formatEnumText } from './format';

type PresenceRow = {
  employee_id: number;
  employee_name: string;
  device_name: string | null;
  connection_state: 'online' | 'offline' | 'unknown';
  work_state: string;
  last_heartbeat_at_utc: string | null;
};
type PresencePayload = { data?: PresenceRow[]; meta?: { server_time_utc?: string } };

const workLabels: Record<string, string> = {
  system_active: 'System Work · input observed', system_idle: 'System Work · idle',
  break: 'On break', non_system_work: 'Non-System Work', unknown: 'Unknown',
};

function heartbeatAge(timestamp: string | null, serverTime: string | undefined): string {
  const time = timestamp ? Date.parse(timestamp) : NaN;
  const serverMillis = serverTime ? Date.parse(serverTime) : NaN;
  if (!Number.isFinite(time)) return 'No heartbeat received';
  if (!Number.isFinite(serverMillis)) return 'Age unavailable';
  const seconds = Math.max(0, Math.floor((serverMillis - time) / 1000));
  return seconds < 60 ? `${seconds}s ago` : `${Math.floor(seconds / 60)}m ago`;
}

export function DesktopPresencePanel({ enabled = true }: { enabled?: boolean }) {
  const client = useQueryClient();
  // Real-time updates: WebSocket first when VITE_REALTIME_WS_URL is set,
  // otherwise the SSE feed (useLiveUpdates) — the 15s polling below stays
  // as the fallback when the stream is down. With no WS URL configured
  // this behaves exactly as before (SSE default).
  const { transport } = useRealtimeLiveUpdates(client, [['desktop-presence-dashboard']], {
    enabled,
    wsUrl: import.meta.env.VITE_REALTIME_WS_URL as string | undefined,
    getToken: fetchLiveWebSocketToken,
  });
  const query = useQuery({
    queryKey: ['desktop-presence-dashboard'],
    queryFn: () => api<PresencePayload>('/api/v1/desktop/presence?per_page=100'),
    enabled,
    retry: false,
    refetchInterval: (q) => (q.state.error instanceof ApiError && q.state.error.status === 426 ? false : 15_000),
    refetchIntervalInBackground: false,
  });
  const rows = Array.isArray(query.data?.data) ? query.data.data : [];
  const refreshedAt = query.dataUpdatedAt;
  return <section className="glass-card employee-data-card role-dashboard-card" aria-live="polite">
    <h2>Desktop connectivity</h2>
    {!enabled ? <p className="dashboard-empty">Desktop status is unavailable for this workspace.</p>
      : query.isPending ? <p role="status" className="dashboard-empty">Loading authorized desktop status…</p>
        : query.isError ? <p role="alert" className="status error">{query.error instanceof ApiError && query.error.status === 426 ? 'Live desktop telemetry requires an HTTPS connection.' : 'Desktop status could not be refreshed for this workspace.'}</p>
          : rows.length === 0 ? <p className="dashboard-empty">No active paired desktop devices are in this authorized scope.</p>
            : <div className="employee-table-wrap"><table><thead><tr><th>Employee</th><th>Connection</th><th>Work state</th><th>Last heartbeat</th></tr></thead>
              <tbody>{rows.map((row) => <tr key={`${row.employee_id}:${row.device_name ?? 'device'}`}>
                <td>{row.employee_name}{row.device_name ? ` · ${row.device_name}` : ''}</td>
                <td><span className={`role-field role-status-badge ${row.connection_state === 'online' ? 'status-active' : row.connection_state === 'offline' ? 'status-rejected' : 'status-draft'}`}>{row.connection_state}</span></td>
                <td>{workLabels[row.work_state] ?? formatEnumText(row.work_state)}</td>
                <td>{heartbeatAge(row.last_heartbeat_at_utc, query.data?.meta?.server_time_utc)}</td>
              </tr>)}</tbody></table></div>}
    {enabled && query.data && refreshedAt > 0 && <p className="status">{transport === 'websocket' || transport === 'sse' ? <><span className="anim-live-dot" aria-hidden="true">●</span> {realtimeTransportLabel(transport)}</> : 'Refreshed'} {new Date(refreshedAt).toLocaleTimeString()}{transport === 'websocket' || transport === 'sse' ? ' · refreshes as activity arrives.' : ' · updates every 15 seconds.'}</p>}
    {query.isError && enabled && <div className="role-action-row"><button className="secondary-button" onClick={() => void query.refetch()}>Retry</button></div>}
  </section>;
}
