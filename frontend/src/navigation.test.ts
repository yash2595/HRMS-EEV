import { describe, expect, it } from 'vitest';
import { navItemForPath, navigation } from './navigation';
import type { Role } from './workspace';

const ROLES = Object.keys(navigation) as Role[];
const ALL_ITEMS = ROLES.flatMap((role) => navigation[role].map((item) => ({ role, ...item })));

// Labels a new joiner should never have to decode. If one of these
// comes back, the portal has slipped back into jargon.
const JARGON_LABELS = [
  'Automation',
  'Idle Exceptions',
  'Attendance Reconciliation',
  'Sessions & devices',
  'Location exemptions',
  'Onboarding review',
  'Organization',
  'Policies & Video',
  'Policy Management',
  'Monthly Analytics',
  'Team Comparison',
  'Bulk Import',
  'WFH',
  'On Duty',
  'TCR',
  'TCR Review',
  'TCR Monthly',
  'TCR Monthly Review',
  'Assignments',
  'Permissions',
  'Offices',
  'Shifts',
  'Assets',
  'Calendar',
];

describe('navigation (plain-English portal menu)', () => {
  it('has no Automation page in any portal (UI removed, backend engine untouched)', () => {
    for (const { role, label, path } of ALL_ITEMS) {
      expect(path, `${role} still routes to the Automation page`).not.toBe('/automations');
      expect(label.toLowerCase(), `${role} still shows an Automation menu item`).not.toContain('automation');
    }
    // No nav entry means App.tsx registers no route for it, so
    // /automations falls through to the "Page unavailable" route.
    expect(navItemForPath('Admin', '/automations')).toBeUndefined();
  });

  it('gives every page a plain one-line description of what it is for', () => {
    for (const { role, label, path, description } of ALL_ITEMS) {
      expect(description.trim().length, `${role} ${path} (${label}) has no description`).toBeGreaterThan(15);
      expect(description, `${role} ${path} description should be one short line`).not.toContain('\n');
      expect(description.length, `${role} ${path} description is too long for a page header`).toBeLessThanOrEqual(140);
    }
  });

  it('uses no jargon labels in any portal', () => {
    for (const { role, label, path } of ALL_ITEMS) {
      expect(JARGON_LABELS, `${role} ${path} still uses jargon label "${label}"`).not.toContain(label);
    }
  });

  it('keeps the renamed pages on their original paths', () => {
    expect(navItemForPath('Employee', '/idle-exceptions')?.label).toBe('Idle Time');
    expect(navItemForPath('Team Leader', '/idle-exceptions')?.label).toBe('Idle Time Review');
    expect(navItemForPath('Admin', '/idle-exceptions')?.label).toBe('Idle Time Review');
    expect(navItemForPath('HR', '/attendance-reconciliation')?.label).toBe('Attendance Matching');
    expect(navItemForPath('Admin', '/attendance-reconciliation')?.label).toBe('Attendance Matching');
    expect(navItemForPath('Employee', '/sessions')?.label).toBe('Devices & Logins');
    expect(navItemForPath('Admin', '/organization')?.label).toBe('Departments & Teams');
    expect(navItemForPath('Admin', '/policy-settings')?.label).toBe('Policy Settings');
    expect(navItemForPath('Employee', '/wfh')?.label).toBe('Work From Home');
    expect(navItemForPath('Employee', '/tcr-monthly')?.label).toBe('Monthly Report (TCR)');
    expect(navItemForPath('HR', '/import')?.label).toBe('Upload Employee List');
    expect(navItemForPath('Admin', '/location-exemptions')?.label).toBe('Location Permission');
  });

  it('does not list the same page twice for a role (duplicate menu entries)', () => {
    for (const role of ROLES) {
      const paths = navigation[role].map((item) => item.path);
      expect(new Set(paths).size, `${role} has duplicate nav paths`).toBe(paths.length);
      const labels = navigation[role].map((item) => item.label);
      expect(new Set(labels).size, `${role} has duplicate nav labels`).toBe(labels.length);
    }
    // The Team Leader "Assignments" entry rendered the exact same
    // page as "Project Tasks" and was removed as a duplicate.
    expect(navItemForPath('Team Leader', '/assignments')).toBeUndefined();
    expect(navItemForPath('Team Leader', '/tasks')?.label).toBe('Project Tasks');
  });

  it('resolves heading label and description from the same metadata as the sidebar', () => {
    for (const { role, label, path, description } of ALL_ITEMS) {
      const found = navItemForPath(role, path);
      expect(found?.label).toBe(label);
      expect(found?.description).toBe(description);
    }
  });
});
