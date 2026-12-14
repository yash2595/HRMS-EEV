<?php

namespace App\Services\Employees;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class HolidayManagementService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly OrganizationAudit $audit,
    ) {}

    public function index(User $actor, string $from, string $to, ?int $officeId, ?string $status = null): array
    {
        $this->authorize($actor);
        $page = DB::table('holidays')->whereBetween('holiday_date', [$from, $to])
            ->when($officeId !== null, fn ($query) => $query->where(fn ($target) => $target->whereNull('office_id')->orWhere('office_id', $officeId)))
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->orderBy('holiday_date')->orderBy('office_id')->orderBy('id')->paginate(100, [
                'id', 'office_id', 'name', 'holiday_date', 'holiday_type', 'status', 'created_by_user_id', 'created_at',
            ]);

        return ['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]];
    }

    public function create(User $actor, array $data): array
    {
        $this->authorize($actor);

        try {
            return DB::transaction(function () use ($actor, $data): array {
                $officeId = $data['office_id'] ?? null;
                if ($officeId !== null && ! DB::table('offices')->where('id', $officeId)
                    ->where('status', 'active')->whereNull('deleted_at')->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages(['office_id' => 'Choose an active office.']);
                }
                $existing = DB::table('holidays')->where('holiday_date', $data['holiday_date'])
                    ->where(fn ($query) => $officeId === null ? $query->whereNull('office_id') : $query->where('office_id', $officeId))
                    ->lockForUpdate()->first();
                if ($existing !== null && $existing->status === 'active') {
                    throw new ConflictHttpException('A holiday already exists for this date and office. Edit or cancel the existing record.');
                }
                if ($existing !== null) {
                    // Cancelled record for this date+scope (the unique index
                    // spans cancelled rows, and a cancelled holiday cannot
                    // be edited or re-cancelled): reactivate it in place
                    // instead of dead-ending the Admin with a 409.
                    DB::table('holidays')->where('id', $existing->id)->update([
                        'name' => trim($data['name']), 'holiday_type' => $data['holiday_type'],
                        'status' => 'active', 'created_by_user_id' => $actor->id,
                        'updated_at' => now('UTC'),
                    ]);
                    $after = $this->holiday((int) $existing->id);
                    $this->audit->record($actor, 'hr.holiday.created', 'holiday', (int) $existing->id, (array) $existing, $after);

                    return $after;
                }
                $id = DB::table('holidays')->insertGetId([
                    'office_id' => $officeId, 'name' => trim($data['name']), 'holiday_date' => $data['holiday_date'],
                    'holiday_type' => $data['holiday_type'], 'status' => 'active',
                    'created_by_user_id' => $actor->id, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
                $after = $this->holiday($id);
                $this->audit->record($actor, 'hr.holiday.created', 'holiday', $id, null, $after);

                return $after;
            }, 3);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw new ConflictHttpException('A holiday already exists for this date and office.');
            }
            throw $exception;
        }
    }

    public function update(User $actor, int $id, array $data): array
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($actor, $id, $data): array {
            $holiday = DB::table('holidays')->where('id', $id)->lockForUpdate()->first();
            abort_if($holiday === null, 404);
            if ($holiday->status !== 'active') {
                throw new ConflictHttpException('Only an active holiday can be edited.');
            }
            $officeId = array_key_exists('office_id', $data) ? $data['office_id'] : $holiday->office_id;
            if ($officeId !== null && ! DB::table('offices')->where('id', $officeId)
                ->where('status', 'active')->whereNull('deleted_at')->exists()) {
                throw ValidationException::withMessages(['office_id' => 'Choose an active office.']);
            }
            $duplicate = DB::table('holidays')->where('id', '<>', $id)->where('holiday_date', $data['holiday_date'] ?? $holiday->holiday_date)
                ->where(fn ($query) => $officeId === null ? $query->whereNull('office_id') : $query->where('office_id', $officeId))
                ->exists();
            if ($duplicate) {
                throw new ConflictHttpException('A holiday already exists for this date and office.');
            }
            $before = $this->holiday($id);
            DB::table('holidays')->where('id', $id)->update([
                'office_id' => $officeId, 'name' => trim($data['name'] ?? $holiday->name),
                'holiday_date' => $data['holiday_date'] ?? $holiday->holiday_date,
                'holiday_type' => $data['holiday_type'] ?? $holiday->holiday_type, 'updated_at' => now('UTC'),
            ]);
            $after = $this->holiday($id);
            $this->audit->record($actor, 'hr.holiday.updated', 'holiday', $id, $before, $after);

            return $after;
        }, 3);
    }

    public function cancel(User $actor, int $id, string $reason): array
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($actor, $id, $reason): array {
            $holiday = DB::table('holidays')->where('id', $id)->lockForUpdate()->first();
            abort_if($holiday === null, 404);
            if ($holiday->status !== 'active') {
                throw new ConflictHttpException('Only an active holiday can be cancelled.');
            }
            DB::table('holidays')->where('id', $id)->update(['status' => 'cancelled', 'updated_at' => now('UTC')]);
            $after = $this->holiday($id);
            $after['reason'] = $reason;
            $this->audit->record($actor, 'hr.holiday.cancelled', 'holiday', $id, [
                'status' => 'active', 'holiday_date' => $holiday->holiday_date,
            ], $after);

            return $after;
        }, 3);
    }

    private function holiday(int $id): array
    {
        return (array) DB::table('holidays')->where('id', $id)->first([
            'id', 'office_id', 'name', 'holiday_date', 'holiday_type', 'status', 'created_by_user_id', 'created_at', 'updated_at',
        ]);
    }

    private function authorize(User $actor): void
    {
        abort_unless($this->scope->hasPermission($actor, 'hr.configuration.manage'), 403);
    }
}
