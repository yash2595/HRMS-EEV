<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class EmployeeOfficeAssignmentService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $authorization,
        private readonly OrganizationAudit $audit,
        private readonly OfficeGeofenceService $geofences,
        private readonly LoginLocationPolicy $locationPolicy,
    ) {}

    /** @return array<string, mixed> */
    public function assign(User $actor, int $employeeId, int $officeId, CarbonImmutable $effectiveFrom, ?array $location = null): array
    {
        abort_unless($this->authorization->hasPermission($actor, 'organization.employee-offices.manage'), 403);
        $from = $effectiveFrom->utc()->startOfSecond();
        if ($from->lessThan(CarbonImmutable::now('UTC')->subMinute())) {
            throw ValidationException::withMessages(['effective_from_utc' => 'Office assignments cannot be backdated.']);
        }

        return DB::transaction(function () use ($actor, $employeeId, $officeId, $from, $location): array {
            $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            abort_unless($employee->status === 'active' && $employee->archived_at === null
                && $employee->employment_ended_at === null, 409);
            $office = Office::query()->whereKey($officeId)->where('status', 'active')
                ->whereNull('deleted_at')->lockForUpdate()->firstOrFail();
            abort_unless($office->latitude !== null && $office->longitude !== null
                && $office->geofence_radius_meters !== null, 422);
            if ($location !== null) {
                if ($this->locationPolicy->error($location, CarbonImmutable::now('UTC')) !== null) {
                    throw ValidationException::withMessages(['location' => 'A fresh, accurate browser location is required.']);
                }
                $this->geofences->verifyAgainstOffice($office, $location);
            }

            $assignments = DB::table('employee_office_assignments')->where('employee_id', $employeeId)
                ->whereIn('status', ['active', 'scheduled'])->orderBy('id')->lockForUpdate()->get();
            foreach ($assignments as $assignment) {
                $start = CarbonImmutable::parse($assignment->effective_from_utc, 'UTC');
                $end = $assignment->effective_to_utc === null ? null : CarbonImmutable::parse($assignment->effective_to_utc, 'UTC');
                if ($start->greaterThanOrEqualTo($from)) {
                    throw new ConflictHttpException('An office assignment already starts at or after this time.');
                }
                if ($end === null || $end->greaterThan($from)) {
                    DB::table('employee_office_assignments')->where('id', $assignment->id)->update([
                        'effective_to_utc' => $from, 'updated_at' => CarbonImmutable::now('UTC'),
                    ]);
                }
            }

            $now = CarbonImmutable::now('UTC');
            $id = DB::table('employee_office_assignments')->insertGetId([
                'employee_id' => $employeeId,
                'office_id' => $officeId,
                'assigned_by_user_id' => $actor->getKey(),
                'status' => $from->lessThanOrEqualTo($now) ? 'active' : 'scheduled',
                'effective_from_utc' => $from,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'organization.employee_office.assigned', 'employee_office_assignment', $id,
                null, ['employee_id' => $employeeId, 'office_id' => $officeId, 'effective_from_utc' => $from->toIso8601String()]);

            return (array) DB::table('employee_office_assignments')->where('id', $id)->first();
        }, 3);
    }

    /** @return array<string, mixed> */
    public function cancel(User $actor, int $employeeId, int $assignmentId): array
    {
        abort_unless($this->authorization->hasPermission($actor, 'organization.employee-offices.manage'), 403);

        return DB::transaction(function () use ($actor, $employeeId, $assignmentId): array {
            Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            $assignment = DB::table('employee_office_assignments')->where('id', $assignmentId)
                ->where('employee_id', $employeeId)->lockForUpdate()->first();
            abort_if($assignment === null, 404);
            if ($assignment->status !== 'scheduled'
                || CarbonImmutable::parse($assignment->effective_from_utc, 'UTC')->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
                throw new ConflictHttpException('Only a future office assignment can be cancelled.');
            }
            DB::table('employee_office_assignments')->where('id', $assignmentId)
                ->update(['status' => 'cancelled', 'updated_at' => CarbonImmutable::now('UTC')]);
            $previous = DB::table('employee_office_assignments')->where('employee_id', $employeeId)
                ->whereIn('status', ['active', 'scheduled'])
                ->where('effective_to_utc', $assignment->effective_from_utc)
                ->orderByDesc('effective_from_utc')->lockForUpdate()->first();
            if ($previous !== null) {
                $nextStart = DB::table('employee_office_assignments')->where('employee_id', $employeeId)
                    ->whereIn('status', ['active', 'scheduled'])
                    ->where('effective_from_utc', '>', $assignment->effective_from_utc)
                    ->min('effective_from_utc');
                DB::table('employee_office_assignments')->where('id', $previous->id)
                    ->update(['effective_to_utc' => $nextStart, 'updated_at' => CarbonImmutable::now('UTC')]);
            }
            $this->audit->record($actor, 'organization.employee_office.cancelled', 'employee_office_assignment', $assignmentId,
                ['status' => 'scheduled'], ['status' => 'cancelled']);

            return (array) DB::table('employee_office_assignments')->where('id', $assignmentId)->first();
        }, 3);
    }
}
