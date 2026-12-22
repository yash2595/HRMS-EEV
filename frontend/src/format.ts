const BUSINESS_TIMEZONE = 'Asia/Kolkata';

const SENSITIVE_KEY_PATTERN = /password|token|secret|credential|private|raw_payload|content_path|storage_key|sha256/i;
const RAW_TECHNICAL_KEYS = /^(current_page|last_page|per_page|first_page_url|last_page_url|next_page_url|prev_page_url|path|links|meta|basis|.*_basis|duration_notice|workload_basis|evidence_basis|generated_at_utc|endpoint|created_at|updated_at|deleted_at|uuid|event_id|payload_hash|guard_name|model_type|notifiable_type|notifiable_id|source_url|sort_order|work_timezone|client_device_uuid)$/i;
const REDUNDANT_FOREIGN_KEYS = /^(user_id|office_id|leave_type_id|attendance_day_id|attendance_session_id|work_mode_interval_id|project_task_id|device_id|shift_id|schedule_id|work_schedule_id|cycle_id|template_id|asset_id|client_id|owner_id|organizer_user_id|reviewer_user_id|actor_user_id|.*_by|.*_by_user_id)$/i;

// Generic-renderer leak guard (extends the v48 pagination-key block): internal
// identifiers, codes and links must never reach a generic DataPanel/card, at
// any nesting depth. Dedicated panels that intentionally show e.g. a project
// code render it themselves and do not go through this guard.
const INTERNAL_DISPLAY_KEY = /^(id|ids|code|url|uri|link|href|key|uuid)$|_(ids?|code|url|uri|link|href|path|key|uuid)$/i;
const URL_LIKE_VALUE = /^(?:https?:\/\/|www\.|\/api\/)/i;

export function isInternalDisplayKey(key: string): boolean {
  return INTERNAL_DISPLAY_KEY.test(key.trim());
}

function isUrlLikeValue(value: unknown): boolean {
  return typeof value === 'string' && URL_LIKE_VALUE.test(value.trim());
}

const ACRONYMS = new Map<string, string>([
  ['api', 'API'],
  ['ay', 'AY'],
  ['cgpa', 'CGPA'],
  ['csv', 'CSV'],
  ['dob', 'DOB'],
  ['eev', 'E2V'],
  ['hr', 'HR'],
  ['hrms', 'HRMS'],
  ['iana', 'IANA'],
  ['id', 'ID'],
  ['in', 'IN'],
  ['ip', 'IP'],
  ['kpi', 'KPI'],
  ['mfa', 'MFA'],
  ['pan', 'PAN'],
  ['pdf', 'PDF'],
  ['tcr', 'TCR'],
  ['tds', 'TDS'],
  ['utc', 'UTC'],
  ['wfh', 'WFH'],
]);

