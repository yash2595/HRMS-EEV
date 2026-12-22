<?php

namespace App\Services\WorkTasks;

use App\Models\DeadlineExtensionRequest;
use App\Services\Employees\NotificationPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Deadline extension for every subject type (work task, project task,
 * project) — Yash spec 2026-12-14. No email: everything in-system.
 *
 * Routing:
 *  - Normal case: the decider is the assignee's TL/Manager (resolved
 *    by the caller), even when a colleague/cross-team employee
 *    assigned the work; the request goes straight to that decider.
 *  - Director case (decider sits above the requester's TL in the
 *    reporting chain, or holds the Admin role): request routes
 *    employee -> TL -> decider. The TL forwards with a recommendation
 *    (support true/false + note); only then can the decider approve
 *    or reject. The employee sees the status at each step.
 *
 * History: each request row keeps original_due_date (captured at
 * request time), proposed date, reason, TL recommendation and the
 * decision. Approving updates only the subject's current due date.
 */
class DeadlineExtensionService
{
    public function __construct(
        private readonly ReportingHierarchy $hierarchy,
        private readonly NotificationPublisher $notifications,
    ) {}

    /**
     * @param  array{reason: string, progress_percent: int, proposed_due_date: string}  $data
     */
    public function request(
        string $subjectType,
        int $subjectId,
        string $subjectTitle,
        int $requesterEmployeeId,
        int $deciderEmployeeId,
        string $currentDueDate,
        array $data,
    ): DeadlineExtensionRequest {
        if ($requesterEmployeeId === $deciderEmployeeId) {
            // Self-assigned work: nobody may request an extension from
            // themselves and then approve it (self-approval hole). The
            // owner edits the due date directly instead — same rule the
            // project-extension path already applied.
            throw new HttpException(422, 'You assigned this work to yourself; edit its due date directly instead of requesting an extension.');
        }
        if ($data['proposed_due_date'] <= $currentDueDate) {
            throw new HttpException(422, 'Proposed due date must be after the current due date.');
        }

        $pendingExists = DeadlineExtensionRequest::query()
            ->where('subject_type', $subjectType)->where('subject_id', $subjectId)
            ->whereIn('status', [
                DeadlineExtensionRequest::STATUS_PENDING_TL_FORWARD,
                DeadlineExtensionRequest::STATUS_PENDING_DECISION,
            ])->exists();
        if ($pendingExists) {
            throw new HttpException(422, 'An extension request is already pending for this item.');
        }

        $tlEmployeeId = $this->forwardingTlFor($requesterEmployeeId, $deciderEmployeeId);

        $extension = DeadlineExtensionRequest::query()->create([
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'requested_by_employee_id' => $requesterEmployeeId,
            'decider_employee_id' => $deciderEmployeeId,
            'forwarding_tl_employee_id' => $tlEmployeeId,
            'status' => $tlEmployeeId !== null
                ? DeadlineExtensionRequest::STATUS_PENDING_TL_FORWARD
                : DeadlineExtensionRequest::STATUS_PENDING_DECISION,
            'original_due_date' => $currentDueDate,
            'proposed_due_date' => $data['proposed_due_date'],
            'progress_percent' => $data['progress_percent'],
            'reason' => $data['reason'],
        ]);

        if ($tlEmployeeId !== null) {
            $this->notifyEmployee($tlEmployeeId, 'work_task.extension.tl_forward', $extension,
                'Extension request needs your recommendation',
                'An extension for "'.$subjectTitle.'" was requested. Please forward it with your recommendation.');
        } else {
            $this->notifyEmployee($deciderEmployeeId, 'work_task.extension.requested', $extension,
                'Deadline extension requested',
                'An extension for "'.$subjectTitle.'" to '.$data['proposed_due_date'].' was requested.');
        }

        return $extension;
    }

