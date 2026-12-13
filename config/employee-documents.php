<?php

$employmentEvidence = [
    'employment_proof' => ['alternative'],
    'employment_experience_certificate' => ['experience'],
    'employment_service_certificate' => ['service'],
    'employment_relieving_letter' => ['relieving'],
    'employment_combined_letter' => ['experience', 'relieving'],
    'employment_alternative_proof' => ['alternative'],
    'employment_salary_slip' => ['salary_slip'],
    'employment_letter_of_recommendation' => ['letter_of_recommendation'],
    'employment_professional_reference' => ['professional_reference_letter'],
    'employment_previous_offer' => ['previous_offer_letter'],
    'employment_appointment_letter' => ['appointment_letter'],
    'employment_contract_excerpt' => ['employment_contract_excerpt'],
    'employment_salary_revision' => ['salary_revision_letter'],
    'employment_promotion_letter' => ['promotion_letter'],
    'employment_resignation_acceptance' => ['resignation_acceptance_letter'],
    'employment_full_and_final' => ['full_and_final_settlement'],
    'employment_clearance_certificate' => ['no_dues_clearance'],
    'employment_salary_certificate' => ['salary_certificate'],
    'employment_salary_tds_declaration' => ['salary_tds_declaration'],
    'employment_annual_salary_tds_certificate' => ['annual_salary_tds_certificate'],
];

$latestEmployerEvidenceTypes = [
    'employment_salary_slip', 'employment_letter_of_recommendation', 'employment_professional_reference',
    'employment_previous_offer', 'employment_appointment_letter', 'employment_contract_excerpt',
    'employment_salary_revision', 'employment_promotion_letter', 'employment_resignation_acceptance',
    'employment_full_and_final', 'employment_clearance_certificate', 'employment_salary_certificate',
    'employment_salary_tds_declaration', 'employment_annual_salary_tds_certificate',
];

$requirements = [
    'experience_certificate' => ['title' => 'Experience or service certificate', 'document_types' => ['employment_experience_certificate', 'employment_service_certificate', 'employment_combined_letter']],
    'relieving_letter' => ['title' => 'Relieving letter', 'document_types' => ['employment_relieving_letter', 'employment_combined_letter']],
    'salary_slips_last_three' => ['title' => 'Last three available monthly salary slips', 'document_types' => ['employment_salary_slip']],
    'final_regular_salary_slip' => ['title' => 'Final regular salary slip', 'document_types' => ['employment_salary_slip']],
    'letter_of_recommendation' => ['title' => 'Letter of Recommendation', 'document_types' => ['employment_letter_of_recommendation']],
    'professional_reference_letter' => ['title' => 'Professional reference letter', 'document_types' => ['employment_professional_reference']],
    'professional_reference_contact' => ['title' => 'Approved professional reference contact', 'document_types' => []],
    'previous_offer_letter' => ['title' => 'Previous offer letter', 'document_types' => ['employment_previous_offer']],
    'appointment_letter' => ['title' => 'Appointment letter', 'document_types' => ['employment_appointment_letter']],
    'employment_contract_excerpt' => ['title' => 'Approved employment-contract excerpt', 'document_types' => ['employment_contract_excerpt']],
    'salary_revision_letter' => ['title' => 'Salary revision letter', 'document_types' => ['employment_salary_revision']],
    'promotion_letter' => ['title' => 'Promotion letter', 'document_types' => ['employment_promotion_letter']],
    'resignation_acceptance_letter' => ['title' => 'Resignation acceptance letter', 'document_types' => ['employment_resignation_acceptance']],
    'full_and_final_settlement' => ['title' => 'Full and Final settlement statement', 'document_types' => ['employment_full_and_final']],
    'no_dues_clearance' => ['title' => 'No Dues or clearance certificate', 'document_types' => ['employment_clearance_certificate']],
    'salary_certificate' => ['title' => 'Salary certificate', 'document_types' => ['employment_salary_certificate']],
    'service_certificate' => ['title' => 'Service certificate', 'document_types' => ['employment_service_certificate']],
    'salary_tds_declaration' => ['title' => 'Previous-employer salary/TDS declaration', 'document_types' => ['employment_salary_tds_declaration']],
    'annual_salary_tds_certificate' => ['title' => 'Annual salary TDS certificate', 'document_types' => ['employment_annual_salary_tds_certificate']],
    'approved_alternative_employment_proof' => ['title' => 'Approved alternative employment proof', 'document_types' => ['employment_alternative_proof']],
];

return [
    // Render's default filesystem is ephemeral. Store new employee evidence in MySQL in production;
    // local/test runs retain the private disk unless an operator explicitly changes this setting.
    'storage_disk' => env('EMPLOYEE_DOCUMENTS_STORAGE_DISK', env('APP_ENV') === 'production' ? 'database' : 'private'),
    'max_bytes' => 5 * 1024 * 1024,
    'max_policy_video_bytes' => 40 * 1024 * 1024,
    'policy_video_scanner_timeout' => 120,
    'types' => array_merge([
        'identity', 'identity_proof', 'pan_card', 'masked_aadhaar', 'passport_identity', 'voter_identity', 'driving_licence',
        'domicile_certificate', 'voter_id_application_screenshot',
        'address_proof', 'education_certificate', 'education_marksheet', 'passport_photo', 'bank_account_proof',
        'salary_slip', 'form16', 'resume',
    ], array_keys($employmentEvidence)),
    'employment_evidence' => $employmentEvidence,
    'latest_employer_evidence_types' => $latestEmployerEvidenceTypes,
    'salary_slip_type' => 'employment_salary_slip',
    'current_salary_slip_type' => 'salary_slip',
    'salary_evidence_types' => [
        'employment_salary_slip', 'employment_previous_offer', 'employment_appointment_letter',
        'employment_contract_excerpt', 'employment_salary_revision', 'employment_full_and_final',
        'employment_salary_certificate', 'employment_salary_tds_declaration', 'employment_annual_salary_tds_certificate',
        'bank_account_proof', 'salary_slip', 'form16',
    ],
    'requirements' => $requirements,
    'exception_reason_codes' => ['not_issued', 'pending_issuance', 'unavailable'],
    'decision_reason_codes' => ['hr_approved', 'document_not_issued', 'document_unavailable', 'duplicate_evidence', 'not_applicable'],
    // Fail closed until an operator installs ClamAV and keeps its signatures current.
    'skip_scanner' => filter_var(env('EEV_SKIP_CLAMAV_SCAN', false), FILTER_VALIDATE_BOOLEAN),
    'require_education_evidence' => filter_var(env('EEV_REQUIRE_EDUCATION_EVIDENCE', false), FILTER_VALIDATE_BOOLEAN),
    'scanner_binary' => env('EMPLOYEE_DOCUMENT_SCANNER_BINARY'),
    'scanner_database' => env('EMPLOYEE_DOCUMENT_SCANNER_DATABASE'),
    'scanner_timeout' => (float) env('EMPLOYEE_DOCUMENT_SCANNER_TIMEOUT', 60),
];