const FIELD_LABELS: Record<string, string> = {
  accepted_at_utc: 'Accepted at',
  active_assignment_count: 'Assigned assets',
  active_break: 'On break',
  active_devices: 'Active devices',
  active_required_policies: 'Required policies',
  active_task_count: 'Active tasks',
  after_hours_minutes: 'After-hours time',
  annual_entitlement_days: 'Annual entitlement',
  approved_at_utc: 'Approved at',
  approved_budget: 'Approved budget',
  approved_minutes: 'Approved time',
  archived_at: 'Archived at',
  archived_employees: 'Archived employees',
  arrival_grace_minutes: 'Arrival grace',
  assigned_employee_name: 'Assignee',
  assigned_team_name: 'Assigned team',
  attendance_day_status: 'Attendance status',
  attended_count: 'Meetings attended',
  available_slip_count: 'Available salary slips',
  basic_amount: 'Basic amount',
  component_type: 'Component type',
  gross_amount: 'Gross amount',
  net_amount: 'Net amount',
  pay_frequency: 'Pay frequency',
  break_duration_minutes: 'Break allowance',
  break_seconds: 'Break time',
  budget_utilization_percent: 'Budget utilization',
  budget_utilization_status: 'Budget status',
  cash_received: 'Cash received',
  check_in_at_utc: 'Check in',
  check_in_source: 'Check-in source',
  check_out_at_utc: 'Check out',
  check_out_source: 'Check-out source',
  client_or_partner: 'Client / partner',
  closed_interval_count: 'Completed timers',
  completed_at_utc: 'Completed at',
  completion_percent: 'Progress',
  contract_value: 'Contract value',
  created_at: 'Created',
  current_office: 'Current office',
  declared_non_system_seconds: 'Declared non-system work',
  department_name: 'Department',
  departure_grace_minutes: 'Departure grace',
  designation_name: 'Designation',
  due_on: 'Due date',
  duration_minutes: 'Duration',
  duration_seconds: 'Duration',
  earned_revenue: 'Earned revenue',
  effective_from: 'Effective from',
  effective_from_utc: 'Effective from',
  effective_to: 'Effective to',
  effective_to_utc: 'Effective to',
  eligible_work_seconds: 'Eligible work time',
  employee_acceptances: 'Policy acceptances',
  employee_cost: 'Employee cost',
  employee_count: 'Employees',
  employee_name: 'Employee',
  employee_number: 'Employee ID',
  employment_ended_at: 'Employment ended',
  employment_started_at: 'Joining date',
  ended_at_utc: 'Ended at',
  ends_at_utc: 'Ends at',
  ends_on: 'End date',
  expected_working_minutes: 'Expected shift time',
  fixed_expenses: 'Fixed expenses',
  gross_recorded_seconds: 'Gross recorded time',
  in_session: 'Working now',
  invoiced_revenue: 'Invoiced revenue',
  is_paid: 'Paid',
  is_primary: 'Primary contact',
  is_weekly_off: 'Weekly off',
  last_heartbeat_at_utc: 'Last heartbeat',
  last_seen_at: 'Last seen',
  last_synced_at: 'Last synced',
  last_working_day: 'Last working day',
  leave_type_name: 'Leave type',
  maximum_carry_forward_days: 'Carry forward cap',
  minimum_service_months: 'Minimum service',
  missing_acceptances: 'Missing policy acceptances',
  monthly_accrual_days: 'Monthly accrual',
  net_recorded_seconds: 'Net recorded time',
  notice_given_on: 'Notice given on',
  official_email: 'Official email',
  on_break: 'On break',
  open_count: 'Open cases',
  open_session_count: 'Open sessions',
  other_expenses: 'Other expenses',
  outstanding_receivables: 'Outstanding receivables',
  overdue_task_count: 'Overdue tasks',
  pending: 'Draft summaries',
  pending_count: 'Pending',
  pending_review_count: 'Pending review',
  pending_verification_count: 'Pending document reviews',
  period_month: 'Month',
  period_year: 'Year',
  profit_margin_percent: 'Profit margin',
  profit_margin_status: 'Margin status',
  project_code: 'Project code',
  project_name: 'Project',
  project_role: 'Project role',
  proposed_at_utc: 'Proposed time',
  recent_batch_count: 'Recent import batches',
  recent_heartbeat_devices: 'Online devices',
  recorded_break_minutes: 'Recorded break',
  recorded_days: 'Attendance days',
  recorded_minutes: 'Recorded time',
  recorded_outside_schedule_seconds: 'Outside schedule',
  recorded_seconds: 'Recorded time',
  recorded_sessions: 'Work sessions',
  recorded_task_seconds: 'Task time recorded',
  regular_minutes: 'Regular time',
  remaining_allowance_minutes: 'Remaining break allowance',
  reports_to_employee_name: 'Reporting manager',
  requested_minutes: 'Requested time',
  review_count: 'Performance reviews',
  scheduled_allowance_minutes: 'Break allowance',
  scheduled_break_minutes: 'Break allowance',
  source_timezone: 'Device timezone',
  start_at_utc: 'Starts at',
  started_at_utc: 'Started at',
  starts_at_utc: 'Starts at',
  starts_on: 'Start date',
  submitted_at_utc: 'Submitted at',
  submitted_count: 'Submitted summaries',
  system_active_seconds: 'System active time',
  system_idle_seconds: 'System idle time',
  task_code: 'Task code',
  task_title: 'Task',
  team_name: 'Team',
  total_minutes: 'Total time',
  total_project_cost: 'Total project cost',
  unallocated_approved_tcr_entries: 'Unallocated TCR entries',
  unallocated_work_seconds: 'Unallocated work time',
  unknown_or_unverified_seconds: 'Unverified time',
  unread_count: 'Unread notifications',
  unreconciled_shared_expenses: 'Unreconciled shared expenses',
  upcoming_or_recent_count: 'Meetings',
  updated_at: 'Updated',
  updated_at_utc: 'Updated at',
  uploaded_at_utc: 'Uploaded at',
  vendor_expenses: 'Vendor expenses',
  verification_status: 'Verification status',
  weekday_name: 'Weekday',
  work_date: 'Work date',
  work_mode: 'Work mode',
  work_timezone: 'Timezone',
};

