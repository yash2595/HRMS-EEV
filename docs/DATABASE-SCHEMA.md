# HRMS Database Schema Reference — hrms.e2vllp.com

Generated from the actual Laravel migrations in this code package on 2026-12-16.

- Migration files: **122** (latest: `2026_12_16_160000_add_created_by_to_leave_policies` — adds nullable `leave_policies.created_by_user_id`, no new table; must run on deploy)
- Tables created by migrations (incl. permission tables): **170**


**Senior does NOT create tables manually.** The schema is already inside the code as migrations. On the fresh Hostinger database, running `php artisan migrate --force` creates every table exactly according to this schema. After migrate, verify with phpMyAdmin/`SHOW TABLES;` — fresh-install proof on 2026-12-16 created 172 tables from 120 migrations; this package adds the Drive-sync migration (2 tables), so expect about 174 tables including the `migrations` table.


Aiven was testing/dummy only. Final database is Sir/company Hostinger MySQL, created by senior in hPanel; credentials go only in server `.env`, never in chat.


## Identity & access

- `users`
- `sessions`
- `password_reset_tokens`
- `personal_access_tokens`
- `roles`
- `permissions`
- `model_has_roles`
- `model_has_permissions`
- `role_has_permissions`
- `system_access_sessions`
- `login_activity`
- `first_login_otps`
- `jwt_revoked_tokens`

## Employees & organisation

- `employees`
- `departments`
- `designations`
- `teams`
- `team_members`
- `team_lead_assignments`
- `reporting_relationships`
- `offices`
- `employee_office_assignments`
- `company_profiles`
- `shifts`
- `employee_shift_assignments`
- `weekly_work_schedules`
- `weekly_work_schedule_days`

## Onboarding & documents

- `employee_invitations`
- `employee_onboarding_records`
- `employee_personal_details`
- `employee_addresses`
- `employee_emergency_contacts`
- `educational_records`
- `employment_history`
- `employee_documents`
- `employee_document_media_chunks`
- `employee_employment_document_requirements`
- `employee_policy_acceptances`
- `location_notice_acceptances`
- `employee_import_batches`
- `employee_import_rows`
- `employee_exit_records`
- `employee_drive_folders`
- `employee_drive_sync_items`

## Attendance, tracking & desktop

- `attendance_days`
- `attendance_sessions`
- `attendance_break_sessions`
- `attendance_work_mode_intervals`
- `attendance_work_summaries`
- `attendance_session_work_summaries`
- `attendance_location_records`
- `attendance_policy_decisions`
- `attendance_exceptions`
- `attendance_correction_requests`
- `attendance_reconciliations`
- `attendance_reconciliation_rule_sets`
- `attendance_rule_sets`
- `desktop_devices`
- `desktop_activity_intervals`
- `desktop_sync_rejections`
- `desktop_clock_in_exemptions`
- `desktop_clock_in_exemption_audit`
- `idle_exceptions`
- `idle_session_exclusions`
- `legacy_attendance_session_flags`
- `approved_work_locations`
- `login_geofence_exemptions`
- `login_geofence_exemption_audit`
- `employee_wfh_requests`
- `official_duty_requests`
- `official_duty_intervals`
- `overtime_requests`
- `overtime_request_sessions`
- `overtime_work_reports`

## TCR

- `daily_tcr_reports`
- `tcr_entries`
- `tcr_monthly_submissions`
- `tcr_approvals`
- `tcr_correction_requests`

## Leave & holidays

- `leave_types`
- `leave_policies`
- `leave_policy_leave_types`
- `leave_balances`
- `leave_balance_transactions`
- `leave_applications`
- `holidays`
- `calendar_events`
- `calendar_event_audiences`

## Tasks, projects & meetings

- `work_tasks`
- `work_task_comments`
- `deadline_extension_requests`
- `projects`
- `project_members`
- `project_milestones`
- `project_deliverables`
- `project_tasks`
- `project_task_assignments`
- `project_task_attachments`
- `project_task_comments`
- `project_task_status_history`
- `employee_task_time_intervals`
- `meetings`
- `meeting_participants`
- `meeting_minutes`

## Orientation & policy

- `onboarding_orientation_configs`
- `orientation_completion_records`
- `orientation_greeting_audios`
- `orientation_playback_events`
- `orientation_playback_sessions`
- `orientation_watched_segments`
- `employee_orientation_video_progress`
- `policy_documents`
- `policy_media_chunks`
- `notices`
- `notice_recipients`
- `notice_acknowledgements`

## Approvals, notifications & audit

- `approval_workflows`
- `approval_workflow_steps`
- `approval_records`
- `approval_record_history`
- `notifications`
- `notification_rules`
- `notification_preferences`
- `audit_logs`
- `system_settings`
- `automation_rules`
- `automation_executions`
- `data_export_batches`
- `data_export_downloads`

## Assets & expenses

- `assets`
- `asset_assignments`
- `asset_documents`
- `asset_document_media_chunks`
- `expense_categories`
- `project_expenses`
- `project_expense_allocations`
- `project_expense_documents`
- `vendors`

## Finance records (payroll rules pending Director)

- `employee_salary_components`
- `employee_salary_records`
- `employee_payroll_bank_details`
- `salary_components`
- `salary_slips`
- `salary_adjustment_requests`
- `incentive_rules`
- `incentive_requests`
- `form16_documents`
- `finance_period_locks`
- `employee_project_cost_allocations`
- `project_invoices`
- `project_invoice_payments`
- `project_kpis`

## Performance (KPI rules pending Director)

- `kpi_templates`
- `employee_kpi_records`
- `performance_cycles`
- `performance_reviews`
- `appraisal_records`
- `employee_action_plans`

## Biometric/ADMS (hardware excluded)

- `biometric_devices`
- `biometric_device_employee_mappings`
- `biometric_attendance_punches`
- `biometric_ingestion_batches`
- `biometric_ingestion_records`

## Framework & queue

- `cache`
- `cache_locks`
- `jobs`
- `job_batches`
- `failed_jobs`
- `employee_dashboard_preferences`

## Other tables

- `project_revenue_records`

## Key relations

- `users` 1-1 `employees`; employee belongs to department/designation/office; reporting via `reporting_relationships` + team lead assignments.
- `attendance_sessions` belong to employee + attendance day; `desktop_activity_intervals` belong to desktop device + session; buckets must sum to session gross seconds.
- `daily_tcr_reports`/`tcr_entries` belong to employee; `tcr_monthly_submissions` compile a month and lock on submit.
- `work_tasks` assigner/assignee employees; deadline extensions keep original date + history.
- `employee_documents` belong to employee; `employee_drive_sync_items` track append-only Drive copies (Admin only).
- `audit_logs` hash-chained record of who/when/what for sensitive actions.

