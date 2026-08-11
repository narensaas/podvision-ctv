<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SyncProgressRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Bounded. A device flushing a thousand queued pings in one request
            // is a bug on that device, and accepting it makes it our outage.
            'progress' => ['required', 'array', 'min:1', 'max:50'],

            'progress.*.content_id' => ['required', 'integer', 'exists:contents,id'],
            'progress.*.position_seconds' => ['required', 'integer', 'min:0'],
            'progress.*.duration_seconds' => ['required', 'integer', 'min:0'],

            // The conflict clock. Required, because without it the server can
            // only fall back to receipt order, which is the thing this whole
            // design exists to avoid.
            'progress.*.client_recorded_at' => ['required', 'date'],

            'terminal' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'progress.*.client_recorded_at.required' =>
                'client_recorded_at is required. Server receipt time is not a valid substitute for playback time.',
        ];
    }
}
