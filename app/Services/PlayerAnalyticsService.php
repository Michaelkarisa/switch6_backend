<?php

namespace App\Services;

use App\Models\Lineup;
use App\Models\MatchModel;
use App\Models\Player;
use App\Models\PlayerCard;
use App\Models\Scorer;

/**
 * Player performance across matches: goals, assists, cards, fouls, appearances and ranking
 * (platform-wide and within the player's club, ranked by goals then assists).
 *
 * "Fouls" has no log of its own; it is derived from cards (a yellow or red is a recorded foul).
 */
class PlayerAnalyticsService
{
    public function forPlayer(Player $player, int $recentLimit = 20): array
    {
        $goals   = Scorer::where('player_id', $player->id)->where('goal_type', '!=', 'own_goal')->count();
        $ownGoal = Scorer::where('player_id', $player->id)->where('goal_type', 'own_goal')->count();
        $assists = Scorer::where('assist_player_id', $player->id)->count();
        $yellow  = PlayerCard::where('player_id', $player->id)->where('card', 'Yellow')->count();
        $red     = PlayerCard::where('player_id', $player->id)->where('card', 'Red')->count();

        $lineups     = Lineup::where('player_id', $player->id)->get(['match_id', 'is_starter', 'minute_in', 'minute_out']);
        $appearances = $lineups->count();
        $starts      = $lineups->where('is_starter', true)->count();

        return [
            'summary' => [
                'appearances'      => $appearances,
                'starts'           => $starts,
                'goals'            => $goals,
                'own_goals'        => $ownGoal,
                'assists'          => $assists,
                'yellow_cards'     => $yellow,
                'red_cards'        => $red,
                'fouls'            => $yellow + $red,
                'goals_per_match'  => $appearances > 0 ? round($goals / $appearances, 2) : 0,
                'contributions'    => $goals + $assists,
            ],
            'rank'           => $this->rank($player, $goals, $assists),
            'recent_matches' => $this->recentMatches($player, $recentLimit),
        ];
    }

    /** @return array{platform: array, club: array} */
    private function rank(Player $player, int $goals, int $assists): array
    {
        $goalCounts   = Scorer::where('goal_type', '!=', 'own_goal')->selectRaw('player_id, count(*) as c')->groupBy('player_id')->pluck('c', 'player_id');
        $assistCounts = Scorer::whereNotNull('assist_player_id')->selectRaw('assist_player_id as player_id, count(*) as c')->groupBy('assist_player_id')->pluck('c', 'player_id');

        $build = function ($playerIds) use ($goalCounts, $assistCounts, $player, $goals, $assists) {
            $ahead = 0;
            foreach ($playerIds as $id) {
                if ($id === $player->id) {
                    continue;
                }
                $g = (int) ($goalCounts[$id] ?? 0);
                $a = (int) ($assistCounts[$id] ?? 0);
                if ($g > $goals || ($g === $goals && $a > $assists)) {
                    $ahead++;
                }
            }

            return ['position' => $ahead + 1, 'out_of' => max(1, count($playerIds)), 'goals' => $goals];
        };

        return [
            'platform' => $build(Player::pluck('id')->all()),
            'club'     => $player->club_id
                ? $build(Player::where('club_id', $player->club_id)->pluck('id')->all())
                : ['position' => 1, 'out_of' => 1, 'goals' => $goals],
        ];
    }

    private function recentMatches(Player $player, int $limit): array
    {
        $matchIds = Lineup::where('player_id', $player->id)->pluck('match_id')
            ->merge(Scorer::where('player_id', $player->id)->pluck('match_id'))
            ->merge(Scorer::where('assist_player_id', $player->id)->pluck('match_id'))
            ->merge(PlayerCard::where('player_id', $player->id)->pluck('match_id'))
            ->filter()->unique()->values();

        if ($matchIds->isEmpty()) {
            return [];
        }

        $matches = MatchModel::with(['homeClub:id,name', 'awayClub:id,name', 'league:id,name,short_name'])
            ->whereIn('id', $matchIds)->orderByDesc('match_date')->limit($limit)->get();

        $scorers = Scorer::whereIn('match_id', $matches->pluck('id'))->get();
        $cards   = PlayerCard::where('player_id', $player->id)->whereIn('match_id', $matches->pluck('id'))->get();

        return $matches->map(function (MatchModel $m) use ($player, $scorers, $cards) {
            $mine    = $scorers->where('match_id', $m->id);
            $myCards = $cards->where('match_id', $m->id);

            return [
                'match_id'   => $m->id,
                'date'       => $m->match_date?->format('Y-m-d'),
                'status'     => $m->status,
                'league'     => $m->league?->short_name ?? $m->league?->name ?? 'Friendly',
                'home'       => $m->homeClub?->name ?? '',
                'away'       => $m->awayClub?->name ?? '',
                'home_score' => (int) $m->home_score,
                'away_score' => (int) $m->away_score,
                'goals'      => $mine->where('player_id', $player->id)->where('goal_type', '!=', 'own_goal')->count(),
                'assists'    => $mine->where('assist_player_id', $player->id)->count(),
                'yellow'     => $myCards->where('card', 'Yellow')->count(),
                'red'        => $myCards->where('card', 'Red')->count(),
            ];
        })->values()->all();
    }
}