export function isSensitiveKey(key: string): boolean {
  return SENSITIVE_KEY_PATTERN.test(key);
}

export function isHiddenTechnicalKey(key: string): boolean {
  return RAW_TECHNICAL_KEYS.test(key);
}

export function formatFieldLabel(key: string): string {
  const normalized = key.trim();
  if (FIELD_LABELS[normalized]) return FIELD_LABELS[normalized];
  const stripped = normalized.replace(/_utc$/, '');
  if (FIELD_LABELS[stripped]) return FIELD_LABELS[stripped];
  const words = stripped.replaceAll('_', ' ').replaceAll('-', ' ').trim().split(/\s+/).filter(Boolean);
  if (words.length === 0) return key;
  return words.map((word, index) => {
    const lower = word.toLowerCase();
    const acronym = ACRONYMS.get(lower);
    if (acronym) return acronym;
    return index === 0 ? lower.charAt(0).toUpperCase() + lower.slice(1) : lower;
  }).join(' ');
}

export function formatDurationSeconds(totalSeconds: number): string {
  const safe = Math.max(0, Math.round(totalSeconds));
  if (safe < 60) return `${safe}s`;
  const totalMinutes = Math.floor(safe / 60);
  return formatDurationMinutes(totalMinutes);
}

export function formatDurationMinutes(totalMinutes: number): string {
  const safe = Math.max(0, Math.round(totalMinutes));
  const hours = Math.floor(safe / 60);
  const minutes = safe % 60;
  if (hours === 0) return `${minutes} min`;
  if (minutes === 0) return `${hours} h`;
  return `${hours} h ${minutes} min`;
}

export function formatDateOnly(value: string): string {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return value;
  const parsed = new Date(`${value}T00:00:00Z`);
  if (!Number.isFinite(parsed.getTime())) return value;
  return new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeZone: 'UTC' }).format(parsed);
}

export function formatTimestamp(value: string, timezone = BUSINESS_TIMEZONE): string {
  const trimmed = value.trim();
  const normalized = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d+)?$/.test(trimmed)
    ? `${trimmed.replace(' ', 'T')}Z`
    : trimmed;
  if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/.test(normalized)) return value;
  const parsed = new Date(normalized);
  if (!Number.isFinite(parsed.getTime())) return value;
  return new Intl.DateTimeFormat('en-IN', {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: timezone,
  }).format(parsed);
}

const STATUS_TOKENS = new Set([
  'absent', 'active', 'approved', 'archived', 'cancelled', 'cleared', 'closed', 'completed', 'connected',
  'draft', 'ended', 'expired', 'failed', 'idle', 'inactive', 'issued', 'locked', 'lost', 'offline', 'online',
  'open', 'paused', 'pending', 'present', 'published', 'queued', 'rejected', 'returned', 'revoked', 'running',
  'scheduled', 'submitted', 'unknown', 'verified', 'withdrawn',
]);

export function formatEnumText(value: string): string {
  const trimmed = value.trim();
  if (!trimmed) return '—';
  if (trimmed === 'SYSTEM_WORK') return 'System work';
  if (trimmed === 'NON_SYSTEM_WORK') return 'Non-system work';
  if (/^[a-z]+(?:_[a-z0-9]+)+$/.test(trimmed)) {
    const words = trimmed.split('_');
    return words.map((word, index) => {
      const acronym = ACRONYMS.get(word);
      if (acronym) return acronym;
      return index === 0 ? word.charAt(0).toUpperCase() + word.slice(1) : word;
    }).join(' ');
  }
  if (STATUS_TOKENS.has(trimmed)) {
    return trimmed.charAt(0).toUpperCase() + trimmed.slice(1);
  }
  return trimmed;
}

