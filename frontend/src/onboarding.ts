import { api, apiBlob } from './api';

export type Page<T> = { data: T[]; meta?: { current_page: number; last_page: number; total: number } };
export type DocumentItem = {
  id: number; document_type: string; verification_status: string; employment_history_id?: number | null;
  employment_evidence_period?: string | null; size_bytes?: number; uploaded_at_utc?: string;
};
export type PolicyItem = {
  id: number; policy_type: string; version: string; title?: string | null; sha256: string;
  media_type: 'pdf' | 'mp4'; original_filename?: string | null; size_bytes?: number;
  mandatory: boolean; accepted: boolean; read_completed: boolean; content_url: string;
};
export type OrientationGreeting = {
  candidate_name: string;
  first_name?: string | null;
  designation?: string | null;
  greeting_text?: string | null;
  audio_url: string | null;
  audio_missing: boolean;
  voice_configured: boolean;
};

export type OrientationVoiceConfig = {
  configured: boolean;
  provider: string | null;
  voice_id: string | null;
  model: string | null;
};

export type Orientation = {
  configured: boolean; content_version: string | null; duration_seconds: number | null; max_playback_rate: number;
  position_seconds: number; verified_position_seconds: number; completed_at_utc: string | null;
  content_url: string | null; player_provider?: 'private_file' | 'youtube'; playback_session_id?: string | null;
  next_event_sequence?: number;
  greeting?: OrientationGreeting | null;
  acknowledged_at_utc?: string | null;
};
export type CandidateSnapshot = {
  status: { stage: string; review_notes: string | null };
  personal: Record<string, unknown>;
  addresses: Record<string, unknown>;
  classification: Record<string, unknown>;
  employment: Record<string, unknown>;
  education: Page<Record<string, unknown>>;
  documents: Page<DocumentItem>;
  policies: PolicyItem[];
  orientation: Orientation;
  emergencyContacts: Page<Record<string, unknown>>;
};

export type EducationQualificationOption = {
  key: string;
  badge: string;
  title: string;
  subtitle: string;
  qualificationValue: string;
  defaultCourse: string;
  defaultCertificateType: string;
  isCertification?: boolean;
};

export const EDUCATION_QUALIFICATION_OPTIONS: readonly EducationQualificationOption[] = [
  {
    key: 'tenth',
    badge: '10th',
    title: '10th / Secondary',
    subtitle: 'Matriculation / Class X board',
    qualificationValue: '10th',
    defaultCourse: 'Secondary School (Class X)',
    defaultCertificateType: '10th_passing',
  },
  {
    key: 'twelfth',
    badge: '12th',
    title: '12th / Higher Secondary',
    subtitle: 'Senior Secondary / Class XII / PUC',
    qualificationValue: '12th',
    defaultCourse: 'Higher Secondary (Class XII)',
    defaultCertificateType: '12th_passing',
  },
  {
    key: 'iti',
    badge: 'ITI',
    title: 'ITI Certificate',
    subtitle: 'Industrial Training Institute trade',
    qualificationValue: 'ITI',
    defaultCourse: '',
    defaultCertificateType: 'iti_certificate',
  },
  {
    key: 'diploma',
    badge: 'Diploma',
    title: 'Diploma',
    subtitle: 'Polytechnic or vocational diploma',
    qualificationValue: 'Diploma',
    defaultCourse: '',
    defaultCertificateType: 'diploma_certificate',
  },
  {
    key: 'undergraduate',
    badge: 'UG',
    title: 'Undergraduate / Graduation',
    subtitle: 'B.Tech, BCA, BBA, B.Sc, B.Com, BA, etc.',
    qualificationValue: 'Undergraduate',
    defaultCourse: '',
    defaultCertificateType: 'undergraduate_degree',
  },
  {
    key: 'postgraduate',
    badge: 'PG',
    title: 'Postgraduate',
    subtitle: 'MBA, MCA, M.Tech, M.Sc, MA, etc.',
    qualificationValue: 'Postgraduate',
    defaultCourse: '',
    defaultCertificateType: 'postgraduate_degree',
  },
  {
    key: 'doctorate',
    badge: 'PhD',
    title: 'Doctorate (PhD)',
    subtitle: 'Doctoral or post-doctoral degree',
    qualificationValue: 'Doctorate (PhD)',
    defaultCourse: '',
    defaultCertificateType: 'doctorate_certificate',
  },
  {
    key: 'professional_certification',
    badge: 'Cert',
    title: 'Professional Certification',
    subtitle: 'Industry, cloud, or accredited credential',
    qualificationValue: 'Professional Certification',
    defaultCourse: '',
    defaultCertificateType: 'professional_certification',
    isCertification: true,
  },
  {
    key: 'other',
    badge: 'Other',
    title: 'Other Qualification',
    subtitle: 'Any additional academic qualification',
    qualificationValue: '',
    defaultCourse: '',
    defaultCertificateType: 'other_educational_certificate',
  },
];

export const EDUCATION_CERTIFICATE_TYPE_OPTIONS: ReadonlyArray<[string, string]> = [
  ['10th_passing', '10th Passing Certificate'],
  ['12th_passing', '12th Passing Certificate'],
  ['iti_certificate', 'ITI Certificate'],
  ['diploma_certificate', 'Diploma Certificate'],
  ['undergraduate_degree', 'Undergraduate Degree Certificate (B.Tech, BCA, BBA, etc.)'],
  ['postgraduate_degree', 'Postgraduate Degree Certificate (MBA, MCA, M.Tech, etc.)'],
  ['provisional_degree', 'Provisional Degree Certificate'],
  ['doctorate_certificate', 'Doctorate Certificate (PhD)'],
  ['professional_certification', 'Professional Certification'],
  ['other_educational_certificate', 'Other Educational Certificate'],
];

