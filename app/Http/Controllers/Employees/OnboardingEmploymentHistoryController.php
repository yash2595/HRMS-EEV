<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Http\Resources\Employees\OnboardingEmployeeEmploymentHistoryResource;
use App\Services\Employees\OnboardingEmploymentHistoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class OnboardingEmploymentHistoryController extends Controller
{
    public function index(Request $request, OnboardingEmploymentHistoryService $service)
    {
        $state = $service->show($request->user());
        Gate::forUser($request->user())->authorize('viewEmploymentHistory', $state['employee']);

        return response()->json(['data' => [
            'employment_category' => $state['employee']->employment_category,
            'declared_employer_count' => $state['employee']->previous_employer_count,
            'record_count' => $state['records']->count(),
            'remaining_slots' => $state['employee']->employment_category === 'experienced'
                ? max(0, (int) $state['employee']->previous_employer_count - $state['records']->count())
                : null,
            'count_matches' => $state['employee']->employment_category === 'experienced'
                ? $state['records']->count() === (int) $state['employee']->previous_employer_count
                : null,
            'records' => OnboardingEmployeeEmploymentHistoryResource::collection($state['records'])->resolve($request),
            'experience' => $state['experience'],
        ]])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, OnboardingEmploymentHistoryService $service)
    {
        $record = $service->create($request->user(), $request->all());

        return (new OnboardingEmployeeEmploymentHistoryResource($record))->response()
            ->setStatusCode(Response::HTTP_CREATED)->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, int $record, OnboardingEmploymentHistoryService $service)
    {
        return (new OnboardingEmployeeEmploymentHistoryResource($service->update($request->user(), $record, $request->all())))
            ->response()->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, int $record, OnboardingEmploymentHistoryService $service): Response
    {
        $service->delete($request->user(), $record);

        return response()->noContent();
    }

    public function reorder(Request $request, OnboardingEmploymentHistoryService $service)
    {
        $records = $service->reorder($request->user(), $request->all());

        return response()->json(['data' => [
            'record_ids' => $records->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
            'records' => OnboardingEmployeeEmploymentHistoryResource::collection($records)->resolve($request),
        ]])->header('Cache-Control', 'no-store');
    }

    public function confirmLatest(Request $request, OnboardingEmploymentHistoryService $service)
    {
        return response()->json(['data' => $service->confirmLatest($request->user(), $request->all())])
            ->header('Cache-Control', 'no-store');
    }
}
