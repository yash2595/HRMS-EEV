import { describe, expect, it } from 'vitest';
import { assistantFeatures, assistantRequest } from './aiAssistant';

const values = {
  question: '  What is the policy?  ', workDate: '2026-12-04', documentId: '23', meetingId: '41',
  projectId: '8', from: '2026-12-01', to: '2026-12-04',
};

describe('HRMS assistant request contracts', () => {
  it('offers the approved assistance categories without treating AI as an approval workflow', () => {
    expect(assistantFeatures.map(({ id }) => id)).toEqual([
      'tcr_draft', 'policy_question', 'document_extract', 'meeting_assist', 'task_assignment_suggestions', 'finance_insights',
    ]);
    expect(assistantFeatures.find(({ id }) => id === 'task_assignment_suggestions')?.description).toContain('currently unavailable');
  });

  it('sends only the selected source identifiers and trims policy questions', () => {
    expect(assistantRequest('policy_question', values)).toEqual({ feature: 'policy_question', question: 'What is the policy?' });
    expect(assistantRequest('tcr_draft', values)).toEqual({ feature: 'tcr_draft', work_date: '2026-12-04' });
    expect(assistantRequest('document_extract', values)).toEqual({ feature: 'document_extract', document_id: '23' });
    expect(assistantRequest('meeting_assist', values)).toEqual({ feature: 'meeting_assist', meeting_id: '41' });
  });

  it('sends a bounded finance period and no extra project metrics from the browser', () => {
    expect(assistantRequest('finance_insights', values)).toEqual({
      feature: 'finance_insights', project_id: '8', from: '2026-12-01', to: '2026-12-04',
    });
  });
});
