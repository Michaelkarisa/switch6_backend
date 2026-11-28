<?php

namespace App\Http\Requests;

use App\Services\ImageStorageService;
use Illuminate\Foundation\Http\FormRequest;

/** Every column of the players table that a user can fill in. */
class StorePlayerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public static function fieldRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name'          => [$req, 'string', 'max:100'],
            'nick_name'     => ['nullable', 'string', 'max:20'],
            'club_id'       => [$req, 'uuid', 'exists:clubs,id'],
            'position'      => [$req, 'string', 'max:50'],
            'age'           => ['nullable', 'integer', 'min:5', 'max:60'],
            'nationality'   => ['nullable', 'string', 'max:100'],
            'jersey_number' => ['nullable', 'integer', 'min:0', 'max:99'],
            'market_value'  => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'role'          => ['nullable', 'string', 'max:255'],     // e.g. captain, vice-captain
            'profile_image' => ImageStorageService::RULE,         // uploaded photo (no URL field)
            'attributes'    => ['nullable', 'array'],                 // free-form: foot, height, weight...
        ];
    }

    public function rules(): array
    {
        return self::fieldRules(true);
    }
}
