<?php

namespace App\Services\Employees;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class NoticeManagementService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly OrganizationAudit $audit,
        private readonly NotificationPublisher $notifications,
    ) {}

    public function create(User $actor, array $data): array
    {
        return DB::transaction(function () use ($actor, $data): array {
            $this->assertManager($actor);
            $audience = $data['audience_type'];
            $departmentId = $data['department_id'] ?? null;
            $teamId = $data['team_id'] ?? null;
            $ids = $data['employee_ids'] ?? [];
            if (($audience === 'department') !== ($departmentId !== null)
                || ($audience === 'team') !== ($teamId !== null)
                || ($audience === 'selected_employees') !== ($ids !== [])
                || ($audience !== 'selected_employees' && $ids !== [])
                || count($ids) !== count(array_unique($ids))) {
                throw ValidationException::withMessages(['audience_type' => 'Choose exactly one valid notice audience.']);
            }
            if ($departmentId !== null && ! DB::table('departments')->where('id', $departmentId)->where('status', 'active')->whereNull('deleted_at')->exists()) {
                throw ValidationException::withMessages(['department_id' => 'Choose an active department.']);
            }
            if ($teamId !== null && ! DB::table('teams')->where('id', $teamId)->where('status', 'active')->whereNull('deleted_at')->exists()) {
                throw ValidationException::withMessages(['team_id' => 'Choose an active team.']);
            }
            if ($ids !== [] && $this->scope->employees($actor, 'hr.notices.manage', ['organization'])
                ->whereIn('employees.id', $ids)->count() !== count($ids)) {
                throw ValidationException::withMessages(['employee_ids' => 'Every selected recipient must be an active employee.']);
            }
            $id = DB::table('notices')->insertGetId([
                'created_by_user_id' => $actor->id, 'department_id' => $departmentId,
                'team_id' => $teamId, 'title' => trim($data['title']), 'body' => trim($data['body']),
                'audience_type' => $audience, 'status' => 'draft',
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            foreach ($ids as $employeeId) {
                DB::table('notice_recipients')->insert([
                    'notice_id' => $id, 'employee_id' => $employeeId,
                    'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
            }
            $this->audit->record($actor, 'notice.created', 'notice', $id, null,
                ['audience_type' => $audience, 'recipient_count' => count($ids)]);

            return $this->notice($id);
        }, 3);
    }

    public function publish(User $actor, int $id, array $data): array
    {
        return DB::transaction(function () use ($actor, $id, $data): array {
            $this->assertManager($actor);
            $notice = DB::table('notices')->where('id', $id)->lockForUpdate()->first();
            abort_if($notice === null, 404);
            if ($notice->status !== 'draft') {
                throw new ConflictHttpException('Only a draft notice can be published.');
            }
            $now = CarbonImmutable::now('UTC');
            $publishAt = isset($data['publish_at_utc'])
                ? CarbonImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $data['publish_at_utc'], 'UTC') : $now;
            $expiresAt = isset($data['expires_at_utc'])
                ? CarbonImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $data['expires_at_utc'], 'UTC') : null;
            if ($expiresAt !== null && $expiresAt->lessThanOrEqualTo($publishAt)) {
                throw ValidationException::withMessages(['expires_at_utc' => 'Expiry must be after publication.']);
            }
            DB::table('notices')->where('id', $id)->update([
                'status' => $publishAt->greaterThan($now) ? 'scheduled' : 'published',
                'publish_at_utc' => $publishAt, 'expires_at_utc' => $expiresAt,
                'updated_at' => $now,
            ]);
            if (! $publishAt->greaterThan($now)) {
                $this->notifyPublishedNotice($id);
            }
            $this->audit->record($actor, 'notice.published', 'notice', $id, null,
                ['scheduled' => $publishAt->greaterThan($now), 'publish_at_utc' => $publishAt->toIso8601String()]);

            return $this->notice($id);
        }, 3);
    }

    public function dispatchDueNotices(): int
    {
        $now = CarbonImmutable::now('UTC');
        $noticeIds = DB::table('notices')->where('status', 'scheduled')->where('publish_at_utc', '<=', $now)
            ->orderBy('id')->limit(100)->pluck('id')->map(fn ($id): int => (int) $id);
        $published = 0;

        foreach ($noticeIds as $noticeId) {
            $didPublish = DB::transaction(function () use ($noticeId, $now): bool {
                $notice = DB::table('notices')->where('id', $noticeId)->lockForUpdate()->first();
                if ($notice === null || $notice->status !== 'scheduled'
                    || $notice->publish_at_utc === null || CarbonImmutable::parse($notice->publish_at_utc, 'UTC')->greaterThan($now)) {
                    return false;
                }
                DB::table('notices')->where('id', $noticeId)->update(['status' => 'published', 'updated_at' => $now]);
                $this->notifyPublishedNotice($noticeId);

                return true;
            }, 3);
            $published += $didPublish ? 1 : 0;
        }

        return $published;
    }

    public function withdraw(User $actor, int $id): array
    {
        return DB::transaction(function () use ($actor, $id): array {
            $this->assertManager($actor);
            $notice = DB::table('notices')->where('id', $id)->lockForUpdate()->first();
            abort_if($notice === null, 404);
            if (! in_array($notice->status, ['published', 'scheduled'], true)) {
                throw new ConflictHttpException('Only a published or scheduled notice can be withdrawn.');
            }
            DB::table('notices')->where('id', $id)->update(['status' => 'withdrawn', 'updated_at' => now('UTC')]);
            $this->audit->record($actor, 'notice.withdrawn', 'notice', $id);

            return $this->notice($id);
        }, 3);
    }

    public function visible(User $actor, int $perPage): array
    {
        $employeeId = $this->scope->activeEmployeeId($actor);
        abort_if($employeeId === null, 403);
        $page = $this->visibleQuery($employeeId)->leftJoin('notice_recipients as own_receipt', function ($join) use ($employeeId): void {
            $join->on('own_receipt.notice_id', '=', 'notices.id')->where('own_receipt.employee_id', '=', $employeeId);
        })->orderByDesc('notices.publish_at_utc')->orderByDesc('notices.id')->paginate($perPage, [
            'notices.id', 'notices.title', 'notices.body', 'notices.audience_type',
            'notices.publish_at_utc', 'notices.expires_at_utc', 'own_receipt.read_at_utc',
        ]);

        return ['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]];
    }

    public function manageIndex(User $actor, ?string $status, int $perPage): array
    {
        $this->assertManager($actor);
        $page = DB::table('notices')->when($status !== null, fn ($query) => $query->where('status', $status))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage, [
                'id', 'created_by_user_id', 'department_id', 'team_id', 'title', 'audience_type',
                'status', 'publish_at_utc', 'expires_at_utc', 'created_at',
            ]);

        return ['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]];
    }

    public function markRead(User $actor, int $id): void
    {
        $employeeId = $this->scope->activeEmployeeId($actor);
        abort_if($employeeId === null, 403);
        DB::transaction(function () use ($actor, $id, $employeeId): void {
            abort_unless($this->visibleQuery($employeeId)->where('notices.id', $id)->exists(), 404);
            $inserted = DB::table('notice_recipients')->insertOrIgnore([
                'notice_id' => $id, 'employee_id' => $employeeId,
                'read_at_utc' => now('UTC'), 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $updated = DB::table('notice_recipients')->where('notice_id', $id)->where('employee_id', $employeeId)
                ->whereNull('read_at_utc')->update(['read_at_utc' => now('UTC'), 'updated_at' => now('UTC')]);
            if ($inserted === 1 || $updated === 1) {
                $this->audit->record($actor, 'notice.read', 'notice', $id);
            }
        }, 3);
    }

    public function isVisibleToEmployee(int $employeeId, int $noticeId): bool
    {
        return $this->visibleQuery($employeeId)->where('notices.id', $noticeId)->exists();
    }

    private function notifyPublishedNotice(int $noticeId): void
    {
        $notice = DB::table('notices')->where('id', $noticeId)->first();
        if ($notice === null) {
            return;
        }

        $recipients = DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id')
            ->where('employees.status', 'active')->whereNull('employees.archived_at')
            ->whereNull('employees.employment_ended_at')->where('users.account_status', 'active')->whereNull('users.deleted_at')
            ->select(['employees.id as employee_id', 'users.id as user_id']);

        match ($notice->audience_type) {
            'department' => $recipients->whereExists(fn ($query) => $query->selectRaw('1')->from('designations')
                ->whereColumn('designations.id', 'employees.designation_id')
                ->where('designations.department_id', $notice->department_id)),
            'team' => $recipients->whereExists(fn ($query) => $query->selectRaw('1')->from('team_members')
                ->whereColumn('team_members.employee_id', 'employees.id')->where('team_members.team_id', $notice->team_id)
                ->whereIn('team_members.status', ['active', 'scheduled'])->where('team_members.effective_from', '<=', now('UTC'))
                ->where(fn ($period) => $period->whereNull('team_members.effective_to')->orWhere('team_members.effective_to', '>', now('UTC')))),
            'selected_employees' => $recipients->whereExists(fn ($query) => $query->selectRaw('1')->from('notice_recipients')
                ->whereColumn('notice_recipients.employee_id', 'employees.id')->where('notice_recipients.notice_id', $noticeId)),
            default => $recipients,
        };

        $recipients->chunkById(100, function ($rows) use ($noticeId): void {
            foreach ($rows as $recipient) {
                $this->notifications->publish(
                    (int) $recipient->user_id,
                    'notice.published',
                    'notice',
                    'notice',
                    $noticeId,
                    'Company notice available',
                    'A company notice is available in your employee portal.',
                    'notice:'.$noticeId.':published',
                );
            }
        }, 'employees.id', 'employee_id');
    }

    private function visibleQuery(int $employeeId): Builder
    {
        $now = now('UTC');

        return DB::table('notices')->whereIn('notices.status', ['published', 'scheduled'])
            ->where('notices.publish_at_utc', '<=', $now)
            ->where(fn ($query) => $query->whereNull('notices.expires_at_utc')->orWhere('notices.expires_at_utc', '>', $now))
            ->where(function ($query) use ($employeeId, $now): void {
                $query->where('notices.audience_type', 'all')
                    ->orWhere(function ($scope) use ($employeeId): void {
                        $scope->where('notices.audience_type', 'department')->whereExists(fn ($subquery) => $subquery
                            ->selectRaw('1')->from('employees')->join('designations', 'designations.id', '=', 'employees.designation_id')
                            ->where('employees.id', $employeeId)->whereColumn('designations.department_id', 'notices.department_id'));
                    })->orWhere(function ($scope) use ($employeeId, $now): void {
                        $scope->where('notices.audience_type', 'team')->whereExists(fn ($subquery) => $subquery
                            ->selectRaw('1')->from('team_members')->where('team_members.employee_id', $employeeId)
                            ->whereColumn('team_members.team_id', 'notices.team_id')->whereIn('team_members.status', ['active', 'scheduled'])
                            ->where('team_members.effective_from', '<=', $now)
                            ->where(fn ($period) => $period->whereNull('team_members.effective_to')->orWhere('team_members.effective_to', '>', $now)));
                    })->orWhere(function ($scope) use ($employeeId): void {
                        $scope->where('notices.audience_type', 'selected_employees')->whereExists(fn ($subquery) => $subquery
                            ->selectRaw('1')->from('notice_recipients')->whereColumn('notice_recipients.notice_id', 'notices.id')
                            ->where('notice_recipients.employee_id', $employeeId));
                    });
            });
    }

    private function notice(int $id): array
    {
        return (array) DB::table('notices')->where('id', $id)->first([
            'id', 'title', 'body', 'audience_type', 'department_id', 'team_id', 'status',
            'publish_at_utc', 'expires_at_utc', 'created_at', 'updated_at',
        ]);
    }

    private function assertManager(User $actor): void
    {
        abort_unless($this->scope->hasPermission($actor, 'hr.notices.manage'), 403);
    }
}
