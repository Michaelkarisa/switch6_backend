<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stream sessions (run by the broadcaster who owns the match), the events inside them built from the
 * match's real goals and cards, and per-platform audience snapshots every 15 minutes.
 */
class StreamSeeder extends Seeder
{
    public function run(): void
    {
        $platforms = ['youtube', 'facebook'];

        foreach (DB::table('matches')->whereIn('status', ['live', 'completed'])->get() as $m) {
            if (! $m->author_id) {
                continue;
            }

            $sessionId = (string) Str::uuid();
            $started   = $m->match_date ? \Illuminate\Support\Carbon::parse($m->match_date) : now()->subDay();
            $live      = $m->status === 'live';

            DB::table('stream_sessions')->insert([
                'id' => $sessionId, 'match_id' => $m->id, 'other_match_id' => null,
                'status' => $live ? 'live' : 'ended', 'match_period' => $live ? 'second_half' : 'fulltime',
                'broadcaster_id' => $m->author_id, 'members' => json_encode([$m->author_id]),
                'current_streamer' => $m->author_id, 'platform_targets' => json_encode($platforms),
                'last_activity_at' => $live ? now() : $started->copy()->addMinutes(110),
                'created_at' => $started, 'updated_at' => now(),
            ]);

            $events = [];
            foreach (DB::table('scorers')->where('match_id', $m->id)->get() as $g) {
                $events[] = ['goal', ['player_id' => $g->player_id, 'club_id' => $g->club_id, 'minute' => $g->minute, 'goal_type' => $g->goal_type], (int) $g->minute];
            }
            foreach (DB::table('player_cards')->where('match_id', $m->id)->get() as $c) {
                $events[] = ['card', ['player_id' => $c->player_id, 'card' => $c->card, 'minute' => $c->minute], (int) $c->minute];
            }
            foreach (DB::table('ad_events')->where('match_id', $m->id)->where('event_type', 'injected')->limit(6)->get() as $a) {
                $events[] = ['ad', ['advertisement_id' => $a->advertisement_id, 'period' => $a->period], match ($a->period) { 'halftime' => 45, 'fulltime' => 90, 'first_half' => random_int(10, 40), 'second_half' => random_int(55, 85), default => 0 }];
            }

            DB::table('stream_events')->insert(array_map(fn ($e) => [
                'id' => (string) Str::uuid(), 'match_id' => $m->id, 'session_id' => $sessionId,
                'type' => $e[0], 'payload' => json_encode($e[1]), 'occurred_at' => $started->copy()->addMinutes($e[2]),
            ], $events));

            // Audience snapshots: one row per platform every 15 minutes. A live match is only part-way through.
            $views = [];
            foreach ($platforms as $platform) {
                $audience = random_int(200, 1500);
                foreach (range(0, $live ? 60 : 90, 15) as $minute) {
                    $audience = max(50, $audience + random_int(-100, 400));
                    $views[] = [
                        'id' => (string) Str::uuid(), 'match_id' => $m->id, 'platform' => $platform,
                        'view_count' => $audience, 'minute' => $minute, 'created_at' => $started->copy()->addMinutes($minute),
                    ];
                }
            }
            DB::table('match_views')->insert($views);
        }
    }
}
