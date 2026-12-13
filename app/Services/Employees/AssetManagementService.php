<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AssetManagementService
{
    public function __construct(private readonly EmployeeScopedAuthorization $scope, private readonly OrganizationAudit $audit) {}

    public function index(User $actor, ?int $employeeId, int $pageSize = 30): array
    {
        if ($employeeId === null) {
            $employeeId = $this->scope->activeEmployeeId($actor);
            abort_if($employeeId === null, 403);
        }
        if ($employeeId === $this->scope->activeEmployeeId($actor)) {
            abort_unless($this->scope->containsEmployee($actor, 'assets.view.own', $employeeId, ['self']), 403);
            $query = DB::table('asset_assignments as assignments')->join('assets', 'assets.id', '=', 'assignments.asset_id')
                ->where('assignments.employee_id', $employeeId);
        } else {
            abort_unless($this->scope->containsEmployee($actor, 'assets.view.all', $employeeId, ['organization']), 404);
            $query = DB::table('asset_assignments as assignments')->join('assets', 'assets.id', '=', 'assignments.asset_id')
                ->where('assignments.employee_id', $employeeId);
        }
        $page = $query->orderByDesc('assignments.issued_on')->orderByDesc('assignments.id')->paginate($pageSize,
            ['assignments.id', 'assignments.employee_id', 'assets.id as asset_id', 'assets.asset_tag', 'assets.asset_type', 'assets.name',
                'assignments.issued_on', 'assignments.condition_at_issue', 'assignments.returned_on',
                'assignments.condition_at_return', 'assignments.status']);

        return ['data' => $page->items(), 'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]];
    }

    public function register(User $actor, array $data): array
    {
        $this->requirePermission($actor, 'assets.manage');

        return DB::transaction(function () use ($actor, $data): array {
            if (isset($data['office_id'])) {
                abort_unless(DB::table('offices')->where('id', $data['office_id'])->where('status', 'active')->whereNull('deleted_at')->exists(), 422);
            }
            $id = DB::table('assets')->insertGetId([
                'office_id' => $data['office_id'] ?? null, 'created_by_user_id' => $actor->id,
                'asset_tag' => strtoupper(trim($data['asset_tag'])), 'asset_type' => trim($data['asset_type']),
                'name' => trim($data['name']), 'manufacturer' => $data['manufacturer'] ?? null,
                'model' => $data['model'] ?? null, 'serial_number' => $data['serial_number'] ?? null,
                'purchased_on' => $data['purchased_on'] ?? null, 'status' => 'in_stock', 'notes' => $data['notes'] ?? null,
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'asset.registered', 'asset', $id, null, ['status' => 'in_stock']);

            return $this->asset($id);
        }, 3);
    }

    public function issue(User $actor, int $assetId, array $data): array
    {
        $this->requirePermission($actor, 'assets.manage');
        abort_unless($this->scope->containsEmployee($actor, 'assets.manage', (int) $data['employee_id'], ['organization']), 403);

        return DB::transaction(function () use ($actor, $assetId, $data): array {
            $asset = DB::table('assets')->where('id', $assetId)->lockForUpdate()->first();
            abort_if($asset === null, 404);
            $employee = Employee::query()->whereKey($data['employee_id'])->active()->whereNull('archived_at')
                ->whereNull('employment_ended_at')->whereHas('user', fn ($query) => $query->where('account_status', 'active'))
                ->lockForUpdate()->first();
            abort_if($employee === null, 404);
            if ($asset->status !== 'in_stock') {
                throw new ConflictHttpException('Only an in-stock asset can be issued.');
            }
            if ($asset->purchased_on !== null && $data['issued_on'] < $asset->purchased_on) {
                throw ValidationException::withMessages(['issued_on' => 'An asset cannot be issued before its purchase date.']);
            }
            $assignmentId = DB::table('asset_assignments')->insertGetId([
                'asset_id' => $assetId, 'employee_id' => $employee->id, 'issued_by_user_id' => $actor->id,
                'issued_on' => $data['issued_on'], 'condition_at_issue' => $data['condition_at_issue'] ?? null,
                'status' => 'issued', 'notes' => $data['notes'] ?? null, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            DB::table('assets')->where('id', $assetId)->update(['status' => 'assigned', 'updated_at' => now('UTC')]);
            $this->audit->record($actor, 'asset.issued', 'asset_assignment', $assignmentId, null,
                ['asset_id' => $assetId, 'employee_id' => (int) $employee->id]);

            return $this->assignment($assignmentId);
        }, 3);
    }

    public function transfer(User $actor, int $assignmentId, array $data): array
    {
        $this->requirePermission($actor, 'assets.manage');

        return DB::transaction(function () use ($actor, $assignmentId, $data): array {
            $current = DB::table('asset_assignments')->where('id', $assignmentId)->lockForUpdate()->first();
            abort_if($current === null, 404);
            if ($current->status !== 'issued') {
                throw new ConflictHttpException('Only an active asset assignment can be transferred.');
            }
            $asset = DB::table('assets')->where('id', $current->asset_id)->lockForUpdate()->firstOrFail();
            $nextEmployee = Employee::query()->whereKey($data['employee_id'])->active()->whereNull('archived_at')
                ->whereNull('employment_ended_at')->whereHas('user', fn ($query) => $query->where('account_status', 'active'))
                ->lockForUpdate()->first();
            abort_if($nextEmployee === null || (int) $nextEmployee->id === (int) $current->employee_id, 422);
            $date = $data['transferred_on'];
            if ($date < $current->issued_on || $date > CarbonImmutable::now('UTC')->toDateString()) {
                throw ValidationException::withMessages(['transferred_on' => 'Choose a transfer date within the assignment period.']);
            }
            DB::table('asset_assignments')->where('id', $assignmentId)->update([
                'returned_on' => $date, 'condition_at_return' => $data['condition_at_return'] ?? null,
                'status' => 'returned', 'updated_at' => now('UTC'),
            ]);
            $newId = DB::table('asset_assignments')->insertGetId([
                'asset_id' => $current->asset_id, 'employee_id' => $nextEmployee->id, 'issued_by_user_id' => $actor->id,
                'issued_on' => $date, 'condition_at_issue' => $data['condition_at_issue'] ?? null,
                'status' => 'issued', 'notes' => $data['notes'] ?? null, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            DB::table('assets')->where('id', $current->asset_id)->update(['status' => 'assigned', 'updated_at' => now('UTC')]);
            $this->audit->record($actor, 'asset.transferred', 'asset_assignment', $newId,
                ['previous_assignment_id' => $assignmentId, 'employee_id' => (int) $current->employee_id],
                ['employee_id' => (int) $nextEmployee->id, 'issued_on' => $date]);

            return $this->assignment($newId);
        }, 3);
    }

    public function return(User $actor, int $assignmentId, array $data): array
    {
        $this->requirePermission($actor, 'assets.manage');

        return DB::transaction(function () use ($actor, $assignmentId, $data): array {
            $assignment = DB::table('asset_assignments')->where('id', $assignmentId)->lockForUpdate()->first();
            abort_if($assignment === null, 404);
            if ($assignment->status !== 'issued') {
                throw new ConflictHttpException('This asset assignment is already closed.');
            }
            if ($data['returned_on'] < $assignment->issued_on) {
                throw ValidationException::withMessages(['returned_on' => 'Return date cannot be before issue date.']);
            }
            $exitId = $data['employee_exit_record_id'] ?? null;
            if ($exitId !== null && ! DB::table('employee_exit_records')->where('id', $exitId)
                ->where('employee_id', $assignment->employee_id)->whereIn('status', ['draft', 'notice_period', 'pending_clearance'])->exists()) {
                throw ValidationException::withMessages(['employee_exit_record_id' => 'Choose an active exit record for this employee.']);
            }
            DB::table('asset_assignments')->where('id', $assignmentId)->update([
                'returned_on' => $data['returned_on'], 'condition_at_return' => $data['condition_at_return'] ?? null,
                'status' => $data['status'], 'employee_exit_record_id' => $exitId, 'updated_at' => now('UTC'),
            ]);
            DB::table('assets')->where('id', $assignment->asset_id)->update([
                'status' => $data['status'] === 'lost' ? 'lost' : 'in_stock', 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'asset.returned', 'asset_assignment', $assignmentId,
                ['status' => 'issued'], ['status' => $data['status'], 'employee_exit_record_id' => $exitId]);

            return $this->assignment($assignmentId);
        }, 3);
    }

    public function activeAssignments(int $employeeId): int
    {
        return DB::table('asset_assignments')->where('employee_id', $employeeId)->where('status', 'issued')->count();
    }

    private function requirePermission(User $actor, string $permission): void
    {
        abort_unless($this->scope->hasPermission($actor, $permission), 403);
    }

    private function asset(int $id): array
    {
        return (array) DB::table('assets')->where('id', $id)->first([
            'id', 'office_id', 'asset_tag', 'asset_type', 'name', 'manufacturer', 'model', 'serial_number', 'purchased_on', 'status',
        ]);
    }

    private function assignment(int $id): array
    {
        return (array) DB::table('asset_assignments')->where('id', $id)->first([
            'id', 'asset_id', 'employee_id', 'employee_exit_record_id', 'issued_on', 'condition_at_issue', 'returned_on',
            'condition_at_return', 'status', 'notes',
        ]);
    }
}
