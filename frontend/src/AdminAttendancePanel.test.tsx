// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { AdminAttendancePanel } from './AdminAttendancePanel';

describe('AdminAttendancePanel', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('renders org attendance rows, switches tabs, and isolates errors', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/attendance/admin/records')) {
        return new Response(
          JSON.stringify({
            data: [
              {
                attendance_day_id: 10,
                work_date: '2026-12-09',
                employee_id: 7,
                employee_number: 'EMP-7',
                full_name: 'Bhardwaj',
                department_name: 'Engineering',
                designation_name: 'Engineer',
                status: 'Present',
                work_mode: 'office',
                check_in_ist: '09:30 am',
                check_out_ist: null,
                worked_minutes: 120,
                break_minutes: 10,
                biometric_status: 'present',
                system_session_status: 'present',
                tcr_status: 'submitted',
                system_status: 'Verified',
                final_status: null,
                override_reason: null,
                open_exceptions_count: 0,
                resolved_exceptions_count: 0,
              },
            ],
            summary: { total: 1, present: 1, absent: 0 },
            meta: { current_page: 1, per_page: 25, total: 1, last_page: 1 },
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } },
        );
      }
      if (url.includes('/api/v1/attendance/admin/legacy-unpaired-sessions')) {
        return new Response(
          JSON.stringify({
            data: [{
              employee_id: 19,
              employee: 'Legacy Worker',
              attendance_session_id: 42,
              check_in_at_utc: '2026-12-01T03:30:00Z',
              mode: 'office',
              reason: 'no paired device',
            }],
            meta: { current_page: 1, per_page: 50, total: 1, last_page: 1 },
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } },
        );
      }
      return new Response(JSON.stringify({ message: 'Server error' }), {
        status: 500,
        headers: { 'Content-Type': 'application/json' },
      });
    });

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter initialEntries={['/attendance?tab=records']}>
        <QueryClientProvider client={queryClient}>
          <AdminAttendancePanel />
        </QueryClientProvider>
      </MemoryRouter>,
    );

    expect(await screen.findByText(/Bhardwaj \(EMP-7\)/)).toBeTruthy();

    fireEvent.click(screen.getByRole('button', { name: 'Exceptions & TCR' }));
    await waitFor(() => {
      expect(screen.getByText(/Failed to load exceptions & TCR reports/i)).toBeTruthy();
    });

    fireEvent.click(screen.getByRole('button', { name: 'Legacy Unpaired Sessions' }));
    expect(await screen.findByText('Legacy Worker')).toBeTruthy();
    expect(screen.getByText('no paired device')).toBeTruthy();
    expect(screen.getByText('#42')).toBeTruthy();
    expect(screen.getByText(/Read-only review/)).toBeTruthy();
  });

  it('renders the Group 7 login-activity tab from the dedicated table', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/admin/login-activity')) {
        return new Response(
          JSON.stringify({
            data: [{
              id: 3,
              user_name: 'Bhardwaj',
              employee_number: 'EMP-7',
              event: 'login',
              ip_address: '127.0.0.1',
              client_type: 'web',
              location_result: 'verified',
              occurred_at_utc: '2026-12-12T04:00:00Z',
            }],
            meta: { current_page: 1, per_page: 25, total: 1, last_page: 1 },
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } },
        );
      }
      return new Response(JSON.stringify({ message: 'Server error' }), {
        status: 500,
        headers: { 'Content-Type': 'application/json' },
      });
    });

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter initialEntries={['/attendance?tab=login_activity']}>
        <QueryClientProvider client={queryClient}>
          <AdminAttendancePanel />
        </QueryClientProvider>
      </MemoryRouter>,
    );

    expect(await screen.findByText('Bhardwaj (EMP-7)')).toBeTruthy();
    expect(screen.getByText('Verified')).toBeTruthy();
    expect(screen.getByText('127.0.0.1')).toBeTruthy();
  });

  it('bounds the From/To date pickers so an inverted range cannot be picked', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async () => new Response(
      JSON.stringify({ data: [], meta: { current_page: 1, per_page: 25, total: 0, last_page: 1 } }),
      { status: 200, headers: { 'Content-Type': 'application/json' } },
    ));
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter initialEntries={['/attendance?tab=records&from=2026-12-01&to=2026-12-16']}>
        <QueryClientProvider client={queryClient}>
          <AdminAttendancePanel />
        </QueryClientProvider>
      </MemoryRouter>,
    );
    const from = screen.getByLabelText(/From/) as HTMLInputElement;
    const to = screen.getByLabelText(/To/) as HTMLInputElement;
    expect(from.value).toBe('2026-12-01');
    expect(from.max).toBe('2026-12-16');
    expect(to.value).toBe('2026-12-16');
    expect(to.min).toBe('2026-12-01');
  });

  it('shows loading, not false zeroes, on the desktop and exceptions tabs while pending', () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(() => new Promise<Response>(() => {}));
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter initialEntries={['/attendance?tab=desktop&from=2026-01-01&to=2026-01-02']}>
        <QueryClientProvider client={queryClient}>
          <AdminAttendancePanel />
        </QueryClientProvider>
      </MemoryRouter>,
    );
    expect(screen.getByText(/Loading blocked attempts/)).toBeTruthy();
    expect(screen.getByText(/Loading heartbeat-loss closures/)).toBeTruthy();
    expect(screen.getByText(/Loading invalid check-ins/)).toBeTruthy();
    expect(screen.queryByText(/0 blocked attempt/)).toBeNull();
    expect(screen.queryByText(/0 closure/)).toBeNull();
    expect(screen.queryByText(/0 flagged check-in/)).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Exceptions & TCR' }));
    expect(screen.getByText(/Loading exceptions & TCR reports/)).toBeTruthy();
    expect(screen.queryByText(/Attendance & Login\/Logout Exceptions \(0\)/)).toBeNull();
  });

  it('shows error with retry, not false zeroes or blank, on desktop, exceptions and profile tabs', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async () => new Response(
      JSON.stringify({ message: 'Server error' }),
      { status: 500, headers: { 'Content-Type': 'application/json' } },
    ));
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter initialEntries={['/attendance?tab=desktop&employee_id=7']}>
        <QueryClientProvider client={queryClient}>
          <AdminAttendancePanel />
        </QueryClientProvider>
      </MemoryRouter>,
    );
    expect(await screen.findByText(/Unable to load blocked attempts/)).toBeTruthy();
    expect(screen.getByText(/Unable to load heartbeat-loss closures/)).toBeTruthy();
    expect(screen.getByText(/Unable to load invalid check-ins/)).toBeTruthy();
    expect(screen.queryByText(/0 blocked attempt/)).toBeNull();
    expect(screen.getAllByRole('button', { name: 'Retry' }).length).toBeGreaterThanOrEqual(3);

    fireEvent.click(screen.getByRole('button', { name: 'Exceptions & TCR' }));
    expect(await screen.findByText(/Failed to load exceptions & TCR reports/)).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Retry' })).toBeTruthy();

    fireEvent.click(screen.getByRole('button', { name: 'Employee Profile' }));
    expect(await screen.findByText(/Failed to load employee profile/)).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Retry' })).toBeTruthy();
  });
});
