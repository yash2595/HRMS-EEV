// Holiday Calendar (Dec 2026): Admin/HR page to manage company holidays.
// Holidays uploaded here automatically mark those days as no-geofence days
// (outside-office-hours rule treats Admin holidays as outside office hours).
// Upload is preview-before-confirm: POST /hr/holidays/import/preview parses
// the file without writing, then POST /hr/holidays/import imports it.
// Contract (backend implements): GET /hr/holidays?from&to&office_id&status,
// POST /hr/holidays, POST /hr/holidays/{id}/cancel, POST import/preview,
// POST import, GET /organization/offices for the office dropdown.

import { useMemo, useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ApiError, api } from './api';
import { navItemForPath } from './navigation';
import type { Role } from './workspace';

export const HOLIDAYS_URL = '/api/v1/hr/holidays';
export const HOLIDAY_IMPORT_PREVIEW_URL = '/api/v1/hr/holidays/import/preview';
export const HOLIDAY_IMPORT_URL = '/api/v1/hr/holidays/import';
export const OFFICES_URL = '/api/v1/organization/offices';

export const HOLIDAY_TYPES = ['public', 'company', 'optional'] as const;
export type HolidayType = (typeof HOLIDAY_TYPES)[number];
export type HolidayStatus = 'active' | 'cancelled';

export const MAX_HOLIDAY_FILE_BYTES = 5 * 1024 * 1024;
export const ACCEPTED_HOLIDAY_EXTENSIONS = ['.csv', '.xlsx'];

export interface Holiday {
  id: number;
  office_id: number | null;
  name: string;
  holiday_date: string;
  holiday_type: HolidayType;
  status: HolidayStatus;
  created_by_user_id: number | null;
  created_at: string | null;
}

export interface Office {
  id: number;
  code: string;
  name: string;
}

export interface PreviewRow {
  row: number;
  holiday_date: string;
  name: string;
  holiday_type: string;
  office: string;
  office_id: number | null;
  office_name: string | null;
  status: 'ok' | 'duplicate' | 'invalid';
  errors: string[];
}

export interface PreviewData {
  rows: PreviewRow[];
  valid_count: number;
  invalid_count: number;
  duplicate_count: number;
  total_count: number;
}

export interface ImportResult {
  parsed_count: number;
  imported_count: number;
  skipped_count: number;
  holidays: unknown[];
  skipped: unknown[];
}

export function holidaysUrl(year: number, officeId: number | null, status: 'all' | HolidayStatus): string {
  const params = new URLSearchParams({
    from: `${year}-01-01`,
    to: `${year}-12-31`,
  });
  if (officeId !== null) params.set('office_id', String(officeId));
  if (status !== 'all') params.set('status', status);
  return `${HOLIDAYS_URL}?${params.toString()}`;
}

export function holidayYears(currentYear = new Date().getFullYear()): number[] {
  return [currentYear - 2, currentYear - 1, currentYear, currentYear + 1, currentYear + 2];
}

/** Client-side file check; null when the file may be uploaded. */
export function validateHolidayFile(file: File): string | null {
  const lower = file.name.toLowerCase();
  if (!ACCEPTED_HOLIDAY_EXTENSIONS.some((ext) => lower.endsWith(ext))) {
    return 'Only .csv or .xlsx files are accepted.';
  }
  if (file.size > MAX_HOLIDAY_FILE_BYTES) {
    return 'File is too large. Holiday files must be 5 MB or smaller.';
  }
  return null;
}

export function buildHolidayTemplateCsv(): string {
  return [
    'date,name,type,office',
    '2026-01-26,Republic Day,public,',
    '2026-03-03,Founders Day,company,HQ',
    '',
  ].join('\n');
}

export function validateCancelReason(reason: string): string | null {
  return reason.trim().length >= 10 ? null : 'Cancellation reason must be at least 10 characters.';
}

function asRecord(value: unknown): Record<string, unknown> | null {
  return value !== null && typeof value === 'object' && !Array.isArray(value)
    ? value as Record<string, unknown> : null;
}

function asHolidayType(value: unknown): HolidayType {
  return value === 'public' || value === 'optional' ? value : 'company';
}

