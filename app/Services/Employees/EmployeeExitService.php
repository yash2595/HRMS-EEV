<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class EmployeeExitService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly EmployeeStructureLock $structureLock,
        private readonly EmployeeArchiveService $archive,
        private readonly OrganizationAudit $audit,
    ) {}

    public function start(User $actor, array $data): array
    {
        $employeeId = (int) $data['employee_id'];
        abort_unless($this->scope->containsEmployee($actor, 'employee-exits.manage', $employeeId, ['organization']), 403);

        return DB::transaction(function () use ($actor, $data, $employeeId): array {
            $employee = Employee::query()->whereKey($employeeId)->active()->lockForUpdate()->firstOrFail();
            if ($data['notice_given_on'] < $employee->employment_started_at->toDateString()) {
                throw ValidationException::withMessages(['notice_given_on' => 'Notice date cannot precede employment.']);
            }
            if (DB::table('employee_exit_records')->where('employee_id', $employeeId)
                ->whereIn('status', ['draft', 'notice_period', 'pending_clearance'])->exists()) {
                throw new ConflictHttpException('An active exit process already exists for this employee.');
            }
            $id = DB::table('employee_exit_records')->insertGetId([
                'employee_id' => $employeeId, 'initiated_by_user_id' => $actor->id,
                'exit_type' => $data['exit_type'], 'notice_given_on' => $data['notice_given_on'],
                'last_working_day' => $data['last_working_day'], 'reason' => trim($data['reason']),
                'status' => 'notice_period', 'asset_clearance_status' => 'pending',
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'employee.exit.started', 'employee_exit_record', $id, null,
                ['employee_id' => $employeeId, 'exit_type' => $data['exit_type'], 'last_working_day' => $data['last_working_day']]);
            $notifier = app(WorkflowEventNotifier::class);
            $name = $notifier->employeeName($employeeId);
            $body = 'Exit process ('.$data['exit_type'].') for '.$name.' started; last working day '.$data['last_working_day'].'.';
            $notifier->notifyEmployee($employeeId, 'employee.exit_initiated', 'exit', 'employee_exit_record', $id,
                'Exit process initiated', 'Your exit process has been initiated. Last working day: '.$data['last_working_day'].'. Please complete asset return and handover.',
                'exit-initiated-'.$id);
            $notifier->notifyHr('employee-exits.manage', 'employee.exit_initiated', 'exit', 'employee_exit_record', $id,
                'Employee exit initiated', $body, 'exit-initiated-'.$id, (int) $actor->id);
            $notifier->notifyReviewer($employeeId, 'employees.reporting.view', 'employees.reporting.view', 'employee-exits.manage',
                'employee.exit_initiated', 'exit', 'employee_exit_record', $id,
                'Employee exit initiated', $body, 'exit-initiated-'.$id, (int) $actor->id);

            return $this->record($id);
        }, 3);
    }

    public function complete(User $actor, int $id, string $confirmationReason): array
    {
        abort_unless($this->scope->hasPermission($actor, 'employee-exits.manage'), 403);

        return $this->structureLock->run(function () use ($actor, $id, $confirmationReason): array {
            $exit = DB::table('employee_exit_records')->where('id', $id)->lockForUpdate()->first();
            abort_if($exit === null, 404);
            abort_unless($this->scope->containsEmployee($actor, 'employee-exits.manage', (int) $exit->employee_id,
                ['organization']), 403);
            if (! in_array($exit->status, ['notice_period', 'pending_clearance'], true)) {
                throw new ConflictHttpException('This exit process cannot be completed again.');
            }
            $today = CarbonImmutable::now('UTC')->toDateString();
            if ($exit->last_working_day === null || $exit->last_working_day > $today) {
                throw ValidationException::withMessages(['last_working_day' => 'Exit completion is available on or after the last working day.']);
            }
            if (DB::table('asset_assignments')->where('employee_id', $exit->employee_id)->where('status', 'issued')->exists()) {
                throw new ConflictHttpException('Return or clear assigned assets before completing the exit.');
            }
            if (DB::table('project_tasks')->where('assigned_employee_id', $exit->employee_id)
                ->whereIn('status', ['not_started', 'in_progress', 'pending_review', 'on_hold', 'delayed'])->exists()) {
                throw new ConflictHttpException('Reassign or complete the employee’s open project tasks first.');
            }
            $employee = Employee::query()->whereKey($exit->employee_id)->lockForUpdate()->firstOrFail();
            if (DB::table('approval_records')->where('requested_by_user_id', $employee->user_id)->where('decision', 'pending')->exists()) {
                throw new ConflictHttpException('Hand over or resolve the employee’s pending approvals first.');
            }
            $at = $exit->last_working_day < $today
                ? CarbonImmutable::parse($exit->last_working_day, 'UTC')->endOfDay()
                : CarbonImmutable::now('UTC');
            $this->archive->archive((int) $employee->id, $at, $actor);
            User::query()->whereKey($employee->user_id)->firstOrFail()->tokens()->delete();
            DB::table('sessions')->where('user_id', $employee->user_id)->delete();
            DB::table('employee_exit_records')->where('id', $id)->update([
                'status' => 'completed', 'asset_clearance_status' => 'cleared',
                'completed_by_user_id' => $actor->id, 'completed_at_utc' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'employee.exit.completed', 'employee_exit_record', $id,
                ['status' => $exit->status], ['status' => 'completed', 'confirmation_reason' => $confirmationReason]);
            $notifier = app(WorkflowEventNotifier::class);
            $body = 'Exit process for '.$notifier->employeeName((int) $exit->employee_id).' ('.$exit->exit_type.') is completed; the employee record is archived.';
            // The exited employee's account is archived, so the publisher
            // will not deliver to them; HR + reporting chain are notified.
            $notifier->notifyHr('employee-exits.manage', 'employee.exit_completed', 'exit', 'employee_exit_record', $id,
                'Employee exit completed', $body, 'exit-completed-'.$id, (int) $actor->id);
            $notifier->notifyReviewer((int) $exit->employee_id, 'employees.reporting.view', 'employees.reporting.view', 'employee-exits.manage',
                'employee.exit_completed', 'exit', 'employee_exit_record', $id,
                'Employee exit completed', $body, 'exit-completed-'.$id, (int) $actor->id);

            return $this->record($id);
        });
    }

    public function index(User $actor, int $employeeId): array
    {
        abort_unless($this->scope->hasPermission($actor, 'employee-exits.manage'), 403);
        abort_unless(Employee::query()->whereKey($employeeId)->exists(), 404);
        $rows = DB::table('employee_exit_records')->where('employee_id', $employeeId)->orderByDesc('id')->limit(50)
            ->get(['id']);

        return $rows->map(fn (object $row): array => $this->record((int) $row->id))->all();
    }

    private function record(int $id): array
    {
        $row = DB::table('employee_exit_records')->where('id', $id)->first([
            'id', 'employee_id', 'initiated_by_user_id', 'completed_by_user_id', 'exit_type', 'status',
            'notice_given_on', 'last_working_day', 'asset_clearance_status', 'reason', 'completed_at_utc',
        ]);
        abort_if($row === null, 404);
        $employee = DB::table('employees')->where('id', $row->employee_id)->first(['status', 'archived_at']);
        $record = (array) $row;
        $record['exit_status_label'] = ExitStatusLabel::derive(
            $employee?->status, $employee?->archived_at, $row->exit_type, $row->status);

        return $record;
    }
}
