// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  buildHolidayTemplateCsv,
  HolidayCalendarPage,
  holidaysFromResponse,
  holidaysUrl,
  holidayYears,
  importErrorLines,
  officesFromResponse,
  previewFromResponse,
  validateCancelReason,
  validateHolidayFile,
} from './HolidayCalendarPage';
import { ApiError } from './api';

const officesPayload = {
  data: [
    { id: 1, code: 'HQ', name: 'E2V Headquarters', city: 'Noida', state: 'UP', country_code: 'IN', status: 'active' },
    { id: 2, code: 'BR', name: 'Branch Office', city: 'Delhi', state: 'DL', country_code: 'IN', status: 'active' },
  ],
  meta: { current_page: 1, per_page: 100, total: 2 },
};

const holidaysPayload = {
  data: [
    { id: 1, office_id: null, name: 'Republic Day', holiday_date: '2026-01-26', holiday_type: 'public', status: 'active', created_by_user_id: 1, created_at: '2026-01-01T00:00:00Z' },
    { id: 2, office_id: 1, name: 'Diwali', holiday_date: '2026-11-08', holiday_type: 'public', status: 'active', created_by_user_id: 1, created_at: '2026-01-01T00:00:00Z' },
    { id: 3, office_id: 2, name: 'Holi', holiday_date: '2026-03-03', holiday_type: 'optional', status: 'cancelled', created_by_user_id: 1, created_at: '2026-01-01T00:00:00Z' },
  ],
  meta: { current_page: 1, per_page: 20, total: 3 },
};

const previewOkPayload = {
  data: {
    rows: [
      { row: 2, holiday_date: '2026-01-26', name: 'Republic Day', holiday_type: 'public', office: '', office_id: null, office_name: null, status: 'ok', errors: [] },
      { row: 3, holiday_date: '2026-11-08', name: 'Diwali', holiday_type: 'public', office: 'HQ', office_id: 1, office_name: 'E2V Headquarters', status: 'duplicate', errors: [] },
    ],
    valid_count: 1, invalid_count: 0, duplicate_count: 1, total_count: 2,
  },
};

const previewInvalidPayload = {
  data: {
    rows: [
      { row: 2, holiday_date: '2026-13-40', name: '', holiday_type: 'public', office: '', office_id: null, office_name: null, status: 'invalid', errors: ['Invalid date.', 'Name is required.'] },
      { row: 3, holiday_date: '2026-11-08', name: 'Diwali', holiday_type: 'public', office: 'HQ', office_id: 1, office_name: 'E2V Headquarters', status: 'ok', errors: [] },
    ],
    valid_count: 1, invalid_count: 1, duplicate_count: 0, total_count: 2,
  },
};

const importResultPayload = {
  data: { parsed_count: 2, imported_count: 1, skipped_count: 1, holidays: [{ id: 4 }], skipped: [] },
};

describe('holiday calendar helpers', () => {
  it('builds the year-scoped list URL with optional filters', () => {
    expect(holidaysUrl(2026, null, 'all')).toBe('/api/v1/hr/holidays?from=2026-01-01&to=2026-12-31');
    expect(holidaysUrl(2025, 1, 'cancelled')).toBe('/api/v1/hr/holidays?from=2025-01-01&to=2025-12-31&office_id=1&status=cancelled');
    expect(holidayYears(2026)).toEqual([2024, 2025, 2026, 2027, 2028]);
  });

  it('validates file type and the 5 MB cap', () => {
    expect(validateHolidayFile(new File(['x'], 'holidays.txt', { type: 'text/plain' })))
      .toBe('Only .csv or .xlsx files are accepted.');
    expect(validateHolidayFile(new File([new Uint8Array(5 * 1024 * 1024 + 1)], 'big.csv', { type: 'text/csv' })))
      .toBe('File is too large. Holiday files must be 5 MB or smaller.');
    expect(validateHolidayFile(new File(['date,name'], 'holidays.csv', { type: 'text/csv' }))).toBeNull();
    expect(validateHolidayFile(new File(['x'], 'holidays.XLSX'))).toBeNull();
  });

  it('builds a CSV template with the required header and two example rows', () => {
    const csv = buildHolidayTemplateCsv();
    const lines = csv.trim().split('\n');
    expect(lines[0]).toBe('date,name,type,office');
    expect(lines).toHaveLength(3);
    expect(lines[1]).toContain('Republic Day');
    expect(lines[2]).toContain('Founders Day');
  });

  it('requires a cancellation reason of at least 10 characters', () => {
    expect(validateCancelReason('')).not.toBeNull();
    expect(validateCancelReason('too short')).not.toBeNull();
    expect(validateCancelReason('Holiday moved to Monday.')).toBeNull();
  });

  it('keeps row numbers on structured-import 422 errors', () => {
    const error = new ApiError(422, 'The given data was invalid.', undefined, {
      'rows.3': ["Date '32/13/2026' is invalid. Use YYYY-MM-DD."],
      'rows.5': ['Name is required.'],
      file: ['No holiday rows found in the uploaded file.'],
    });
    expect(importErrorLines(error)).toEqual([
      "Row 3: Date '32/13/2026' is invalid. Use YYYY-MM-DD.",
      'Row 5: Name is required.',
      'No holiday rows found in the uploaded file.',
    ]);
    expect(importErrorLines(new Error('boom'))).toEqual([]);
  });

  it('normalises holidays, offices and preview rows, and degrades on bad payloads', () => {
    const holidays = holidaysFromResponse(holidaysPayload);
    expect(holidays).toHaveLength(3);
    expect(holidays[0]).toEqual({
      id: 1, office_id: null, name: 'Republic Day', holiday_date: '2026-01-26',
      holiday_type: 'public', status: 'active', created_by_user_id: 1, created_at: '2026-01-01T00:00:00Z',
    });
    expect(holidaysFromResponse({ data: [{ id: 'bad' }] })).toEqual([]);
    expect(holidaysFromResponse({})).toEqual([]);
    expect(officesFromResponse(officesPayload)).toEqual([
      { id: 1, code: 'HQ', name: 'E2V Headquarters' },
      { id: 2, code: 'BR', name: 'Branch Office' },
    ]);
    const preview = previewFromResponse(previewInvalidPayload);
    expect(preview?.invalid_count).toBe(1);
    expect(preview?.rows[0]?.errors).toEqual(['Invalid date.', 'Name is required.']);
    expect(previewFromResponse({})).toBeNull();
  });
});

