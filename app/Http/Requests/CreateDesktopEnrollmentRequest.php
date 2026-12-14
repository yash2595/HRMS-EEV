<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateDesktopEnrollmentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'client_device_uuid' => ['required', 'uuid'],
            'device_name' => ['required', 'string', 'min:1', 'max:120'],
            'platform' => ['required', 'in:windows,macos,linux'],
            'app_version' => ['nullable', 'string', 'max:32'],
            'replace_existing' => ['sometimes', 'boolean'],
        ];
    }
}
