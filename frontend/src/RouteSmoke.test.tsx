// @vitest-environment jsdom
//
// Route render smoke coverage (production sweep round 2).
//
// Every portal page is rendered through the REAL App shell + router
// (not the page component in isolation), once per role that can reach
// it, with the API mocked at the fetch boundary. Two server states:
//
//   1. empty     — a brand-new company: every list is empty, every
//                  object payload is its empty form. Catches
//                  white-screens and broken empty states, the first
//                  thing a new tenant sees.
//   2. populated — every list returns one rich generic record, so
//                  row-rendering code executes. Catches unguarded
//                  fields leaking "undefined"/"NaN"/"Invalid Date".
//   3. error     — every page-data endpoint returns HTTP 500. Catches
//                  crashes in error paths (a page must show its error
//                  state, never blank the portal).
// Plus the public auth routes and the app-level states (initial
// setup, workspace selection, onboarding gate).
//
// The route list comes from `navigation` in navigation.ts (the same table the
// sidebar and <Routes> are built from), so a new page added there is
// automatically smoke-tested here; the enumeration test below pins the
// exact counts so silent route loss is also caught.
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { App } from './App';
import { navigation } from './navigation';
import type { Role } from './workspace';

const ROLES = Object.keys(navigation) as Role[];

// Authenticated role-route combinations from the navigation table.
const NAV_COMBOS = ROLES.flatMap((role) =>
  navigation[role].map((item) => ({ role, label: item.label, path: item.path })),
);
// /onboarding is also routed for roles without a nav entry (candidate
// onboarding workflow); HR/Admin already cover it via navigation.
const EXTRA_COMBOS = (['Employee', 'Team Leader', 'Manager'] as Role[]).map((role) => ({
  role,
  label: 'Onboarding (candidate)',
  path: '/onboarding',
}));
const ALL_COMBOS = [...NAV_COMBOS, ...EXTRA_COMBOS];