function asHoliday(value: unknown): Holiday | null {
  const row = asRecord(value);
  if (!row || typeof row.id !== 'number' || typeof row.name !== 'string'
    || typeof row.holiday_date !== 'string') return null;
  return {
    id: row.id,
    office_id: typeof row.office_id === 'number' ? row.office_id : null,
    name: row.name,
    holiday_date: row.holiday_date,
    holiday_type: asHolidayType(row.holiday_type),
    status: row.status === 'cancelled' ? 'cancelled' : 'active',
    created_by_user_id: typeof row.created_by_user_id === 'number' ? row.created_by_user_id : null,
    created_at: typeof row.created_at === 'string' ? row.created_at : null,
  };
}

export function holidaysFromResponse(payload: unknown): Holiday[] {
  const data = asRecord(payload)?.data;
  if (!Array.isArray(data)) return [];
  return data.flatMap((row) => {
    const parsed = asHoliday(row);
    return parsed === null ? [] : [parsed];
  });
}

function asOffice(value: unknown): Office | null {
  const row = asRecord(value);
  if (!row || typeof row.id !== 'number' || typeof row.name !== 'string') return null;
  return {
    id: row.id,
    code: typeof row.code === 'string' ? row.code : '',
    name: row.name,
  };
}

export function officesFromResponse(payload: unknown): Office[] {
  const data = asRecord(payload)?.data;
  if (!Array.isArray(data)) return [];
  return data.flatMap((row) => {
    const parsed = asOffice(row);
    return parsed === null ? [] : [parsed];
  });
}

function asPreviewRow(value: unknown): PreviewRow | null {
  const row = asRecord(value);
  if (!row || typeof row.row !== 'number') return null;
  return {
    row: row.row,
    holiday_date: typeof row.holiday_date === 'string' ? row.holiday_date : '',
    name: typeof row.name === 'string' ? row.name : '',
    holiday_type: typeof row.holiday_type === 'string' ? row.holiday_type : '',
    office: typeof row.office === 'string' ? row.office : '',
    office_id: typeof row.office_id === 'number' ? row.office_id : null,
    office_name: typeof row.office_name === 'string' ? row.office_name : null,
    status: row.status === 'duplicate' || row.status === 'invalid' ? row.status : 'ok',
    errors: Array.isArray(row.errors)
      ? row.errors.filter((error): error is string => typeof error === 'string') : [],
  };
}

export function previewFromResponse(payload: unknown): PreviewData | null {
  const data = asRecord(asRecord(payload)?.data);
  if (!data || !Array.isArray(data.rows)) return null;
  return {
    rows: data.rows.flatMap((row) => {
      const parsed = asPreviewRow(row);
      return parsed === null ? [] : [parsed];
    }),
    valid_count: typeof data.valid_count === 'number' ? data.valid_count : 0,
    invalid_count: typeof data.invalid_count === 'number' ? data.invalid_count : 0,
    duplicate_count: typeof data.duplicate_count === 'number' ? data.duplicate_count : 0,
    total_count: typeof data.total_count === 'number' ? data.total_count : 0,
  };
}

export function importResultFromResponse(payload: unknown): ImportResult | null {
  const data = asRecord(asRecord(payload)?.data);
  if (!data) return null;
  return {
    parsed_count: typeof data.parsed_count === 'number' ? data.parsed_count : 0,
    imported_count: typeof data.imported_count === 'number' ? data.imported_count : 0,
    skipped_count: typeof data.skipped_count === 'number' ? data.skipped_count : 0,
    holidays: Array.isArray(data.holidays) ? data.holidays : [],
    skipped: Array.isArray(data.skipped) ? data.skipped : [],
  };
}

function describeError(error: unknown, fallback: string): string {
  return error instanceof ApiError ? error.message : fallback;
}

function skippedLines(skipped: unknown[]): string[] {
  return skipped.flatMap((item) => {
    const row = asRecord(item);
    if (!row) return [String(item)];
    const label = typeof row.row === 'number' ? `Row ${row.row}` : 'Row';
    const errors = Array.isArray(row.errors)
      ? row.errors.filter((e): e is string => typeof e === 'string') : [];
    const message = typeof row.message === 'string' ? row.message : '';
    const detail = errors.length > 0 ? errors.join('; ') : message;
    return [`${label}: ${detail || 'skipped'}`];
  });
}

