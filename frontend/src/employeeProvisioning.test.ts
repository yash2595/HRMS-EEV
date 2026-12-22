import { describe, expect, it } from 'vitest';
import {
  activationCodeSuccessNotice, activeProvisioningRows, buildEmployeeProvisioningPayload, changeProvisioningDepartment,
  changeProvisioningOffice, employeeEmploymentTypeOptions, provisioningDesignations, provisioningTeams,
} from './employeeProvisioning';

describe('employee provisioning form contract', () => {
  it('keeps only active departments and designations in the selected department', () => {
    const rows = [
      { id: 1, status: 'active', department_id: 5, name: 'Developer' },
      { id: 2, status: 'inactive', department_id: 5, name: 'Former title' },
      { id: 3, status: 'active', department_id: 6, name: 'Other department' },
      { id: 4, status: 'active', department_id: 5, code: 'REVIEW-SYSADMIN', name: 'Bootstrap admin' },
    ];

    expect(activeProvisioningRows(rows)).toEqual([rows[0], rows[2], rows[3]]);
    expect(provisioningDesignations(rows, '5')).toEqual([rows[0]]);
  });

  it('resets department-dependent designation and team values', () => {
    const form = { department_id: '5', designation_id: '17', team_id: '25', office_id: '2' };
    expect(changeProvisioningDepartment(form, '6')).toEqual({
      department_id: '6', designation_id: '', team_id: '', office_id: '2',
    });
  });

  it('limits teams to the selected department and office, keeping location-neutral teams', () => {
    const rows = [
      { id: 1, status: 'active', department_id: 5, office_id: 2 },
      { id: 2, status: 'active', department_id: 5, office_id: null },
      { id: 3, status: 'active', department_id: 5, office_id: 3 },
      { id: 4, status: 'inactive', department_id: 5, office_id: 2 },
    ];
    expect(provisioningTeams(rows, '5', '2')).toEqual([rows[0], rows[1]]);
    expect(changeProvisioningOffice({ department_id: '5', office_id: '2', team_id: '1' }, '3', rows).team_id).toBe('');
    expect(changeProvisioningOffice({ department_id: '5', office_id: '2', team_id: '2' }, '3', rows).team_id).toBe('2');
  });

  it('serializes numeric references, a required office, the optional team and separate account role', () => {
    const payload = buildEmployeeProvisioningPayload({
      full_name: 'Yash Example', easy_timepro_id: ' 1001 ', official_email: 'yash@example.test', mobile_number: '+91 98765 43210',
      department_id: '5', designation_id: '17', office_id: '2', reporting_manager_employee_id: '19',
      team_id: '', joining_date: '2026-12-20', pre_onboarding_date: '2026-12-15', employment_type: 'Full-time',
    }, 'HR');
    expect(payload).toMatchObject({
      role: 'HR', easy_timepro_id: '1001', department_id: 5, designation_id: 17, office_id: 2,
      reporting_manager_employee_id: 19, team_id: null, employment_type: 'Full-time',
    });
    expect(Number.isNaN(payload.office_id)).toBe(false);
  });

  it('sends null reporting manager for Manager/HR who report to Director/Admin', () => {
    const payload = buildEmployeeProvisioningPayload({
      full_name: 'Mgr Example', easy_timepro_id: '1002', official_email: 'mgr@example.test', mobile_number: '9876543210',
      department_id: '5', designation_id: '17', office_id: '2', reporting_manager_employee_id: '',
      team_id: '', joining_date: '2026-12-20', pre_onboarding_date: '2026-12-15', employment_type: 'Full-time',
    }, 'Manager');
    expect(payload.reporting_manager_employee_id).toBeNull();
  });

  it('offers only values that fit Laravel’s employment type contract', () => {
    expect(employeeEmploymentTypeOptions.length).toBeGreaterThan(0);
    for (const value of employeeEmploymentTypeOptions) {
      expect(value).toMatch(/^[A-Za-z][A-Za-z0-9 _-]{0,31}$/);
    }
  });

  it('formats a clean success notice whenever an activation code is created', () => {
    expect(activationCodeSuccessNotice('sameer@internboot.com', 'below'))
      .toBe('Activation code created successfully for sameer@internboot.com. Share it from the pending invitation below.');
    expect(activationCodeSuccessNotice('', 'inline'))
      .toBe('Activation code created successfully. Share the one-time code below.');
  });
});