export type EducationDraft = {
  optionKey: string;
  qualification: string;
  course: string;
  institution: string;
  board_or_university: string;
  passing_year: string;
  score_type: string;
  score_value: string;
  score_max: string;
  specialization: string;
  qualification_status: string;
  certificate_type: string;
  certificate_document_id: string;
  marksheet_document_id: string;
};

export function matchEducationOptionKey(qualification: string): string {
  const value = qualification.trim().toLowerCase();
  if (!value) return 'other';
  if (value.includes('professional certification') || value === 'professional_certification') {
    return 'professional_certification';
  }
  if (value.includes('phd') || value.includes('doctor')) return 'doctorate';
  if (
    value.includes('postgrad') || value.includes('post-grad') || value.includes('master')
    || /\b(m\.?tech|mba|mca|m\.?sc|m\.?com|ma|pg)\b/.test(value)
  ) {
    return 'postgraduate';
  }
  if (
    value.includes('undergrad') || value.includes('bachelor') || value.includes('graduation')
    || /\b(b\.?tech|bca|bba|b\.?sc|b\.?com|ba|be|ug)\b/.test(value)
  ) {
    return 'undergraduate';
  }
  if (value.includes('diploma')) return 'diploma';
  if (/\biti\b/.test(value)) return 'iti';
  if (value.includes('12th') || value === 'xii' || value.includes('class xii') || value.includes('higher secondary') || value.includes('senior secondary') || value.includes('hsc')) {
    return 'twelfth';
  }
  if (value.includes('10th') || value === 'x' || value.includes('class x') || value.includes('matric') || value.includes('ssc')) {
    return 'tenth';
  }
  return 'other';
}

export function isSchoolMarksheetOnlyQualification(qualification: string, optionKey = ''): boolean {
  if (optionKey === 'tenth' || optionKey === 'twelfth') return true;
  const matched = matchEducationOptionKey(qualification);
  return matched === 'tenth' || matched === 'twelfth';
}

export function defaultCertificateTypeForQualification(qualification: string, fallbackKey = 'other'): string {
  const matchedKey = qualification.trim() ? matchEducationOptionKey(qualification) : fallbackKey;
  return EDUCATION_QUALIFICATION_OPTIONS.find((item) => item.key === matchedKey)?.defaultCertificateType
    ?? 'other_educational_certificate';
}

const CERTIFICATE_TYPE_BY_OPTION: Record<string, string[]> = {
  tenth: ['10th_passing'],
  twelfth: ['12th_passing'],
  iti: ['iti_certificate'],
  diploma: ['diploma_certificate', 'provisional_degree'],
  undergraduate: ['undergraduate_degree', 'provisional_degree'],
  postgraduate: ['postgraduate_degree', 'provisional_degree'],
  doctorate: ['doctorate_certificate', 'provisional_degree'],
  professional_certification: ['professional_certification'],
};

export function certificateTypeOptionsForQualification(
  optionKey: string,
  qualification = '',
): Array<[string, string]> {
  const resolvedKey = optionKey === 'other' && qualification.trim()
    ? matchEducationOptionKey(qualification)
    : optionKey;
  const allowed = CERTIFICATE_TYPE_BY_OPTION[resolvedKey];
  if (!allowed) return [...EDUCATION_CERTIFICATE_TYPE_OPTIONS];
  return EDUCATION_CERTIFICATE_TYPE_OPTIONS.filter(([key]) => allowed.includes(key));
}

export function educationDraftFromOption(optionKey: string): EducationDraft {
  const option = EDUCATION_QUALIFICATION_OPTIONS.find((item) => item.key === optionKey)
    ?? EDUCATION_QUALIFICATION_OPTIONS[EDUCATION_QUALIFICATION_OPTIONS.length - 1];
  return {
    optionKey: option.key,
    qualification: option.qualificationValue,
    course: option.defaultCourse,
    institution: '',
    board_or_university: '',
    passing_year: '',
    score_type: 'percentage',
    score_value: '',
    score_max: '',
    specialization: '',
    qualification_status: 'completed',
    certificate_type: option.defaultCertificateType,
    certificate_document_id: '',
    marksheet_document_id: '',
  };
}

export function educationDraftFromRecord(record: Record<string, unknown>): EducationDraft {
  const qualification = String(record.qualification ?? '');
  const optionKey = matchEducationOptionKey(qualification);
  const status = String(record.qualification_status ?? 'completed') || 'completed';
  const scoreType = String(record.score_type ?? 'percentage') || 'percentage';
  return {
    optionKey,
    qualification,
    course: String(record.course ?? ''),
    institution: String(record.institution ?? ''),
    board_or_university: String(record.board_or_university ?? ''),
    passing_year: status === 'completed' ? String(record.passing_year ?? '') : '',
    score_type: scoreType,
    score_value: String(record.score_value ?? ''),
    score_max: scoreType === 'cgpa' ? String(record.score_max ?? '10') : String(record.score_max ?? ''),
    specialization: String(record.specialization ?? ''),
    qualification_status: status,
    certificate_type: defaultCertificateTypeForQualification(qualification, optionKey),
    certificate_document_id: record.certificate_document_id ? String(record.certificate_document_id) : '',
    marksheet_document_id: record.marksheet_document_id ? String(record.marksheet_document_id) : '',
  };
}