export function formatCurrencyAmount(value: string | number, currency = 'INR'): string {
  const numeric = typeof value === 'number' ? value : Number(value);
  if (!Number.isFinite(numeric)) return String(value);
  try {
    return new Intl.NumberFormat('en-IN', {
      style: 'currency',
      currency: currency || 'INR',
      maximumFractionDigits: 2,
    }).format(numeric);
  } catch {
    return `${currency} ${new Intl.NumberFormat('en-IN', { maximumFractionDigits: 2 }).format(numeric)}`;
  }
}

function isPlainNumberKey(key: string): boolean {
  return /(^id$|_id$|year$|version$|sequence|postal_code)/i.test(key);
}

function summarizeRecord(record: Record<string, unknown>, depth: number): string {
  if (depth > 3) return 'Details available';
  const labelCandidates = ['name', 'employee_name', 'full_name', 'title', 'subject', 'work_date', 'weekday_name', 'project_name', 'contact_name', 'company_name', 'qualification'];
  const primaryKey = labelCandidates.find((field) => typeof record[field] === 'string' && String(record[field]).trim() !== '');
  const parts: string[] = [];
  if (primaryKey) {
    parts.push(formatReadableValue(primaryKey, record[primaryKey], depth + 1, record));
  }
  for (const [key, item] of Object.entries(record)) {
    if (key === primaryKey || item === null || item === undefined || item === '') continue;
    if (isSensitiveKey(key) || isHiddenTechnicalKey(key) || isInternalDisplayKey(key)) continue;
    if (isUrlLikeValue(item)) continue;
    const formatted = formatReadableValue(key, item, depth + 1, record);
    if (formatted && formatted !== '—') {
      parts.push(`${formatFieldLabel(key)}: ${formatted}`);
    }
    if (parts.length >= 5) break;
  }
  return parts.length > 0 ? parts.join(' · ') : 'No details';
}

export function formatReadableValue(
  key: string,
  value: unknown,
  depth = 0,
  siblingContext?: Record<string, unknown>,
): string {
  if (value === null || value === undefined || value === '') return '—';
  if (typeof value === 'boolean') return value ? 'Yes' : 'No';
  if (typeof value === 'number') {
    if (!Number.isFinite(value)) return '—';
    if (/^(is_|has_|requires_|allow_|half_day)/i.test(key) && (value === 0 || value === 1)) return value === 1 ? 'Yes' : 'No';
    if (key.endsWith('_seconds')) return formatDurationSeconds(value);
    if (key.endsWith('_minutes') || key === 'hours') {
      return key === 'hours' ? `${value} h` : formatDurationMinutes(value);
    }
    if (key.endsWith('_percent')) return `${new Intl.NumberFormat('en-IN', { maximumFractionDigits: 2 }).format(value)}%`;
    if (isPlainNumberKey(key)) return String(value);
    return new Intl.NumberFormat('en-IN', { maximumFractionDigits: 2 }).format(value);
  }
  if (typeof value === 'string') {
    const trimmed = value.trim();
    if (
      depth < 3 &&
      ((trimmed.startsWith('{') && trimmed.endsWith('}')) || (trimmed.startsWith('[') && trimmed.endsWith(']')))
    ) {
      try {
        const parsed: unknown = JSON.parse(trimmed);
        if (parsed !== null && typeof parsed === 'object') {
          return formatReadableValue(key, parsed, depth + 1, siblingContext);
        }
      } catch {
        // Not valid JSON; format as plain text below.
      }
    }
    if (/^\d{4}-\d{2}-\d{2}$/.test(trimmed)) return formatDateOnly(trimmed);
    if (/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/.test(trimmed)) {
      const tz = typeof siblingContext?.work_timezone === 'string' && siblingContext.work_timezone
        ? siblingContext.work_timezone
        : BUSINESS_TIMEZONE;
      return formatTimestamp(trimmed, tz);
    }
    if (/^\d{2}:\d{2}:\d{2}$/.test(trimmed)) return trimmed.slice(0, 5);
    const tz = typeof siblingContext?.work_timezone === 'string' && siblingContext.work_timezone
      ? siblingContext.work_timezone
      : BUSINESS_TIMEZONE;
    const withFormattedDates = trimmed.replace(
      /\b\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})\b/g,
      (iso) => formatTimestamp(iso, tz),
    );
    return formatEnumText(withFormattedDates);
  }
  if (Array.isArray(value)) {
    if (value.length === 0) return 'None';
    if (depth > 2) return `${value.length} items`;
    const items = value
      .filter((entry) => entry !== null && entry !== undefined)
      .slice(0, 6)
      .map((entry) => {
        if (typeof entry === 'object' && !Array.isArray(entry)) {
          return summarizeRecord(entry as Record<string, unknown>, depth + 1);
        }
        return formatReadableValue(key, entry, depth + 1, siblingContext);
      })
      .filter(Boolean);
    const suffix = value.length > 6 ? ` (+${value.length - 6} more)` : '';
    return `${items.join('; ')}${suffix}`;
  }
  if (typeof value === 'object') {
    return summarizeRecord(value as Record<string, unknown>, depth + 1);
  }
  return String(value);
}