    /**
     * The TL who must forward first, or null for the direct route.
     * Director case = decider above the requester's TL in the chain,
     * or decider holds Admin. If there is no TL distinct from both
     * parties, the route is direct (nobody to forward through).
     */
    public function forwardingTlFor(int $requesterEmployeeId, int $deciderEmployeeId): ?int
    {
        if ($requesterEmployeeId === $deciderEmployeeId) {
            return null;
        }
        $directorCase = $this->hierarchy->employeeIsAdmin($deciderEmployeeId)
            || $this->hierarchy->isAboveTeamLead($deciderEmployeeId, $requesterEmployeeId);
        if (! $directorCase) {
            return null;
        }
        $tlEmployeeId = $this->hierarchy->teamLeadEmployeeId($requesterEmployeeId);
        if ($tlEmployeeId === null
            || $tlEmployeeId === $requesterEmployeeId
            || $tlEmployeeId === $deciderEmployeeId) {
            return null;
        }

        return $tlEmployeeId;
    }

    public function forward(DeadlineExtensionRequest $extension, int $actorEmployeeId, bool $support, ?string $note): DeadlineExtensionRequest
    {
        if ($extension->status !== DeadlineExtensionRequest::STATUS_PENDING_TL_FORWARD) {
            throw new HttpException(422, 'This extension request is not waiting for a TL forward.');
        }
        if ((int) $extension->forwarding_tl_employee_id !== $actorEmployeeId) {
            throw new HttpException(403, 'Only the assigned Team Lead can forward this extension request.');
        }

        $extension->forceFill([
            'status' => DeadlineExtensionRequest::STATUS_PENDING_DECISION,
            'tl_support' => $support,
            'tl_note' => $note,
            'tl_forwarded_at_utc' => CarbonImmutable::now('UTC'),
        ])->save();

        $title = $this->subjectTitle($extension);
        $this->notifyEmployee((int) $extension->decider_employee_id, 'work_task.extension.requested', $extension,
            'Deadline extension requested',
            'An extension for "'.$title.'" to '.$extension->proposed_due_date->toDateString()
                .' was forwarded by the Team Lead ('.($support ? 'supports' : 'does not support').').');
        $this->notifyEmployee((int) $extension->requested_by_employee_id, 'work_task.extension.forwarded', $extension,
            'Extension request forwarded',
            'Your Team Lead forwarded your extension request for "'.$title.'" ('
                .($support ? 'supports' : 'does not support').'). It is now with the decider.');

        return $extension->fresh();
    }

    /**
     * Approve or reject. $applyApprovedDate performs the subject's
     * due-date update inside the same transaction.
     */
    public function decide(
        DeadlineExtensionRequest $extension,
        int $actorEmployeeId,
        bool $approve,
        ?string $reason,
        callable $applyApprovedDate,
    ): DeadlineExtensionRequest {
        if ($extension->status === DeadlineExtensionRequest::STATUS_PENDING_TL_FORWARD) {
            throw new HttpException(422, 'The Team Lead must forward this extension request before it can be decided.');
        }
        if ($extension->status !== DeadlineExtensionRequest::STATUS_PENDING_DECISION) {
            throw new HttpException(422, 'This extension request has already been decided.');
        }
        if ((int) $extension->decider_employee_id !== $actorEmployeeId) {
            throw new HttpException(403, 'Only the assigned Team Lead/Manager (or Director, for Director-assigned work) can decide this extension request.');
        }
        if ((int) $extension->requested_by_employee_id === $actorEmployeeId) {
            // Defence in depth for rows created before the request-side
            // self-assignment guard: a requester never decides their own
            // extension (mirrors overtime/leave self-approval guards).
            throw new HttpException(403, 'You cannot decide your own extension request.');
        }

        DB::transaction(function () use ($extension, $actorEmployeeId, $approve, $reason, $applyApprovedDate): void {
            if ($approve) {
                $applyApprovedDate($extension->proposed_due_date->toDateString());
            }
            $extension->forceFill([
                'status' => $approve
                    ? DeadlineExtensionRequest::STATUS_APPROVED
                    : DeadlineExtensionRequest::STATUS_REJECTED,
                'decision_reason' => $reason,
                'decided_by_employee_id' => $actorEmployeeId,
                'decided_at_utc' => CarbonImmutable::now('UTC'),
            ])->save();
        });

        $title = $this->subjectTitle($extension);
        $this->notifyEmployee((int) $extension->requested_by_employee_id,
            $approve ? 'work_task.extension.approved' : 'work_task.extension.rejected', $extension,
            $approve ? 'Deadline extension approved' : 'Deadline extension rejected',
            $approve
                ? 'Your extension for "'.$title.'" was approved. New due date: '.$extension->proposed_due_date->toDateString().'.'
                : 'Your extension for "'.$title.'" was rejected.'.($reason !== null && $reason !== '' ? ' Reason: '.$reason : ''));
        if ($extension->forwarding_tl_employee_id !== null) {
            $this->notifyEmployee((int) $extension->forwarding_tl_employee_id,
                $approve ? 'work_task.extension.approved' : 'work_task.extension.rejected', $extension,
                $approve ? 'Deadline extension approved' : 'Deadline extension rejected',
                'The extension for "'.$title.'" you forwarded was '.($approve ? 'approved.' : 'rejected.'));
        }

        return $extension->fresh();
    }

