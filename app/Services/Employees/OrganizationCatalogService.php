<?php

namespace App\Services\Employees;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Office;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;

class OrganizationCatalogService
{
    /** @param array<string, mixed> $attributes */
    public function create(string $resource, array $attributes, User $actor): Model
    {
        $modelClass = $this->modelClass($resource);

        return DB::transaction(function () use ($resource, $modelClass, $attributes, $actor): Model {
            Gate::forUser($actor)->authorize('create', $modelClass);
            $changeReason = $this->authorizeGeofenceMutation($resource, $attributes, $actor);
            $this->assertActiveReferences($resource, $attributes);

            $model = new $modelClass($attributes);
            $model->save();

            app(OrganizationAudit::class)->record(
                $actor,
                'organization.'.$resource.'.created',
                $resource,
                (int) $model->getKey(),
                null,
                $this->stateWithReason($model, $changeReason),
            );

            return $model->refresh();
        }, 3);
    }

    /** @param array<string, mixed> $attributes */
    public function update(string $resource, int $id, array $attributes, User $actor): Model
    {
        $modelClass = $this->modelClass($resource);

        return DB::transaction(function () use ($resource, $modelClass, $id, $attributes, $actor): Model {
            $model = $modelClass::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('update', $model);
            $changeReason = $this->authorizeGeofenceMutation($resource, $attributes, $actor);
            $this->assertActiveReferences($resource, array_merge($model->getAttributes(), $attributes));

            if (($attributes['status'] ?? null) === 'inactive' && $model->status === 'active') {
                $this->assertNoActiveDependents($resource, $id);
            }

            $before = $this->state($model);
            $model->fill($attributes);
            $model->save();

            app(OrganizationAudit::class)->record(
                $actor,
                'organization.'.$resource.'.updated',
                $resource,
                $id,
                $before,
                $this->stateWithReason($model, $changeReason),
            );

            return $model->refresh();
        }, 3);
    }

    public function archive(string $resource, int $id, User $actor): Model
    {
        $modelClass = $this->modelClass($resource);

        return DB::transaction(function () use ($resource, $modelClass, $id, $actor): Model {
            $model = $modelClass::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('archive', $model);
            $changeReason = $this->authorizeGeofenceMutation($resource, [], $actor, true);
            $this->assertNoActiveDependents($resource, $id);

            $before = $this->state($model);
            $model->status = 'inactive';
            $model->save();
            $model->delete();

            app(OrganizationAudit::class)->record(
                $actor,
                'organization.'.$resource.'.archived',
                $resource,
                $id,
                $before,
                $this->stateWithReason($model, $changeReason),
            );

            return $model;
        }, 3);
    }

    /** @return class-string<Model> */
    private function modelClass(string $resource): string
    {
        return match ($resource) {
            'departments' => Department::class,
            'designations' => Designation::class,
            'offices' => Office::class,
            'teams' => Team::class,
            default => throw new \InvalidArgumentException('Unknown organization resource.'),
        };
    }

    /** @param array<string, mixed> $attributes */
    private function assertActiveReferences(string $resource, array $attributes): void
    {
        if ($resource === 'designations' || $resource === 'teams') {
            $departmentActive = DB::table('departments')
                ->where('id', $attributes['department_id'] ?? 0)
                ->where('status', 'active')
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();

            if ($departmentActive === null) {
                throw ValidationException::withMessages(['department_id' => 'An active department is required.']);
            }
        }

        if ($resource === 'teams' && ! empty($attributes['office_id'])) {
            $officeActive = DB::table('offices')
                ->where('id', $attributes['office_id'])
                ->where('status', 'active')
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();

            if ($officeActive === null) {
                throw ValidationException::withMessages(['office_id' => 'An active office is required.']);
            }
        }
    }