function json(payload: unknown, status = 200): Response {
  return new Response(JSON.stringify(payload), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

function currentUserPayload(role: Role) {
  const workspace = { id: 1, name: role, permissions: ['desktop.devices.manage-own'] };
  return {
    data: {
      id: 7,
      name: 'Smoke Tester',
      email: 'smoke@example.com',
      workspaces: [workspace],
      active_workspace: workspace,
      initial_setup_required: false,
      onboarding_stage: 'approved',
      employee: {
        id: 11,
        employee_number: 'EEV-11',
        designation: 'Engineer',
        department: 'Engineering',
        office_id: 1,
        office: 'Head Office',
      },
    },
  };
}

/**
 * Empty-company payloads per endpoint. The default for an unlisted GET
 * is `{ data: [] }` (every list endpoint's empty form); endpoints whose
 * contract is an object are listed explicitly with their empty object.
 */
function emptyPayload(url: string): unknown {
  const path = url.split('?')[0];
  if (path === '/api/v1/notifications/counts') return { data: { unread: 0 } };
  if (path === '/api/v1/desktop/status') {
    return {
      data: {
        connected: true,
        state: 'connected',
        device_id: 24,
        bound_to_current_session: true,
        another_device_connected: false,
        max_age_seconds: 90,
        last_heartbeat_at_utc: new Date().toISOString(),
      },
    };
  }
  if (path === '/api/v1/desktop/devices') {
    return {
      data: [{
        id: 24,
        client_device_uuid: '123e4567-e89b-42d3-a456-426614174000',
        device_name: 'E2V Workforce Windows Desktop',
        status: 'active',
        last_heartbeat_at_utc: new Date().toISOString(),
      }],
    };
  }
  if (path === '/api/v1/me/sessions') {
    return { data: { web_sessions: [], api_tokens: [], desktop_devices: [] } };
  }
  if (path === '/api/v1/me/mfa') {
    // Top-level shape (no data wrapper), incl. grace-nag fields.
    return {
      enabled: false, confirmed_at: null, recovery_codes_remaining: 0,
      required: false, missing: false, enforcement_enabled: false, mfa_enrol_url: null,
    };
  }
  if (path === '/api/v1/onboarding') return { data: { stage: 'approved', review_notes: null } };
  if (path === '/api/v1/office-hours') return { data: null };
  if (path === '/api/v1/dashboard' || path === '/api/v1/admin-dashboard') return { data: {} };
  if (path === '/api/v1/desktop/session-pulse') return { data: { next_pulse_after_seconds: 60 } };
  if (path === '/sanctum/csrf-cookie') return {};
  return { data: [] };
}

/**
 * One rich generic record. List endpoints return `[row]` in the
 * populated scenario so row-rendering code (dates, amounts, statuses,
 * nested names) actually executes — that is where unguarded-field
 * crashes hide. Fields cover the names pages commonly read; a page
 * that needs a field absent here must still not crash (real rows have
 * nullable columns), it may only show its fallback.
 */
function smokeRow(): Record<string, unknown> {
  const today = new Date().toISOString().slice(0, 10);
  const now = new Date().toISOString();
  return {
    id: 1, employee_id: 11, project_id: 5, team_id: 3, department_id: 2,
    office_id: 1, user_id: 7, manager_id: 8, team_leader_id: 9,
    name: 'Smoke Record', employee_name: 'Smoke Tester', full_name: 'Smoke Tester',
    title: 'Smoke title', subject: 'Smoke subject', description: 'Smoke description',
    message: 'Smoke message', reason: 'Smoke reason', notes: 'Smoke notes',
    status: 'pending', state: 'active', type: 'general', category: 'general',
    code: 'SMK-1', employee_number: 'EEV-11', email: 'smoke@example.com',
    designation: 'Engineer', designation_name: 'Engineer',
    department: 'Engineering', department_name: 'Engineering',
    team_name: 'Core Team', project_name: 'Alpha', office_name: 'Head Office',
    manager_name: 'Smoke Manager', reporting_manager_name: 'Smoke Manager',
    work_date: today, date: today, start_date: today, end_date: today,
    from_date: today, to_date: today, joining_date: today, due_date: today,
    created_at: now, updated_at: now, starts_at: now, ends_at: now,
    starts_at_utc: now, ends_at_utc: now, submitted_at: now, read_at: null,
    amount: '1000.00', total: 1, count: 1, percent: 50, percentage: 50,
    allocation_percent: 50, minutes: 60, requested_minutes: 60,
    eligible_minutes: 60, approved_minutes: 60, duration_seconds: 3600,
    worked_seconds: 3600, active_seconds: 3000, idle_seconds: 600,
    unread: 0, is_read: false, is_active: true, is_current: true,
    priority: 'medium', work_mode: 'SYSTEM_WORK', mode: 'SYSTEM_WORK',
    employee: { id: 11, name: 'Smoke Tester', employee_number: 'EEV-11', department: 'Engineering', designation: 'Engineer' },
    project: { id: 5, name: 'Alpha', code: 'PRJ-5', status: 'active' },
    team: { id: 3, name: 'Core Team' },
    department_record: { id: 2, name: 'Engineering' },
    office: { id: 1, name: 'Head Office' },
    user: { id: 7, name: 'Smoke Tester', email: 'smoke@example.com' },
    data: { event_key: 'general', title: 'Smoke title', message: 'Smoke message' },
    entries: [], items: [], records: [], members: [], balances: [],
    permissions: [], roles: [],
  };
}

function populatedPayload(url: string): unknown {
  const path = url.split('?')[0];
  if (path === '/api/v1/me/sessions') {
    return {
      data: {
        web_sessions: [{
          id: 1, type: 'web', status: 'active',
          logged_in_at_utc: new Date().toISOString(),
          ip_address: '203.0.113.7', browser_information: 'Chrome on Windows',
          device_information: 'Windows', is_current: true,
        }],
        api_tokens: [],
        desktop_devices: [{
          id: 24, client_device_uuid: '123e4567-e89b-42d3-a456-426614174000',
          device_name: 'E2V Workforce Windows Desktop', status: 'active',
          last_heartbeat_at_utc: new Date().toISOString(),
        }],
      },
    };
  }
  if (path === '/api/v1/dashboard' || path === '/api/v1/admin-dashboard') {
    const today = new Date().toISOString().slice(0, 10);
    const section = (data: unknown) => ({ availability: 'available', status: 'ready', data });
    return {
      data: {
        sections: {
          workforce: section({ status_counts: { active: 3 }, departments: [{ name: 'Engineering', employee_count: 3 }] }),
          approvals: section({ total: 2, by_category: { leave: 1, tcr: 1 } }),
          attendance_trend: section([{ work_date: today, present: 3, absent: 0 }]),
          work_summaries: section({ submitted_count: 2, pending: 1 }),
          onboarding: section({ status_counts: { approved: 3 } }),
          desktop_connectivity: section({ active_devices: 1 }),
        },
      },
    };
  }
  if (path === '/api/v1/office-hours') {
    return { data: { configured: true, start: '09:00', end: '18:00', timezone: 'Asia/Kolkata', is_after_hours: false } };
  }
  // Object-contract endpoints keep their empty-object form; every
  // other endpoint is treated as a list with one record.
  const empty = emptyPayload(url) as { data?: unknown };
  if (!('data' in empty)) return empty; // top-level object contract (e.g. /me/mfa)
  if (empty.data !== undefined && !Array.isArray(empty.data)) return empty;
  return { data: [smokeRow()], meta: { total: 1, per_page: 50, current_page: 1, last_page: 1 } };
}

type Scenario = 'empty' | 'populated' | 'error' | 'signed-out';

function installFetchMock(role: Role, scenario: Scenario, userOverrides: Record<string, unknown> = {}) {
  const seen: string[] = [];
  vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
    const url = typeof input === 'string' ? input : input.toString();
    seen.push(url);
    const path = url.split('?')[0];
    // Shell-critical endpoints keep working in every scenario: the
    // point is page-data failure, not a dead session.
    if (path === '/api/v1/me') {
      return scenario === 'signed-out'
        ? json({ message: 'Unauthenticated.' }, 401)
        : json({ data: { ...currentUserPayload(role).data, ...userOverrides } });
    }
    if (path === '/api/v1/notifications/counts'
      || path === '/api/v1/desktop/status'
      || path === '/api/v1/desktop/devices'
      || path === '/sanctum/csrf-cookie') {
      return json(emptyPayload(url));
    }
    if (scenario === 'error') return json({ message: 'Smoke-test server failure.' }, 500);
    if (scenario === 'populated') return json(populatedPayload(url));
    return json(emptyPayload(url));
  });
  return seen;
}

