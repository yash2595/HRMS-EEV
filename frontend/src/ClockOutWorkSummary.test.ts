import { describe, expect, it } from 'vitest';
import {
  logoutSummaryIsValid,
  sessionMinuteCap,
  summaryTotalMinutes,
  trackedSummaryRows,
} from './ClockOutWorkSummary';

describe('logout work summary helpers', () => {
  it('pre-fills one row per tracked task with summed tracked minutes', () => {
    const now = Date.parse('2026-12-13T12:00:00Z');
    const rows = trackedSummaryRows([
      {
        project_id: 3, project_name: 'Alpha', task_id: 11, task_code: 'ALP-T1', task_title: 'Build logout summary',
        started_at_utc: '2026-12-13T10:00:00Z', ended_at_utc: '2026-12-13T10:45:00Z',
      },
      {
        project_id: 3, project_name: 'Alpha', task_id: 11, task_code: 'ALP-T1', task_title: 'Build logout summary',
        started_at_utc: '2026-12-13T11:00:00Z', ended_at_utc: null, // still running: counts to now
      },
      {
        project_id: 4, project_name: 'Beta', task_id: 12, task_code: null, task_title: 'Reviews',
        started_at_utc: '2026-12-13T11:50:00Z', ended_at_utc: '2026-12-13T11:50:40Z', // under a minute
      },
    ], now);

    expect(rows).toHaveLength(2);
    expect(rows[0]).toMatchObject({ projectId: 3, taskId: 11, trackedMinutes: 105, minutes: '105' });
    expect(rows[0]?.label).toContain('ALP-T1');
    // A tracked task always pre-fills at least 1 minute so it can be confirmed.
    expect(rows[1]).toMatchObject({ projectId: 4, taskId: 12, trackedMinutes: 0, minutes: '1' });
  });

  it('gates clock-out until every entry has minutes and a note within the session cap', () => {
    const base = { key: 'a', projectId: 3, taskId: 11, label: 'Task', trackedMinutes: 60, minutes: '60', workDone: '' };
    expect(logoutSummaryIsValid([], 120)).toBe(false);
    expect(logoutSummaryIsValid([base], 120)).toBe(false); // no work-done note yet
    expect(logoutSummaryIsValid([{ ...base, workDone: 'Done the thing.' }], 120)).toBe(true);
    expect(logoutSummaryIsValid([{ ...base, minutes: '0', workDone: 'Done the thing.' }], 120)).toBe(false);
    expect(logoutSummaryIsValid([{ ...base, minutes: '121', workDone: 'Done the thing.' }], 120)).toBe(false); // over session
    expect(logoutSummaryIsValid([{ ...base, workDone: 'ab' }], 120)).toBe(false); // note too short
    expect(summaryTotalMinutes([{ ...base, minutes: '45' }, { ...base, key: 'b', minutes: '15' }])).toBe(60);
  });

  it('caps total minutes at the session length, rounded up, at least one minute', () => {
    const start = '2026-12-13T10:00:00Z';
    expect(sessionMinuteCap(start, Date.parse('2026-12-13T10:00:30Z'))).toBe(1);
    expect(sessionMinuteCap(start, Date.parse('2026-12-13T12:00:00Z'))).toBe(120);
    expect(sessionMinuteCap(start, Date.parse('2026-12-13T12:00:01Z'))).toBe(121);
    expect(sessionMinuteCap(null, Date.now())).toBe(1440);
  });
});
