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
});
