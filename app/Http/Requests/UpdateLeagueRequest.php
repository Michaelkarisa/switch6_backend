<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateLeagueRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return LeagueRules::fields(false) + ['author_id' => ['sometimes', 'uuid', 'exists:users,id']];
    }
}
