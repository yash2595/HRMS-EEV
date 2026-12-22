import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  buildEducationRecordPayload, buildEmploymentClassification, buildEmploymentRecordPayload, buildOnboardingAddressPayload,
  calculateEmploymentDuration, certificateTypeOptionsForQualification, educationDraftFromOption, emptyEmployerDraft, formatFriendlyDocumentLabel,
  isSchoolMarksheetOnlyQualification, loadCandidate, matchEducationOptionKey, onboardingAddressAndContactsComplete,
  onboardingDashboardAllowed, onboardingEducationComplete,
  onboardingDocumentsComplete, onboardingEmploymentComplete, onboardingMandatoryIdentityDocsStatus, onboardingPersonalComplete, onboardingPoliciesComplete, onboardingSectionBlocker,
  normalizeOrientation, onboardingSectionUnlocked, onboardingVideoComplete, parseYoutubePlaybackMessage, policyContentPath, unwrapPage, unwrapPolicies, youtubePlayerUrl,
  type CandidateSnapshot, type Orientation, type PolicyItem,
} from './onboarding';

afterEach(() => vi.unstubAllGlobals());

function completeCandidateSnapshot(): CandidateSnapshot {
  const photo = { id: 1, document_type: 'passport_photo', verification_status: 'pending' };
  const certificate = { id: 2, document_type: 'education_certificate', verification_status: 'pending' };
  const marksheet = { id: 3, document_type: 'education_marksheet', verification_status: 'pending' };
  const address = { line_1: '1 Main Road', line_2: 'Block A', locality: 'Central', city: 'Delhi', district: 'Delhi', state: 'Delhi', postal_code: '110001', country_code: 'IN', proof_document_id: 8 };
  return {
    status: { stage: 'profile_pending', review_notes: null },
    personal: { full_name: 'Asha', father_name: 'Parent', mother_name: 'Parent', date_of_birth: '2000-01-01', gender: 'prefer_not_to_say', personal_email: 'asha@example.com', mobile_number: '9876543210', alternate_number: '9876543211', photo_document_id: 1 },
    addresses: { current_address: address, permanent_address: address },
    classification: { employment_category: 'fresher' },
    employment: { records: [], experience: { is_complete: true, confirmation: { status: 'not_required' } } },
    education: { data: [{ qualification: 'Bachelor', course: 'Arts', specialization: 'History', institution: 'College', board_or_university: 'University', passing_year: 2022, qualification_status: 'completed', score_type: 'percentage', score_value: 80, score_max: 100, certificate_document_id: 2, marksheet_document_id: 3 }] },
    documents: { data: [
      photo, certificate, marksheet,
      { id: 4, document_type: 'masked_aadhaar', verification_status: 'pending' },
      { id: 5, document_type: 'pan_card', verification_status: 'pending' },
      { id: 6, document_type: 'domicile_certificate', verification_status: 'pending' },
      { id: 7, document_type: 'driving_licence', verification_status: 'pending' },
      { id: 8, document_type: 'address_proof', verification_status: 'pending' },
      { id: 9, document_type: 'resume', verification_status: 'pending' },
      { id: 10, document_type: 'bank_account_proof', verification_status: 'pending' },
    ] },
    policies: [{ id: 1, policy_type: 'handbook', version: 'v1', sha256: 'a'.repeat(64), media_type: 'pdf', mandatory: true, accepted: true, read_completed: true, content_url: '/api/v1/onboarding/policies/1/content' }],
    orientation: { configured: true, content_version: 'v1', duration_seconds: 30, max_playback_rate: 1, position_seconds: 30, verified_position_seconds: 30, completed_at_utc: '2026-12-07T10:00:00Z', content_url: '/api/v1/onboarding/orientation/content' },
    emergencyContacts: { data: [{ contact_name: 'Contact', relationship: 'Parent', phone_number: '9876543210', alternate_phone_number: '9876543212', is_primary: true }] },
  };
}

