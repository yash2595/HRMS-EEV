<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ConsumeDesktopEnrollmentRequest extends FormRequest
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
            'pairing_code' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/D'],
            'client_device_uuid' => ['required', 'uuid'],
        ];
    }
}
