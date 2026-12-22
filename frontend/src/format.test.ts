import { describe, expect, it } from 'vitest';
import {
  cleanRecordFields,
  extractRowTitle,
  formatCurrencyAmount,
  formatDateOnly,
  formatDurationMinutes,
  formatDurationSeconds,
  formatEnumText,
  formatFieldLabel,
  formatReadableValue,
  formatTimestamp,
  isSectionAvailable,
  isSectionLinkOnly,
  notificationSelectOption,
} from './format';

describe('shared data formatting helpers', () => {
  it('formats durations, dates, timestamps, currency, and enum codes into human-readable text', () => {
    expect(formatDurationSeconds(45)).toBe('45s');
    expect(formatDurationSeconds(3660)).toBe('1 h 1 min');
    expect(formatDurationMinutes(90)).toBe('1 h 30 min');
    expect(formatDateOnly('2026-12-07')).toContain('2026');
    expect(formatTimestamp('2026-12-07T04:00:00.000000Z')).toContain('2026');
    expect(formatEnumText('pending_hr_verification')).toBe('Pending HR verification');
    expect(formatEnumText('SYSTEM_WORK')).toBe('System work');
    expect(formatCurrencyAmount('12500.50', 'INR')).toContain('12,500.5');
    expect(formatFieldLabel('tcr_status')).toBe('TCR status');
  });

  it('never emits JSON brackets or sensitive fields when formatting nested objects and arrays', () => {
    const nested = {
      id: 7,
      employee_id: 12,
      employee_name: 'Asha Rao',
      api_token: 'secret-value',
      storage_key: 'private/file.pdf',
      permissions: ['attendance.view', 'tcr.manage'],
      sessions: [
        { id: 3, check_in_at_utc: '2026-12-07T04:00:00Z', work_mode: 'office' },
      ],
    };

    const fields = cleanRecordFields(nested);
    const rendered = JSON.stringify(fields);
    expect(rendered).not.toContain('secret-value');
    expect(rendered).not.toContain('private/file.pdf');
    expect(rendered).not.toContain('employee_id');
    expect(formatReadableValue('sessions', nested.sessions)).not.toContain('{');
    expect(formatReadableValue('permissions', nested.permissions)).toBe('attendance.view; tcr.manage');
  });

  it('recognizes both availability and status section contracts', () => {
    expect(isSectionAvailable({ availability: 'available', data: {} })).toBe(true);
    expect(isSectionAvailable({ availability: 'unavailable' })).toBe(false);
    expect(isSectionAvailable({ status: 'ready', data: {} })).toBe(true);
    expect(isSectionLinkOnly({ availability: 'link_only', data: null })).toBe(true);
  });

  it('extracts readable row titles without falling back to raw #1 codes when named fields exist', () => {
    expect(extractRowTitle({ work_date: '2026-12-07', status: 'present' }, 0)).toContain('2026');
    expect(extractRowTitle({ subject: 'Weekly Sync' }, 0)).toBe('Weekly Sync');
  });

  it('unpacks JSON-encoded strings and omits raw internal API endpoints', () => {
    const notificationRow = {
      id: 'notif-1',
      data: '{"title":"Welcome to Q4 Sprint","message":"Tasks assigned","category":"announcement"}',
      endpoint: '/api/v1/attendance/discrepancies',
      source_url: '/api/v1/project-dashboard/team',
    };
    const fields = cleanRecordFields(notificationRow);
    const rendered = JSON.stringify(fields);
    expect(rendered).toContain('Welcome to Q4 Sprint');
    expect(rendered).not.toContain('{\\"title');
    expect(rendered).not.toContain('/api/v1/');
    expect(extractRowTitle(notificationRow, 0)).toBe('Welcome to Q4 Sprint');
    expect(notificationSelectOption(notificationRow)).toEqual({
      id: 'notif-1',
      label: 'Welcome to Q4 Sprint · Unread',
    });
  });

  it('strips internal database IDs, audit timestamps, hashes, and empty values from cleanRecordFields', () => {
    const dirtyRow = {
      id: 42,
      employee_id: 7,
      employee_name: 'Riya Verma',
      attendance_day_id: 99,
      attendance_session_id: 108,
      office_id: 3,
      work_timezone: 'Asia/Kolkata',
      created_at: '2026-12-07T04:00:00Z',
      updated_at: '2026-12-07T04:10:00Z',
      deleted_at: null,
      payload_hash: 'abc123',
      status: 'approved',
      notes: '',
      total_minutes: 120,
    };
    expect(cleanRecordFields(dirtyRow)).toEqual([
      ['Employee', 'Riya Verma'],
      ['Status', 'Approved'],
      ['Total time', '2 h'],
    ]);
  });

  it('never leaks URL, *_id, or *_code fields through the generic renderer', () => {
    const fields = cleanRecordFields({
      id: 9,
      title: 'Quarterly review',
      status: 'scheduled',
      meeting_id: 44,
      salary_component_id: 3,
      employee_salary_record_id: 12,
      leave_type_code: 'PL',
      code: 'MTG-44',
      document_url: 'https://hrms.e2vllp.com/storage/private.pdf',
      download_link: '/api/v1/documents/9/download',
      file_path: 'private/documents/9.pdf',
      event_key: 'meeting.scheduled',
      client_device_uuid: 'b3f1c2d4-0000-4000-8000-000000000000',
      website: 'https://example.com/internal',
      action: '/api/v1/meetings/44/join',
    });
    const rendered = JSON.stringify(fields);
    expect(rendered).toContain('Quarterly review');
    expect(rendered).toContain('Scheduled');
    for (const leaked of ['MTG-44', 'meeting.scheduled', 'hrms.e2vllp.com', '/api/v1/', 'private/documents', 'example.com', 'b3f1c2d4', '"44"', 'PL']) {
      expect(rendered).not.toContain(leaked);
    }
    expect(extractRowTitle({ code: 'MTG-44', event_key: 'meeting.scheduled' }, 0)).toBe('Item 1');
  });

  it('never leaks internal keys from nested objects or arrays', () => {
    const fields = cleanRecordFields({
      employee_name: 'Asha Rao',
      approver: { id: 5, name: 'Dev Shah', employee_code: 'EEV-005', profile_url: 'https://hrms.e2vllp.com/employees/5' },
      attachments: [{ id: 1, name: 'Offer letter', document_id: 77, storage_path: 'private/offer.pdf', download_url: '/api/v1/documents/77' }],
    });
    const rendered = JSON.stringify(fields);
    expect(rendered).toContain('Dev Shah');
    expect(rendered).toContain('Offer letter');
    for (const leaked of ['EEV-005', 'hrms.e2vllp.com', '/api/v1/', 'private/offer.pdf', '77']) {
      expect(rendered).not.toContain(leaked);
    }
  });

  it('shows only whitelisted safe fields for salary records', () => {
    const fields = cleanRecordFields({
      id: 21,
      employee_id: 7,
      employee_name: 'Riya Verma',
      effective_from: '2026-04-01',
      effective_to: null,
      pay_frequency: 'monthly',
      gross_amount: '85000.00',
      currency: 'INR',
      status: 'active',
      payroll_batch_id: 99,
      slip_url: 'https://hrms.e2vllp.com/storage/slip-21.pdf',
      internal_note_code: 'SAL-SECRET',
      components: [
        { code: 'BASIC', name: 'Basic pay', component_type: 'earning', amount: '42500.00', currency: 'INR', salary_component_id: 1 },
        { code: 'HRA', name: 'House rent allowance', component_type: 'earning', amount: '21250.00', currency: 'INR' },
      ],
    });
    const rendered = JSON.stringify(fields);
    expect(fields.map(([label]) => label)).toEqual([
      'Employee', 'Effective from', 'Pay frequency', 'Gross amount', 'Currency', 'Status', 'Components',
    ]);
    expect(rendered).toContain('85,000');
    expect(rendered).toContain('Basic pay');
    expect(rendered).toContain('42,500');
    for (const leaked of ['BASIC', 'HRA', 'SAL-SECRET', 'hrms.e2vllp.com', 'payroll', '99']) {
      expect(rendered).not.toContain(leaked);
    }
  });
});