describe('candidate onboarding contracts', () => {
  it('normalizes the YouTube embed origin and widgetid to match the browser origin', () => {
    expect(youtubePlayerUrl(
      'https://www.youtube.com/embed/5F9Ys0z9i0Q?rel=0&controls=0&enablejsapi=1&origin=http%3A%2F%2Flocalhost',
      'http://127.0.0.1:5173',
      12,
    )).toBe('https://www.youtube.com/embed/5F9Ys0z9i0Q?rel=0&controls=0&enablejsapi=1&origin=http%3A%2F%2F127.0.0.1%3A5173&widgetid=1&start=12');
    expect(youtubePlayerUrl('https://www.youtube.com/embed/5F9Ys0z9i0Q?origin=http%3A%2F%2Flocalhost', '')).toBe('https://www.youtube.com/embed/5F9Ys0z9i0Q?enablejsapi=1&widgetid=1');
  });

  it('keeps the YouTube ended state even when its event payload is numeric zero', () => {
    expect(parseYoutubePlaybackMessage('{"event":"onStateChange","info":0}')).toEqual({ playerState: 0, currentTime: undefined });
    expect(parseYoutubePlaybackMessage('{"event":"infoDelivery","info":{"playerState":0,"currentTime":28}}'))
      .toEqual({ playerState: 0, currentTime: 28 });
    expect(parseYoutubePlaybackMessage('{"event":"infoDelivery","info":{"currentTime":9.5,"playbackRate":1.5}}'))
      .toEqual({ playerState: undefined, currentTime: 9.5, playbackRate: 1.5 });
    expect(parseYoutubePlaybackMessage('{not json')).toBeNull();
  });

  it('omits permanent_address when copying current_address and normalizes postal/country/proof values', () => {
    const empty = { line_1: '', line_2: '', locality: '', city: '', district: '', state: '', postal_code: '', country_code: 'IN', proof_document_id: '' };
    const current = { ...empty, line_1: 'A42', line_2: '', locality: 'Sector 62', city: 'Noida', district: 'Noida', state: 'UP', postal_code: ' 201309 ', country_code: 'in' };
    const copied = buildOnboardingAddressPayload({ same_as_current_address: true, current_address: current, permanent_address: empty });
    expect(copied).toEqual({
      same_as_current_address: true,
      current_address: {
        line_1: 'A42', line_2: null, locality: 'Sector 62', city: 'Noida', district: 'Noida',
        state: 'UP', postal_code: '201309', country_code: 'IN', proof_document_id: null,
      },
    });
    expect('permanent_address' in copied).toBe(false);

    const separate = buildOnboardingAddressPayload({
      same_as_current_address: false,
      current_address: current,
      permanent_address: { ...current, line_1: 'B12', proof_document_id: '15' },
    });
    expect(separate.permanent_address?.line_1).toBe('B12');
    expect(separate.permanent_address?.proof_document_id).toBe(15);
  });

  it('sends no stale experience values for a fresher', () => {
    expect(buildEmploymentClassification({ employment_category: 'fresher', declared_experience_years: '8', previous_employer_count: '2' }))
      .toEqual({ employment_category: 'fresher' });
  });

  it('validates experienced candidates and accepts valid zero-year month totals', () => {
    expect(buildEmploymentClassification({ employment_category: 'experienced', declared_experience_years: '0', declared_experience_months: '4', previous_employer_count: '1' }))
      .toEqual({ employment_category: 'experienced', declared_experience_years: 0, declared_experience_months: 4, previous_employer_count: 1 });
    expect(() => buildEmploymentClassification({ employment_category: 'experienced', declared_experience_years: '0', declared_experience_months: '0', previous_employer_count: '1' })).toThrow();
    expect(() => buildEmploymentClassification({ employment_category: 'experienced', declared_experience_years: '2', declared_experience_months: '12', previous_employer_count: '1' })).toThrow();
  });

  it('fails closed for dashboard access until backend approval', () => {
    expect(onboardingDashboardAllowed('approved')).toBe(true);
    expect(onboardingDashboardAllowed('not_required')).toBe(true);
    for (const stage of ['password_setup', 'profile_pending', 'policies_pending', 'orientation_pending', 'ready_for_review', 'hr_review', 'rejected', 'unknown']) {
      expect(onboardingDashboardAllowed(stage)).toBe(false);
    }
  });

  it('unwraps a backend pagination envelope without inventing rows', () => {
    expect(unwrapPage<{ id: number }>({ data: [{ id: 8 }], meta: { total: 1 } })).toEqual({ data: [{ id: 8 }], meta: { total: 1 } });
    expect(unwrapPage({ error: 'unavailable' })).toEqual({ data: [] });
  });

  it('converts only the approved policy endpoint into the same-origin proxy path', () => {
    vi.stubGlobal('window', { location: { origin: 'http://127.0.0.1:5173' } });
    expect(policyContentPath('http://127.0.0.1:8000/api/v1/onboarding/policies/9/content')).toBe('/api/v1/onboarding/policies/9/content');
    expect(policyContentPath('https://attacker.invalid/api/v1/onboarding/policies/9/content')).toBeNull();
    expect(policyContentPath('javascript:alert(1)')).toBeNull();
  });

  it('unwraps backend policy envelopes and arrays cleanly', () => {
    const sample = [{
      id: 2, policy_type: 'employee_handbook', version: 'v1', sha256: 'b'.repeat(64),
      mandatory: true, accepted: false, read_completed: false, content_url: '/api/v1/onboarding/policies/2/content',
    }];
    expect(unwrapPolicies({ policies: sample })).toEqual(sample);
    expect(unwrapPolicies(sample)).toEqual(sample);
    expect(unwrapPolicies({})).toEqual([]);
  });

  it('enforces sequential password -> policies -> video -> saved profile completion step locking', () => {
    const unaccepted: PolicyItem[] = [{
      id: 1, policy_type: 'nda', version: 'v1', media_type: 'pdf', sha256: 'a'.repeat(64),
      mandatory: true, accepted: false, read_completed: false, content_url: '/api/v1/onboarding/policies/1/content',
    }];
    const accepted: PolicyItem[] = [{ ...unaccepted[0], accepted: true, read_completed: true }];
    const unfinishedVideo: Orientation = {
      configured: true, content_version: 'v1', duration_seconds: 30, max_playback_rate: 1,
      position_seconds: 10, verified_position_seconds: 10, completed_at_utc: null, content_url: '/api/v1/onboarding/orientation/content',
    };
    const finishedVideo: Orientation = { ...unfinishedVideo, completed_at_utc: '2026-12-07T10:00:00Z' };
    const snapshot = completeCandidateSnapshot();

    expect(onboardingPoliciesComplete([])).toBe(false);
    expect(onboardingPoliciesComplete(unaccepted)).toBe(false);
    expect(onboardingPoliciesComplete(accepted)).toBe(true);
    expect(onboardingVideoComplete(unfinishedVideo)).toBe(false);
    expect(onboardingVideoComplete(finishedVideo)).toBe(true);

    // Before confirming password: only step 0 accessible
    snapshot.policies = unaccepted;
    snapshot.orientation = unfinishedVideo;
    expect(onboardingSectionUnlocked(0, false, snapshot)).toBe(true);
    expect(onboardingSectionUnlocked(1, false, snapshot)).toBe(false);

    // After password, before policy accept: step 1 accessible, step 2+ blocked
    expect(onboardingSectionUnlocked(1, true, snapshot)).toBe(true);
    expect(onboardingSectionUnlocked(2, true, snapshot)).toBe(false);

    // After policy accept, before video end: step 2 accessible, step 3+ blocked
    snapshot.policies = accepted;
    expect(onboardingSectionUnlocked(2, true, snapshot)).toBe(true);
    expect(onboardingSectionUnlocked(3, true, snapshot)).toBe(false);

    // After full video end: profile & review unlocked
    snapshot.orientation = finishedVideo;
    expect(onboardingSectionUnlocked(3, true, snapshot)).toBe(true);
    expect(onboardingSectionUnlocked(8, true, snapshot)).toBe(true);
    expect(onboardingSectionUnlocked(8, true, {
      ...snapshot,
      documents: { data: snapshot.documents.data.filter((document) => document.document_type !== 'domicile_certificate') },
    })).toBe(false);
    expect(onboardingSectionUnlocked(4, true, { ...snapshot, personal: { ...snapshot.personal, father_name: '' } })).toBe(false);
    expect(onboardingSectionUnlocked(5, true, { ...snapshot, emergencyContacts: { data: [] } })).toBe(false);
    expect(onboardingSectionUnlocked(6, true, { ...snapshot, education: { data: [] } })).toBe(false);
    expect(onboardingSectionUnlocked(7, true, { ...snapshot, classification: {} })).toBe(false);
    expect(onboardingSectionUnlocked(8, true, { ...snapshot, personal: { ...snapshot.personal, photo_document_id: null }, documents: { data: snapshot.documents.data.filter((d) => d.document_type !== 'passport_photo') } })).toBe(false);
    expect(onboardingSectionBlocker(4, true, { ...snapshot, personal: { ...snapshot.personal, father_name: '' } }))
      .toContain('Still needed: father name');
    const missingDocs = { ...snapshot, documents: { data: snapshot.documents.data.filter((d) => d.document_type !== 'pan_card') } };
    expect(onboardingSectionBlocker(8, true, missingDocs)).toContain('Still needed: PAN Card');
    // Saved contacts with none marked Primary (the live stuck state):
    // blocker must say Make primary, not ask to save the contact again.
    const noPrimary = { ...snapshot, emergencyContacts: { data: [
      { contact_name: 'A', relationship: 'Parent', phone_number: '9876543210', alternate_phone_number: '9876543212', is_primary: false },
      { contact_name: 'B', relationship: 'Sibling', phone_number: '9876543211', alternate_phone_number: '9876543213', is_primary: false },
    ] } };
    expect(onboardingSectionUnlocked(5, true, noPrimary)).toBe(false);
    expect(onboardingSectionBlocker(5, true, noPrimary)).toContain('Make primary');
    const onePrimary = { ...snapshot, emergencyContacts: { data: [
      { contact_name: 'A', relationship: 'Parent', phone_number: '9876543210', alternate_phone_number: '9876543212', is_primary: true },
    ] } };
    expect(onboardingSectionUnlocked(5, true, onePrimary)).toBe(true);
    expect(onboardingSectionBlocker(5, true, onePrimary)).toBeNull();
    // Emergency alternate phone is compulsory (Yash, 2026-12-21): a saved
    // primary without it does NOT complete, and the blocker says why.
    const noAlternate = { ...snapshot, emergencyContacts: { data: [
      { contact_name: 'A', relationship: 'Parent', phone_number: '9876543210', alternate_phone_number: null, is_primary: true },
    ] } };
    expect(onboardingSectionUnlocked(5, true, noAlternate)).toBe(false);
    expect(onboardingAddressAndContactsComplete(snapshot.addresses, noAlternate.emergencyContacts)).toBe(false);
    expect(onboardingSectionBlocker(5, true, noAlternate)).toContain('alternate phone number');
  });

  it('requires completed education evidence and a valid saved work classification', () => {
    const snapshot = completeCandidateSnapshot();
    expect(onboardingPersonalComplete(snapshot.personal)).toBe(true);
    expect(onboardingPersonalComplete({ ...snapshot.personal, photo_document_id: null })).toBe(false);
    expect(onboardingPersonalComplete({ ...snapshot.personal, alternate_number: '' })).toBe(true);
    expect(onboardingPersonalComplete({ ...snapshot.personal, alternate_number: null })).toBe(true);
    expect(onboardingAddressAndContactsComplete(snapshot.addresses, snapshot.emergencyContacts)).toBe(true);
    expect(onboardingEducationComplete(snapshot.education, snapshot.documents.data)).toBe(true);
    expect(onboardingEducationComplete(snapshot.education, snapshot.documents.data.filter((document) => document.id !== 3))).toBe(false);
    expect(onboardingEmploymentComplete(snapshot.classification, snapshot.employment)).toBe(true);
    expect(onboardingEmploymentComplete({ employment_category: 'experienced', declared_experience_years: 1, declared_experience_months: 0, previous_employer_count: 1 }, { records: [], experience: {} })).toBe(false);
    const completeEmployer = {
      company_name: 'Acme Corp',
      company_address: '100 Main St',
      joined_on: '2023-01-01',
      left_on: '2024-01-01',
      designation: 'Engineer',
      department: 'Engineering',
      reporting_manager_name: 'Priya',
      reporting_manager_email: 'priya@acme.test',
      reporting_manager_phone: '+91 9876543210',
      last_drawn_annual_ctc: '1200000',
      last_drawn_monthly_ctc: '100000',
      last_drawn_in_hand_salary: '85000',
      experience_kind: 'professional',
    };
    expect(onboardingEmploymentComplete(
      { employment_category: 'experienced', declared_experience_years: 1, declared_experience_months: 0, previous_employer_count: 1 },
      { records: [completeEmployer], experience: { is_complete: true, confirmation: { status: 'missing' } } },
    )).toBe(true);
    expect(onboardingEmploymentComplete(
      { employment_category: 'experienced', declared_experience_years: 1, declared_experience_months: 0, previous_employer_count: 1 },
      { records: [{ ...completeEmployer, last_drawn_annual_ctc: '' }], experience: { is_complete: true, confirmation: { status: 'current' } } },
    )).toBe(false);
  });

  it('calculates inclusive employment duration and normalizes employment payloads', () => {
    expect(calculateEmploymentDuration('2023-01-01', '2023-12-31', '2026-01-01')).toEqual({
      valid: true,
      years: 1,
      months: 0,
      remainderDays: 0,
      actualDays: 365,
      label: '1 year (365 days)',
    });
    expect(calculateEmploymentDuration('2024-03-10', '2024-03-01', '2026-01-01')).toEqual({
      valid: false,
      error: 'Last working date must be on or after joining date.',
    });
    expect(calculateEmploymentDuration('2024-03-01', '', '2026-01-01')).toBeNull();

    const draft = {
      ...emptyEmployerDraft(),
      company_name: '  Acme Corp  ',
      joined_on: '2023-01-01',
      last_drawn_annual_ctc: '1200000.50',
    };
    expect(buildEmploymentRecordPayload(draft, false)).toEqual({
      company_name: 'Acme Corp',
      joined_on: '2023-01-01',
      last_drawn_annual_ctc: '1200000.50',
      experience_kind: 'professional',
    });
    expect(buildEmploymentRecordPayload(draft, true)).toMatchObject({
      company_name: 'Acme Corp',
      reporting_manager_name: null,
      last_drawn_annual_ctc: '1200000.50',
      last_drawn_monthly_ctc: null,
    });
  });

  it('maps education selections, builds clean payloads, and formats friendly document labels without raw IDs', () => {
    expect(matchEducationOptionKey('10th')).toBe('tenth');
    expect(matchEducationOptionKey('B.Tech Computer Science')).toBe('undergraduate');
    expect(matchEducationOptionKey('MBA')).toBe('postgraduate');
    expect(matchEducationOptionKey('PhD')).toBe('doctorate');
    expect(matchEducationOptionKey('Professional Certification')).toBe('professional_certification');

    const ugDraft = {
      ...educationDraftFromOption('undergraduate'),
      course: 'B.Tech CSE',
      institution: 'State Tech Institute',
      board_or_university: 'Technical University',
      passing_year: '2022',
      score_type: 'cgpa',
      score_value: '8.75',
      score_max: '10',
      certificate_document_id: '42',
      marksheet_document_id: '43',
    };
    const payload = buildEducationRecordPayload(ugDraft, false);
    expect(payload).toEqual({
      qualification: 'Undergraduate',
      course: 'B.Tech CSE',
      institution: 'State Tech Institute',
      board_or_university: 'Technical University',
      qualification_status: 'completed',
      passing_year: 2022,
      score_type: 'cgpa',
      score_value: '8.75',
      score_max: 10,
      certificate_document_id: 42,
      marksheet_document_id: 43,
    });
    expect(payload).not.toHaveProperty('optionKey');
    expect(payload).not.toHaveProperty('certificate_type');

    const pursuingPatch = buildEducationRecordPayload({
      ...ugDraft,
      qualification_status: 'pursuing',
      score_type: 'percentage',
      score_value: '78',
    }, true);
    expect(pursuingPatch.passing_year).toBeNull();
    expect(pursuingPatch.score_max).toBeNull();

    const label = formatFriendlyDocumentLabel({
      id: 987,
      document_type: 'education_certificate',
      verification_status: 'pending',
      size_bytes: 204800,
      uploaded_at_utc: '2026-12-09T06:00:00Z',
    }, 'Certificate');
    expect(label).toContain('Certificate');
    expect(label).toContain('200 KB');
    expect(label).toContain('Pending verification');
    expect(label).not.toContain('987');
    expect(certificateTypeOptionsForQualification('tenth')).toEqual([['10th_passing', '10th Passing Certificate']]);
    expect(certificateTypeOptionsForQualification('undergraduate').map(([k]) => k)).toEqual([
      'undergraduate_degree',
      'provisional_degree',
    ]);
    expect(certificateTypeOptionsForQualification('other').length).toBe(10);

    expect(isSchoolMarksheetOnlyQualification('10th')).toBe(true);
    expect(isSchoolMarksheetOnlyQualification('12th')).toBe(true);
    expect(isSchoolMarksheetOnlyQualification('Undergraduate')).toBe(false);
    expect(onboardingEducationComplete(
      {
        data: [
          {
            qualification: '10th', course: 'Class X', institution: 'School', board_or_university: 'CBSE', specialization: 'General',
            passing_year: 2019, qualification_status: 'completed', score_type: 'percentage', score_value: 88,
            marksheet_document_id: null, certificate_document_id: null,
          },
          {
            qualification: 'Undergraduate', course: 'B.Tech', institution: 'Institute', board_or_university: 'University', specialization: 'CSE',
            passing_year: 2023, qualification_status: 'completed', score_type: 'cgpa', score_value: 8.5, score_max: 10,
            marksheet_document_id: null, certificate_document_id: null,
          },
        ],
      },
      [],
    )).toBe(false);
    expect(onboardingEducationComplete(
      {
        data: [
          {
            qualification: '10th', course: 'Class X', institution: 'School', board_or_university: 'CBSE', specialization: 'General',
            passing_year: 2019, qualification_status: 'completed', score_type: 'percentage', score_value: 88,
            marksheet_document_id: 3, certificate_document_id: null,
          },
          {
            qualification: '12th', course: 'Class XII', institution: 'School', board_or_university: 'CBSE', specialization: 'Science',
            passing_year: 2021, qualification_status: 'completed', score_type: 'percentage', score_value: 90,
            marksheet_document_id: 3,
          },
        ],
      },
      [{ id: 3, document_type: 'education_marksheet', verification_status: 'pending' }],
    )).toBe(true);
  });

  it('tracks mandatory Aadhaar, PAN, Domicile, and 1-of-3 photo ID or Voter ID apply screenshot', () => {
    const emptyStatus = onboardingMandatoryIdentityDocsStatus([]);
    expect(emptyStatus.allUploaded).toBe(false);
    expect(emptyStatus.uploadedCount).toBe(0);
    expect(emptyStatus.missing).toEqual([
      'Aadhaar Card',
      'PAN Card',
      'Domicile Certificate',
      'Driving Licence / Passport / Voter ID (or Voter ID Apply Screenshot)',
    ]);

    const withVoterApply = onboardingMandatoryIdentityDocsStatus([
      { id: 10, document_type: 'masked_aadhaar', verification_status: 'pending' },
      { id: 11, document_type: 'pan_card', verification_status: 'verified' },
      { id: 12, document_type: 'domicile_certificate', verification_status: 'pending' },
      { id: 13, document_type: 'voter_id_application_screenshot', verification_status: 'pending' },
    ]);
    expect(withVoterApply.allUploaded).toBe(true);
    expect(withVoterApply.uploadedCount).toBe(4);
    expect(withVoterApply.missing).toEqual([]);

    const withRejectedDomicile = onboardingMandatoryIdentityDocsStatus([
      { id: 10, document_type: 'masked_aadhaar', verification_status: 'pending' },
      { id: 11, document_type: 'pan_card', verification_status: 'verified' },
      { id: 12, document_type: 'domicile_certificate', verification_status: 'rejected' },
      { id: 13, document_type: 'driving_licence', verification_status: 'pending' },
    ]);
    expect(withRejectedDomicile.allUploaded).toBe(false);
    expect(withRejectedDomicile.missing).toEqual(['Domicile Certificate']);
    expect(onboardingDocumentsComplete([
      { id: 10, document_type: 'masked_aadhaar', verification_status: 'pending' },
      { id: 11, document_type: 'pan_card', verification_status: 'verified' },
      { id: 12, document_type: 'domicile_certificate', verification_status: 'pending' },
      { id: 13, document_type: 'driving_licence', verification_status: 'pending' },
    ])).toBe(false);
    expect(onboardingDocumentsComplete([
      { id: 10, document_type: 'masked_aadhaar', verification_status: 'pending' },
      { id: 11, document_type: 'pan_card', verification_status: 'verified' },
      { id: 12, document_type: 'domicile_certificate', verification_status: 'pending' },
      { id: 13, document_type: 'driving_licence', verification_status: 'pending' },
      { id: 14, document_type: 'passport_photo', verification_status: 'pending' },
      { id: 15, document_type: 'address_proof', verification_status: 'pending' },
      { id: 16, document_type: 'resume', verification_status: 'pending' },
      { id: 17, document_type: 'bank_account_proof', verification_status: 'pending' },
    ])).toBe(true);
    expect(onboardingDocumentsComplete([
      { id: 10, document_type: 'masked_aadhaar', verification_status: 'pending' },
      { id: 11, document_type: 'pan_card', verification_status: 'verified' },
      { id: 13, document_type: 'driving_licence', verification_status: 'pending' },
    ])).toBe(false);
  });
});

