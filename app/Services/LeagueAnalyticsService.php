<?php

namespace App\Services;

use App\Models\AdEvent;
use App\Models\League;
use App\Models\LeagueBid;
use App\Models\MatchBid;
use App\Models\MatchModel;
use App\Models\Scorer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything the league page shows beyond the table: top scorers and assisters, discipline, team and match
 * records, goal timing, and the ads running in the league with what was bid for them.
 */
class LeagueAnalyticsService
{
    /** @param Collection<int,array> $standings already computed by the caller */
    public function analytics(League $league, Collection $standings): array
    {
        $matchIds = MatchModel::where('league_id', $league->id)->where('status', 'completed')->pluck('id');

        $goals = Scorer::whereIn('match_id', $matchIds)->get(['player_id', 'club_id', 'minute', 'goal_type', 'assist_player_id']);
        $real  = $goals->where('goal_type', '!=', 'own_goal');

        $names = DB::table('players')->leftJoin('clubs', 'clubs.id', '=', 'players.club_id')
            ->whereIn('players.id', $real->pluck('player_id')->merge($goals->pluck('assist_player_id'))->filter()->unique())
            ->get(['players.id', 'players.name', 'players.profile_url', 'players.jersey_number', 'clubs.id as club_id', 'clubs.name as club'])->keyBy('id');

        $assistCount = $goals->whereNotNull('assist_player_id')->groupBy('assist_player_id')->map->count();

        $topScorers = $real->groupBy('player_id')->map(fn ($rows, $pid) => [
            'player_id' => (string) $pid,
            'name'      => $names[$pid]->name ?? 'Unknown',
            'club'      => $names[$pid]->club ?? '',
            'club_id'   => $names[$pid]->club_id ?? null,
            'photo'     => $names[$pid]->profile_url ?? null,
            'goals'     => $rows->count(),
            'penalties' => $rows->where('goal_type', 'penalty')->count(),
            'assists'   => (int) ($assistCount[$pid] ?? 0),
        ])->sortBy([['goals', 'desc'], ['assists', 'desc'], ['name', 'asc']])->take(10)->values()
          ->map(fn ($r, $i) => ['rank' => $i + 1] + $r)->all();

        $topAssists = $assistCount->sortDesc()->take(10)->map(fn ($n, $pid) => [
            'player_id' => (string) $pid, 'name' => $names[$pid]->name ?? 'Unknown', 'club' => $names[$pid]->club ?? '', 'assists' => $n,
        ])->values()->map(fn ($r, $i) => ['rank' => $i + 1] + $r)->all();

        $cards = DB::table('player_cards')->whereIn('match_id', $matchIds)->whereNull('deleted_at')->get(['player_id', 'card']);
        $discipline = [
            'yellow' => $cards->where('card', 'Yellow')->count(),
            'red'    => $cards->where('card', 'Red')->count(),
            'most_carded' => $this->mostCarded($cards),
        ];

        $matches = MatchModel::with(['homeClub:id,name', 'awayClub:id,name'])->whereIn('id', $matchIds)->get();
        $label = fn (?MatchModel $m) => $m ? [
            'match_id' => $m->id, 'home' => $m->homeClub?->name ?? '—', 'away' => $m->awayClub?->name ?? '—',
            'score' => "{$m->home_score}-{$m->away_score}", 'date' => $m->match_date?->toDateString(),
        ] : null;

        $home = $matches->filter(fn ($m) => $m->home_score > $m->away_score)->count();
        $away = $matches->filter(fn ($m) => $m->home_score < $m->away_score)->count();

        $buckets = ['0-15' => [0, 15], '16-30' => [16, 30], '31-45' => [31, 45], '46-60' => [46, 60], '61-75' => [61, 75], '76-90' => [76, 90], '90+' => [91, 200]];

        return [
            'top_scorers'  => $topScorers,
            'top_assists'  => $topAssists,
            'discipline'   => $discipline,
            'results'      => [
                'home_wins' => $home, 'away_wins' => $away, 'draws' => $matches->count() - $home - $away,
                'clean_sheets' => $matches->sum(fn ($m) => ($m->home_score == 0 ? 1 : 0) + ($m->away_score == 0 ? 1 : 0)),
                'biggest_win'  => $label($matches->sortByDesc(fn ($m) => abs($m->home_score - $m->away_score))->first()),
                'highest_scoring' => $label($matches->sortByDesc(fn ($m) => $m->home_score + $m->away_score)->first()),
            ],
            'teams' => [
                'best_attack'  => $standings->sortByDesc('goals_for')->first(),
                'best_defence' => $standings->sortBy('goals_against')->first(),
                'most_wins'    => $standings->sortByDesc('won')->first(),
            ],
            'goals_by_minute' => collect($buckets)->map(fn ($r, $label) => [
                'segment' => $label, 'goals' => $goals->filter(fn ($g) => $g->minute !== null && $g->minute >= $r[0] && $g->minute <= $r[1])->count(),
            ])->values()->all(),
        ];
    }

    /**
     * Ads running in this league and what was bid for them. League sponsors play in every match of the
     * league; per-match bids and general campaigns are counted for the league's matches too.
     */
    public function sponsorship(League $league): array
    {
        $bids = LeagueBid::with(['ad:id,title,ad_format,file_type,status,user_id', 'user:id,name', 'user.advertiserProfile:id,user_id,business_name'])
            ->where('league_id', $league->id)->whereNotIn('status', ['pending_payment', 'payment_failed'])
            ->orderByDesc('amount')->get();

        $matchIds = MatchModel::where('league_id', $league->id)->pluck('id');
        $events = AdEvent::whereIn('match_id', $matchIds)->where('event_type', 'injected');

        $matchBids = MatchBid::whereIn('match_id', $matchIds)->whereNotIn('status', ['pending_payment', 'payment_failed']);

        return [
            'sponsors' => $bids->map(fn (LeagueBid $b) => [
                'id'         => $b->id,
                'advertiser' => $b->user?->advertiserProfile?->business_name ?? $b->user?->name ?? 'Advertiser',
                'ad_title'   => $b->ad?->title,
                'ad_format'  => $b->ad?->ad_format,
                'period'     => $b->period,
                'amount'     => (int) $b->amount,
                'status'     => $b->status,
                'slot_rank'  => $b->slot_rank,
                'created_at' => $b->created_at,
            ])->values()->all(),
            'summary' => [
                'league_sponsorship_total' => (int) $bids->whereIn('status', ['won', 'completed', 'pending'])->sum('amount'),
                'active_sponsors'          => $bids->where('status', 'won')->pluck('user_id')->unique()->count(),
                'open_bids'                => $bids->where('status', 'pending')->count(),
                'match_bids_total'         => (int) (clone $matchBids)->whereIn('status', ['won', 'pending'])->sum('amount'),
                'ad_impressions'           => (clone $events)->count(),
                'ads_running'              => (clone $events)->distinct('advertisement_id')->count('advertisement_id'),
            ],
        ];
    }

    private function mostCarded(Collection $cards): array
    {
        $top = $cards->groupBy('player_id')->map->count()->sortDesc()->take(5);
        if ($top->isEmpty()) {
            return [];
        }
        $players = DB::table('players')->leftJoin('clubs', 'clubs.id', '=', 'players.club_id')->whereIn('players.id', $top->keys())->get(['players.id', 'players.name', 'clubs.name as club'])->keyBy('id');

        return $top->map(fn ($n, $pid) => ['player_id' => (string) $pid, 'name' => $players[$pid]->name ?? 'Unknown', 'club' => $players[$pid]->club ?? '', 'cards' => $n])->values()->all();
    }
}