export function isRedundantForeignKey(key: string, row: Record<string, unknown>): boolean {
  void row;
  // Every *_id (not just the previously listed ones) is internal plumbing for
  // the generic renderer; human identifiers use *_number / *_name instead.
  if (isInternalDisplayKey(key)) return true;
  if (REDUNDANT_FOREIGN_KEYS.test(key)) return true;
  return false;
}

// Salary records get a whitelist, not a blacklist: only these fields may be
// shown by the generic renderer, whatever else the payload carries.
const SALARY_SAFE_FIELDS = [
  'employee_name', 'effective_from', 'effective_to', 'pay_frequency',
  'gross_amount', 'net_amount', 'basic_amount', 'total_amount', 'amount',
  'currency', 'status', 'period_month', 'period_year',
  'paid_on', 'payment_date', 'disbursed_on',
] as const;
const SALARY_COMPONENT_SAFE_FIELDS = ['name', 'component_type', 'amount', 'currency'] as const;

function isSalaryRecord(row: Record<string, unknown>): boolean {
  if ('gross_amount' in row || 'pay_frequency' in row) return true;
  const components = row.components;
  return Array.isArray(components) && components.some(
    (entry) => entry !== null && typeof entry === 'object' && !Array.isArray(entry)
      && ('component_type' in entry || 'amount' in entry),
  );
}

function cleanSalaryRecordFields(row: Record<string, unknown>): Array<[string, string]> {
  const currency = typeof row.currency === 'string' && row.currency.trim() !== '' ? row.currency : 'INR';
  const fields: Array<[string, string]> = [];
  for (const key of SALARY_SAFE_FIELDS) {
    const value = row[key];
    if (value === null || value === undefined || value === '') continue;
    const formatted = key.endsWith('_amount') || key === 'amount'
      ? formatCurrencyAmount(value as string | number, currency)
      : formatReadableValue(key, value, 0, row);
    if (formatted && formatted !== '—') fields.push([formatFieldLabel(key), formatted]);
  }
  if (Array.isArray(row.components) && row.components.length > 0) {
    const parts = row.components
      .filter((entry): entry is Record<string, unknown> => entry !== null && typeof entry === 'object' && !Array.isArray(entry))
      .map((component) => {
        const safe: Record<string, unknown> = {};
        for (const key of SALARY_COMPONENT_SAFE_FIELDS) {
          if (component[key] !== null && component[key] !== undefined && component[key] !== '') safe[key] = component[key];
        }
        const name = typeof safe.name === 'string' && safe.name.trim() !== '' ? safe.name : null;
        const details = Object.entries(safe)
          .filter(([key]) => key !== 'name')
          .map(([key, value]) => `${formatFieldLabel(key)}: ${key === 'amount'
            ? formatCurrencyAmount(value as string | number, typeof safe.currency === 'string' ? safe.currency : currency)
            : formatReadableValue(key, value, 1, safe)}`);
        return [name, ...details].filter(Boolean).join(' · ');
      })
      .filter(Boolean);
    if (parts.length > 0) fields.push(['Components', parts.join('; ')]);
  }
  return fields;
}

function parseNotificationPayload(value: unknown): Record<string, unknown> | null {
  if (value && typeof value === 'object' && !Array.isArray(value)) {
    return value as Record<string, unknown>;
  }
  if (typeof value === 'string' && value.trim().startsWith('{')) {
    try {
      const parsed: unknown = JSON.parse(value);
      if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
        return parsed as Record<string, unknown>;
      }
    } catch {
      return null;
    }
  }
  return null;
}

