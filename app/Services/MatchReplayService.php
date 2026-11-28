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

    /** Goals (with scorer + assist) merged with the stream events, in match order. */
    private function timeline(MatchModel $match): array
    {
        $out = [];

        Scorer::where('match_id', $match->id)->with(['player:id,name', 'assistPlayer:id,name', 'club:id,name'])->get()
            ->each(function (Scorer $g) use (&$out) {
                $out[] = [
                    'type' => 'goal', 'minute' => $g->minute, 'club_id' => $g->club_id, 'club' => $g->club->name ?? null,
                    'player' => $g->player->name ?? null, 'assist' => $g->assistPlayer->name ?? null, 'detail' => $g->goal_type,
                    'seconds' => $g->minute !== null ? $g->minute * 60 : null, 'in_recording' => false,
                ];
            });

        $sessions = StreamSession::where('match_id', $match->id)->pluck('id');
        $events = StreamEvent::query()->where('match_id', $match->id)->orWhereIn('session_id', $sessions)->orderBy('occurred_at')->get();
        // Recording starts with the stream session; offsets are only trustworthy relative to it.
        $sessionStart = StreamSession::where('match_id', $match->id)->min('created_at');
        $start = $sessionStart ? \Illuminate\Support\Carbon::parse($sessionStart) : null;

        foreach ($events as $e) {
            $p = (array) ($e->payload ?? []);
            $type = strtolower((string) $e->type);
            if ($type === 'goal') continue;                      // goals already come from the scorers table, with names
            $minute = isset($p['minute']) ? (int) $p['minute'] : null;
            $out[] = [
                'type'    => $type ?: 'event',
                'minute'  => $minute,
                'club'    => $p['club'] ?? $p['team'] ?? null,
                'club_id' => $p['club_id'] ?? null,
                'player'  => $p['player'] ?? $p['player_name'] ?? ($p['player_out'] ?? null),
                'assist'  => null,
                'detail'  => $p['detail'] ?? $p['reason'] ?? (isset($p['player_in']) ? 'On: ' . $p['player_in'] : ($p['card'] ?? null)),
                // Position in the recording when the payload has no minute: seconds since the first event.
                'seconds' => $minute !== null ? $minute * 60 : ($start ? max(0, (int) $start->diffInSeconds($e->occurred_at, false)) : null),
                'in_recording' => $minute === null && $start !== null,   // true = seconds are a position in the recording, so "jump to" is accurate
            ];
        }

        usort($out, fn ($a, $b) => ($a['seconds'] ?? PHP_INT_MAX) <=> ($b['seconds'] ?? PHP_INT_MAX));

        return $out;
    }
}
