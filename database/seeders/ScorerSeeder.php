<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Goals. A match's score is never typed in, it is the number of scorers per side, so every
 * live/completed match gets exactly home_score + away_score scorer rows (scorers come from that
 * match's lineup; an occasional own goal is scored by the opposing team's player).
 */
class ScorerSeeder extends Seeder
{
    public function run(): void
    {
        $rows = [];

        $matches = DB::table('matches')->whereIn('status', ['live', 'completed'])->get();

        foreach ($matches as $m) {
            foreach (['home' => $m->home_club_id, 'away' => $m->away_club_id] as $side => $clubId) {
                $goals = (int) $m->{$side . '_score'};
                $opponent = $side === 'home' ? $m->away_club_id : $m->home_club_id;

                $squad    = DB::table('lineups')->where('match_id', $m->id)->where('club_id', $clubId)->pluck('player_id')->all();
                $starters = DB::table('lineups')->where('match_id', $m->id)->where('club_id', $clubId)->where('is_starter', true)->pluck('player_id')->all();
                $theirs   = DB::table('lineups')->where('match_id', $m->id)->where('club_id', $opponent)->where('is_starter', true)->pluck('player_id')->all();

                $minutes = [];
                for ($i = 0; $i < $goals; $i++) {
                    $minutes[] = random_int(2, 90);
                }
                sort($minutes);

                foreach ($minutes as $minute) {
                    $own  = $theirs && random_int(1, 12) === 1;
                    $pool = $own ? $theirs : ($starters ?: $squad);
                    if (! $pool) {
                        continue;
                    }
                    $scorer = $pool[array_rand($pool)];
                    $assist = null;
                    if (! $own && count($squad) > 1 && random_int(1, 10) <= 7) {
                        $mates  = array_values(array_diff($squad, [$scorer]));
                        $assist = $mates[array_rand($mates)];
                    }

                    $rows[] = [
                        'id' => (string) Str::uuid(), 'match_id' => $m->id, 'player_id' => $scorer,
                        'club_id' => $clubId,                  // the team the goal counts for
                        'minute' => $minute,
                        'goal_type' => $own ? 'own_goal' : collect(['regular', 'regular', 'regular', 'penalty', 'free_kick'])->random(),
                        'assist_player_id' => $assist,
                        'created_at' => now(), 'updated_at' => now(),
                    ];
                }
            }
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('scorers')->insert($chunk);
        }
    }
}