export function buildEducationRecordPayload(
  draft: EducationDraft,
  isUpdate: boolean,
): Record<string, string | number | null> {
  const status = draft.qualification_status || 'completed';
  const scoreType = draft.score_type || 'percentage';
  const payload: Record<string, string | number | null> = {};
  const setText = (key: string, value: string, clearable: boolean) => {
    const trimmed = value.trim();
    if (trimmed !== '') payload[key] = trimmed;
    else if (isUpdate && clearable) payload[key] = null;
  };
  const setInt = (key: string, value: string, allowSetNull: boolean) => {
    const num = Number(value);
    if (value.trim() !== '' && Number.isInteger(num) && num > 0) payload[key] = num;
    else if (isUpdate && allowSetNull) payload[key] = null;
  };

  setText('qualification', draft.qualification, false);
  setText('course', draft.course, true);
  setText('institution', draft.institution, false);
  setText('board_or_university', draft.board_or_university, true);
  setText('qualification_status', status, false);
  if (status === 'completed') {
    setInt('passing_year', draft.passing_year, false);
  } else if (isUpdate) {
    payload.passing_year = null;
  }
  setText('score_type', scoreType, true);
  setText('score_value', draft.score_value, true);
  if (scoreType === 'cgpa' && draft.score_max.trim() !== '') {
    const scale = Number(draft.score_max);
    if (Number.isFinite(scale) && scale > 0) payload.score_max = scale;
  } else if (isUpdate && scoreType !== 'cgpa') {
    payload.score_max = null;
  }
  setText('specialization', draft.specialization, true);
  setInt('certificate_document_id', draft.certificate_document_id, true);
  setInt('marksheet_document_id', draft.marksheet_document_id, true);
  return payload;
}

export function formatFriendlyDocumentLabel(doc: DocumentItem, kindLabel: string): string {
  const statusMap: Record<string, string> = {
    pending: 'Pending verification',
    verified: 'Verified',
    rejected: 'Rejected',
  };
  const status = statusMap[doc.verification_status] ?? doc.verification_status;
  const parts = [kindLabel];
  if (doc.uploaded_at_utc) {
    const parsed = new Date(doc.uploaded_at_utc);
    if (!Number.isNaN(parsed.getTime())) {
      parts.push(parsed.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }));
    }
  }
  if (typeof doc.size_bytes === 'number' && doc.size_bytes > 0) {
    parts.push(doc.size_bytes >= 1024 * 1024
      ? `${(doc.size_bytes / (1024 * 1024)).toFixed(1)} MB`
      : `${Math.max(1, Math.round(doc.size_bytes / 1024))} KB`);
  }
  parts.push(status);
  return parts.join(' · ');
}

export type EmploymentClassification = {
  employment_category: 'fresher' | 'experienced';
  declared_experience_years?: number;
  declared_experience_months?: number;
  previous_employer_count?: number;
};

export type AddressDraft = {
  line_1: string; line_2: string; locality: string; city: string; district: string;
  state: string; postal_code: string; country_code: string; proof_document_id: string;
};

export function buildOnboardingAddressPayload(input: {
  same_as_current_address: boolean;
  current_address: AddressDraft;
  permanent_address: AddressDraft;
}): {
  same_as_current_address: boolean;
  current_address: Record<string, string | number | null>;
  permanent_address?: Record<string, string | number | null>;
} {
  const normalize = (address: AddressDraft) => {
    const proofId = Number(address.proof_document_id);
    const line2 = address.line_2.trim();
    return {
      line_1: address.line_1.trim(),
      line_2: line2 || null,
      locality: address.locality.trim(),
      city: address.city.trim(),
      district: address.district.trim(),
      state: address.state.trim(),
      postal_code: address.postal_code.trim(),
      country_code: address.country_code.trim().toUpperCase(),
      proof_document_id: Number.isInteger(proofId) && proofId > 0 ? proofId : null,
    };
  };
  return {
    same_as_current_address: input.same_as_current_address,
    current_address: normalize(input.current_address),
    ...(input.same_as_current_address ? {} : { permanent_address: normalize(input.permanent_address) }),
  };
}

export type EmployerDraft = {
  company_name: string;
  company_address: string;
  joined_on: string;
  left_on: string;
  designation: string;
  department: string;
  reporting_manager_name: string;
  reporting_manager_email: string;
  reporting_manager_phone: string;
  last_drawn_annual_ctc: string;
  last_drawn_monthly_ctc: string;
  last_drawn_in_hand_salary: string;
  experience_kind: string;
};

export function emptyEmployerDraft(): EmployerDraft {
  return {
    company_name: '',
    company_address: '',
    joined_on: '',
    left_on: '',
    designation: '',
    department: '',
    reporting_manager_name: '',
    reporting_manager_email: '',
    reporting_manager_phone: '',
    last_drawn_annual_ctc: '',
    last_drawn_monthly_ctc: '',
    last_drawn_in_hand_salary: '',
    experience_kind: 'professional',
  };
}

export function employerDraftFromRecord(record?: Record<string, unknown> | null): EmployerDraft {
  const base = emptyEmployerDraft();
  if (!record) return base;
  return {
    company_name: String(record.company_name ?? ''),
    company_address: String(record.company_address ?? ''),
    joined_on: String(record.joined_on ?? ''),
    left_on: String(record.left_on ?? ''),
    designation: String(record.designation ?? ''),
    department: String(record.department ?? ''),
    reporting_manager_name: String(record.reporting_manager_name ?? ''),
    reporting_manager_email: String(record.reporting_manager_email ?? ''),
    reporting_manager_phone: String(record.reporting_manager_phone ?? ''),
    last_drawn_annual_ctc: String(record.last_drawn_annual_ctc ?? ''),
    last_drawn_monthly_ctc: String(record.last_drawn_monthly_ctc ?? ''),
    last_drawn_in_hand_salary: String(record.last_drawn_in_hand_salary ?? ''),
    experience_kind: String(record.experience_kind ?? 'professional') || 'professional',
  };
}

const CLEARABLE_EMPLOYER_FIELDS = new Set<keyof EmployerDraft>([
  'company_address', 'left_on', 'designation', 'department',
  'reporting_manager_name', 'reporting_manager_email', 'reporting_manager_phone',
  'last_drawn_annual_ctc', 'last_drawn_monthly_ctc', 'last_drawn_in_hand_salary',
]);

export function buildEmploymentRecordPayload(
  draft: EmployerDraft,
  isUpdate: boolean,
): Record<string, string | null> {
  const payload: Record<string, string | null> = {};
  (Object.keys(draft) as Array<keyof EmployerDraft>).forEach((key) => {
    const trimmed = String(draft[key] ?? '').trim();
    if (trimmed !== '') {
      payload[key] = trimmed;
    } else if (isUpdate && CLEARABLE_EMPLOYER_FIELDS.has(key)) {
      payload[key] = null;
    }
  });
  return payload;
}

