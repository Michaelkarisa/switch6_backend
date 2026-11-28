<?php

namespace App\Services;

use App\Models\AdEvent;
use App\Models\Advertisement;
use App\Models\LeagueBid;
use App\Models\MatchModel;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Analytics for league-sponsored campaigns. These are NOT general campaigns: a league campaign is tied to
 * specific leagues and runs through each league's whole season, so the numbers are framed around the season
 * (how far through it we are, how many matches were reached, what each slot delivered) instead of "matches
 * bought".
 *
 * Definitions:
 *   impressions  'injected' events (the ad was put on air)
 *   plays        'played' events;   completions: 'completed' events
 *   views        audience summed over 'played' events (viewers present while the ad played)
 *   cost per 1,000 views = spend / views x 1,000
 */
class LeagueCampaignAnalyticsService
{
    public function __construct(private AdCampaignLifecycleService $lifecycle) {}

    /** Every league campaign the user may see: their own, or all of them for finance admins. */
    public function listFor(User $user): array
    {
        $this->lifecycle->closeFinished();

        $ads = Advertisement::where('campaign_type', 'league')
            ->when(! $this->isFinanceAdmin($user), fn ($q) => $q->where('user_id', $user->id))
            ->latest()->get();

        return $ads->map(fn (Advertisement $ad) => $this->card($ad))->values()->all();
    }

