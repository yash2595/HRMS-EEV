export type AssistantFeature = 'tcr_draft' | 'policy_question' | 'document_extract' | 'meeting_assist' | 'task_assignment_suggestions' | 'finance_insights';
export type AssistantFormValues = { question: string; workDate: string; documentId: string; meetingId: string; projectId: string; from: string; to: string };

export const assistantFeatures: Array<{ id: AssistantFeature; label: string; description: string }> = [
  { id: 'tcr_draft', label: 'TCR description', description: 'Drafts wording from recorded work descriptions; never adds hours or saves a TCR.' },
  { id: 'policy_question', label: 'Policy Q&A', description: 'Answers from current, verified policy documents and returns cited versions.' },
  { id: 'document_extract', label: 'Document extraction', description: 'Extracts limited resume or employment/education facts for human review.' },
  { id: 'meeting_assist', label: 'Meeting notes', description: 'Drafts a summary and action items from authorized agenda or authored minutes.' },
  { id: 'task_assignment_suggestions', label: 'Task suggestions', description: 'Requires an authoritative employee skills source; currently unavailable.' },
  { id: 'finance_insights', label: 'Project finance insights', description: 'Describes backend-calculated project metrics for authorized finance viewers.' },
];

export function assistantRequest(feature: AssistantFeature, values: AssistantFormValues): Record<string, string> {
  switch (feature) {
    case 'tcr_draft': return { feature, work_date: values.workDate };
    case 'policy_question': return { feature, question: values.question.trim() };
    case 'document_extract': return { feature, document_id: values.documentId };
    case 'meeting_assist': return { feature, meeting_id: values.meetingId };
    case 'finance_insights': return { feature, project_id: values.projectId, ...(values.from ? { from: values.from } : {}), ...(values.to ? { to: values.to } : {}) };
    case 'task_assignment_suggestions': return { feature };
  }
}
