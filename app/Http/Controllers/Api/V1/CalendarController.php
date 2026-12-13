<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Calendar\SmartCalendarService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CalendarController extends Controller
{
    public function index(Request $request, SmartCalendarService $calendar): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'timezone' => ['required', 'timezone'], 'visibility' => ['sometimes', Rule::in(['personal', 'team', 'organization'])],
            'sources' => ['sometimes', 'array', 'max:7'], 'sources.*' => ['required', 'string', Rule::in([
                'meeting', 'custom', 'leave', 'holiday', 'task', 'attendance', 'overtime',
            ]), 'distinct'],
        ]);

        return response()->json($calendar->events($this->actor($request), $data['from'], $data['to'], $data['timezone'],
            $data['visibility'] ?? 'personal', $data['sources'] ?? [
                'meeting', 'custom', 'leave', 'holiday', 'task', 'attendance', 'overtime',
            ]));
    }

    public function storeCustomEvent(Request $request, SmartCalendarService $calendar): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'title' => ['required', 'string', 'max:190'], 'description' => ['nullable', 'string', 'max:10000'],
            'timezone' => ['required', 'timezone'], 'all_day' => ['required', 'boolean'],
            'starts_on' => ['required_if:all_day,true', 'prohibited_unless:all_day,true', 'date_format:Y-m-d'],
            'ends_on' => ['required_if:all_day,true', 'prohibited_unless:all_day,true', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'starts_at' => ['required_unless:all_day,true', 'prohibited_if:all_day,true', 'date'],
            'ends_at' => ['required_unless:all_day,true', 'prohibited_if:all_day,true', 'date', 'after:starts_at'],
            'is_private' => ['sometimes', 'boolean'], 'audiences' => ['required', 'array', 'min:1', 'max:100'],
            'audiences.*' => ['required', 'array:type,id'], 'audiences.*.type' => ['required', Rule::in(['employee', 'team', 'department', 'office'])],
            'audiences.*.id' => ['required', 'integer', 'min:1'], 'status' => ['prohibited'],
            'created_by_user_id' => ['prohibited'], 'event_type' => ['prohibited'],
        ]);
        $data = $validator->validate();

        return response()->json(['data' => $calendar->createCustomEvent($this->actor($request), $data, $data['audiences'])], 201);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
