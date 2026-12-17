<?php

namespace App\Services;

use App\Models\MatchModel;
use App\Models\Scorer;
use App\Models\StreamEvent;
use App\Models\StreamSession;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Rewatch + event timeline for a completed match.
 * The media server posts the HLS URL once the match is completed; the club/broadcaster who owns the match
 * (and admins) can then watch it and see every match event (goals, cards, substitutions, stream events).
 */
class MatchReplayService
{
    public function canView(User $user, MatchModel $match): bool
    {
        return $user->isAnyAdmin() || $match->author_id === $user->id;
    }

    /** Called by the media server. Only completed matches take a replay; only https .m3u8 URLs are accepted. */
    public function attach(MatchModel $match, string $url): MatchModel
    {
        if ($match->status !== 'completed') {
            throw ValidationException::withMessages(['match_id' => 'A replay can only be added to a completed match.']);
        }
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));
        if (! str_starts_with($url, 'https://') || ! str_ends_with($path, '.m3u8')) {
            throw ValidationException::withMessages(['replay_url' => 'The replay must be an https HLS (.m3u8) URL.']);
        }
        $match->forceFill(['replay_url' => $url, 'replay_posted_at' => now()])->save();

        return $match;
    }

    public function detail(MatchModel $match): array
    {
        $match->loadMissing(['homeClub:id,name,logo_url', 'awayClub:id,name,logo_url']);

        return [
            'match' => [
                'id'        => $match->id,
                'status'    => $match->status,
                'date'      => optional($match->match_date)->toIso8601String(),
                'venue'     => $match->venue,
                'home'      => ['id' => $match->home_club_id, 'name' => $match->homeClub->name ?? 'Home', 'logo_url' => $match->homeClub->logo_url ?? null, 'score' => (int) $match->home_score],
                'away'      => ['id' => $match->away_club_id, 'name' => $match->awayClub->name ?? 'Away', 'logo_url' => $match->awayClub->logo_url ?? null, 'score' => (int) $match->away_score],
            ],
            'replay_url'       => $match->replay_url,
            'replay_posted_at' => optional($match->replay_posted_at)->toIso8601String(),
            'events'           => $this->timeline($match),
        ];
    }

    /**
     * Goals (with scorer and assist) merged with the stream events, in match order.
     * Each event has two clocks:
     *   match_time  seconds since kick-off, turned into the minute shown ("32'", "45+2'")
     *   recording_seconds  where it sits in the recording, from the server timestamp (occurred_at): what "Watch" jumps to
     */
    private function timeline(MatchModel $match): array
    {
        $sessions = StreamSession::where('match_id', $match->id)->pluck('id');
        $events = StreamEvent::query()->where('match_id', $match->id)->orWhereIn('session_id', $sessions)->get();
        // The recording starts with the stream session, so offsets are measured from there.
        $sessionStart = StreamSession::where('match_id', $match->id)->min('created_at');
        $start = $sessionStart ? \Illuminate\Support\Carbon::parse($sessionStart) : null;
        $at = fn ($e) => $start ? max(0, round($start->diffInMilliseconds($e->occurred_at, false) / 1000, 1)) : null;

        // A scored goal has no server timestamp of its own; borrow the position of the matching "goal" stream event, if there is one.
        $goalPos = [];
        foreach ($events as $e) {
            if (strtolower((string) $e->type) === 'goal' && isset(((array) $e->payload)['player_id'])) {
                $goalPos[((array) $e->payload)['player_id'] . ':' . intdiv((int) $e->match_time, 60)] = $at($e);
            }
        }

        $out = [];
        Scorer::where('match_id', $match->id)->with(['player:id,name', 'assistPlayer:id,name', 'club:id,name'])->get()
            ->each(function (Scorer $g) use (&$out, $goalPos) {
                $rec = $goalPos[$g->player_id . ':' . (int) $g->minute] ?? null;
                $out[] = [
                    'type' => 'goal', 'minute' => $g->minute, 'minute_label' => $g->minute !== null ? $g->minute . "'" : null,
                    'match_time' => $g->minute !== null ? $g->minute * 60 : null, 'period' => null,
                    'recording_seconds' => $rec, 'in_recording' => $rec !== null,
                    'club_id' => $g->club_id, 'club' => $g->club->name ?? null,
                    'player' => $g->player->name ?? null, 'assist' => $g->assistPlayer->name ?? null, 'detail' => $g->goal_type,
                ];
            });

        foreach ($events as $e) {
            $p = (array) ($e->payload ?? []);
            $type = strtolower((string) $e->type);
            if ($type === 'goal') continue;                          // goals already come from the scorers table, with names
            // Older events have no match_time: fall back to the minute in their payload.
            $seconds = $e->match_time ?? (isset($p['minute']) ? (int) $p['minute'] * 60 : null);
            $rec = $at($e);
            $out[] = [
                'type'    => $type ?: 'event',
                'minute'  => $seconds !== null ? intdiv($seconds, 60) : null,
                'minute_label' => StreamEvent::minuteLabel($seconds, $e->match_period),
                'match_time' => $seconds, 'period' => $e->match_period,
                'recording_seconds' => $rec, 'in_recording' => $rec !== null,
                'club'    => $p['club'] ?? $p['team'] ?? null,
                'club_id' => $p['club_id'] ?? null,
                'player'  => $p['player'] ?? $p['player_name'] ?? ($p['player_out'] ?? null),
                'assist'  => null,
                'detail'  => $p['detail'] ?? $p['reason'] ?? (isset($p['player_in']) ? 'On: ' . $p['player_in'] : ($p['card'] ?? null)),
            ];
        }

        // Match order: by match time; events without one go last, in recording order.
        usort($out, fn ($a, $b) => [$a['match_time'] === null, $a['match_time'] ?? 0, $a['recording_seconds'] ?? 0] <=> [$b['match_time'] === null, $b['match_time'] ?? 0, $b['recording_seconds'] ?? 0]);

        return $out;
    }
}
