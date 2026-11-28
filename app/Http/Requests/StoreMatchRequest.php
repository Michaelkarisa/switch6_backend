<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreMatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'home_club_id' => [
                'required',
                'exists:clubs,id',
                'different:away_club_id',
            ],

            'away_club_id' => [
                'required',
                'exists:clubs,id',
                'different:home_club_id',
            ],

            'match_date' => [
                'required',
                'date',
            ],

            'venue' => [
                'nullable',
                'string',
                'max:255',
            ],

            'referee' => [
                'nullable',
                'string',
                'max:255',
            ],

            'referee_id' => [
                'nullable',
                'exists:referees,id',
            ],

            'home_formation' => [
                'nullable',
                'string',
                'max:50',
            ],

            'away_formation' => [
                'nullable',
                'string',
                'max:50',
            ],

            'author_id' => [
                'nullable',
                'exists:users,id',
            ],

            'league_id' => [
                'nullable',
                'exists:leagues,id',
            ],

            // League fixture: created by the league manager, auto-creates each club's own match.
            'is_league_fixture' => ['nullable', 'boolean'],

            // Optional: reference the league's official match at the same date and time.
            'league_match_id' => ['nullable', 'uuid', 'exists:matches,id'],
        ];
    }
}