describe('HolidayCalendarPage', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  function mockApiFetch(previewPayload: unknown = previewOkPayload) {
    const calls: { url: string; method: string; body: unknown }[] = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      const method = (init?.method ?? 'GET').toUpperCase();
      calls.push({ url, method, body: init?.body ?? null });
      const okJson = (payload: unknown, status = 200) =>
        new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': 'application/json' } });
      if (url.includes('/api/v1/organization/offices')) return okJson(officesPayload);
      if (url.includes('/api/v1/hr/holidays/import/preview')) return okJson(previewPayload);
      if (url.includes('/api/v1/hr/holidays/import')) return okJson(importResultPayload, 201);
      if (/\/api\/v1\/hr\/holidays\/\d+\/cancel/.test(url)) {
        return okJson({ data: { id: 2, status: 'cancelled' } });
      }
      if (url.includes('/api/v1/hr/holidays')) {
        if (method === 'POST') {
          return okJson({ data: { id: 9, office_id: null, name: 'Diwali', holiday_date: '2026-11-08', holiday_type: 'company', status: 'active' } }, 201);
        }
        return okJson(holidaysPayload);
      }
      return okJson({ data: [] });
    });
    return calls;
  }

  function renderPage() {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <HolidayCalendarPage />
        </QueryClientProvider>
      </MemoryRouter>,
    );
  }

  function fileInput(): HTMLInputElement {
    return screen.getByLabelText(/Holiday file/) as HTMLInputElement;
  }

  it('renders the no-geofence copy, the columns note and the holidays list', async () => {
    mockApiFetch();
    renderPage();

    expect(await screen.findByRole('heading', { name: 'Holiday Calendar' })).toBeTruthy();
    expect(screen.getByText(/automatically mark those days as no-geofence days/i)).toBeTruthy();
    expect(screen.getByText(/date \(YYYY-MM-DD\), name, type \(public\/company\/optional\)/i)).toBeTruthy();
    expect(await screen.findByText('Diwali')).toBeTruthy();
    expect(screen.getByText('Republic Day')).toBeTruthy();
    expect(screen.getByText('Holi')).toBeTruthy();
    // Null office renders as "All offices".
    expect(screen.getAllByText('All offices').length).toBeGreaterThan(0);
    expect(screen.getByText('E2V Headquarters')).toBeTruthy();
  });

  it('re-queries the list for the selected year', async () => {
    const calls = mockApiFetch();
    renderPage();

    await screen.findByText('Diwali');
    fireEvent.change(screen.getByLabelText('Year'), { target: { value: '2025' } });
    await waitFor(() => {
      expect(calls.some((call) => call.url.includes('from=2025-01-01') && call.url.includes('to=2025-12-31'))).toBe(true);
    });
  });

  it('rejects a wrong file type and an over-5 MB file before any upload', async () => {
    mockApiFetch();
    renderPage();
    await screen.findByText('Diwali');

    fireEvent.change(fileInput(), { target: { files: [new File(['x'], 'holidays.txt', { type: 'text/plain' })] } });
    expect(await screen.findByText('Only .csv or .xlsx files are accepted.')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Upload & Preview' })).toHaveProperty('disabled', true);

    fireEvent.change(fileInput(), {
      target: { files: [new File([new Uint8Array(5 * 1024 * 1024 + 1)], 'big.csv', { type: 'text/csv' })] },
    });
    expect(await screen.findByText('File is too large. Holiday files must be 5 MB or smaller.')).toBeTruthy();
  });

  it('previews rows from the mocked preview response and confirms the import', async () => {
    const calls = mockApiFetch();
    renderPage();
    await screen.findByText('Diwali');

    fireEvent.change(fileInput(), { target: { files: [new File(['date,name'], 'holidays.csv', { type: 'text/csv' })] } });
    fireEvent.click(screen.getByRole('button', { name: 'Upload & Preview' }));

    expect(await screen.findByText(/Preview — 2 rows/)).toBeTruthy();
    expect(screen.getByText('duplicate')).toBeTruthy();
    expect(screen.getAllByText('E2V Headquarters').length).toBeGreaterThan(1); // list row + preview row
    const confirm = screen.getByRole('button', { name: 'Confirm Import' });
    expect((confirm as HTMLButtonElement).disabled).toBe(false);
    fireEvent.click(confirm);

    expect(await screen.findByText('Imported 1 holiday, skipped 1.')).toBeTruthy();
    await waitFor(() => {
      expect(calls.some((call) => call.url.includes('/hr/holidays/import') && call.method === 'POST')).toBe(true);
    });
  });

  it('disables Confirm Import when any preview row is invalid and explains why', async () => {
    mockApiFetch(previewInvalidPayload);
    renderPage();
    await screen.findByText('Diwali');

    fireEvent.change(fileInput(), { target: { files: [new File(['date,name'], 'holidays.csv', { type: 'text/csv' })] } });
    fireEvent.click(screen.getByRole('button', { name: 'Upload & Preview' }));

    expect(await screen.findByText(/Preview — 2 rows/)).toBeTruthy();
    expect(screen.getByText(/Invalid date\./)).toBeTruthy(); // joined with the name error in one cell
    const confirm = screen.getByRole('button', { name: 'Confirm Import' });
    expect((confirm as HTMLButtonElement).disabled).toBe(true);
    expect(screen.getByText(/Confirm Import is disabled because 1 row is invalid/i)).toBeTruthy();
  });

  it('cancels a holiday only with a reason of at least 10 characters', async () => {
    const calls = mockApiFetch();
    renderPage();
    await screen.findByText('Diwali');

    fireEvent.click(screen.getAllByRole('button', { name: 'Cancel' })[0]);
    const reason = await screen.findByLabelText(/Cancellation reason/);
    const confirmButton = screen.getByRole('button', { name: 'Confirm cancellation' });
    expect((confirmButton as HTMLButtonElement).disabled).toBe(true);

    fireEvent.change(reason, { target: { value: 'too short' } });
    expect(await screen.findByText('Cancellation reason must be at least 10 characters.')).toBeTruthy();
    expect((confirmButton as HTMLButtonElement).disabled).toBe(true);

    fireEvent.change(reason, { target: { value: 'Holiday moved to the following Monday.' } });
    fireEvent.click(confirmButton);

    await waitFor(() => {
      const cancel = calls.find((call) => /\/hr\/holidays\/\d+\/cancel/.test(call.url));
      expect(cancel).toBeDefined();
      expect(JSON.parse(cancel?.body as string)).toEqual({ reason: 'Holiday moved to the following Monday.' });
    });
    expect(await screen.findByText(/cancelled\./)).toBeTruthy();
  });

  it('posts a single holiday from the add form with type company by default', async () => {
    const calls = mockApiFetch();
    renderPage();
    await screen.findByText('Diwali');

    fireEvent.change(screen.getByLabelText('Date'), { target: { value: '2026-11-08' } });
    fireEvent.change(screen.getByLabelText('Holiday name'), { target: { value: 'Diwali' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add holiday' }));

    await waitFor(() => {
      const post = calls.find((call) => call.url.endsWith('/api/v1/hr/holidays') && call.method === 'POST');
      expect(post).toBeDefined();
      expect(JSON.parse(post?.body as string)).toEqual({
        name: 'Diwali', holiday_date: '2026-11-08', holiday_type: 'company',
      });
    });
    expect(await screen.findByText(/added for 2026-11-08/)).toBeTruthy();
  });

  it('shows an offices error with retry while holidays still load', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      const okJson = (payload: unknown, status = 200) =>
        new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': 'application/json' } });
      if (url.includes('/api/v1/organization/offices')) return okJson({ message: 'Server error' }, 500);
      if (url.includes('/api/v1/hr/holidays')) return okJson(holidaysPayload);
      return okJson({ data: [] });
    });
    renderPage();

    expect(await screen.findByText(/Offices could not be loaded/)).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Retry offices' })).toBeTruthy();
    // Holidays are not blanked by the offices failure.
    expect(await screen.findByText('Diwali')).toBeTruthy();
    // Office selects are disabled and say so instead of silently implying "All offices" was chosen.
    const officeSelects = screen.getAllByLabelText('Office') as HTMLSelectElement[];
    expect(officeSelects.length).toBeGreaterThanOrEqual(2);
    for (const select of officeSelects) expect(select.disabled).toBe(true);
    expect(screen.getByText(/Offices unavailable — applies to all offices/)).toBeTruthy();
  });
});
