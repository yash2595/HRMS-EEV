export type ProvisioningRow = Record<string, unknown>;

export const employeeEmploymentTypeOptions = [
  'Full-time',
  'Part-time',
  'Contract',
  'Fixed-term',
] as const;

export function activeProvisioningRows(rows: ProvisioningRow[]): ProvisioningRow[] {
  return rows.filter((row) => row.status === 'active');
}

export function provisioningDesignations(rows: ProvisioningRow[], departmentId: string): ProvisioningRow[] {
  return activeProvisioningRows(rows).filter((row) => String(row.department_id) === departmentId
    && String(row.code) !== 'REVIEW-SYSADMIN');
}

export function provisioningTeams(rows: ProvisioningRow[], departmentId: string, officeId: string): ProvisioningRow[] {
  return activeProvisioningRows(rows).filter((row) => String(row.department_id) === departmentId
    && (row.office_id === null || row.office_id === undefined || String(row.office_id) === officeId));
}

export function changeProvisioningDepartment<T extends Record<string, string>>(form: T, departmentId: string): T {
  return { ...form, department_id: departmentId, designation_id: '', team_id: '' };
}

export function changeProvisioningOffice<T extends Record<string, string>>(form: T, officeId: string, teams: ProvisioningRow[]): T {
  const selectedTeam = teams.find((row) => String(row.id) === form.team_id);
  const teamStillMatches = selectedTeam !== undefined && selectedTeam.status === 'active'
    && String(selectedTeam.department_id) === form.department_id
    && (selectedTeam.office_id === null || selectedTeam.office_id === undefined || String(selectedTeam.office_id) === officeId);

  return { ...form, office_id: officeId, team_id: teamStillMatches ? form.team_id : '' };
}

export function activationCodeSuccessNotice(email?: string, location: 'below' | 'inline' = 'below'): string {
  const cleanEmail = email?.trim() ?? '';
  const suffix = location === 'below'
    ? 'Share it from the pending invitation below.'
    : 'Share the one-time code below.';
  return cleanEmail
    ? `Activation code created successfully for ${cleanEmail}. ${suffix}`
    : `Activation code created successfully. ${suffix}`;
}

export function buildEmployeeProvisioningPayload(form: Record<string, string>, role: 'Employee' | 'HR' | 'Manager' = 'Employee') {
  return {
    ...form,
    easy_timepro_id: String(form.easy_timepro_id ?? '').trim(),
    role,
    department_id: Number(form.department_id),
    designation_id: Number(form.designation_id),
    office_id: Number(form.office_id),
    reporting_manager_employee_id: form.reporting_manager_employee_id ? Number(form.reporting_manager_employee_id) : null,
    team_id: form.team_id ? Number(form.team_id) : null,
  };
}