describe('normalizeOrientation null safety', () => {
  it('turns null/garbage orientation into the empty shape', () => {
    for (const value of [null, undefined, 'nope', 42, []]) {
      const orientation = normalizeOrientation(value);
      expect(orientation.configured).toBe(false);
      expect(orientation.position_seconds).toBe(0);
      expect(orientation.max_playback_rate).toBe(1);
      expect(orientation.content_url).toBeNull();
      expect(orientation.greeting).toBeNull();
    }
  });
  it('keeps valid fields and drops invalid ones', () => {
    const orientation = normalizeOrientation({
      configured: true, content_version: 'v3', duration_seconds: 'long',
      max_playback_rate: 1.5, position_seconds: 120, content_url: '/video',
      greeting: { candidate_name: 'Yash', audio_url: null, audio_missing: true, voice_configured: false },
    });
    expect(orientation.configured).toBe(true);
    expect(orientation.content_version).toBe('v3');
    expect(orientation.duration_seconds).toBeNull();
    expect(orientation.position_seconds).toBe(120);
    expect(orientation.greeting?.candidate_name).toBe('Yash');
  });
});

describe('loadCandidate combined snapshot', () => {
  it('makes exactly one API call to the snapshot endpoint', async () => {
    const payload = { data: {
      status: { stage: 'draft', review_notes: null },
      personal: { full_name: 'Asha' }, addresses: {}, classification: {}, employment: {},
      education: { data: [] }, documents: { data: [] }, policies: [],
      orientation: null, emergency_contacts: { data: [] },
    } };
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 200, json: async () => payload });
    vi.stubGlobal('document', { cookie: '' });
    vi.stubGlobal('fetch', fetchMock);
    const snapshot = await loadCandidate(7);
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(String(fetchMock.mock.calls[0][0])).toContain('/api/v1/onboarding/snapshot');
    expect(snapshot.status.stage).toBe('draft');
    expect(snapshot.personal.full_name).toBe('Asha');
  });
});
