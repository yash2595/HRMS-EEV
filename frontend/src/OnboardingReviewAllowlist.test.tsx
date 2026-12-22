// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { CandidateReviewSummary } from './OnboardingWorkflow';

describe('onboarding review allowlist', () => {
  afterEach(() => cleanup());

  it('renders only allowlisted fields and never leaks raw/internal values', () => {
    render(
      <CandidateReviewSummary
        details={{
          employee: {
            name: 'Test Candidate',
            employee_number: 'E100',
            official_email: 'candidate@example.test',
            joining_date: '2026-12-20',
            department: 'Engineering',
            id: 999001,
            internal_secret: 'LEAK-EMPLOYEE',
            bank_account_number: 'LEAK-BANK',
            employment_ended_at: '2020-01-01',
            teams: [{ name: 'Alpha', membership_type: 'primary', id: 555001 }],
            reporting_managers: [{ name: 'Manager One', employee_number: 'E1', employee_id: 777001 }],
          },
          submission: { version: 2, status: 'submitted', submitted_at_utc: '2026-12-19T04:30:00Z' },
          personal_information: {
            father_name: 'Father Name',
            mobile_number: '9000000000',
            aadhaar_number: 'LEAK-AADHAAR',
            raw_payload: { nested: 'LEAK-NESTED' },
          },
          addresses: [{
            address_type: 'current', line_1: '1 Main Street', city: 'Pune',
            proof_document_id: 424242, internal_note: 'LEAK-ADDRESS',
          }],
          emergency_contacts: [{
            contact_name: 'Contact One', relationship: 'Sibling',
            phone_number: '9111111111', is_primary: true, id: 888001,
          }],
          education_records: [{
            qualification: 'BTech', institution: 'Example University',
            passing_year: 2020, certificate_document_id: 313131, marksheet_document_id: 323232,
          }],
          employment_history: [{
            company_name: 'Acme', designation: 'Developer', joined_on: '2021-01-01',
            onboarding_sort_order: 9, salary: 'LEAK-SALARY',
          }],
          policy_acceptances: [{
            title: 'Code of Conduct', version: 2, policy_type: 'code', mandatory: true,
            accepted_at_utc: '2026-12-19T04:30:00Z', policy_document_id: 606060,
          }],
          orientation: {
            watched_seconds: 120, duration_seconds: 180,
            completed_at_utc: '2026-12-19T04:30:00Z',
            content_version: 'LEAK-VERSION', tracking_state: 'LEAK-TRACKING',
            last_position_seconds: 119,
          },
        }}
      />,
    );

    // Allowlisted values still show.
    for (const text of ['Test Candidate', 'Engineering', 'Father Name', '1 Main Street',
      'Contact One', 'BTech', 'Acme', 'Code of Conduct', '120']) {
      expect(screen.getByText(new RegExp(text))).toBeTruthy();
    }
    // Raw/internal values and their labels never reach the screen.
    const rendered = document.body.textContent ?? '';
    for (const leak of ['LEAK-EMPLOYEE', 'LEAK-BANK', 'LEAK-AADHAAR', 'LEAK-NESTED',
      'LEAK-ADDRESS', 'LEAK-SALARY', 'LEAK-VERSION', 'LEAK-TRACKING',
      '999001', '424242', '313131', '323232', '606060', '555001', '777001', '888001']) {
      expect(rendered).not.toContain(leak);
    }
    for (const label of [/Proof Document/i, /Certificate Document/i, /Marksheet Document/i,
      /Sort Order/i, /Tracking State/i, /Content Version/i, /Internal Secret/i]) {
      expect(screen.queryByText(label)).toBeNull();
    }
  });

  it('mobile onboarding CSS collapses grids to one column without fixed minimum tracks', () => {
    const styles = readFileSync(join(process.cwd(), 'src/styles.css'), 'utf8');
    const mobile = styles.slice(styles.indexOf('Mobile onboarding'));
    expect(mobile).toContain('@media (max-width: 760px)');
    expect(mobile).toContain('.onboarding-form,');
    expect(mobile).toContain('.onboarding-fieldset,');
    expect(mobile).toContain('.edu-picker-grid { grid-template-columns: minmax(0, 1fr); }');
    expect(mobile).toContain('.onboarding-field input,');
    expect(mobile).toContain('min-width: 0; max-width: 100%;');
    expect(mobile).toContain('@media (max-width: 390px)');
  });
});