function parseIsoDateUtc(value: string): Date | null {
  if (!/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/.test(value)) return null;
  const [year, month, day] = value.split('-').map(Number);
  const date = new Date(Date.UTC(year, month - 1, day));
  if (
    date.getUTCFullYear() !== year
    || date.getUTCMonth() !== month - 1
    || date.getUTCDate() !== day
  ) {
    return null;
  }
  return date;
}

function utcAnniversary(start: Date, months: number): Date {
  const baseMonthIndex = start.getUTCMonth() + months;
  const targetYear = start.getUTCFullYear() + Math.floor(baseMonthIndex / 12);
  const targetMonth = ((baseMonthIndex % 12) + 12) % 12;
  const daysInMonth = new Date(Date.UTC(targetYear, targetMonth + 1, 0)).getUTCDate();
  return new Date(Date.UTC(targetYear, targetMonth, Math.min(start.getUTCDate(), daysInMonth)));
}

export function formatEmploymentDurationSummary(
  years: number, months: number, remainderDays: number, actualDays: number,
): string {
  const parts: string[] = [];
  if (years > 0) parts.push(`${years} ${years === 1 ? 'year' : 'years'}`);
  if (months > 0) parts.push(`${months} ${months === 1 ? 'month' : 'months'}`);
  if (remainderDays > 0 || parts.length === 0) {
    parts.push(`${remainderDays} ${remainderDays === 1 ? 'day' : 'days'}`);
  }
  return `${parts.join(', ')} (${actualDays} ${actualDays === 1 ? 'day' : 'days'})`;
}

export function calculateEmploymentDuration(
  joinedOn: string,
  leftOn: string,
  asOf = new Date().toISOString().slice(0, 10),
): { valid: true; years: number; months: number; remainderDays: number; actualDays: number; label: string }
  | { valid: false; error: string }
  | null {
  const start = parseIsoDateUtc(joinedOn.trim());
  const last = parseIsoDateUtc(leftOn.trim());
  if (!start || !last) return null;
  if (last.getTime() < start.getTime()) {
    return { valid: false, error: 'Last working date must be on or after joining date.' };
  }
  const cutoff = parseIsoDateUtc(asOf);
  if (cutoff && (start.getTime() > cutoff.getTime() || last.getTime() > cutoff.getTime())) {
    return { valid: false, error: 'Joining and last working dates cannot be in the future.' };
  }
  const end = new Date(Date.UTC(last.getUTCFullYear(), last.getUTCMonth(), last.getUTCDate() + 1));
  const actualDays = Math.round((end.getTime() - start.getTime()) / 86_400_000);
  let wholeMonths = (end.getUTCFullYear() - start.getUTCFullYear()) * 12
    + (end.getUTCMonth() - start.getUTCMonth());
  let anniversary = utcAnniversary(start, wholeMonths);
  if (anniversary.getTime() > end.getTime()) {
    wholeMonths -= 1;
    anniversary = utcAnniversary(start, wholeMonths);
  }
  const remainderDays = Math.round((end.getTime() - anniversary.getTime()) / 86_400_000);
  const years = Math.floor(wholeMonths / 12);
  const months = wholeMonths % 12;
  return {
    valid: true,
    years,
    months,
    remainderDays,
    actualDays,
    label: formatEmploymentDurationSummary(years, months, remainderDays, actualDays),
  };
}

export function buildEmploymentClassification(input: Record<string, string>): EmploymentClassification {
  if (input.employment_category === 'fresher') return { employment_category: 'fresher' };
  if (input.employment_category !== 'experienced') throw new Error('Choose fresher or experienced.');
  const years = Number(input.declared_experience_years);
  const months = Number(input.declared_experience_months);
  const employers = Number(input.previous_employer_count);
  if (!Number.isInteger(years) || years < 0 || years > 100
    || !Number.isInteger(months) || months < 0 || months > 11 || (years === 0 && months === 0)
    || !Number.isInteger(employers) || employers < 1 || employers > 100) {
    throw new Error('Experienced candidates need non-zero experience and a valid previous-employer count.');
  }
  return { employment_category: 'experienced', declared_experience_years: years,
    declared_experience_months: months, previous_employer_count: employers };
}

export function onboardingDashboardAllowed(stage: string): boolean {
  return stage === 'not_required' || stage === 'approved';
}

export const onboardingSections = [
  'Reset password',
  'Policies',
  'Orientation video',
  'Personal details',
  'Addresses & contacts',
  'Education',
  'Work history',
  'Documents',
  'Review & submit',
] as const;

export function onboardingPoliciesComplete(policies: PolicyItem[]): boolean {
  return policies.length > 0 && policies.every((policy) => policy.accepted);
}

export function onboardingVideoComplete(orientation: Orientation): boolean {
  return Boolean(orientation.configured && orientation.completed_at_utc);
}

function hasValue(value: unknown): boolean {
  return value !== null && value !== undefined && String(value).trim() !== '';
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return Boolean(value && typeof value === 'object' && !Array.isArray(value));
}