    public function detail(string $adId, User $user): ?array
    {
        $this->lifecycle->closeFinished();

        $ad = Advertisement::where('campaign_type', 'league')->find($adId);
        if (! $ad || ($ad->user_id !== $user->id && ! $this->isFinanceAdmin($user))) {
            return null;
        }

        $bids      = LeagueBid::with('league:id,name,short_name,logo_url')->where('advertisement_id', $ad->id)->get();
        $leagueIds = $bids->pluck('league_id')->unique()->values();
        $matches   = MatchModel::with(['homeClub:id,name', 'awayClub:id,name'])->whereIn('league_id', $leagueIds)->get()->keyBy('id');
        $events    = AdEvent::where('advertisement_id', $ad->id)->whereIn('match_id', $matches->keys())->get();

        $stats = fn (Collection $ev) => [
            'impressions' => $ev->where('event_type', 'injected')->count(),
            'plays'       => $ev->where('event_type', 'played')->count(),
            'completions' => $ev->where('event_type', 'completed')->count(),
            'views'       => (int) $ev->where('event_type', 'played')->sum('view_count'),
        ];

        $summary = $this->summarise($ad, $bids, $events, $stats($events));

        $leagues = $leagueIds->map(function ($leagueId) use ($bids, $matches, $events, $stats) {
            $league   = $bids->firstWhere('league_id', $leagueId)?->league;
            $lMatches = $matches->where('league_id', $leagueId);
            $lEvents  = $events->whereIn('match_id', $lMatches->keys());
            $played   = $lMatches->where('status', 'completed')->count();
            $total    = $lMatches->count();

            return [
                'league_id'        => $leagueId,
                'name'             => $league?->name ?? 'League',
                'logo_url'         => $league?->logo_url,
                'matches_total'    => $total,
                'matches_played'   => $played,
                'matches_live'     => $lMatches->where('status', 'live')->count(),
                'matches_upcoming' => $lMatches->where('status', 'scheduled')->count(),
                'season_progress'  => $total > 0 ? (int) round($played / $total * 100) : 0,
                'season_finished'  => $this->lifecycle->leagueSeasonFinished($leagueId),
                'matches_reached'  => $lEvents->pluck('match_id')->unique()->count(),
                'periods'          => $bids->where('league_id', $leagueId)->sortBy('period')->map(function ($b) use ($lEvents, $stats) {
                    return [
                        'period'    => $b->period,
                        'amount'    => (int) $b->amount,
                        'status'    => $b->status,
                        'slot_rank' => $b->slot_rank,
                    ] + $stats($lEvents->where('period', $b->period));
                })->values()->all(),
            ] + $stats($lEvents);
        })->values()->all();

        $byPeriod = $events->groupBy('period')->map(fn ($ev, $period) => ['period' => (string) $period] + $stats($ev))->values()->all();
        $byPlatform = $events->groupBy(fn ($e) => $e->platform ?: 'unknown')
            ->map(fn ($ev, $platform) => ['platform' => (string) $platform] + array_intersect_key($stats($ev), array_flip(['impressions', 'views'])))->values()->all();

        $timeline = $events->groupBy(fn ($e) => $e->created_at->copy()->startOfWeek()->toDateString())->sortKeys()
            ->map(fn ($ev, $week) => ['week' => (string) $week] + array_intersect_key($stats($ev), array_flip(['impressions', 'views'])))->values()->all();

        $byMatch = $events->groupBy('match_id')->map(function ($ev, $matchId) use ($matches, $stats) {
            $m = $matches[$matchId] ?? null;

            return [
                'match_id' => (string) $matchId,
                'home'     => $m?->homeClub?->name ?? '',
                'away'     => $m?->awayClub?->name ?? '',
                'date'     => $m?->match_date?->toDateString(),
                'status'   => (string) ($m?->status ?? ''),
            ] + $stats($ev);
        })->sortByDesc('date')->take(30)->values()->all();

        return [
            'campaign' => $this->campaignHeader($ad, $bids),
            'summary'  => $summary,
            'leagues'  => $leagues,
            'by_period'   => $byPeriod,
            'by_platform' => $byPlatform,
            'timeline'    => $timeline,
            'matches'     => $byMatch,
        ];
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** List row: header + headline numbers. */
    private function card(Advertisement $ad): array
    {
        $bids      = LeagueBid::with('league:id,name')->where('advertisement_id', $ad->id)->get();
        $leagueIds = $bids->pluck('league_id')->unique();
        $matchIds  = MatchModel::whereIn('league_id', $leagueIds)->pluck('id');
        $events    = AdEvent::where('advertisement_id', $ad->id)->whereIn('match_id', $matchIds)->get();

        $stats = [
            'impressions' => $events->where('event_type', 'injected')->count(),
            'plays'       => $events->where('event_type', 'played')->count(),
            'completions' => $events->where('event_type', 'completed')->count(),
            'views'       => (int) $events->where('event_type', 'played')->sum('view_count'),
        ];

        return ['campaign' => $this->campaignHeader($ad, $bids), 'summary' => $this->summarise($ad, $bids, $events, $stats)];
    }

    private function campaignHeader(Advertisement $ad, Collection $bids): array
    {
        $leagues = $bids->pluck('league.name')->filter()->unique()->values()->all();
        $status  = $ad->status === 'expired' ? 'completed'
            : ($bids->contains('status', 'won') ? 'running' : ($bids->contains('status', 'pending') ? 'bidding' : $ad->status));

        return [
            'id'          => $ad->id,
            'title'       => $ad->title,
            'status'      => $status,
            'ad_format'   => $ad->ad_format,
            'file_type'   => $ad->file_type,
            'leagues'     => $leagues,
            'periods'     => $bids->pluck('period')->unique()->values()->all(),
            'bids_count'  => $bids->count(),
            'spend'       => (int) $bids->whereIn('status', ['won', 'completed', 'pending'])->sum('amount'),
            'created_at'  => $ad->created_at,
        ];
    }

    private function summarise(Advertisement $ad, Collection $bids, Collection $events, array $stats): array
    {
        $spend   = (int) $bids->whereIn('status', ['won', 'completed', 'pending'])->sum('amount');
        $reached = $events->pluck('match_id')->unique()->count();
        $leagueIds = $bids->pluck('league_id')->unique();

        $total  = MatchModel::whereIn('league_id', $leagueIds)->count();
        $played = MatchModel::whereIn('league_id', $leagueIds)->where('status', 'completed')->count();

        return $stats + [
            'spend'                => $spend,
            'matches_reached'      => $reached,
            'matches_total'        => $total,
            'matches_played'       => $played,
            'season_progress'      => $total > 0 ? (int) round($played / $total * 100) : 0,
            'completion_rate'      => $stats['plays'] > 0 ? round($stats['completions'] / $stats['plays'] * 100, 1) : 0,
            'avg_views_per_match'  => $reached > 0 ? (int) round($stats['views'] / $reached) : 0,
            'cost_per_1000_views'  => $stats['views'] > 0 ? round($spend / $stats['views'] * 1000, 2) : 0,
        ];
    }

    private function isFinanceAdmin(User $user): bool
    {
        return $user->isAnyAdmin() && $user->hasAdminScope('finance');
    }
}
