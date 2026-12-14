// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { EmployeeWorkspaceDashboard } from './EmployeeWorkspace';
import { RoleWorkspacePage } from './RoleWorkspacePages';

vi.mock('./auth', () => ({
  captureLoginLocation: vi.fn(async () => ({
    latitude: 28.6139,
    longitude: 77.209,
    accuracy_meters: 20,
    captured_at: new Date().toISOString(),
  })),
  formatLocationCaptureError: vi.fn(() => 'Location unavailable.'),
}));

function mockEmptyApi() {
  vi.spyOn(globalThis, 'fetch').mockImplementation(async () =>
    new Response(JSON.stringify({ data: [] }), {
      status: 200,
      headers: { 'Content-Type': 'application/json' },
    }),
  );
}

function renderWithProviders(ui: React.ReactNode) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <MemoryRouter>
      <QueryClientProvider client={queryClient}>{ui}</QueryClientProvider>
    </MemoryRouter>,
  );
}

describe('KPI pending-approval banner', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    window.localStorage.clear();
  });

  it('performance workspace states KPI rules are pending Director approval, not live scoring', async () => {
    mockEmptyApi();
    renderWithProviders(<RoleWorkspacePage role="HR" item={{ label: 'Performance', path: '/performance' }} />);

    const banner = await screen.findByRole('note');
    expect(banner.textContent).toContain('KPI rules are pending Director approval.');
    expect(banner.textContent).toContain('configuration only');
    expect(banner.textContent).toContain('this is not live KPI scoring');
    expect(banner.textContent).toContain('no appraisal outcome is calculated from it yet');
    // No live-scoring claim anywhere on the page.
    expect(document.body.textContent).not.toMatch(/live KPI scoring is (active|enabled|on)/i);
    expect(document.body.textContent).not.toMatch(/your (KPI )?score is/i);
  });

  it('employee dashboard states KPI rules are pending Director approval, not live scoring', async () => {
    mockEmptyApi();
    renderWithProviders(<EmployeeWorkspaceDashboard name="Test Employee" userId={7} officeId={1} />);

    expect(await screen.findByText('KPI Performance')).toBeTruthy();
    expect(screen.getByText('KPI rules pending Director approval — not live scoring yet')).toBeTruthy();
    expect(document.body.textContent).not.toMatch(/live (KPI )?scoring is (active|enabled|on)/i);
    expect(document.body.textContent).not.toMatch(/your (KPI )?score is/i);
  });
});
