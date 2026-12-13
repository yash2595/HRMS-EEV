<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Office;
use App\Models\Team;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\OrganizationCatalogService;
use App\Services\Employees\PolicySettings;
use App\Services\Employees\WorkspaceContext;
use App\Support\FastPagination;
use App\Support\VersionedCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrganizationCatalogController extends Controller
{
    public function index(Request $request, string $resource): JsonResponse
    {
        $modelClass = $this->modelClass($resource);
        Gate::authorize('viewAny', $modelClass);
        $actor = $this->actor($request);
        $filters = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'in:active,inactive'],
            'department_id' => ['sometimes', 'integer', 'min:1'],
            'office_id' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $pageNumber = max(1, (int) $request->input('page', 1));
        $canUseCache = ! app()->environment('testing') && empty($filters['q']);
        $versionKey = 'cat_ver:'.$resource;
        $cacheVersion = 0;
        if ($canUseCache) {
            $includeGeofence = $resource === 'offices'
                && app(WorkspaceContext::class)->activeRoleName($actor) === 'Admin'
                && app(EmployeeScopedAuthorization::class)->hasPermission($actor, 'organization.offices.geofence.manage');
            $teamScopeKey = $resource === 'teams' && ! app(EmployeeScopedAuthorization::class)->hasPermission($actor, 'organization.teams.view')
                ? (string) (app(EmployeeScopedAuthorization::class)->activeEmployeeId($actor) ?? 0)
                : 'all';
            $cacheKey = 'cat:'.$resource.':p'.$pageNumber.':pp'.((int) ($filters['per_page'] ?? 20))
                .':s'.($filters['status'] ?? '').':d'.($filters['department_id'] ?? '').':o'.($filters['office_id'] ?? '')
                .':g'.($includeGeofence ? '1' : '0').':t'.$teamScopeKey;
            $hit = VersionedCache::get($versionKey, $cacheKey);
            $cacheVersion = $hit['version'];
            if ($hit['hit'] && is_array($hit['payload'])) {
                return response()->json($hit['payload']);
            }
        }

        $columns = match ($resource) {
            'departments' => ['id', 'code', 'name', 'status', 'created_at', 'updated_at'],
            'designations' => ['id', 'department_id', 'code', 'name', 'status', 'created_at', 'updated_at'],
            'offices' => ['id', 'code', 'name', 'city', 'state', 'country_code', 'status', 'created_at', 'updated_at'],
            'teams' => ['id', 'department_id', 'office_id', 'code', 'name', 'status', 'created_at', 'updated_at'],
        };
        if ($resource === 'offices'
            && app(WorkspaceContext::class)->activeRoleName($actor) === 'Admin'
            && app(EmployeeScopedAuthorization::class)->hasPermission($actor, 'organization.offices.geofence.manage')) {
            array_splice($columns, 6, 0, ['latitude', 'longitude', 'geofence_radius_meters']);
        }
        $query = $modelClass::query()->select($columns)->orderBy('id');

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['department_id']) && in_array($resource, ['designations', 'teams'], true)) {
            $query->where('department_id', $filters['department_id']);
        }
        if (isset($filters['office_id']) && $resource === 'teams') {
            $query->where('office_id', $filters['office_id']);
        }
        if (! empty($filters['q'])) {
            $search = '%'.$filters['q'].'%';
            $query->where(function ($builder) use ($resource, $search): void {
                $builder->where('code', 'like', $search)->orWhere('name', 'like', $search);
                if ($resource === 'offices') {
                    $builder->orWhere('city', 'like', $search)->orWhere('state', 'like', $search);
                }
            });
        }
        if ($resource === 'teams' && ! app(EmployeeScopedAuthorization::class)->hasPermission($actor, 'organization.teams.view')) {
            $employeeId = app(EmployeeScopedAuthorization::class)->activeEmployeeId($actor);
            $query->whereIn('id', DB::table('team_members')
                ->where('employee_id', $employeeId ?? 0)
                ->whereIn('status', ['active', 'scheduled'])
                ->where('effective_from', '<=', now('UTC'))
                ->where(fn ($membership) => $membership->whereNull('effective_to')->orWhere('effective_to', '>', now('UTC')))
                ->select('team_id'));
        }

        $page = FastPagination::paginate($query, (int) ($filters['per_page'] ?? 20), $columns, $pageNumber);
        $payload = [
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ];
        if ($canUseCache && isset($cacheKey)) {
            VersionedCache::put($cacheKey, $cacheVersion, $payload, app()->isProduction() ? 120 : 45);
        }

        return response()->json($payload);
    }

    public function store(Request $request, string $resource, OrganizationCatalogService $catalog): JsonResponse
    {
        $actor = $this->actor($request);
        $modelClass = $this->modelClass($resource);
        Gate::forUser($actor)->authorize('manageAny', $modelClass);
        $data = $this->validatedAttributes($request, $resource, true);
        $record = $catalog->create($resource, $data, $actor);
        VersionedCache::bump('cat_ver:'.$resource);

        return response()->json(['data' => $this->serialize($resource, $record, $actor)], 201);
    }

    public function update(Request $request, string $id, string $resource, OrganizationCatalogService $catalog): JsonResponse
    {
        $id = (int) $id;
        $actor = $this->actor($request);
        $modelClass = $this->modelClass($resource);
        Gate::forUser($actor)->authorize('manageAny', $modelClass);
        $existing = $modelClass::query()->findOrFail($id);
        $data = $this->validatedAttributes($request, $resource, false, $id, $existing);
        $record = $catalog->update($resource, $id, $data, $actor);
        VersionedCache::bump('cat_ver:'.$resource);
        if ($resource === 'designations') {
            VersionedCache::bump('chart_ver');
        }

        return response()->json(['data' => $this->serialize($resource, $record, $actor)]);
    }

    public function archive(Request $request, string $id, string $resource, OrganizationCatalogService $catalog): JsonResponse
    {
        $id = (int) $id;
        $actor = $this->actor($request);
        $modelClass = $this->modelClass($resource);
        Gate::forUser($actor)->authorize('archiveAny', $modelClass);
        $record = $catalog->archive($resource, $id, $actor);
        VersionedCache::bump('cat_ver:'.$resource);
        if ($resource === 'designations') {
            VersionedCache::bump('chart_ver');
        }

        return response()->json([
            'data' => ['id' => $record->getKey(), 'status' => 'inactive', 'archived' => true],
        ]);
    }

    private function validatedAttributes(Request $request, string $resource, bool $creating, ?int $id = null, ?Model $existing = null): array
    {
        $presence = $creating ? 'required' : 'sometimes';
        $unique = fn (string $table, string $column = 'code') => Rule::unique($table, $column)->ignore($id);
        $rules = [
            'code' => [$presence, 'string', 'max:32', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $unique($resource)],
            'name' => [$presence, 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ];

        if ($resource === 'departments') {
            $rules['name'][] = $unique('departments', 'name');
        } elseif ($resource === 'designations') {
            $rules['department_id'] = [$presence, 'integer', 'min:1', Rule::exists('departments', 'id')->where(fn ($query) => $query->where('status', 'active')->whereNull('deleted_at'))];
            $departmentId = $request->input('department_id', $existing?->getAttribute('department_id'));
            $rules['name'][] = Rule::unique('designations', 'name')->where(fn ($query) => $query->where('department_id', $departmentId))->ignore($id);
        } elseif ($resource === 'offices') {
            $rules += [
                'address_line_1' => ['sometimes', 'nullable', 'string', 'max:255'],
                'address_line_2' => ['sometimes', 'nullable', 'string', 'max:255'],
                'city' => ['sometimes', 'nullable', 'string', 'max:120'],
                'state' => ['sometimes', 'nullable', 'string', 'max:120'],
                'postal_code' => ['sometimes', 'nullable', 'string', 'max:20'],
                'country_code' => ['sometimes', 'nullable', 'string', 'size:2', 'alpha:upper'],
                'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
                'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
                'geofence_radius_meters' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.app(PolicySettings::class)->loginGeofenceMaxOfficeRadiusMeters()],
            ];
        } elseif ($resource === 'teams') {
            $rules['department_id'] = [$presence, 'integer', 'min:1', Rule::exists('departments', 'id')->where(fn ($query) => $query->where('status', 'active')->whereNull('deleted_at'))];
            $rules['office_id'] = ['sometimes', 'nullable', 'integer', 'min:1', Rule::exists('offices', 'id')->where(fn ($query) => $query->where('status', 'active')->whereNull('deleted_at'))];
            $departmentId = $request->input('department_id', $existing?->getAttribute('department_id'));
            $rules['name'][] = Rule::unique('teams', 'name')->where(fn ($query) => $query->where('department_id', $departmentId))->ignore($id);
        } else {
            throw new \InvalidArgumentException('Unknown organization resource.');
        }

        $data = $request->validate($rules);

        if ($resource === 'offices') {
            $state = array_merge($existing?->getAttributes() ?? [], $data);
            $coordinates = [$state['latitude'] ?? null, $state['longitude'] ?? null, $state['geofence_radius_meters'] ?? null];
            $provided = count(array_filter($coordinates, static fn ($value): bool => $value !== null));

            if ($provided !== 0 && $provided !== 3) {
                throw ValidationException::withMessages(['geofence' => 'Latitude, longitude and geofence radius must be provided together.']);
            }
        }

        return $data;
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

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }

    /** @return array<string, mixed> */
    private function serialize(string $resource, Model $record, User $actor): array
    {
        $columns = match ($resource) {
            'departments' => ['id', 'code', 'name', 'status', 'created_at', 'updated_at'],
            'designations' => ['id', 'department_id', 'code', 'name', 'status', 'created_at', 'updated_at'],
            'offices' => ['id', 'code', 'name', 'address_line_1', 'address_line_2', 'city', 'state', 'postal_code', 'country_code', 'latitude', 'longitude', 'geofence_radius_meters', 'status', 'created_at', 'updated_at'],
            'teams' => ['id', 'department_id', 'office_id', 'code', 'name', 'status', 'created_at', 'updated_at'],
        };

        $values = $record->only($columns);
        if ($resource === 'offices'
            && (app(WorkspaceContext::class)->activeRoleName($actor) !== 'Admin'
                || ! app(EmployeeScopedAuthorization::class)->hasPermission($actor, 'organization.offices.geofence.manage'))) {
            unset($values['latitude'], $values['longitude'], $values['geofence_radius_meters']);
        }

        return $values;
    }
}