    private function assertNoActiveDependents(string $resource, int $id): void
    {
        $now = now('UTC');
        $effectiveOfficeSql = app(EmployeeOfficeAssignmentResolver::class)->officeIdSql('employees', 'UTC_TIMESTAMP(6)');

        $hasDependents = match ($resource) {
            'departments' => DB::table('designations')->where('department_id', $id)->where('status', 'active')->whereNull('deleted_at')->exists()
                || DB::table('teams')->where('department_id', $id)->where('status', 'active')->whereNull('deleted_at')->exists()
                || DB::table('employees')->join('designations', 'designations.id', '=', 'employees.designation_id')
                    ->where('designations.department_id', $id)->where('employees.status', 'active')
                    ->whereNull('employees.archived_at')->whereNull('employees.employment_ended_at')->exists(),
            'designations' => DB::table('employees')->where('designation_id', $id)->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at')->exists(),
            'offices' => DB::table('employees')->whereRaw("{$effectiveOfficeSql} = ?", [$id])
                ->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at')->exists()
                || DB::table('employee_office_assignments')
                    ->where('office_id', $id)->whereIn('status', ['active', 'scheduled'])
                    ->where(fn ($query) => $query->whereNull('effective_to_utc')->orWhere('effective_to_utc', '>', now('UTC')))->exists()
                || DB::table('teams')->where('office_id', $id)->where('status', 'active')->whereNull('deleted_at')->exists(),
            'teams' => DB::table('team_members')
                ->where('team_id', $id)
                ->whereIn('status', ['active', 'scheduled'])
                ->where(function ($query) use ($now): void {
                    $query->whereNull('effective_to')->orWhere('effective_to', '>', $now);
                })
                ->exists()
                || DB::table('team_lead_assignments')
                    ->where('team_id', $id)
                    ->whereIn('status', ['active', 'scheduled'])
                    ->where(function ($query) use ($now): void {
                        $query->whereNull('effective_to')->orWhere('effective_to', '>', $now);
                    })
                    ->exists(),
            default => false,
        };

        if ($hasDependents) {
            throw ValidationException::withMessages(['status' => 'This resource has active or scheduled assignments and cannot be deactivated or archived.']);
        }
    }

    /** @return array<string, mixed> */
    private function state(Model $model): array
    {
        return $model->only(array_values(array_filter([
            'id', 'department_id', 'office_id', 'code', 'name', 'address_line_1', 'address_line_2',
            'city', 'state', 'postal_code', 'country_code', 'latitude', 'longitude',
            'geofence_radius_meters', 'status', 'deleted_at',
        ], static fn (string $key): bool => array_key_exists($key, $model->getAttributes()))));
    }

    /** Enforces Admin workspace, recent credential proof and reason for any geofence-affecting change. */
    private function authorizeGeofenceMutation(string $resource, array $attributes, User $actor, bool $archiving = false): ?string
    {
        if ($resource !== 'offices' || (! $archiving && array_intersect(
            ['latitude', 'longitude', 'geofence_radius_meters', 'status'], array_keys($attributes),
        ) === [])) {
            return null;
        }

        abort_unless(app(WorkspaceContext::class)->activeRoleName($actor) === 'Admin'
            && app(EmployeeScopedAuthorization::class)->hasPermission($actor, 'organization.offices.geofence.manage'), 403);

        $request = app('request');
        $rules = [
            'current_password' => ['required', 'string', 'max:1024'],
            'change_reason' => ['required', 'string', 'min:10', 'max:500', 'not_regex:/\A\s*\z/u'],
        ];
        $currentActor = User::query()->whereKey($actor->getKey())->sharedLock()->firstOrFail();
        $requiresMfa = $currentActor->hasEnabledTwoFactorAuthentication();
        if ($requiresMfa) {
            $rules['mfa_code'] = ['required', 'digits:6'];
        }
        $proof = $request->validate($rules);

        if (! Hash::check($proof['current_password'], $currentActor->password)) {
            throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
        }

        $reason = trim($proof['change_reason']);
        if (mb_strlen($reason) < 10) {
            throw ValidationException::withMessages(['change_reason' => 'Provide a meaningful reason of at least 10 characters.']);
        }

        if ($requiresMfa) {
            try {
                $secret = Fortify::currentEncrypter()->decrypt($currentActor->two_factor_secret);
                $valid = app(TwoFactorAuthenticationProvider::class)->verify($secret, $proof['mfa_code']);
            } catch (\Throwable) {
                $valid = false;
            }
            if (! $valid) {
                throw ValidationException::withMessages(['mfa_code' => 'The MFA proof is invalid.']);
            }

            try {
                $replayKey = 'security:office-geofence-reauth:'.$currentActor->getKey().':'
                    .hash('sha256', $proof['mfa_code']);
                if (! Cache::add($replayKey, true, 90)) {
                    throw ValidationException::withMessages(['mfa_code' => 'This MFA proof has already been used.']);
                }
            } catch (ValidationException $exception) {
                throw $exception;
            } catch (\Throwable) {
                abort(503, 'Secure re-authentication is temporarily unavailable.');
            }
        }

        return $reason;
    }

    /** @return array<string, mixed> */
    private function stateWithReason(Model $model, ?string $reason): array
    {
        $state = $this->state($model);
        if ($reason !== null) {
            $state['change_reason'] = $reason;
        }

        return $state;
    }
}
