<?php

namespace App\Http\Requests;

use App\Services\ImageStorageService;
use Illuminate\Validation\Rule;

/** Shared league field rules so create and edit can't drift apart. */
class LeagueRules
{
    public const TYPES = ['League', 'Cup', 'Friendly'];

    /** @return array<string, array<int, mixed>> */
    public static function fields(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            // The base name WITHOUT the season, e.g. "Football Kenya Federation Shield Cup".
            'leaguename'      => [$req, 'string', 'max:100'],
            // Season is free text: 2026 or 2026/2027. Full name = leaguename + season.
            'season'          => [$req, 'string', 'regex:/^\d{4}(\/\d{4})?$/', function ($attr, $value, $fail) {
                if (str_contains((string) $value, '/')) {
                    [$a, $b] = array_map('intval', explode('/', $value));
                    if ($b !== $a + 1) {
                        $fail('A two-year season must run into the next year, e.g. 2026/2027.');
                    }
                }
            }],
            // Base short name WITHOUT the season, e.g. "FKF Shield Cup". Short name = short_name + season.
            'short_name'      => ['nullable', 'string', 'max:30'],
            'type'            => [$req, 'string', Rule::in(self::TYPES)],
            'region'          => [$req, 'string', 'max:100'],
            'country'         => ['nullable', 'string', 'max:100'],
            'tier'            => ['nullable', 'integer', 'min:1', 'max:10'],
            'teams_count'     => ['nullable', 'integer', 'min:2', 'max:100'],
            'start_date'      => ['nullable', 'date'],
            'end_date'        => ['nullable', 'date', 'after_or_equal:start_date'],
            'description'     => ['nullable', 'string', 'max:1000'],
            'logo'            => ImageStorageService::RULE,
            'animated_logo'   => ImageStorageService::RULE,
            'remove_logo'          => ['sometimes', 'boolean'],
            'remove_animated_logo' => ['sometimes', 'boolean'],
        ];
    }
}
