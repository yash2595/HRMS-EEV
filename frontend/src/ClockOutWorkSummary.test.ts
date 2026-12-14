import { describe, expect, it } from 'vitest';
import {
  composeOvertimeReport,
  isOvertimeSessionFor,
  logoutSummaryBlockers,
  logoutSummaryIsValid,
  mapServerRowErrors,
  minutesHint,
  sessionMinuteCap,
  summaryRowErrors,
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

describe('second same-day clock-out (2026-12-14 regression)', () => {
  it('clips pre-fill to the current session so it is submittable once notes are filled', () => {
    // Yash: out 12:13 IST, back in 13:02 IST, clock-out ~13:55 IST.
    // Whole-day intervals include the morning session (already submitted
    // to the TCR draft); only the second session may pre-fill.
    const now = Date.parse('2026-12-14T08:25:00Z'); // 13:55 IST
    const checkIn = '2026-12-14T07:32:00Z'; // 13:02 IST
    const cap = sessionMinuteCap(checkIn, now);
    expect(cap).toBe(53);
    const rows = trackedSummaryRows([
      {
        project_id: 3, project_name: 'Alpha', task_id: 11, task_code: 'ALP-T1', task_title: 'Morning work',
        started_at_utc: '2026-12-14T04:30:00Z', ended_at_utc: '2026-12-14T06:30:00Z', // first session
      },
      {
        project_id: 3, project_name: 'Alpha', task_id: 11, task_code: 'ALP-T1', task_title: 'Morning work',
        started_at_utc: '2026-12-14T07:40:00Z', ended_at_utc: '2026-12-14T08:10:00Z', // second session
      },
    ], now, checkIn).map((row) => ({ ...row, workDone: 'Did the work properly.' }));
    expect(rows).toHaveLength(1);
    expect(rows[0]).toMatchObject({ trackedMinutes: 30, minutes: '30' });
    expect(summaryTotalMinutes(rows)).toBe(30);
    expect(logoutSummaryIsValid(rows, cap)).toBe(true);
  });

  it('drops intervals ending at/before check-in and clips straddling ones without rescaling', () => {
    const now = Date.parse('2026-12-14T08:25:00Z');
    const rows = trackedSummaryRows([
      { // ends exactly at check-in: belongs to the earlier session
        project_id: 3, task_id: 11, task_title: 'Earlier',
        started_at_utc: '2026-12-14T06:32:00Z', ended_at_utc: '2026-12-14T07:32:00Z',
      },
      { // straddles check-in: only 07:32–08:02 (30 min) counts, not 60
        project_id: 3, task_id: 12, task_title: 'Straddling',
        started_at_utc: '2026-12-14T07:02:00Z', ended_at_utc: '2026-12-14T08:02:00Z',
      },
      { // still running past now: clipped to now (08:25), 25 min
        project_id: 3, task_id: 13, task_title: 'Running',
        started_at_utc: '2026-12-14T08:00:00Z', ended_at_utc: null,
      },
    ], now, '2026-12-14T07:32:00Z');
    expect(rows.map((row) => [row.taskId, row.minutes])).toEqual([[12, '30'], [13, '25']]);
  });
});

describe('validation messaging', () => {
  const base = { key: 'a', projectId: 3, taskId: 11, label: 'Task', trackedMinutes: 60, minutes: '60', workDone: 'Done.' };

  it('names exact blockers with numbers', () => {
    const rows = [
      { ...base, minutes: '100', workDone: '' },
      { ...base, key: 'b', minutes: '50', workDone: 'x' },
    ];
    expect(logoutSummaryBlockers(rows, 53)).toEqual([
      '2 entries need a work-done note (at least 3 characters).',
      'Total 150 min is 97 over this session (53 min). Reduce the minutes to match this session only.',
    ]);
    expect(logoutSummaryBlockers([], 53)).toEqual([
      'Add at least one entry — general work or a task — before clocking out.',
    ]);
  });

  it('explains float/empty minutes and short notes per row, and counts floats in the total', () => {
    expect(summaryRowErrors({ ...base, minutes: '45.5' }).minutes).toContain('whole number');
    expect(summaryRowErrors({ ...base, minutes: '' }).minutes).toContain('whole number');
    expect(summaryRowErrors({ ...base, minutes: '0' }).minutes).toContain('between 1 and 1440');
    expect(summaryRowErrors({ ...base, minutes: '1441' }).minutes).toContain('1441');
    expect(summaryRowErrors({ ...base, workDone: 'ab' }).note).toContain('currently 2');
    expect(summaryTotalMinutes([{ ...base, minutes: '45.5' }, { ...base, key: 'b', minutes: '10' }])).toBe(55.5);
    expect(minutesHint('90')).toBe('1h 30m');
    expect(minutesHint(45)).toBe('45m');
    expect(minutesHint('')).toBe('');
  });

  it('rejects more than 50 rows with a named blocker', () => {
    const rows = Array.from({ length: 51 }, (_, i) => ({ ...base, key: `r${i}`, minutes: '1' }));
    expect(logoutSummaryIsValid(rows, 1440)).toBe(false);
    expect(logoutSummaryBlockers(rows, 1440)[0]).toContain('Too many entries: 51 (maximum 50)');
  });
});

describe('overtime report composition', () => {
  const entry = (minutes: number, work_done: string) => ({ project_task_id: 11, minutes, work_done });

  it('prefers the typed note and caps it at 4000 chars', () => {
    expect(composeOvertimeReport([entry(30, 'Composed')], 'Typed note')).toBe('Typed note');
    expect(composeOvertimeReport([], 'x'.repeat(5000))).toHaveLength(4000);
  });

  it('truncates composed lines at a line boundary within 4000 chars', () => {
    const entries = Array.from({ length: 20 }, () => entry(30, 'y'.repeat(400)));
    const report = composeOvertimeReport(entries, '');
    expect(report.length).toBeLessThanOrEqual(4000);
    expect(report.endsWith('y')).toBe(true);
    expect(report.split('\n').every((line) => line.endsWith('y'.repeat(400)))).toBe(true);
    // A single oversized line is hard-truncated rather than dropped.
    expect(composeOvertimeReport([entry(30, 'z'.repeat(5000))], '')).toHaveLength(4000);
  });
});

describe('server error mapping', () => {
  it('maps work_summary.N.* and entries.N.* onto rows', () => {
    const mapped = mapServerRowErrors({
      'work_summary.0.minutes': ['Too many minutes.'],
      'entries.1.work_done': ['Note rejected.'],
      'work_summary': ['Summary invalid.'],
      location: ['Ignored here.'],
    });
    expect(mapped.rowErrors).toEqual({ 0: ['Too many minutes.'], 1: ['Note rejected.'] });
    expect(mapped.general).toEqual(['Summary invalid.']);
    expect(mapServerRowErrors(null)).toEqual({ rowErrors: {}, general: [] });
  });
});

describe('isOvertimeSessionFor overnight wrap + timezone', () => {
  const nightShift = { start: '22:00', end: '06:00', timezone: 'Asia/Kolkata', is_after_hours: false };
  it('treats the wrapped window as inside, not always-overtime', () => {
    // 23:30 IST = 18:00 UTC, 02:00 IST = 20:30 UTC previous day: inside.
    expect(isOvertimeSessionFor('2026-12-14T18:00:00Z', nightShift)).toBe(false);
    expect(isOvertimeSessionFor('2026-12-14T20:30:00Z', nightShift)).toBe(false);
    // 12:00 IST = 06:30 UTC: outside the night window.
    expect(isOvertimeSessionFor('2026-12-14T06:30:00Z', nightShift)).toBe(true);
    // Exactly at end 06:00 IST = 00:30 UTC: outside.
    expect(isOvertimeSessionFor('2026-12-14T00:30:00Z', nightShift)).toBe(true);
  });
  it('uses the office timezone instead of a hardcoded IST offset', () => {
    const dubai = { start: '09:00', end: '18:00', timezone: 'Asia/Dubai', is_after_hours: false };
    // 05:30 UTC = 09:30 Dubai (inside) but 11:00 IST would also be inside;
    // 14:30 UTC = 18:30 Dubai (outside) while IST 20:00 also outside —
    // use 04:00 UTC = 08:00 Dubai (outside) vs 09:30 IST (inside).
    expect(isOvertimeSessionFor('2026-12-14T04:00:00Z', dubai)).toBe(true);
    expect(isOvertimeSessionFor('2026-12-14T04:00:00Z', { ...dubai, timezone: 'Asia/Kolkata' })).toBe(false);
  });
  it('a 24-hour window has no outside', () => {
    expect(isOvertimeSessionFor('2026-12-14T00:00:00Z',
      { start: '09:00', end: '09:00', timezone: 'Asia/Kolkata', is_after_hours: false })).toBe(false);
  });
});