export function cleanRecordFields(row: Record<string, unknown>): Array<[string, string]> {
  const expanded: Record<string, unknown> = {};
  for (const [key, value] of Object.entries(row)) {
    if (key === 'data') {
      const nested = parseNotificationPayload(value);
      if (nested) {
        for (const [nestedKey, nestedValue] of Object.entries(nested)) {
          if (/^(reference_id|reference_type|event_key|required_permission)$/i.test(nestedKey)) continue;
          if (!Object.hasOwn(expanded, nestedKey)) expanded[nestedKey] = nestedValue;
        }
        continue;
      }
    }
    expanded[key] = value;
  }
  if (isSalaryRecord(expanded)) return cleanSalaryRecordFields(expanded);
  return Object.entries(expanded)
    .filter(([key, value]) => value !== null && value !== undefined && value !== '' && !isSensitiveKey(key) && !isHiddenTechnicalKey(key) && !isRedundantForeignKey(key, expanded) && !isUrlLikeValue(value))
    .map(([key, value]): [string, string] => [formatFieldLabel(key), formatReadableValue(key, value, 0, expanded)])
    .filter(([, formatted]) => formatted !== '—' && formatted !== '');
}

export function isSectionAvailable(section: Record<string, unknown> | undefined): boolean {
  if (!section) return false;
  if (typeof section.availability === 'string') {
    return section.availability === 'available';
  }
  return section.status === 'ready';
}

export function isSectionLinkOnly(section: Record<string, unknown> | undefined): boolean {
  return Boolean(section && section.availability === 'link_only');
}

export function extractRowTitle(row: Record<string, unknown>, fallbackIndex: number): string {
  const parsedData = parseNotificationPayload(row.data);
  const candidates = [
    row.title,
    parsedData?.title,
    row.name,
    row.employee_name,
    row.full_name,
    row.subject,
    parsedData?.subject,
    row.project_name,
    row.leave_type_name,
    row.asset_name,
    row.employee_number,
    row.work_date,
    row.duty_date,
    row.starts_on,
    row.period,
  ];
  for (const candidate of candidates) {
    if (typeof candidate === 'string' && candidate.trim() !== '') {
      if (/^\d{4}-\d{2}-\d{2}$/.test(candidate)) return formatDateOnly(candidate);
      return formatEnumText(candidate);
    }
  }
  return `Item ${fallbackIndex + 1}`;
}

export function notificationSelectOption(row: Record<string, unknown>): { id: string; label: string } | null {
  const rawId = row.id;
  if (rawId === undefined || rawId === null || String(rawId).trim() === '') return null;
  const id = String(rawId);
  let parsedData: Record<string, unknown> | null = null;
  if (row.data && typeof row.data === 'object' && !Array.isArray(row.data)) {
    parsedData = row.data as Record<string, unknown>;
  } else if (typeof row.data === 'string' && row.data.trim().startsWith('{')) {
    try {
      const parsed: unknown = JSON.parse(row.data);
      if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) parsedData = parsed as Record<string, unknown>;
    } catch {
      parsedData = null;
    }
  }
  const title = String(row.title ?? row.subject ?? parsedData?.title ?? parsedData?.subject ?? row.category ?? 'Notification');
  const readAt = typeof row.read_at === 'string' && row.read_at.trim() !== '' ? formatTimestamp(row.read_at) : null;
  const statusText = readAt ? `Read (${readAt})` : typeof row.status === 'string' && row.status ? formatEnumText(row.status) : 'Unread';
  return { id, label: `${title} · ${statusText}` };
}

export function initialsFromName(name: string): string {
  const parts = name.trim().split(/\s+/).filter(Boolean);
  if (parts.length === 0) return 'EE';
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return `${parts[0][0] ?? ''}${parts[1][0] ?? ''}`.toUpperCase();
}

export function formatMinutesCompact(minutes: number): string {
  const safe = Math.max(0, Math.round(minutes));
  const h = Math.floor(safe / 60);
  const m = safe % 60;
  return `${h}h ${String(m).padStart(2, '0')}m`;
}

export function formatSecondsClock(seconds: number): string {
  const safe = Math.max(0, Math.floor(seconds));
  const h = Math.floor(safe / 3600);
  const m = Math.floor((safe % 3600) / 60);
  const s = safe % 60;
  return [h, m, s].map((v) => String(v).padStart(2, '0')).join(':');
}