    public function subjectTitle(DeadlineExtensionRequest $extension): string
    {
        $table = match ($extension->subject_type) {
            DeadlineExtensionRequest::SUBJECT_WORK_TASK => 'work_tasks',
            DeadlineExtensionRequest::SUBJECT_PROJECT_TASK => 'project_tasks',
            DeadlineExtensionRequest::SUBJECT_PROJECT => 'projects',
            default => null,
        };
        if ($table === null) {
            return 'task';
        }
        $column = $extension->subject_type === DeadlineExtensionRequest::SUBJECT_PROJECT ? 'name' : 'title';
        $title = DB::table($table)->where('id', $extension->subject_id)->value($column);

        return is_string($title) && $title !== '' ? $title : 'task';
    }

    /**
     * Batch form of subjectTitle(): at most one query per subject type.
     *
     * @param  list<DeadlineExtensionRequest>  $extensions
     * @return array<int, string> extension id => subject title
     */
    public function subjectTitles(array $extensions): array
    {
        $tables = [
            DeadlineExtensionRequest::SUBJECT_WORK_TASK => ['work_tasks', 'title'],
            DeadlineExtensionRequest::SUBJECT_PROJECT_TASK => ['project_tasks', 'title'],
            DeadlineExtensionRequest::SUBJECT_PROJECT => ['projects', 'name'],
        ];
        $idsByType = [];
        foreach ($extensions as $extension) {
            if (isset($tables[$extension->subject_type])) {
                $idsByType[$extension->subject_type][] = (int) $extension->subject_id;
            }
        }
        $titlesByType = [];
        foreach ($idsByType as $type => $subjectIds) {
            [$table, $column] = $tables[$type];
            $titlesByType[$type] = DB::table($table)
                ->whereIn('id', array_values(array_unique($subjectIds)))
                ->pluck($column, 'id')->all();
        }

        $result = [];
        foreach ($extensions as $extension) {
            $title = $titlesByType[$extension->subject_type][(int) $extension->subject_id] ?? null;
            $result[(int) $extension->getKey()] = is_string($title) && $title !== '' ? $title : 'task';
        }

        return $result;
    }

    private function notifyEmployee(int $employeeId, string $eventKey, DeadlineExtensionRequest $extension, string $title, string $body): void
    {
        $userId = $this->hierarchy->userIdForEmployee($employeeId);
        if ($userId === null) {
            return;
        }
        $this->notifications->publish($userId, $eventKey, 'work_tasks',
            'deadline_extension_request', (int) $extension->getKey(), $title, $body,
            $eventKey.':'.$extension->getKey().':'.$extension->status);
    }
}
