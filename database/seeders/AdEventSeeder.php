<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ad delivery log. Events only exist where the ad could really have played:
 *   self ads    -> only matches created by the ad's own broadcaster
 *   match bids  -> only the match + period the bid won
 *   league bids -> every match of the league the bid won, in the period it won
 *   general     -> any played match, in the ad's own periods
 */
class AdEventSeeder extends Seeder
{
    public function run(): void
    {
        $matches = DB::table('matches')->whereIn('status', ['live', 'completed'])->get(['id', 'author_id', 'league_id']);
        $ads     = DB::table('advertisements')->where('status', 'active')->get();
        if ($matches->isEmpty() || $ads->isEmpty()) {
            return;
        }

        $matchWins  = DB::table('match_bids')->where('status', 'won')->get()->groupBy('advertisement_id');
        $leagueWins = DB::table('league_bids')->where('status', 'won')->get()->groupBy('advertisement_id');
        $rows = [];

        foreach ($ads as $ad) {
            $targets = [];   // [match_id, period]

            switch ($ad->campaign_type) {
                case 'self':
                    foreach ($matches->where('author_id', $ad->broadcaster_id) as $m) {
                        foreach (json_decode($ad->periods ?? '[]', true) ?: [] as $p) {
                            $targets[] = [$m->id, $p];
                        }
                    }
                    break;
                case 'bid':
                    foreach ($matchWins[$ad->id] ?? [] as $b) {
                        if ($matches->contains('id', $b->match_id)) {
                            $targets[] = [$b->match_id, $b->period];
                        }
                    }
                    break;
                case 'league':
                    foreach ($leagueWins[$ad->id] ?? [] as $b) {
                        foreach ($matches->where('league_id', $b->league_id) as $m) {
                            $targets[] = [$m->id, $b->period];
                        }
                    }
                    break;
                default:
                    foreach ($matches->shuffle()->take(random_int(3, 6)) as $m) {
                        foreach (json_decode($ad->periods ?? '[]', true) ?: [] as $p) {
                            $targets[] = [$m->id, $p];
                        }
                    }
            }

            foreach ($targets as [$matchId, $period]) {
                $platform = collect(['youtube', 'facebook', 'rtmp_custom'])->random();
                $views    = random_int(50, 1200);
                $at       = now()->subDays(random_int(0, 20));
                // In-match image slots repeat every 10 minutes (about four showings per half).
                $showings = in_array($period, ['first_half', 'second_half'], true) ? 4 : 1;
                for ($n = 0; $n < $showings; $n++) {
                    foreach (['injected', 'played', 'completed'] as $type) {
                        if ($type === 'completed' && random_int(1, 10) === 1) {
                            continue;   // viewer left before the ad finished
                        }
                        $rows[] = [
                            'id' => (string) Str::uuid(), 'advertisement_id' => $ad->id, 'match_id' => $matchId,
                            'event_type' => $type, 'period' => $period,
                            'play_time' => $type === 'injected' ? null : min((int) $ad->duration, random_int(5, 30)),
                            'view_count' => $type === 'injected' ? null : max(20, $views + random_int(-40, 40)),
                            'platform' => $platform, 'created_at' => $at, 'updated_at' => $at,
                        ];
                    }
                }
            }
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('ad_events')->insert($chunk);
        }
    }
}
