<?php

namespace App\Http\Requests;

use App\Models\Player;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreLineupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            '*.match_id'   => ['required', 'exists:matches,id'],
            '*.club_id'    => ['required', 'exists:clubs,id'],
            '*.position'   => ['required', 'string'],
            '*.is_starter' => ['required', 'boolean'],
            '*.minute_in'  => ['nullable', 'integer'],
            '*.minute_out' => ['nullable', 'integer'],
            '*.lineup_id'  => ['nullable', 'string'],
            '*.player_id'  => ['required', 'exists:players,id'], // Base validation; unique rule added dynamically below
        ];
        return $rules;
    }

    /**
     * A lineup can only use players the club itself lists: the player's club must be the club the lineup row is for.
     * (Players are added on the club page; there is no other way to create one for a match.)
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $items   = $this->all();
            $players = Player::whereIn('id', array_column($items, 'player_id'))->pluck('club_id', 'id');

            foreach ($items as $i => $item) {
                if (($players[$item['player_id']] ?? null) !== $item['club_id']) {
                    $validator->errors()->add("{$i}.player_id", 'This player is not registered with the club, so they cannot be used in its lineup.');
                }
            }
        });
    }
}
