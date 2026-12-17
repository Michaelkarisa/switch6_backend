<?php

namespace App\Http\Requests;

use App\Models\StreamEvent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStreamEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'session_id'   => ['required', 'uuid', 'exists:stream_sessions,id'],
            'match_id'     => ['nullable', 'uuid', 'exists:matches,id'],          // taken from the session when left out
            'type'         => ['required', 'string', 'max:100'],
            'payload'      => ['sometimes', 'array'],
            // Seconds since the match started: 0-5400 for 90 minutes, more for stoppage time and extra time (up to 4 hours).
            'match_time'   => ['nullable', 'integer', 'min:0', 'max:14400'],
            'match_period' => ['nullable', 'string', Rule::in(StreamEvent::PERIODS)],
        ];
    }
}
