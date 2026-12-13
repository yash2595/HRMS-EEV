<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\EmployeeOfficeAssignmentService;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\InitialOrganizationSetupService;
use App\Services\Employees\LoginLocationPolicy;
use App\Services\Employees\OfficeGeofenceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmployeeOfficeAssignmentController extends Controller
{
    public function index(Request $request, string $employee, EmployeeScopedAuthorization $authorization): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($authorization->hasPermission($actor, 'organization.employee-offices.manage'), 403);
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = DB::table('employee_office_assignments')->where('employee_id', (int) $employee)
            ->orderByDesc('effective_from_utc')->paginate((int) ($data['per_page'] ?? 20));

        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function store(Request $request, string $employee, EmployeeOfficeAssignmentService $assignments): JsonResponse
    {
        $actor = $this->actor($request);
        $initialSetup = app(InitialOrganizationSetupService::class)->isPending($request, $actor);
        abort_unless(! $initialSetup || (string) $employee === (string) $actor->employee?->getKey(), 404);
        $data = $request->validate([
            'office_id' => ['required', 'integer', 'min:1'],
            'effective_from_utc' => [$initialSetup ? 'prohibited' : 'required', 'date_format:Y-m-d\TH:i:sP'],
            'status' => ['prohibited'],
            'assigned_by_user_id' => ['prohibited'],
            'employee_id' => ['prohibited'],
            'location' => [$initialSetup ? 'required' : 'prohibited', 'array:latitude,longitude,accuracy_meters,captured_at'],
            'location.latitude' => [$initialSetup ? 'required' : 'prohibited', 'numeric', 'between:-90,90'],
            'location.longitude' => [$initialSetup ? 'required' : 'prohibited', 'numeric', 'between:-180,180'],
            'location.accuracy_meters' => [$initialSetup ? 'required' : 'prohibited', 'numeric', 'gt:0'],
            'location.captured_at' => [$initialSetup ? 'required' : 'prohibited', 'string'],
        ]);
        $location = $initialSetup ? $data['location'] : null;
        if ($initialSetup) {
            $error = app(LoginLocationPolicy::class)->error($location, CarbonImmutable::now('UTC'));
            if ($error !== null) {
                throw ValidationException::withMessages([
                    'location' => 'A fresh, accurate browser location is required to complete setup.',
                ]);
            }
            app(OfficeGeofenceService::class)->assertNotReplayed($actor->employee, $location);
        }
        $effectiveFrom = $initialSetup
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::parse($data['effective_from_utc'])->utc();
        $result = $assignments->assign($actor, (int) $employee, (int) $data['office_id'], $effectiveFrom, $location);
        if ($initialSetup) {
            app(InitialOrganizationSetupService::class)->clear($request);
        }

        return response()->json(['data' => $result, 'setup_complete' => $initialSetup], 201);
    }

    public function cancel(Request $request, string $employee, string $assignment, EmployeeOfficeAssignmentService $assignments): JsonResponse
    {
        return response()->json(['data' => $assignments->cancel($this->actor($request), (int) $employee, (int) $assignment)]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
