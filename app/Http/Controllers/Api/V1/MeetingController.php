<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Calendar\MeetingManagementService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class MeetingController extends Controller
{
    public function index(Request $request, MeetingManagementService $meetings): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'timezone' => ['required', 'timezone'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $data['from'], $data['timezone']);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $data['to'], $data['timezone'])->addDay();
        abort_if($start->diffInDays($end, absolute: true) > 93, 422, 'Meeting searches cannot exceed 93 days.');

        return response()->json($meetings->index($this->actor($request), $start->utc()->toDateTimeString(),
            $end->utc()->toDateTimeString(), (int) ($data['per_page'] ?? 30)));
    }

    public function store(Request $request, MeetingManagementService $meetings): JsonResponse
    {
        $data = $this->meetingData($request);

        return response()->json(['data' => $meetings->create($this->actor($request), $data)], 201);
    }

    public function show(Request $request, string $meeting, MeetingManagementService $meetings): JsonResponse
    {
        return response()->json(['data' => $meetings->detail($this->actor($request), (int) $meeting)]);
    }

    public function update(Request $request, string $meeting, MeetingManagementService $meetings): JsonResponse
    {
        return response()->json(['data' => $meetings->update($this->actor($request), (int) $meeting, $this->meetingData($request))]);
    }

    public function cancel(Request $request, string $meeting, MeetingManagementService $meetings): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        return response()->json(['data' => $meetings->cancel($this->actor($request), (int) $meeting, $data['reason'])]);
    }

    /** @return array<string, mixed> */
    private function meetingData(Request $request): array
    {
        $validator = Validator::make($request->all(), [
            'subject' => ['required', 'string', 'max:190'], 'description' => ['nullable', 'string', 'max:10000'],
            'agenda' => ['nullable', 'string', 'max:10000'], 'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'], 'timezone' => ['required', 'timezone'],
            'meeting_type' => ['sometimes', Rule::in(['one_to_one', 'team', 'project', 'appraisal', 'other'])],
            'team_id' => ['nullable', 'integer', 'min:1'], 'is_private' => ['sometimes', 'boolean'],
            'location' => ['nullable', 'string', 'max:255'],
            'participants' => ['required', 'array', 'min:1', 'max:100'],
            'participants.*' => ['required', 'array:employee_id,external_name,external_email,role'],
            'participants.*.employee_id' => ['nullable', 'integer', 'min:1'],
            'participants.*.external_name' => ['nullable', 'string', 'max:190'],
            'participants.*.external_email' => ['nullable', 'email', 'max:254'],
            'participants.*.role' => ['sometimes', Rule::in(['required', 'optional', 'presenter'])],
            'organizer_user_id' => ['prohibited'], 'status' => ['prohibited'], 'calendar_event_id' => ['prohibited'],
            'reminder_minutes' => ['prohibited'],
        ]);
        $validator->after(function ($validator): void {
            foreach ((array) ($validator->getData()['participants'] ?? []) as $index => $participant) {
                if (! is_array($participant)) {
                    continue;
                }
                $internal = isset($participant['employee_id']);
                $external = isset($participant['external_name']);
                if ($internal === $external) {
                    $validator->errors()->add("participants.$index", 'Choose one internal employee or one external name.');
                }
                if ($external && isset($participant['external_email']) && ! $participant['external_email']) {
                    $validator->errors()->add("participants.$index.external_email", 'Provide a valid email or omit it.');
                }
            }
        });

        return $validator->validate();
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
