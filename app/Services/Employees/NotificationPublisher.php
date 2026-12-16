<?php

namespace App\Services\Employees;

use App\Support\RequestMemo;

use App\Models\User;
use App\Support\SmtpConfiguration;
use App\Support\VersionedCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class NotificationPublisher
{
    public function publish(int $recipientId, string $eventKey, string $category, string $referenceType, int $referenceId, string $title, string $body, ?string $occurrenceKey = null, ?string $requiredPermission = null, ?array $context = null): bool
    {
        // Synchronous path: a notification failure must never roll
        // back the business transaction that triggered it (leave
        // approval, TCR submit, clock-out...), so swallow + log here
        // centrally instead of at every caller. Callers that run
        // behind an async boundary (PublishWorkflowNotification job)
        // must use publishOrFail() instead so the job retry/backoff
        // actually engages instead of the notification being lost.
        try {
            return $this->publishOrFail($recipientId, $eventKey, $category, $referenceType, $referenceId, $title, $body, $occurrenceKey, $requiredPermission, $context);
        } catch (\Throwable $exception) {
            Log::warning('notification.publish_failed', [
                'recipient_id' => $recipientId,
                'event_key' => $eventKey,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'exception_class' => $exception::class,
            ]);

            return false;
        }
    }

    /**
     * Same publish, but failures propagate. For queued callers only:
     * the job is the async boundary, so rethrowing triggers its
     * tries/backoff and, after exhaustion, failed_jobs visibility —
     * and cannot roll back any business transaction (that already
     * committed before dispatch). Idempotency keys make a retry
     * after a partial publish safe (insertOrIgnore). A suppressed
     * mail_not_configured email row is a normal outcome, not an
     * exception, and is returned as success exactly as in publish().
     */
    public function publishOrFail(int $recipientId, string $eventKey, string $category, string $referenceType, int $referenceId, string $title, string $body, ?string $occurrenceKey = null, ?string $requiredPermission = null, ?array $context = null): bool
    {
        return $this->publishInternal($recipientId, $eventKey, $category, $referenceType, $referenceId, $title, $body, $occurrenceKey, $requiredPermission, $context);
    }

    private function publishInternal(int $recipientId, string $eventKey, string $category, string $referenceType, int $referenceId, string $title, string $body, ?string $occurrenceKey = null, ?string $requiredPermission = null, ?array $context = null): bool
    {
        $recipient = User::query()->find($recipientId);
        if (! $recipient?->canCompleteAuthentication()) {
            return false;
        }

        $rule = DB::table('notification_rules')->where('event_key', $eventKey)->where('status', 'active')
            ->orderByDesc('version')->first();
        $configuredChannels = $rule === null ? null : json_decode($rule->channels, true);
        $channels = $rule === null ? ['in_app'] : ($rule->enabled && is_array($configuredChannels) ? $configuredChannels : []);
        $employeeId = $recipient->employee()->value('id');
        $preferences = $employeeId === null ? collect() : DB::table('notification_preferences')
            ->where('employee_id', $employeeId)->where('event_key', $eventKey)->get()->keyBy('channel');
        $inAppPreference = $preferences->get('in_app');
        $inAppEnabled = in_array('in_app', $channels, true) && ($inAppPreference === null || $inAppPreference->enabled);

        // Optional caller context (e.g. the employee the alert is ABOUT, as
        // opposed to the recipient) rides in the payload so the inbox and
        // the admin notification log can show trigger + employee + time
        // without a second lookup. Context never overrides core keys.
        $payload = ['title' => $title, 'body' => $body, 'event_key' => $eventKey, 'reference_type' => $referenceType,
            'reference_id' => $referenceId, 'required_permission' => $requiredPermission];
        foreach ($context ?? [] as $key => $value) {
            if (is_string($key) && ! array_key_exists($key, $payload)) {
                $payload[$key] = $value;
            }
        }
        $data = json_encode($payload, JSON_THROW_ON_ERROR);
        $key = hash('sha256', implode('|', [$occurrenceKey ?? $eventKey, $category, $referenceType, $referenceId, $recipientId, 'in_app']));
        $inAppInserted = $inAppEnabled ? DB::table('notifications')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'type' => 'workflow', 'notifiable_type' => $recipient->getMorphClass(),
            'notifiable_id' => $recipientId, 'data' => $data, 'idempotency_key' => $key,
            'category' => $category, 'reference_type' => $referenceType, 'reference_id' => $referenceId,
            'channel' => 'in_app', 'delivery_status' => 'delivered', 'delivered_at_utc' => now('UTC'),
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]) : 0;
        if ($inAppInserted === 1) {
            VersionedCache::bump('notif_ver:'.$recipientId);
        }

        if (! in_array('email', $channels, true)) {
            return $inAppInserted === 1;
        }
        $emailPreference = $preferences->get('email');
        if ($employeeId === null || ($emailPreference !== null && ! $emailPreference->enabled)) {
            return $inAppInserted === 1;
        }
        $nextAttempt = $this->emailDeliveryTime($emailPreference, (int) ($rule->delay_minutes ?? 0));
        // Mail unconfigured must not silently drop the email: persist
        // a suppressed row Admin can see in the notification log /
        // mail-failures list and retry once mail is configured
        // (e.g. Hostinger token added). No next attempt is scheduled,
        // so the dispatcher never picks it up on its own.
        $mailConfigured = $this->mailConfigured();

        $emailRow = [
            'id' => (string) Str::uuid(), 'type' => 'workflow', 'notifiable_type' => $recipient->getMorphClass(),
            'notifiable_id' => $recipientId, 'data' => $data,
            'idempotency_key' => hash('sha256', implode('|', [$occurrenceKey ?? $eventKey, $category, $referenceType, $referenceId, $recipientId, 'email'])),
            'category' => $category, 'reference_type' => $referenceType, 'reference_id' => $referenceId,
            'channel' => 'email',
            'delivery_status' => $mailConfigured ? 'pending' : 'suppressed',
            'next_attempt_at_utc' => $mailConfigured ? $nextAttempt : null,
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ];
        if (RequestMemo::hasColumn('notifications', 'last_error_code')) {
            $emailRow['last_error_code'] = $mailConfigured ? null : 'mail_not_configured';
        }
        $emailInserted = DB::table('notifications')->insertOrIgnore($emailRow);

        return $inAppInserted === 1 || $emailInserted === 1;
    }

    /**
     * Active HR users holding the given permission, ordered deterministically.
     * Same eligibility shape as the leave-review HR fallback: an active,
     * verified account with an active, unarchived employee record that can
     * complete authentication.
     *
     * @return array<int, int> user ids
     */
    public function hrRecipients(string $permission): array
    {
        $users = User::query()->where('account_status', 'active')->whereNotNull('email_verified_at')
            ->where('must_change_password', false)
            ->whereHas('employee', fn ($query) => $query->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at'))
            ->whereHas('roles', fn ($roles) => $roles->where('name', 'HR')->whereHas('permissions',
                fn ($permissions) => $permissions->where('name', $permission)))
            ->orderBy('id')->get();

        $ids = [];
        foreach ($users as $user) {
            if ($user->canCompleteAuthentication()) {
                $ids[] = (int) $user->getKey();
            }
        }

        return $ids;
    }

    /**
     * Active HR/Admin holders of an organisation-wide review permission,
     * ordered deterministically (C11 fallback so a request with no
     * assigned reviewer is never left unnotified; assertReviewer-style
     * organisation scope means these holders can actually decide).
     *
     * @return array<int, int> user ids
     */
    public function organizationReviewers(string $permission): array
    {
        $users = User::query()->where('account_status', 'active')->whereNotNull('email_verified_at')
            ->where('must_change_password', false)
            ->whereHas('employee', fn ($query) => $query->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at'))
            ->whereHas('roles', fn ($roles) => $roles->whereIn('name', ['HR', 'Admin'])->whereHas('permissions',
                fn ($permissions) => $permissions->where('name', $permission)))
            ->orderBy('id')->get();

        $ids = [];
        foreach ($users as $user) {
            if ($user->canCompleteAuthentication()) {
                $ids[] = (int) $user->getKey();
            }
        }

        return $ids;
    }

    public function assignedReviewer(int $employeeId, string $permission): ?int
    {
        if (! RequestMemo::hasTable('reporting_relationships')) {
            return null;
        }
        $at = now('UTC');
        $managerId = DB::table('reporting_relationships as reports')
            ->join('employees as managers', 'managers.id', '=', 'reports.reports_to_employee_id')
            ->where('reports.employee_id', $employeeId)->where('reports.relationship_type', 'primary')
            ->where('reports.status', 'active')->where('reports.effective_from', '<=', $at)
            ->where(fn ($query) => $query->whereNull('reports.effective_to')->orWhere('reports.effective_to', '>', $at))
            ->where('managers.status', 'active')->whereNull('managers.archived_at')
            // C11: duplicate primary rows resolve deterministically —
            // latest effective_from wins, then highest relationship id.
            ->orderByDesc('reports.effective_from')->orderByDesc('reports.id')
            ->value('managers.user_id');
        if ($managerId === null) {
            return null;
        }

        $manager = User::query()->find($managerId);
        if (! $manager?->canCompleteAuthentication()) {
            return null;
        }

        return $manager->roles()->whereHas('permissions', fn ($query) => $query->where('name', $permission))
            ->exists() ? (int) $managerId : null;
    }

    /**
     * Resolve the reviewer for a submission whose leaf reviewer is the team
     * leader (team-scoped permission) and whose fallback is the direct
     * reporting manager (direct-scoped permission), with an optional final
     * organisation-wide permission held by the reporting manager (e.g. a
     * Manager reporting to Admin). Team Leaders do not hold the direct
     * permission and Managers are not the leaf employee's reporting
     * manager, so resolving only the direct permission notified nobody.
     *
     * @return array{user_id: int, permission: string}|null
     */
    public function assignedTeamOrDirectReviewer(int $employeeId, string $teamPermission, string $directPermission, ?string $allPermission = null): ?array
    {
        $teamReviewerId = $this->assignedTeamReviewer($employeeId, $teamPermission);
        if ($teamReviewerId !== null) {
            return ['user_id' => $teamReviewerId, 'permission' => $teamPermission];
        }

        $directReviewerId = $this->assignedReviewer($employeeId, $directPermission);
        if ($directReviewerId !== null) {
            return ['user_id' => $directReviewerId, 'permission' => $directPermission];
        }

        if ($allPermission !== null) {
            $orgReviewerId = $this->assignedReviewer($employeeId, $allPermission);
            if ($orgReviewerId !== null) {
                return ['user_id' => $orgReviewerId, 'permission' => $allPermission];
            }
        }

        return null;
    }

    /**
     * Reviewer for attendance-correction / idle-exception submissions: the
     * team leader holding the team review permission first, then a reporting
     * manager holding the team permission (Team Leader as reporting
     * manager), then a reporting manager holding the department permission
     * (Manager), then an organisation-wide holder as reporting manager.
     *
     * @return array{user_id: int, permission: string}|null
     */
    public function assignedCorrectionReviewer(int $employeeId): ?array
    {
        $teamReviewerId = $this->assignedTeamReviewer($employeeId, 'attendance.corrections.review.team');
        if ($teamReviewerId !== null) {
            return ['user_id' => $teamReviewerId, 'permission' => 'attendance.corrections.review.team'];
        }

        foreach (['attendance.corrections.review.team', 'attendance.corrections.review.department', 'attendance.corrections.review.all'] as $permission) {
            $reviewerId = $this->assignedReviewer($employeeId, $permission);
            if ($reviewerId !== null) {
                return ['user_id' => $reviewerId, 'permission' => $permission];
            }
        }

        return null;
    }

    public function assignedTeamReviewer(int $employeeId, string $permission): ?int
    {
        if (! RequestMemo::hasTable('team_members') || ! RequestMemo::hasTable('teams') || ! RequestMemo::hasTable('team_lead_assignments')) {
            return null;
        }
        $at = CarbonImmutable::now('UTC');
        $reviewerIds = DB::table('team_members as members')
            ->join('teams', 'teams.id', '=', 'members.team_id')
            ->join('team_lead_assignments as leadership', 'leadership.team_id', '=', 'members.team_id')
            ->join('employees as leaders', 'leaders.id', '=', 'leadership.employee_id')
            ->where('members.employee_id', $employeeId)->where('members.status', 'active')
            ->where('members.effective_from', '<=', $at)
            ->where(fn ($query) => $query->whereNull('members.effective_to')->orWhere('members.effective_to', '>', $at))
            ->where('teams.status', 'active')->whereNull('teams.deleted_at')
            ->where('leadership.status', 'active')->where('leadership.effective_from', '<=', $at)
            ->where(fn ($query) => $query->whereNull('leadership.effective_to')->orWhere('leadership.effective_to', '>', $at))
            ->where('leaders.status', 'active')->whereNull('leaders.archived_at')
            ->whereNull('leaders.employment_ended_at')->whereNotNull('leaders.user_id')
            ->orderBy('members.team_id')->orderBy('leadership.id')->pluck('leaders.user_id')->unique();

        foreach ($reviewerIds as $reviewerId) {
            $reviewer = User::query()->find($reviewerId);
            if ($reviewer?->canCompleteAuthentication()
                && $reviewer->roles()->whereHas('permissions', fn ($query) => $query->where('name', $permission))->exists()) {
                return (int) $reviewerId;
            }
        }

        return null;
    }

    /**
     * Hostinger-aware mail readiness: true for hostinger with an API
     * token, complete SMTP, or a failover with a delivering sub-mailer.
     * (Previously SMTP-only, so on the Hostinger mailer no email
     * notification rows were ever created.)
     */
    public function mailConfigured(): bool
    {
        return SmtpConfiguration::mailConfiguredFromConfig();
    }

    /** @deprecated Use mailConfigured(); kept for existing callers. */
    public function smtpConfigured(): bool
    {
        return $this->mailConfigured();
    }

    private function emailDeliveryTime(?object $preference, int $delayMinutes): ?\DateTimeInterface
    {
        $now = CarbonImmutable::now('UTC')->addMinutes(max(0, min($delayMinutes, 10080)));
        if ($preference === null || $preference->quiet_hours_start === null || $preference->quiet_hours_end === null) {
            return $now;
        }
        try {
            $timezone = $preference->timezone ?: config('app.timezone', 'UTC');
            $local = $now->setTimezone($timezone);
            $start = CarbonImmutable::parse($local->format('Y-m-d').' '.$preference->quiet_hours_start, $timezone);
            $end = CarbonImmutable::parse($local->format('Y-m-d').' '.$preference->quiet_hours_end, $timezone);
            if ($start->equalTo($end)) {
                return $now;
            }
            if ($start->greaterThan($end)) {
                if ($local->greaterThanOrEqualTo($start)) {
                    $end = $end->addDay();
                } elseif ($local->lessThan($end)) {
                    return $end->utc();
                } else {
                    return $now;
                }
            } elseif ($local->lessThan($start) || $local->greaterThanOrEqualTo($end)) {
                return $now;
            }

            return $end->utc();
        } catch (\Throwable) {
            return null;
        }
    }
}
