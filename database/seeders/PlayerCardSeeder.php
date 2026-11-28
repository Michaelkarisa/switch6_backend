<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Cards are shown to players who actually played: drawn from each played match's lineup, in that match's league. */
class PlayerCardSeeder extends Seeder
{
    public function run(): void
    {
        $rows = [];

        foreach (DB::table('matches')->whereIn('status', ['live', 'completed'])->get(['id', 'league_id']) as $m) {
            $lineup = DB::table('lineups')->where('match_id', $m->id)->where('is_starter', true)->pluck('player_id')->all();
            if (! $lineup) {
                continue;
            }
            shuffle($lineup);

            foreach (array_slice($lineup, 0, random_int(0, 4)) as $playerId) {
                $rows[] = [
                    'id' => (string) Str::uuid(), 'player_id' => $playerId, 'match_id' => $m->id, 'league_id' => $m->league_id,
                    'minute' => random_int(10, 90), 'card' => random_int(1, 10) === 1 ? 'Red' : 'Yellow',
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('player_cards')->insert($chunk);
        }
    }
}