function educationRecordComplete(record: Record<string, unknown>, documents: DocumentItem[]): boolean {
  const required = ['qualification', 'course', 'institution', 'board_or_university', 'specialization', 'qualification_status', 'score_type', 'score_value'];
  if (required.some((field) => !hasValue(record[field]))) return false;
  const status = String(record.qualification_status);
  if (status === 'completed' && !hasValue(record.passing_year)) return false;
  if (status !== 'completed' && hasValue(record.passing_year)) return false;
  const scoreType = String(record.score_type);
  if (!['percentage', 'cgpa'].includes(scoreType) || !hasValue(record.score_value)) return false;
  if (scoreType === 'cgpa' && !hasValue(record.score_max)) return false;

  const qualification = String(record.qualification).trim().toLowerCase();
  const evidenceTypes = qualification === 'professional certification' || qualification === 'professional_certification'
    || qualification.startsWith('professional certification:')
    ? [['certificate_document_id', 'education_certificate']]
    : status === 'completed'
      ? (isSchoolMarksheetOnlyQualification(qualification)
        ? [['marksheet_document_id', 'education_marksheet']]
        : [['marksheet_document_id', 'education_marksheet'], ['certificate_document_id', 'education_certificate']])
      : [];
  // Education evidence is compulsory for completed qualifications.
  return evidenceTypes.every(([field, type]) => {
    if (!hasValue(record[field])) return false;
    const documentId = Number(record[field]);
    return Number.isInteger(documentId) && documents.some((document) => document.id === documentId
      && document.document_type === type && document.verification_status !== 'rejected');
  });
}

export function onboardingPersonalComplete(personal: Record<string, unknown>): boolean {
  // Personal alternate number is optional (Yash, 2026-12-21).
  return ['full_name', 'father_name', 'mother_name', 'date_of_birth', 'gender', 'personal_email', 'mobile_number', 'photo_document_id']
    .every((field) => hasValue(personal[field]));
}

export function onboardingAddressAndContactsComplete(
  addresses: Record<string, unknown>, emergencyContacts: Page<Record<string, unknown>>,
): boolean {
  const addressFields = ['line_1', 'line_2', 'locality', 'city', 'district', 'state', 'postal_code', 'country_code', 'proof_document_id'];
  const current = addresses.current_address;
  const permanent = addresses.permanent_address;
  if (!isRecord(current) || !isRecord(permanent)
    || addressFields.some((field) => !hasValue(current[field]) || !hasValue(permanent[field]))) return false;
  return hasCompletePrimaryEmergencyContact(emergencyContacts);
}

export function hasCompletePrimaryEmergencyContact(emergencyContacts: Page<Record<string, unknown>>): boolean {
  // Emergency contact primary AND alternate numbers are both compulsory
  // (Yash, 2026-12-21: "kya pata kab zarurat pad jaye").
  return emergencyContacts.data.some((contact) =>
    (contact.is_primary === true || contact.is_primary === 1 || contact.is_primary === 'true')
    && ['contact_name', 'relationship', 'phone_number', 'alternate_phone_number']
      .every((field) => hasValue(contact[field])));
}

export function hasPrimaryEmergencyContact(emergencyContacts: Page<Record<string, unknown>>): boolean {
  return emergencyContacts.data.some((contact) =>
    contact.is_primary === true || contact.is_primary === 1 || contact.is_primary === 'true');
}

export function onboardingAddressesComplete(addresses: Record<string, unknown>): boolean {
  const addressFields = ['line_1', 'line_2', 'locality', 'city', 'district', 'state', 'postal_code', 'country_code', 'proof_document_id'];
  const current = addresses.current_address;
  const permanent = addresses.permanent_address;
  return isRecord(current) && isRecord(permanent)
    && addressFields.every((field) => hasValue(current[field]) && hasValue(permanent[field]));
}

export function onboardingEducationComplete(
  education: Page<Record<string, unknown>>, documents: DocumentItem[],
): boolean {
  return education.data.length > 0 && education.data.every((record) => educationRecordComplete(record, documents));
}

const REQUIRED_EMPLOYER_FIELDS = [
  'company_name', 'company_address', 'joined_on', 'left_on',
  'designation', 'department',
  'reporting_manager_name', 'reporting_manager_email', 'reporting_manager_phone',
  'last_drawn_annual_ctc', 'last_drawn_monthly_ctc', 'last_drawn_in_hand_salary',
  'experience_kind',
] as const;

export function onboardingEmploymentComplete(
  classification: Record<string, unknown>, employment: Record<string, unknown>, documents: DocumentItem[] = [],
): boolean {
  const category = classification.employment_category;
  if (category === 'fresher') {
    const records = Array.isArray(employment.records) ? employment.records : [];
    return records.length === 0 && !documents.some((document) => document.document_type === 'employment_proof'
      && ['pending', 'verified'].includes(document.verification_status));
  }
  if (category !== 'experienced') return false;
  const years = Number(classification.declared_experience_years);
  const months = Number(classification.declared_experience_months);
  const employers = Number(classification.previous_employer_count);
  const records = Array.isArray(employment.records) ? employment.records.filter(isRecord) : [];
  const experience = isRecord(employment.experience) ? employment.experience : {};
  return Number.isInteger(years) && years >= 0 && years <= 100
    && Number.isInteger(months) && months >= 0 && months <= 11 && (years > 0 || months > 0)
    && Number.isInteger(employers) && employers > 0 && records.length === employers
    && records.every((record) => REQUIRED_EMPLOYER_FIELDS.every((field) => hasValue(record[field])))
    && experience.is_complete === true;
}

export const ADDITIONAL_PHOTO_ID_OPTIONS: ReadonlyArray<[string, string]> = [
  ['driving_licence', 'Driving Licence'],
  ['passport_identity', 'Passport'],
  ['voter_identity', 'Voter ID Card'],
  ['voter_id_application_screenshot', 'None of these 3 — Applied for Voter ID (Screenshot)'],
];

export const ADDITIONAL_PHOTO_ID_TYPES = [
  'driving_licence',
  'passport_identity',
  'voter_identity',
  'voter_id_application_screenshot',
] as const;

