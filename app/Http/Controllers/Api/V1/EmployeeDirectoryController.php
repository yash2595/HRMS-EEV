<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Support\FastPagination;
use App\Support\VersionedCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EmployeeDirectoryController extends Controller
{
    public function index(Request $request, EmployeeScopedAuthorization $scope): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $scope->hasPermission($actor, 'employees.directory.view'), 403);
        $data = $request->validate([
            'search' => ['sometimes', 'string', 'min:2', 'max:80'],
            'department_id' => ['sometimes', 'integer', 'min:1'],
            'designation_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', Rule::in(['active', 'inactive', 'suspended', 'archived'])],
            'reporting_manager_eligible' => ['sometimes', 'boolean'],
            'onboarding_status' => ['sometimes', Rule::in(['draft', 'in_progress', 'submitted', 'correction_required', 'approved', 'rejected', 'completed'])],
            'document_type' => ['required_with:document_verification_status', Rule::in(config('employee-documents.types'))],
            'document_verification_status' => ['sometimes', Rule::in(['pending', 'verified', 'rejected', 'missing'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $canUseCache = ! app()->environment('testing') && ! isset($data['search']);
        $pageNum = max(1, (int) $request->input('page', 1));
        $cacheVersion = 0;
        if ($canUseCache) {
            $cacheKey = 'dir:'.sha1(json_encode([$data, $pageNum]));
            $hit = VersionedCache::get('dir_ver', $cacheKey);
            $cacheVersion = $hit['version'];
            if ($hit['hit'] && is_array($hit['payload'])) {
                return response()->json($hit['payload'])->header('Cache-Control', 'private, no-store');
            }
        }
        $query = DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id')
            ->join('designations', 'designations.id', '=', 'employees.designation_id')
            ->join('departments', 'departments.id', '=', 'designations.department_id');
        // Latest exit record per employee, for the PRD exit-status label.
        $hasExitTable = \App\Support\RequestMemo::hasTable('employee_exit_records');
        if ($hasExitTable) {
            $query->leftJoin('employee_exit_records as latest_exit', function ($join): void {
                $join->on('latest_exit.employee_id', '=', 'employees.id')
                    ->whereRaw('latest_exit.id = (SELECT MAX(exit_history.id) FROM employee_exit_records as exit_history WHERE exit_history.employee_id = employees.id)');
            });
        }
        if (isset($data['search'])) {
            $term = str_replace(['%', '_', '\\'], ['\\%', '\\_', '\\\\'], trim($data['search']));
            $query->where(fn ($q) => $q->where('users.name', 'like', '%'.$term.'%')
                ->orWhere('employees.employee_number', 'like', '%'.$term.'%'));
        }
        foreach (['department_id' => 'departments.id', 'designation_id' => 'designations.id', 'status' => 'employees.status'] as $field => $column) {
            if (isset($data[$field])) {
                $query->where($column, $data[$field]);
            }
        }
        if (filter_var($data['reporting_manager_eligible'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->where('employees.status', 'active')
                ->whereNull('employees.archived_at')
                ->whereNull('employees.employment_ended_at')
                ->where('users.account_status', 'active')
                ->whereNull('users.deleted_at');
        }
        if (isset($data['onboarding_status'])) {
            $query->whereExists(fn ($q) => $q->selectRaw('1')->from('employee_onboarding_records')
                ->whereColumn('employee_onboarding_records.employee_id', 'employees.id')
                ->where('employee_onboarding_records.submission_version', '=', function ($latest): void {
                    $latest->selectRaw('MAX(history.submission_version)')->from('employee_onboarding_records as history')
                        ->whereColumn('history.employee_id', 'employees.id');
                })
                ->where('employee_onboarding_records.status', $data['onboarding_status']));
        }
        if (isset($data['document_type'])) {
            $documentType = $data['document_type'];
            $verification = $data['document_verification_status'] ?? null;
            if ($verification === 'missing') {
                $query->whereNotExists(fn ($subquery) => $subquery->selectRaw('1')->from('employee_documents')
                    ->whereColumn('employee_documents.employee_id', 'employees.id')
                    ->where('employee_documents.document_type', $documentType));
            } else {
                $query->whereExists(function ($subquery) use ($documentType, $verification): void {
                    $subquery->selectRaw('1')->from('employee_documents as documents')
                        ->whereColumn('documents.employee_id', 'employees.id')
                        ->where('documents.document_type', $documentType)
                        ->where('documents.id', '=', function ($latest) use ($documentType): void {
                            $latest->selectRaw('MAX(current_documents.id)')->from('employee_documents as current_documents')
                                ->whereColumn('current_documents.employee_id', 'employees.id')
                                ->where('current_documents.document_type', $documentType);
                        });
                    if ($verification !== null) {
                        $subquery->where('documents.verification_status', $verification);
                    }
                });
            }
        }
        $page = FastPagination::paginate($query->orderBy('users.name')->orderBy('employees.id'), (int) ($data['per_page'] ?? 30), [
            'employees.id', 'employees.employee_number', 'users.name', 'designations.id as designation_id',
            'designations.name as designation_name', 'departments.id as department_id', 'departments.name as department_name',
            'employees.office_id', 'employees.employment_started_at', 'employees.employment_ended_at', 'employees.status',
            'employees.archived_at',
            ...($hasExitTable ? ['latest_exit.exit_type as exit_type', 'latest_exit.status as exit_status'] : []),
        ], $pageNum);

        $items = array_map(static function (object $row): array {
            $item = (array) $row;
            $item['exit_status_label'] = \App\Services\Employees\ExitStatusLabel::derive(
                $row->status ?? null, $row->archived_at ?? null, $row->exit_type ?? null, $row->exit_status ?? null);
            $item['employment_status_label'] = $item['exit_status_label'];

            return $item;
        }, $page->items());
        $payload = ['data' => $items, 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]];
        if ($canUseCache && isset($cacheKey)) {
            VersionedCache::put($cacheKey, $cacheVersion, $payload, app()->isProduction() ? 45 : 20);
        }

        return response()->json($payload)->header('Cache-Control', 'private, no-store');
    }
}