/**
 * Flatten an import failure into display lines. The structured import
 * reports per-row errors under `errors["rows.<n>"]`; keep the row number
 * visible instead of dropping it (Object.values would lose it).
 */
export function importErrorLines(error: unknown): string[] {
  if (!(error instanceof ApiError)) return [];
  const lines: string[] = [];
  if (Array.isArray(error.data?.skipped)) {
    lines.push(...skippedLines(error.data.skipped as unknown[]));
  }
  if (error.errors) {
    for (const [field, messages] of Object.entries(error.errors)) {
      const rowMatch = /^rows\.(\d+)$/.exec(field);
      const prefix = rowMatch ? `Row ${rowMatch[1]}: ` : '';
      for (const message of messages) lines.push(`${prefix}${message}`);
    }
  }
  return lines;
}

export function HolidayCalendarPage({ role = 'Admin' }: { role?: Role } = {}) {
  const client = useQueryClient();
  const currentYear = new Date().getFullYear();
  const [year, setYear] = useState(currentYear);
  const [officeFilter, setOfficeFilter] = useState('');
  const [statusFilter, setStatusFilter] = useState<'all' | HolidayStatus>('all');

  const officesQuery = useQuery({
    queryKey: ['holiday-offices'],
    queryFn: () => api<{ data?: unknown }>(`${OFFICES_URL}?status=active&per_page=100`),
  });
  const offices = useMemo(() => officesFromResponse(officesQuery.data), [officesQuery.data]);
  const officeName = (officeId: number | null): string => {
    if (officeId === null) return 'All offices';
    return offices.find((office) => office.id === officeId)?.name ?? `Office ${officeId}`;
  };

  const holidaysQuery = useQuery({
    queryKey: ['holidays', year, officeFilter, statusFilter],
    queryFn: () => api<{ data?: unknown }>(holidaysUrl(
      year,
      officeFilter === '' ? null : Number(officeFilter),
      statusFilter,
    )),
  });
  const holidays = useMemo(() => holidaysFromResponse(holidaysQuery.data), [holidaysQuery.data]);

  // Upload + preview + confirm.
  const [file, setFile] = useState<File | null>(null);
  const [fileError, setFileError] = useState('');
  const [preview, setPreview] = useState<PreviewData | null>(null);
  const [importNotice, setImportNotice] = useState('');
  const [importErrors, setImportErrors] = useState<string[]>([]);

  const previewMutation = useMutation({
    mutationFn: (upload: File) => {
      const body = new FormData();
      body.set('file', upload);
      return api<{ data?: unknown }>(HOLIDAY_IMPORT_PREVIEW_URL, { method: 'POST', body });
    },
    onSuccess: (payload) => {
      const parsed = previewFromResponse(payload);
      if (parsed === null) {
        setFileError('The preview response could not be read. Try the upload again.');
        return;
      }
      setPreview(parsed);
      setImportNotice('');
      setImportErrors([]);
    },
    onError: (error) => setFileError(describeError(error, 'The holiday file could not be previewed.')),
  });

  const importMutation = useMutation({
    mutationFn: (upload: File) => {
      const body = new FormData();
      body.set('file', upload);
      return api<{ data?: unknown }>(HOLIDAY_IMPORT_URL, { method: 'POST', body });
    },
    onSuccess: (payload) => {
      const result = importResultFromResponse(payload);
      setImportNotice(result
        ? `Imported ${result.imported_count} holiday${result.imported_count === 1 ? '' : 's'}, skipped ${result.skipped_count}.`
        : 'Holidays imported.');
      setImportErrors(result ? skippedLines(result.skipped) : []);
      setPreview(null);
      setFile(null);
      void client.invalidateQueries({ queryKey: ['holidays'] });
    },
    onError: (error) => {
      setImportNotice(describeError(error, 'The holiday file could not be imported.'));
      setImportErrors(importErrorLines(error));
    },
  });

  function onFileChange(next: File | null): void {
    setFile(next);
    setPreview(null);
    setImportNotice('');
    setImportErrors([]);
    if (!next) { setFileError(''); return; }
    setFileError(validateHolidayFile(next) ?? '');
  }

  function downloadTemplate(): void {
    const blob = new Blob([buildHolidayTemplateCsv()], { type: 'text/csv' });
    const url = URL.createObjectURL(blob);
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = 'holiday-calendar-template.csv';
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    URL.revokeObjectURL(url);
  }

  const invalidRows = preview?.rows.filter((row) => row.status === 'invalid') ?? [];
  const hasInvalidRows = invalidRows.length > 0;

  // Single-add form.
  const [addDate, setAddDate] = useState('');
  const [addName, setAddName] = useState('');
  const [addType, setAddType] = useState<HolidayType>('company');
  const [addOffice, setAddOffice] = useState('');
  const [addNotice, setAddNotice] = useState('');

  const addMutation = useMutation({
    mutationFn: () => api<{ data?: unknown }>(HOLIDAYS_URL, {
      method: 'POST',
      body: JSON.stringify({
        ...(addOffice === '' ? {} : { office_id: Number(addOffice) }),
        name: addName.trim(),
        holiday_date: addDate,
        holiday_type: addType,
      }),
    }),
    onSuccess: () => {
      setAddNotice(`Holiday “${addName.trim()}” added for ${addDate}.`);
      setAddDate('');
      setAddName('');
      setAddType('company');
      setAddOffice('');
      void client.invalidateQueries({ queryKey: ['holidays'] });
    },
    onError: (error) => setAddNotice(describeError(error, 'The holiday could not be added.')),
  });

  // Cancel flow: pick a row, then give a reason (min 10 chars) inline.
  const [cancelling, setCancelling] = useState<Holiday | null>(null);
  const [cancelReason, setCancelReason] = useState('');
  const [cancelNotice, setCancelNotice] = useState('');

  const cancelMutation = useMutation({
    mutationFn: ({ id, reason }: { id: number; reason: string }) =>
      api<{ data?: unknown }>(`${HOLIDAYS_URL}/${id}/cancel`, {
        method: 'POST',
        body: JSON.stringify({ reason }),
      }),
    onSuccess: () => {
      setCancelNotice(`Holiday “${cancelling?.name ?? ''}” cancelled.`);
      setCancelling(null);
      setCancelReason('');
      void client.invalidateQueries({ queryKey: ['holidays'] });
    },
    onError: (error) => setCancelNotice(describeError(error, 'The holiday could not be cancelled.')),
  });

  const cancelError = cancelling ? validateCancelReason(cancelReason) : null;

  return <div className="role-task-workspace">
    <div className="hero compact"><div><h1>Holiday Calendar</h1>{navItemForPath(role, '/holiday-calendar')?.description && <p>{navItemForPath(role, '/holiday-calendar')?.description}</p>}</div></div>
    <section className="glass-card" aria-label="Holiday calendar">
      <p className="page-lead">Holidays uploaded here automatically mark those days as no-geofence days.</p>
      {officesQuery.isPending && <p role="status" className="status">Loading offices…</p>}
      {officesQuery.isError && <p role="alert" className="status error">
        Offices could not be loaded, so office-specific selection is unavailable. Holidays below still load;
        a holiday added now will apply to all offices. <button type="button" className="secondary-button" onClick={() => void officesQuery.refetch()}>Retry offices</button>
      </p>}
      <p className="form-note">
        The file needs columns: date (YYYY-MM-DD), name, type (public/company/optional),
        office (office code or name; blank = all offices).
      </p>
    </section>

    <section className="glass-card" aria-label="Upload holidays">
      <h2>Upload holidays</h2>
      <form className="role-form" onSubmit={(event: FormEvent) => {
        event.preventDefault();
        if (!file || validateHolidayFile(file)) return;
        setFileError('');
        previewMutation.mutate(file);
      }}>
        <label>Holiday file (.csv or .xlsx, max 5 MB)
          <input
            type="file"
            accept=".csv,.xlsx"
            onChange={(event) => onFileChange(event.target.files?.[0] ?? null)}
          />
        </label>
        <div className="role-action-row">
          <button className="primary-button" type="submit" disabled={!file || fileError !== '' || previewMutation.isPending}>
            {previewMutation.isPending ? 'Uploading…' : 'Upload & Preview'}
          </button>
          <button className="secondary-button" type="button" onClick={downloadTemplate}>
            Download CSV template
          </button>
        </div>
      </form>
      {fileError && <p role="alert" className="status error">{fileError}</p>}
      {previewMutation.isError && <p role="alert" className="status error">{describeError(previewMutation.error, 'The holiday file could not be previewed.')}</p>}

      {preview && <article aria-label="Import preview">
        <h3>Preview — {preview.total_count} row{preview.total_count === 1 ? '' : 's'} ({preview.valid_count} valid, {preview.duplicate_count} duplicate, {preview.invalid_count} invalid)</h3>
        <div className="employee-table-wrap"><table>
          <thead>
            <tr><th>Row</th><th>Date</th><th>Name</th><th>Type</th><th>Office</th><th>Status</th><th>Errors</th></tr>
          </thead>
          <tbody>
            {preview.rows.map((row) => <tr key={row.row}>
              <td>{row.row}</td>
              <td>{row.holiday_date}</td>
              <td>{row.name}</td>
              <td>{row.holiday_type}</td>
              <td>{row.office_name ?? row.office ?? '—'}</td>
              <td><span className={`role-field role-status-badge status-${row.status === 'ok' ? 'approved' : row.status === 'duplicate' ? 'pending' : 'rejected'}`}>{row.status}</span></td>
              <td>{row.errors.length > 0 ? row.errors.join('; ') : '—'}</td>
            </tr>)}
          </tbody>
        </table></div>
        {hasInvalidRows && <p role="alert" className="status error">
          Confirm Import is disabled because {invalidRows.length} row{invalidRows.length === 1 ? ' is' : 's are'} invalid.
          Fix the file and upload it again.
        </p>}
        <div className="role-action-row">
          <button
            className="primary-button"
            type="button"
            disabled={hasInvalidRows || importMutation.isPending || !file}
            onClick={() => { if (file) importMutation.mutate(file); }}
          >
            {importMutation.isPending ? 'Importing…' : 'Confirm Import'}
          </button>
        </div>
      </article>}
      {importNotice && <p role={importNotice.includes('could not') ? 'alert' : 'status'} className={importNotice.includes('could not') ? 'status error' : 'success-notice'}>{importNotice}</p>}
      {importErrors.length > 0 && <ul className="data-card-list">
        {importErrors.map((error, index) => <li key={index} className="data-card-item status error">{error}</li>)}
      </ul>}
    </section>

    <section className="glass-card" aria-label="Add a holiday">
      <h2>Add a holiday</h2>
      <form className="role-form" onSubmit={(event: FormEvent) => {
        event.preventDefault();
        if (!addDate || addName.trim().length < 2) return;
        setAddNotice('');
        addMutation.mutate();
      }}>
        <label>Date
          <input type="date" required value={addDate} onChange={(event) => setAddDate(event.target.value)} />
        </label>
        <label>Holiday name
          <input maxLength={160} minLength={2} required placeholder="e.g. Diwali" value={addName} onChange={(event) => setAddName(event.target.value)} />
        </label>
        <label>Type
          <select value={addType} onChange={(event) => setAddType(event.target.value as HolidayType)}>
            {HOLIDAY_TYPES.map((type) => <option key={type} value={type}>{type}</option>)}
          </select>
        </label>
        <label>Office
          <select value={addOffice} disabled={officesQuery.isPending || officesQuery.isError} onChange={(event) => setAddOffice(event.target.value)}>
            <option value="">{officesQuery.isPending ? 'Loading offices…' : officesQuery.isError ? 'Offices unavailable — applies to all offices' : 'All offices'}</option>
            {offices.map((office) => <option key={office.id} value={office.id}>{office.name}{office.code ? ` (${office.code})` : ''}</option>)}
          </select>
        </label>
        <button className="primary-button" type="submit" disabled={addMutation.isPending || !addDate || addName.trim().length < 2}>
          {addMutation.isPending ? 'Adding…' : 'Add holiday'}
        </button>
      </form>
      {addNotice && <p role={addNotice.includes('could not') ? 'alert' : 'status'} className={addNotice.includes('could not') ? 'status error' : 'success-notice'}>{addNotice}</p>}
    </section>

    <section className="glass-card" aria-label="Holidays list">
      <h2>Holidays</h2>
      <form className="role-form role-filter-bar" onSubmit={(event) => event.preventDefault()}>
        <label>Year
          <select value={year} onChange={(event) => setYear(Number(event.target.value))}>
            {holidayYears(currentYear).map((option) => <option key={option} value={option}>{option}</option>)}
          </select>
        </label>
        <label>Office
          <select value={officeFilter} disabled={officesQuery.isPending || officesQuery.isError} onChange={(event) => setOfficeFilter(event.target.value)}>
            <option value="">{officesQuery.isPending ? 'Loading offices…' : officesQuery.isError ? 'Offices unavailable' : 'All offices'}</option>
            {offices.map((office) => <option key={office.id} value={office.id}>{office.name}{office.code ? ` (${office.code})` : ''}</option>)}
          </select>
        </label>
        <label>Status
          <select value={statusFilter} onChange={(event) => setStatusFilter(event.target.value as 'all' | HolidayStatus)}>
            <option value="all">All</option>
            <option value="active">Active</option>
            <option value="cancelled">Cancelled</option>
          </select>
        </label>
      </form>
      {holidaysQuery.isPending && <p role="status" className="dashboard-empty">Loading holidays…</p>}
      {holidaysQuery.isError && <p role="alert" className="status error">Holidays could not be loaded. <button type="button" className="secondary-button" onClick={() => void holidaysQuery.refetch()}>Retry</button></p>}
      {holidaysQuery.isSuccess && holidays.length === 0 && <p className="dashboard-empty">No holidays for {year}.</p>}
      {holidays.length > 0 && <div className="employee-table-wrap"><table>
        <thead>
          <tr><th>Date</th><th>Name</th><th>Type</th><th>Office</th><th>Status</th><th>Actions</th></tr>
        </thead>
        <tbody>
          {holidays.map((holiday) => <tr key={holiday.id}>
            <td>{holiday.holiday_date}</td>
            <td>{holiday.name}</td>
            <td>{holiday.holiday_type}</td>
            <td>{officeName(holiday.office_id)}</td>
            <td><span className={`role-field role-status-badge status-${holiday.status}`}>{holiday.status}</span></td>
            <td>
              {holiday.status === 'active' && <button
                className="secondary-button"
                type="button"
                onClick={() => { setCancelling(holiday); setCancelReason(''); setCancelNotice(''); }}
              >
                Cancel
              </button>}
            </td>
          </tr>)}
        </tbody>
      </table></div>}
      {cancelling && <form className="role-form" aria-label="Cancel holiday" onSubmit={(event: FormEvent) => {
        event.preventDefault();
        if (cancelError) return;
        cancelMutation.mutate({ id: cancelling.id, reason: cancelReason.trim() });
      }}>
        <p className="form-note"><strong>Cancel “{cancelling.name}” ({cancelling.holiday_date})?</strong> This marks the day as a normal working day again.</p>
        <label>Cancellation reason (min 10 characters)
          <input
            required
            minLength={10}
            maxLength={1000}
            placeholder="e.g. Holiday moved to the following Monday by management."
            value={cancelReason}
            onChange={(event) => setCancelReason(event.target.value)}
          />
        </label>
        {cancelError && <p role="alert" className="status error">{cancelError}</p>}
        <div className="role-action-row">
          <button className="primary-button" type="submit" disabled={cancelError !== null || cancelMutation.isPending}>
            {cancelMutation.isPending ? 'Cancelling…' : 'Confirm cancellation'}
          </button>
          <button className="secondary-button" type="button" onClick={() => { setCancelling(null); setCancelReason(''); }}>Back</button>
        </div>
      </form>}
      {cancelNotice && <p role={cancelNotice.includes('could not') ? 'alert' : 'status'} className={cancelNotice.includes('could not') ? 'status error' : 'success-notice'}>{cancelNotice}</p>}
    </section>
  </div>;
}
