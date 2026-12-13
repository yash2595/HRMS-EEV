<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Http\Resources\Employees\OnboardingEducationRecordResource;
use App\Services\Employees\OnboardingEducationService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class OnboardingEducationController extends Controller
{
    public function index(Request $request)
    {
        $employee = $request->user()->employee()->firstOrFail();
        Gate::authorize('viewEducationRecords', $employee);

        return OnboardingEducationRecordResource::collection(
            $employee->educationRecords()->orderByDesc('passing_year')->orderByDesc('id')->paginate(15)
        )->response()->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, OnboardingEducationService $service)
    {
        return $this->save($request, $service);
    }

    public function update(Request $request, int $record, OnboardingEducationService $service)
    {
        return $this->save($request, $service, $record);
    }

    public function validateRecord(Request $request, int $record, OnboardingEducationService $service)
    {
        return response()->json(['data' => $service->validateForSubmission($request->user(), $record)])->header('Cache-Control', 'no-store');
    }

    private function save(Request $request, OnboardingEducationService $service, ?int $record = null)
    {
        try {
            $result = $service->save($request->user(), $request->all(), $record);
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new ConflictHttpException('This education record already exists.');
            }
            throw $e;
        }

        return (new OnboardingEducationRecordResource($result))->response()
            ->setStatusCode($record === null ? 201 : 200)->header('Cache-Control', 'no-store');
    }
}
