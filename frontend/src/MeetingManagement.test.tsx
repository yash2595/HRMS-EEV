// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { MeetingManagement } from './RoleWorkspacePages';

function okJson(payload: unknown, status = 200) {
  return new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': 'application/json' } });
}

function mockFetch(meetingsResponse: () => Response) {
  vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
    const url = typeof input === 'string' ? input : input.toString();
    if (url.includes('/api/v1/meetings')) return meetingsResponse();
    if (url.includes('/api/v1/calendar')) return okJson({ data: [] });
    if (url.includes('/api/v1/employee-directory')) {
      return okJson({ data: [{ id: 4, name: 'Asha Verma', employee_number: 'EMP-4' }] });
    }
    if (url.includes('/api/v1/organization/teams')) return okJson({ data: [] });
    return okJson({ data: [] });
  });
}

function renderPage() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <MemoryRouter>
      <QueryClientProvider client={queryClient}>
        <MeetingManagement role="Admin" />
      </QueryClientProvider>
    </MemoryRouter>,
  );
}

describe('MeetingManagement list states', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('lists meetings with subject and status', async () => {
    mockFetch(() => okJson({
      data: [{
        id: 11, subject: 'Weekly sync', status: 'scheduled', meeting_type: 'team',
        start_at_utc: '2026-12-20T04:30:00Z', end_at_utc: '2026-12-20T05:30:00Z', location: 'Room 1',
      }],
    }));
    renderPage();
    expect(await screen.findByRole('heading', { name: 'Meetings' })).toBeTruthy();
    expect((await screen.findAllByText(/Weekly sync/)).length).toBeGreaterThanOrEqual(1);
    expect(screen.queryByText(/No meetings in this period/)).toBeNull();
    expect(screen.queryByText(/No scheduled meetings available to cancel/)).toBeNull();
  });

  it('shows an empty state, not a blank list, when there are no meetings', async () => {
    mockFetch(() => okJson({ data: [] }));
    renderPage();
    expect(await screen.findByText(/No meetings in this period\. Schedule one above\./)).toBeTruthy();
    expect(await screen.findByText(/No scheduled meetings available to cancel\./)).toBeTruthy();
  });

  it('shows an error with retry, not empty, when the meeting list fails', async () => {
    mockFetch(() => okJson({ message: 'Server error' }, 500));
    renderPage();
    expect((await screen.findAllByText(/Meeting list could not be loaded/)).length).toBeGreaterThanOrEqual(1);
    expect(screen.getAllByRole('button', { name: 'Retry meetings' }).length).toBeGreaterThanOrEqual(1);
    expect(screen.queryByText(/No meetings in this period/)).toBeNull();
  });
  it('shows loading, not empty, while the meeting list is pending', () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(() => new Promise<Response>(() => {}));
    renderPage();
    expect(screen.getAllByText(/Loading meetings…/).length).toBeGreaterThanOrEqual(1);
    expect(screen.queryByText(/No meetings in this period/)).toBeNull();
  });

});