async function renderRoute(role: Role, path: string, scenario: Scenario, userOverrides: Record<string, unknown> = {}) {
  installFetchMock(role, scenario, userOverrides);
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false, refetchOnWindowFocus: false } },
  });
  const view = render(
    <MemoryRouter initialEntries={[path]}>
      <QueryClientProvider client={queryClient}>
        <App />
      </QueryClientProvider>
    </MemoryRouter>,
  );
  // Wait until the shell + lazy page chunk have mounted and every
  // mocked query has settled, so post-data renders (and any crash they
  // trigger) have flushed before assertions run.
  await waitFor(() => {
    const main = view.container.querySelector('main');
    expect(main, 'portal <main> should mount').toBeTruthy();
    expect(main!.textContent ?? '').not.toContain('Loading workspace page');
    expect((main!.textContent ?? '').trim().length).toBeGreaterThan(0);
    expect(queryClient.isFetching()).toBe(0);
  }, { timeout: 10_000, interval: 10 });
  // Pages with plain useEffect fetches (not react-query) settle a tick
  // later; give them one macrotask, then re-check nothing is fetching.
  await new Promise((resolve) => { setTimeout(resolve, 0); });
  await waitFor(() => expect(queryClient.isFetching()).toBe(0), { timeout: 10_000, interval: 10 });
  return view;
}

function expectNoCrash(container: HTMLElement, role: Role, path: string) {
  const main = container.querySelector('main');
  expect(main, `${role} ${path}: <main> missing (white screen)`).toBeTruthy();
  const text = (main!.textContent ?? '').trim();
  expect(text.length, `${role} ${path}: <main> rendered empty (white screen)`).toBeGreaterThan(0);
  // ErrorBoundary fallback means the page threw during render.
  expect(text, `${role} ${path}: ErrorBoundary fallback shown`).not.toContain('could not be displayed');
  expect(text, `${role} ${path}: route fell through to catch-all`).not.toContain('Page unavailable');
  expect(text, `${role} ${path}: route fell through to catch-all`).not.toContain('This page is not part of the active workspace');
  // A nav page must render its module, not the "not available" stub.
  expect(text, `${role} ${path}: module-unavailable stub rendered`).not.toContain('This module is not available for the current workspace');
  // Leaked JS artefacts mean a field was rendered without a guard.
  for (const artefact of ['undefined', 'NaN', 'Invalid Date', '[object Object]']) {
    expect(text, `${role} ${path}: leaked "${artefact}" into the page`).not.toContain(artefact);
  }
}

