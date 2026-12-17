<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stream sessions (run by the broadcaster who owns the match) and the events inside them:
 *   - goals and cards from the match's real scorers and cards,
 *   - ad plays, only where the ad could really have played:
 *       self ads    -> only matches created by the ad's own broadcaster
 *       match bids  -> only the match + period the bid won
 *       league bids -> every match of the league the bid won, in the period it won
 *       general     -> any played match, in the ad's own periods
 * Ads are mixed into the stream, so each ad play is simply one event of type 'ad'.
 * Every event records the audience on each platform at that moment (stream_events.viewers); per-platform
 * audience samples are also stored in match_views every 15 minutes.
 */
class StreamSeeder extends Seeder
{
    public function run(): void
    {
        $platforms  = ['youtube', 'facebook'];
        $ads        = DB::table('advertisements')->where('status', 'active')->get();
        $matchWins  = DB::table('match_bids')->where('status', 'won')->get()->groupBy('advertisement_id');
        $leagueWins = DB::table('league_bids')->where('status', 'won')->get()->groupBy('advertisement_id');
        $played     = DB::table('matches')->whereIn('status', ['live', 'completed'])->get(['id', 'author_id', 'league_id', 'status', 'match_date']);

        // general campaigns run in a few random matches
        $generalMatches = [];
        foreach ($ads->where('campaign_type', '!=', 'self') as $ad) {
            if (! in_array($ad->campaign_type, ['bid', 'league'], true)) {
                $generalMatches[$ad->id] = $played->shuffle()->take(random_int(3, 6))->pluck('id')->all();
            }
        }

        foreach ($played as $m) {
            if (! $m->author_id) {
                continue;
            }

            $sessionId = (string) Str::uuid();
            $started   = $m->match_date ? Carbon::parse($m->match_date) : now()->subDay();
            $live      = $m->status === 'live';

            DB::table('stream_sessions')->insert([
                'id' => $sessionId, 'match_id' => $m->id, 'other_match_id' => null,
                'status' => $live ? 'live' : 'ended', 'match_period' => $live ? 'second_half' : 'fulltime',
                'broadcaster_id' => $m->author_id, 'members' => json_encode([$m->author_id]),
                'current_streamer' => $m->author_id, 'platform_targets' => json_encode($platforms),
                'last_activity_at' => $live ? now() : $started->copy()->addMinutes(110),
                'created_at' => $started, 'updated_at' => now(),
            ]);

            // Audience curve per platform, one sample every 15 minutes (a live match is only part-way through).
            $curve = [];
            foreach ($platforms as $platform) {
                $audience = random_int(200, 1500);
                foreach (range(0, $live ? 60 : 90, 15) as $minute) {
                    $audience = max(50, $audience + random_int(-100, 400));
                    $curve[$platform][$minute] = $audience;
                }
            }

            $events = [];
            foreach (DB::table('scorers')->where('match_id', $m->id)->get() as $g) {
                $events[] = ['goal', ['player_id' => $g->player_id, 'club_id' => $g->club_id, 'minute' => $g->minute, 'goal_type' => $g->goal_type], (int) $g->minute];
            }
            foreach (DB::table('player_cards')->where('match_id', $m->id)->get() as $c) {
                $events[] = ['card', ['player_id' => $c->player_id, 'card' => $c->card, 'minute' => $c->minute], (int) $c->minute];
            }
            foreach ($this->adPlays($m, $ads, $matchWins, $leagueWins, $generalMatches) as [$adId, $period]) {
                // In-match image slots repeat every 10 minutes (about four showings per half).
                $showings = in_array($period, ['first_half', 'second_half'], true) ? 4 : 1;
                for ($n = 0; $n < $showings; $n++) {
                    $minute = match ($period) {
                        'halftime'    => 45,
                        'fulltime'    => 90,
                        'first_half'  => 8 + $n * 10,
                        'second_half' => 53 + $n * 10,
                        default       => 0,
                    };
                    if ($live && $minute > 60) {
                        continue;
                    }
                    $events[] = ['ad', ['advertisement_id' => $adId, 'period' => $period], $minute];
                }
            }

            // match_time = seconds since kick-off; occurred_at = the server clock (the 15-minute half-time break shifts the second half).
            $rows = [];
            foreach ($events as [$type, $payload, $minute]) {
                $seconds = $minute * 60 + random_int(0, 59);
                $at      = $started->copy()->addSeconds($seconds + ($minute > 45 ? 15 * 60 : 0));
                $period  = $type === 'ad' ? ($payload['period'] ?? null) : ($minute <= 45 ? 'first_half' : ($minute <= 90 ? 'second_half' : 'extra_time'));

                $snap = [];
                foreach ($platforms as $platform) {
                    $sampleMinute = min(intdiv($minute, 15) * 15, max(array_keys($curve[$platform])));
                    $concurrent   = $curve[$platform][$sampleMinute];
                    $snap[$platform] = [
                        'concurrent'  => $concurrent,
                        'total'       => (int) round($concurrent * (1.2 + $minute / 100)),
                        'sampled_at'  => $at->copy()->subSeconds(20)->toIso8601String(),
                        'age_seconds' => 20,
                    ];
                }

                $rows[] = [
                    'id' => (string) Str::uuid(), 'match_id' => $m->id, 'session_id' => $sessionId,
                    'type' => $type, 'payload' => json_encode($payload), 'viewers' => json_encode(['captured_at' => $at->toIso8601String(), 'platforms' => $snap]),
                    'match_time' => $seconds, 'match_period' => $period, 'occurred_at' => $at,
                ];
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('stream_events')->insert($chunk);
            }

            $views = [];
            foreach ($curve as $platform => $samples) {
                foreach ($samples as $minute => $audience) {
                    $views[] = [
                        'id' => (string) Str::uuid(), 'match_id' => $m->id, 'platform' => $platform, 'metric' => 'concurrent',
                        'view_count' => $audience, 'minute' => $minute, 'created_at' => $started->copy()->addMinutes($minute),
                    ];
                }
            }
            DB::table('match_views')->insert($views);
        }
    }

    /** @return array<int, array{0:string,1:string}> [advertisement_id, period] pairs that could play in this match */
    private function adPlays(object $m, $ads, $matchWins, $leagueWins, array $generalMatches): array
    {
        $out = [];
        foreach ($ads as $ad) {
            $periods = json_decode($ad->periods ?? '[]', true) ?: [];
            switch ($ad->campaign_type) {
                case 'self':
                    if ($m->author_id === $ad->broadcaster_id) {
                        foreach ($periods as $p) { $out[] = [$ad->id, $p]; }
                    }
                    break;
                case 'bid':
                    foreach ($matchWins[$ad->id] ?? [] as $b) {
                        if ($b->match_id === $m->id) { $out[] = [$ad->id, $b->period]; }
                    }
                    break;
                case 'league':
                    foreach ($leagueWins[$ad->id] ?? [] as $b) {
                        if ($b->league_id === $m->league_id) { $out[] = [$ad->id, $b->period]; }
                    }
                    break;
                default:
                    if (in_array($m->id, $generalMatches[$ad->id] ?? [], true)) {
                        foreach ($periods as $p) { $out[] = [$ad->id, $p]; }
                    }
            }
        }

        return $out;
    }
}