export function onboardingMandatoryIdentityDocsStatus(documents: DocumentItem[]): {
  aadhaar: DocumentItem | null;
  pan: DocumentItem | null;
  domicile: DocumentItem | null;
  secondaryId: DocumentItem | null;
  uploadedCount: number;
  totalRequired: number;
  allUploaded: boolean;
  missing: string[];
} {
  const findValid = (types: readonly string[]): DocumentItem | null => (
    [...documents]
      .reverse()
      .find((doc) => types.includes(doc.document_type) && doc.verification_status !== 'rejected') ?? null
  );
  const aadhaar = findValid(['masked_aadhaar']);
  const pan = findValid(['pan_card']);
  const domicile = findValid(['domicile_certificate']);
  const secondaryId = findValid(ADDITIONAL_PHOTO_ID_TYPES);
  const missing: string[] = [];
  if (!aadhaar) missing.push('Aadhaar Card');
  if (!pan) missing.push('PAN Card');
  if (!domicile) missing.push('Domicile Certificate');
  if (!secondaryId) missing.push('Driving Licence / Passport / Voter ID (or Voter ID Apply Screenshot)');
  const uploadedCount = 4 - missing.length;
  return {
    aadhaar,
    pan,
    domicile,
    secondaryId,
    uploadedCount,
    totalRequired: 4,
    allUploaded: missing.length === 0,
    missing,
  };
}

export const MANDATORY_ONBOARDING_DOCUMENT_TYPES = [
  'passport_photo', 'masked_aadhaar', 'pan_card', 'domicile_certificate',
  'address_proof', 'resume', 'bank_account_proof',
] as const;

export function onboardingDocumentsComplete(documents: DocumentItem[]): boolean {
  if (!onboardingMandatoryIdentityDocsStatus(documents).allUploaded) return false;
  return MANDATORY_ONBOARDING_DOCUMENT_TYPES.every((type) =>
    documents.some((doc) => doc.document_type === type && doc.verification_status !== 'rejected'));
}

export function youtubePlayerUrl(
  contentUrl: string,
  origin = typeof window !== 'undefined' ? window.location.origin : '',
  startSeconds = 0,
): string {
  try {
    const url = new URL(contentUrl);
    if (!/^https:\/\/(www\.)?youtube(-nocookie)?\.com$/i.test(url.origin)) return contentUrl;
    url.searchParams.set('enablejsapi', '1');
    if (/^https?:\/\//i.test(origin)) {
      url.searchParams.set('origin', origin);
    } else {
      url.searchParams.delete('origin');
    }
    if (!url.searchParams.has('widgetid')) {
      url.searchParams.set('widgetid', '1');
    }
    const safeStart = Math.max(0, Math.floor(Number.isFinite(startSeconds) ? startSeconds : 0));
    if (safeStart > 0 && !url.searchParams.has('start')) {
      url.searchParams.set('start', String(safeStart));
    }
    return url.toString();
  } catch {
    return contentUrl;
  }
}

export function parseYoutubePlaybackMessage(raw: string): { playerState?: number; currentTime?: number; playbackRate?: number } | null {
  let payload: unknown;
  try {
    payload = JSON.parse(raw) as unknown;
  } catch {
    return null;
  }
  if (!payload || typeof payload !== 'object') return null;
  const message = payload as { event?: unknown; info?: unknown };
  const info = message.info;
  const infoObject = info && typeof info === 'object' ? info as Record<string, unknown> : null;
  const rawPlayerState = message.event === 'onStateChange' ? info : infoObject?.playerState;
  const playerState = typeof rawPlayerState === 'number' && Number.isFinite(rawPlayerState)
    ? rawPlayerState
    : typeof rawPlayerState === 'string' && /^-?\d+$/.test(rawPlayerState)
      ? Number(rawPlayerState)
      : undefined;
  const currentTime = typeof infoObject?.currentTime === 'number' && Number.isFinite(infoObject.currentTime)
    ? infoObject.currentTime
    : undefined;
  const playbackRate = typeof infoObject?.playbackRate === 'number' && Number.isFinite(infoObject.playbackRate)
    ? infoObject.playbackRate
    : undefined;
  if (playerState === undefined && currentTime === undefined && playbackRate === undefined) return null;
  return {
    playerState,
    currentTime,
    ...(playbackRate !== undefined ? { playbackRate } : {}),
  };
}

export function onboardingSectionUnlocked(
  index: number,
  passwordConfirmed: boolean,
  snapshot: CandidateSnapshot,
): boolean {
  if (index <= 0) return true;
  if (index === 8 && ['hr_review', 'approved', 'rejected'].includes(snapshot.status.stage)) return true;
  if (!passwordConfirmed) return false;
  if (index === 1) return true;
  if (!onboardingPoliciesComplete(snapshot.policies)) return false;
  if (index === 2) return true;
  if (!onboardingVideoComplete(snapshot.orientation)) return false;
  if (index === 3) return true;
  if (!onboardingPersonalComplete(snapshot.personal)) return false;
  if (index === 4) return true;
  if (!onboardingAddressAndContactsComplete(snapshot.addresses, snapshot.emergencyContacts)) return false;
  if (index === 5) return true;
  if (!onboardingEducationComplete(snapshot.education, snapshot.documents.data)) return false;
  if (index === 6) return true;
  if (!onboardingEmploymentComplete(snapshot.classification, snapshot.employment, snapshot.documents.data)) return false;
  if (index === 7) return true;
  if (!onboardingDocumentsComplete(snapshot.documents.data)) return false;
  return index === 8;
}