describe('route enumeration', () => {
  it('pins the exact route table: 48 unique paths, 132 role-route combos', () => {
    const uniquePaths = [...new Set(NAV_COMBOS.map((combo) => combo.path))].sort();
    expect(uniquePaths).toHaveLength(48);
    expect(NAV_COMBOS).toHaveLength(132);
    expect(ALL_COMBOS).toHaveLength(135);
    expect(Object.fromEntries(ROLES.map((role) => [role, navigation[role].length]))).toEqual({
      Employee: 25,
      'Team Leader': 19,
      Manager: 24,
      HR: 28,
      Admin: 36,
    });
    // No role may list the same path twice (duplicate <Route> keys).
    for (const role of ROLES) {
      const paths = navigation[role].map((item) => item.path);
      expect(new Set(paths).size, `${role} has duplicate nav paths`).toBe(paths.length);
    }
  });
});

describe('route render smoke — empty company (all lists empty)', () => {
  beforeEach(() => { window.localStorage.clear(); window.sessionStorage.clear(); });
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  it.each(ALL_COMBOS)('$role $path ($label) renders without crashing', async ({ role, path }) => {
    const view = await renderRoute(role, path, 'empty');
    expectNoCrash(view.container, role, path);
  }, 20_000);
});

describe('route render smoke — populated lists (one record each)', () => {
  beforeEach(() => { window.localStorage.clear(); window.sessionStorage.clear(); });
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  it.each(ALL_COMBOS)('$role $path ($label) renders records without crashing', async ({ role, path }) => {
    const view = await renderRoute(role, path, 'populated');
    expectNoCrash(view.container, role, path);
  }, 20_000);
});

describe('route render smoke — page API failing (HTTP 500)', () => {
  beforeEach(() => { window.localStorage.clear(); window.sessionStorage.clear(); });
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  it.each(ALL_COMBOS)('$role $path ($label) shows an error state, not a crash', async ({ role, path }) => {
    const view = await renderRoute(role, path, 'error');
    expectNoCrash(view.container, role, path);
  }, 20_000);
});

describe('public routes (signed out)', () => {
  beforeEach(() => { window.localStorage.clear(); window.sessionStorage.clear(); });
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  it.each([
    ['/', 'Welcome to E2V'],
    ['/activate-invitation', 'Create your password'],
    ['/forgot-password', 'Recover your password'],
    ['/reset-password', 'Reset your password'],
    ['/no-such-page', 'Welcome to E2V'],
  ])('%s renders %s', async (path, heading) => {
    installFetchMock('Employee', 'signed-out');
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const view = render(
      <MemoryRouter initialEntries={[path]}>
        <QueryClientProvider client={queryClient}>
          <App />
        </QueryClientProvider>
      </MemoryRouter>,
    );
    await waitFor(() => {
      expect(view.container.textContent ?? '').toContain(heading);
    }, { timeout: 10_000, interval: 10 });
  });

  it('unknown authenticated route shows the Page unavailable card, not a crash', async () => {
    const view = await renderRoute('Admin', '/no-such-page', 'empty');
    expect(view.container.querySelector('main')!.textContent).toContain('Page unavailable');
  });
});

describe('app-level states (not nav routes)', () => {
  beforeEach(() => { window.localStorage.clear(); window.sessionStorage.clear(); });
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  async function renderAppState(role: Role, userOverrides: Record<string, unknown>, expectedText: string) {
    installFetchMock(role, 'empty', userOverrides);
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const view = render(
      <MemoryRouter initialEntries={['/']}>
        <QueryClientProvider client={queryClient}>
          <App />
        </QueryClientProvider>
      </MemoryRouter>,
    );
    await waitFor(() => {
      expect(view.container.textContent ?? '').toContain(expectedText);
      expect(queryClient.isFetching()).toBe(0);
    }, { timeout: 10_000, interval: 10 });
    const text = view.container.textContent ?? '';
    expect(text).not.toContain('could not be displayed');
    for (const artefact of ['undefined', 'NaN', 'Invalid Date', '[object Object]']) {
      expect(text).not.toContain(artefact);
    }
    return view;
  }

  it('initial organization setup renders for a first-run Admin', async () => {
    await renderAppState('Admin', { initial_setup_required: true }, 'Secure first-time setup');
  }, 20_000);

  it('workspace selection renders when no workspace is active', async () => {
    await renderAppState('Employee', {
      active_workspace: null,
      workspaces: [
        { id: 1, name: 'Employee', permissions: [] },
        { id: 2, name: 'Team Leader', permissions: [] },
      ],
    }, 'Choose a workspace');
  }, 20_000);

  it('onboarding gate renders the candidate workflow before approval', async () => {
    const view = await renderAppState('Employee', { onboarding_stage: 'documents_pending' }, 'Sign out');
    // The regular workspace must stay closed behind the gate.
    expect(view.container.textContent ?? '').not.toContain('Employee workspace');
  }, 20_000);
});
