<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DesktopHeartbeatRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'idle_threshold_seconds' => ['prohibited'],
            'idleThresholdSeconds' => ['prohibited'],
            'activity_state' => ['required', 'in:system_active,system_idle,unknown'],
            'client_time_utc' => ['required', 'string', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z\z/D'],
            'system_access_session_id' => ['nullable', 'integer', 'min:1'],
            // Companion build (e.g. 0.1.17). Optional for older installers;
            // persisted on the device so support can tell which build is
            // actually heartbeating instead of guessing from the display.
            'app_version' => ['sometimes', 'nullable', 'string', 'max:32'],
            'location_sharing_enabled' => ['sometimes', 'boolean'],
            'location_sample' => ['sometimes', 'array:latitude,longitude,accuracy_meters,captured_at_utc'],
            'location_sample.latitude' => ['required_with:location_sample', 'numeric', 'between:-90,90'],
            'location_sample.longitude' => ['required_with:location_sample', 'numeric', 'between:-180,180'],
            'location_sample.accuracy_meters' => ['required_with:location_sample', 'numeric', 'gt:0', 'lte:100000'],
            'location_sample.captured_at_utc' => ['required_with:location_sample', 'string', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z\z/D'],
        ];
    }
}