export function onboardingSectionBlocker(index: number, passwordConfirmed: boolean, snapshot: CandidateSnapshot): string | null {
  if (index <= 0) return null;
  if (!passwordConfirmed) return 'Confirm your password before continuing.';
  if (index === 1) return null;
  if (!onboardingPoliciesComplete(snapshot.policies)) return 'Read and accept every required company policy.';
  if (index === 2) return null;
  if (!onboardingVideoComplete(snapshot.orientation)) return 'Finish the required orientation video.';
  if (index === 3) return null;
  if (!onboardingPersonalComplete(snapshot.personal)) {
    const labels: Record<string, string> = { full_name: 'full name', father_name: 'father name', mother_name: 'mother name', date_of_birth: 'date of birth', gender: 'gender', personal_email: 'personal email', mobile_number: 'mobile number', photo_document_id: 'profile photo' };
    const missing = Object.keys(labels).filter((field) => !hasValue(snapshot.personal[field])).map((field) => labels[field]);
    return `Still needed: ${missing.join(', ')}. Fill and save to continue.`;
  }
  if (index === 4) return null;
  if (!onboardingAddressAndContactsComplete(snapshot.addresses, snapshot.emergencyContacts)) {
    if (!onboardingAddressesComplete(snapshot.addresses)) return 'Still needed: both current and permanent address, every required field, and address proof for each. Fill and save addresses to continue.';
    if (snapshot.emergencyContacts.data.length > 0 && !hasPrimaryEmergencyContact(snapshot.emergencyContacts)) {
      return 'Your emergency contact is saved. Click "Make primary" on one saved contact to continue.';
    }
    if (hasPrimaryEmergencyContact(snapshot.emergencyContacts)) {
      return 'Still needed: emergency contact alternate phone number. Add it to your saved primary emergency contact to continue.';
    }
    return 'Save one emergency contact (name, relationship, phone number and alternate phone number — both numbers are required).';
  }
  if (index === 5) return null;
  if (!onboardingEducationComplete(snapshot.education, snapshot.documents.data)) return 'Save at least one complete education record before continuing.';
  if (index === 6) return null;
  if (!onboardingEmploymentComplete(snapshot.classification, snapshot.employment, snapshot.documents.data)) return 'Save your employment category and complete any required work history.';
  if (index === 7) return null;
  if (!onboardingDocumentsComplete(snapshot.documents.data)) {
    const labels: Record<string, string> = { passport_photo: 'profile photo', masked_aadhaar: 'Aadhaar Card', pan_card: 'PAN Card', domicile_certificate: 'Domicile Certificate', address_proof: 'address proof', resume: 'resume', bank_account_proof: 'bank proof' };
    const missing = MANDATORY_ONBOARDING_DOCUMENT_TYPES
      .filter((type) => !snapshot.documents.data.some((doc) => doc.document_type === type && doc.verification_status !== 'rejected'))
      .map((type) => labels[type]);
    if (!onboardingMandatoryIdentityDocsStatus(snapshot.documents.data).secondaryId) missing.push('one more ID (Driving Licence / Passport / Voter ID)');
    return `Still needed: ${missing.join(', ')}. Upload ${missing.length === 1 ? 'it' : 'them'} to continue.`;
  }
  return null;
}

async function data<T>(path: string, init?: RequestInit): Promise<T> {
  const payload = await api<{ data: T }>(path, init);
  return payload.data;
}

export function unwrapPage<T>(payload: unknown): Page<T> {
  if (payload && typeof payload === 'object' && 'data' in payload && Array.isArray(payload.data)) {
    const meta = 'meta' in payload && payload.meta && typeof payload.meta === 'object'
      ? payload.meta as Page<T>['meta'] : undefined;
    return { data: payload.data as T[], meta };
  }
  return { data: [] };
}

export function unwrapPolicies(payload: unknown): PolicyItem[] {
  if (Array.isArray(payload)) return payload as PolicyItem[];
  if (payload && typeof payload === 'object' && 'policies' in payload && Array.isArray((payload as { policies?: unknown }).policies)) {
    return (payload as { policies: PolicyItem[] }).policies;
  }
  return [];
}

// Defensive normalization: the onboarding endpoints can legitimately
// return null sections (nothing saved yet) and the UI dereferences
// these fields directly — a null personal/addresses/classification/
// status/orientation must become an empty shape, never a crash.
function asRecordOrEmpty(value: unknown): Record<string, unknown> {
  return value && typeof value === 'object' && !Array.isArray(value)
    ? value as Record<string, unknown>
    : {};
}

export function normalizeOrientation(value: unknown): Orientation {
  const raw = asRecordOrEmpty(value);
  const numberOr = (candidate: unknown, fallback: number): number =>
    typeof candidate === 'number' && Number.isFinite(candidate) ? candidate : fallback;
  const stringOrNull = (candidate: unknown): string | null =>
    typeof candidate === 'string' && candidate !== '' ? candidate : null;
  const greetingRaw = asRecordOrEmpty(raw.greeting);
  return {
    configured: raw.configured === true,
    content_version: stringOrNull(raw.content_version),
    duration_seconds: typeof raw.duration_seconds === 'number' && Number.isFinite(raw.duration_seconds)
      ? raw.duration_seconds : null,
    max_playback_rate: numberOr(raw.max_playback_rate, 1),
    position_seconds: numberOr(raw.position_seconds, 0),
    verified_position_seconds: numberOr(raw.verified_position_seconds, 0),
    completed_at_utc: stringOrNull(raw.completed_at_utc),
    acknowledged_at_utc: stringOrNull(raw.acknowledged_at_utc),
    content_url: stringOrNull(raw.content_url),
    player_provider: raw.player_provider === 'youtube' ? 'youtube'
      : raw.player_provider === 'private_file' ? 'private_file' : undefined,
    playback_session_id: stringOrNull(raw.playback_session_id),
    next_event_sequence: typeof raw.next_event_sequence === 'number' ? raw.next_event_sequence : undefined,
    greeting: raw.greeting && typeof raw.greeting === 'object' ? {
      candidate_name: typeof greetingRaw.candidate_name === 'string' ? greetingRaw.candidate_name : '',
      first_name: stringOrNull(greetingRaw.first_name),
      designation: stringOrNull(greetingRaw.designation),
      greeting_text: stringOrNull(greetingRaw.greeting_text),
      audio_url: stringOrNull(greetingRaw.audio_url),
      audio_missing: greetingRaw.audio_missing === true,
      voice_configured: greetingRaw.voice_configured === true,
    } : null,
  };
}

