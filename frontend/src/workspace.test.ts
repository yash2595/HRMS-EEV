import { describe, expect, it } from 'vitest';
import type { Workspace } from './api';
import { canSwitchWorkspace, roleFromWorkspace } from './workspace';

const workspace = (name: string): Workspace => ({ id: name.length, name, permissions: [] });

describe('workspace access controls', () => {
  it('shows workspace switching only to explicitly assigned Manager and Team Leader accounts', () => {
    expect(canSwitchWorkspace([workspace('Admin')])).toBe(false);
    expect(canSwitchWorkspace([workspace('HR')])).toBe(false);
    expect(canSwitchWorkspace([workspace('Employee')])).toBe(false);
    expect(canSwitchWorkspace([workspace('Manager')])).toBe(false);
    expect(canSwitchWorkspace([workspace('Manager'), workspace('Team Leader'), workspace('Employee')])).toBe(true);
    expect(canSwitchWorkspace([workspace('Team Leader'), workspace('Employee')])).toBe(true);
  });

  it('recognizes only supported workspaces and does not infer roles from client data', () => {
    expect(roleFromWorkspace(workspace('Manager'))).toBe('Manager');
    expect(roleFromWorkspace(workspace('Candidate'))).toBeNull();
    expect(roleFromWorkspace(null)).toBeNull();
  });
});
