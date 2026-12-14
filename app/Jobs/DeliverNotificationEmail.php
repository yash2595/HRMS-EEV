<?php

namespace App\Jobs;

use App\Mail\WorkflowNotificationMail;
use App\Models\User;
use App\Services\Employees\NoticeManagementService;
use App\Services\Employees\NotificationPublisher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

class DeliverNotificationEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly string $notificationId) {}

    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(NotificationPublisher $publisher): void
    {
        $notification = DB::transaction(function () use ($publisher) {
            $row = DB::table('notifications')->where('id', $this->notificationId)->where('channel', 'email')
                ->lockForUpdate()->first();
            if ($row === null || ! in_array($row->delivery_status, ['pending', 'failed'], true)
                || ($row->next_attempt_at_utc !== null && $row->next_attempt_at_utc > now('UTC')->format('Y-m-d H:i:s.u'))) {
                return null;
            }
            if ($row->attempt_count >= 3) {
                DB::table('notifications')->where('id', $row->id)->update([
                    'delivery_status' => 'failed', 'next_attempt_at_utc' => null,
                    'last_error_code' => 'retry_exhausted', 'updated_at' => now('UTC'),
                ]);

                return null;
            }
            $user = User::query()->find($row->notifiable_id);
            $data = json_decode($row->data, true, flags: JSON_THROW_ON_ERROR);
            $ruleEnabled = DB::table('notification_rules')->where('event_key', $data['event_key'] ?? '')
                ->where('status', 'active')->where('enabled', true)->whereJsonContains('channels', 'email')->exists();
            if (! $user?->canCompleteAuthentication() || ! $publisher->mailConfigured() || ! $ruleEnabled
                || ! $this->stillRelevant($row, $data, $publisher)) {
                DB::table('notifications')->where('id', $row->id)->update([
                    'delivery_status' => 'suppressed', 'last_error_code' => 'recipient_or_mail_unavailable', 'updated_at' => now('UTC'),
                ]);

                return null;
            }
            DB::table('notifications')->where('id', $row->id)->update([
                'delivery_status' => 'pending',
                'attempt_count' => $row->attempt_count + 1,
                'next_attempt_at_utc' => now('UTC')->addMinutes(5), 'updated_at' => now('UTC'),
            ]);

            return [$row, $user->email];
        }, 3);
        if ($notification === null) {
            return;
        }

        [$row, $address] = $notification;
        $data = json_decode($row->data, true, flags: JSON_THROW_ON_ERROR);
        try {
            Mail::to($address)->send(new WorkflowNotificationMail(
                (string) ($data['title'] ?? 'Workforce notification'), (string) ($data['body'] ?? '')
            ));
            DB::table('notifications')->where('id', $row->id)->where('delivery_status', 'pending')->update([
                'delivery_status' => 'delivered', 'delivered_at_utc' => now('UTC'),
                'next_attempt_at_utc' => null, 'last_error_code' => null, 'updated_at' => now('UTC'),
            ]);
        } catch (Throwable $exception) {
            $attemptNumber = (int) $row->attempt_count + 1;
            $retryDelaySeconds = match ($attemptNumber) {
                1 => 60,
                2 => 300,
                default => null,
            };
            DB::table('notifications')->where('id', $row->id)->where('delivery_status', 'pending')->update([
                'delivery_status' => 'failed',
                'last_error_code' => 'transport_failure',
                'next_attempt_at_utc' => $retryDelaySeconds === null ? null : now('UTC')->addSeconds($retryDelaySeconds),
                'updated_at' => now('UTC'),
            ]);
            throw $exception;
        }
    }

    private function stillRelevant(object $row, array $data, NotificationPublisher $publisher): bool
    {
        $eventKey = $data['event_key'] ?? '';
        if ($eventKey === 'notice.published') {
            $employeeId = $row->reference_type === 'notice'
                ? DB::table('employees')->where('user_id', $row->notifiable_id)->value('id') : null;

            return $employeeId !== null && app(NoticeManagementService::class)
                ->isVisibleToEmployee((int) $employeeId, (int) $row->reference_id);
        }
        if (in_array($eventKey, ['work_summary.reminder', 'attendance_exception.reminder'], true)) {
            $ownerDomain = $eventKey === 'work_summary.reminder'
                ? ['table' => 'attendance_work_summaries', 'status' => 'pending']
                : ['table' => 'attendance_exceptions', 'status' => 'open'];
            $owner = DB::table($ownerDomain['table'].' as records')
                ->join('employees as employees', 'employees.id', '=', 'records.employee_id')
                ->where('records.id', $row->reference_id)->where('records.status', $ownerDomain['status'])
                ->value('employees.user_id');

            return $owner !== null && (int) $owner === (int) $row->notifiable_id;
        }
        // official_duty.requested is intentionally not relevance-checked: it
        // is published to several reviewers (reporting manager + team
        // leaders), not a single resolved reviewer.
        if (! in_array($eventKey, ['approval.reminder', 'wfh.requested', 'overtime.submitted', 'correction.requested', 'idle_exception.requested'], true)) {
            return true;
        }
        $domain = match ($row->reference_type) {
            'employee_wfh' => ['table' => 'employee_wfh_requests', 'status' => 'pending'],
            'overtime_request' => ['table' => 'overtime_requests', 'status' => 'submitted'],
            'attendance_correction_request' => ['table' => 'attendance_correction_requests', 'status' => 'pending'],
            'idle_exception' => ['table' => 'idle_exceptions', 'status' => 'pending'],
            'official_duty' => ['table' => 'official_duty_requests', 'status' => 'pending'],
            'daily_tcr_report' => ['table' => 'daily_tcr_reports', 'status' => 'submitted'],
            'leave_application', 'leave_cancellation' => ['table' => 'leave_applications', 'status' => $row->reference_type === 'leave_cancellation' ? 'approved' : 'pending'],
            default => null,
        };
        if ($domain === null) {
            return false;
        }
        $request = DB::table($domain['table'])->where('id', $row->reference_id)
            ->where('status', $domain['status'])->first(['employee_id']);
        if ($request === null) {
            return false;
        }
        $employeeId = (int) $request->employee_id;
        // Same reviewer resolution as the submission notifications: overtime
        // and TCR resolve team-leader first, then direct, then org-wide.
        $reviewerId = match ($row->reference_type) {
            'overtime_request' => $publisher->assignedTeamOrDirectReviewer($employeeId,
                'overtime.requests.review.team', 'overtime.requests.review.direct', 'overtime.requests.review.all')['user_id'] ?? null,
            'daily_tcr_report' => $publisher->assignedTeamOrDirectReviewer($employeeId,
                'tcr.review.team', 'tcr.review.direct', 'tcr.review.all')['user_id'] ?? null,
            'attendance_correction_request', 'idle_exception' => $publisher->assignedCorrectionReviewer($employeeId)['user_id'] ?? null,
            'employee_wfh' => $publisher->assignedReviewer($employeeId, 'wfh.requests.decide')
                ?? $publisher->assignedReviewer($employeeId, 'wfh.requests.decide.all'),
            'official_duty' => $publisher->assignedReviewer($employeeId, 'official-duty.requests.decide')
                ?? $publisher->assignedTeamReviewer($employeeId, 'official-duty.requests.decide')
                ?? $publisher->assignedReviewer($employeeId, 'official-duty.requests.decide.all'),
            default => $publisher->assignedReviewer($employeeId, 'leave.applications.review.direct'),
        };

        return $reviewerId === (int) $row->notifiable_id;
    }
}