export async function loadCandidate(employeeId: number): Promise<CandidateSnapshot> {
  // One combined snapshot call (2026-12-19): previously 10 parallel API
  // calls, and the page stayed on its loading spinner until the slowest
  // returned. The snapshot returns the same payloads in one response;
  // employeeId is kept for caller compatibility — the server always
  // returns the signed-in employee's own data.
  void employeeId;
  const snapshot = asRecordOrEmpty(await data<unknown>('/api/v1/onboarding/snapshot'));
  const statusRecord = asRecordOrEmpty(snapshot.status);
  return {
    status: {
      stage: typeof statusRecord.stage === 'string' ? statusRecord.stage : '',
      review_notes: typeof statusRecord.review_notes === 'string' ? statusRecord.review_notes : null,
    },
    personal: asRecordOrEmpty(snapshot.personal),
    addresses: asRecordOrEmpty(snapshot.addresses),
    classification: asRecordOrEmpty(snapshot.classification),
    employment: asRecordOrEmpty(snapshot.employment),
    education: unwrapPage(snapshot.education), documents: unwrapPage<DocumentItem>(snapshot.documents),
    policies: unwrapPolicies(snapshot.policies as PolicyItem[] | { policies?: PolicyItem[] }),
    orientation: normalizeOrientation(snapshot.orientation ?? null),
    emergencyContacts: unwrapPage(snapshot.emergency_contacts),
  };
}

export function saveJson<T>(path: string, method: 'PATCH' | 'POST' | 'PUT' | 'DELETE', body?: unknown): Promise<T> {
  const init: RequestInit = { method };
  if (body !== undefined) init.body = JSON.stringify(body);
  return api<T>(path, init);
}

export async function uploadDocument(employeeId: number, type: string, file: File, options: {
  employment_history_id?: number; employment_evidence_period?: string; expected_document_id?: number | null;
} = {}): Promise<DocumentItem> {
  const body = new FormData(); body.set('document_type', type); body.set('file', file);
  if (options.employment_history_id) body.set('employment_history_id', String(options.employment_history_id));
  if (options.employment_history_id) body.set('expected_document_id', options.expected_document_id ? String(options.expected_document_id) : '');
  if (options.employment_evidence_period) body.set('employment_evidence_period', options.employment_evidence_period);
  return data(`/api/v1/employees/${employeeId}/documents`, { method: 'POST', body });
}

export async function openDocument(employeeId: number, documentId: number): Promise<Blob> {
  return apiBlob(`/api/v1/employees/${employeeId}/documents/${documentId}/download`);
}

export async function provisionEmployee(input: Record<string, unknown>): Promise<Record<string, unknown>> {
  return data('/api/v1/employees', { method: 'POST', body: JSON.stringify(input) });
}

export async function loadReviewQueue(): Promise<Page<Record<string, unknown>>> {
  return unwrapPage(await api<unknown>('/api/v1/onboarding/review-queue?per_page=50'));
}

export async function loadReviewDetails(employeeId: number): Promise<Record<string, unknown>> {
  return data(`/api/v1/employees/${employeeId}/onboarding/review-details`);
}

export async function reviewOnboarding(employeeId: number, decision: string, notes: string): Promise<void> {
  await api(`/api/v1/employees/${employeeId}/onboarding/review`, {
    method: 'POST', body: JSON.stringify({ decision, ...(notes.trim() ? { notes: notes.trim() } : {}) }),
  });
}

// Orientation greeting / acknowledgement / AI voice endpoints. The server
// wraps payloads in `{ data: ... }`; accept a bare payload too so the UI
// keeps working whichever shape the endpoint returns.
function unwrapData<T>(payload: { data?: T } | T): T {
  if (payload && typeof payload === 'object' && 'data' in payload && (payload as { data?: T }).data !== undefined) {
    return (payload as { data: T }).data;
  }
  return payload as T;
}

export type OrientationAcknowledgeResult = {
  acknowledged_at_utc: string;
  notified: boolean;
};

export async function acknowledgeOrientation(): Promise<OrientationAcknowledgeResult> {
  const payload = await api<{ data?: OrientationAcknowledgeResult } | OrientationAcknowledgeResult>(
    '/api/v1/onboarding/orientation/acknowledge', { method: 'POST' },
  );
  return unwrapData<OrientationAcknowledgeResult>(payload);
}

export type GreetingAudioUploadResult = {
  employee_id: number;
  audio_url: string;
  uploaded_at_utc: string;
};

export async function uploadGreetingAudio(employeeId: number, file: File): Promise<GreetingAudioUploadResult> {
  const body = new FormData();
  body.set('audio', file);
  const payload = await api<{ data?: GreetingAudioUploadResult } | GreetingAudioUploadResult>(
    `/api/v1/onboarding/orientation/employees/${employeeId}/greeting-audio`, { method: 'POST', body },
  );
  return unwrapData<GreetingAudioUploadResult>(payload);
}

export type OrientationVoiceConfigInput = {
  provider: 'elevenlabs' | 'azure' | 'manual';
  voice_id: string;
  model?: string;
  api_key?: string;
};

export async function saveOrientationVoiceConfig(input: OrientationVoiceConfigInput): Promise<OrientationVoiceConfig> {
  const payload = await api<{ data?: OrientationVoiceConfig } | OrientationVoiceConfig>(
    '/api/v1/onboarding/orientation/voice-config',
    {
      method: 'POST',
      body: JSON.stringify({
        provider: input.provider,
        voice_id: input.voice_id,
        ...(input.model?.trim() ? { model: input.model.trim() } : {}),
        ...(input.api_key?.trim() ? { api_key: input.api_key.trim() } : {}),
      }),
    },
  );
  return unwrapData<OrientationVoiceConfig>(payload);
}

export function policyContentPath(contentUrl: string): string | null {
  try {
    const url = new URL(contentUrl, window.location.origin);
    if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password || url.hash
      || !/^\/api\/v1\/onboarding\/policies\/\d+\/content$/.test(url.pathname)) return null;
    const localHost = ['localhost', '127.0.0.1', '::1'].includes(url.hostname);
    if (url.origin !== window.location.origin && !localHost) return null;
    // Fetch only the validated same-origin proxy path; never request the supplied host.
    return `${url.pathname}${url.search}`;
  } catch { return null; }
}

export { apiBlob };
