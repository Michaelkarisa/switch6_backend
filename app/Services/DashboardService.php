<?php

namespace App\Services;

use App\Models\AdEvent;
use App\Models\Advertisement;
use App\Models\BroadcasterRank;
use App\Models\Club;
use App\Models\League;
use App\Models\MatchAdRevenue;
use App\Models\MatchBid;
use App\Models\MatchModel;
use App\Models\Payment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

/**
 * Role dashboards: a compact summary of the figures each role cares about most.
 * Everything here is aggregate SQL (a handful of queries), not per-row loops.
 */
class DashboardService
{
    public function __construct(private PlanSubscriptionService $subscriptions) {}

    /* ───────────────────────── Advertiser ───────────────────────── */

    public function advertiser(User $user): array
    {
        $ads   = Advertisement::where('user_id', $user->id)
            ->get(['id', 'title', 'status', 'campaign_type', 'file_type', 'price', 'periods', 'match_count', 'created_at']);
        $adIds = $ads->pluck('id')->all();

        $byStatus = $ads->groupBy('status')->map->count();

        // One query for every ad's event totals.
        $perAd = $adIds === [] ? collect() : AdEvent::whereIn('advertisement_id', $adIds)
            ->selectRaw("advertisement_id,
                SUM(CASE WHEN event_type = 'injected'  THEN 1 ELSE 0 END) AS impressions,
                SUM(CASE WHEN event_type = 'played'    THEN 1 ELSE 0 END) AS plays,
                SUM(CASE WHEN event_type = 'completed' THEN 1 ELSE 0 END) AS completed,
                SUM(CASE WHEN event_type = 'played'    THEN COALESCE(play_time, 0) ELSE 0 END) AS play_secs,
                COUNT(DISTINCT match_id) AS matches")
            ->groupBy('advertisement_id')
            ->get()
            ->keyBy('advertisement_id');

        $impressions = (int) $perAd->sum('impressions');
        $plays       = (int) $perAd->sum('plays');
        $completed   = (int) $perAd->sum('completed');
        $playSecs    = (int) $perAd->sum('play_secs');

        $matchesReached = $adIds === [] ? 0 : AdEvent::whereIn('advertisement_id', $adIds)
            ->where('event_type', 'injected')->whereNotNull('match_id')->distinct()->count('match_id');

        // 14-day trend + week-over-week change
        $from = Carbon::today()->subDays(13);
        $rows = $adIds === [] ? collect() : AdEvent::whereIn('advertisement_id', $adIds)
            ->where('created_at', '>=', $from)
            ->selectRaw("DATE(created_at) AS d,
                SUM(CASE WHEN event_type = 'injected' THEN 1 ELSE 0 END) AS impressions,
                SUM(CASE WHEN event_type = 'played'   THEN 1 ELSE 0 END) AS plays")
            ->groupBy('d')->get()->keyBy('d');

        $trend = [];
        for ($i = 0; $i < 14; $i++) {
            $day = $from->copy()->addDays($i)->toDateString();
            $trend[] = [
                'date'        => $day,
                'impressions' => (int) ($rows[$day]->impressions ?? 0),
                'plays'       => (int) ($rows[$day]->plays ?? 0),
            ];
        }
        $last7 = array_sum(array_column(array_slice($trend, 7), 'impressions'));
        $prev7 = array_sum(array_column(array_slice($trend, 0, 7), 'impressions'));

        $byPeriod = $adIds === [] ? [] : AdEvent::whereIn('advertisement_id', $adIds)
            ->where('event_type', 'injected')->whereNotNull('period')
            ->selectRaw('period, COUNT(*) AS count')->groupBy('period')->orderByDesc('count')->get()
            ->map(fn ($r) => ['period' => $r->period, 'count' => (int) $r->count])->values()->all();

        // Best performers
        $topAds = $ads->map(function ($ad) use ($perAd) {
            $s = $perAd[$ad->id] ?? null;
            $impr = (int) ($s->impressions ?? 0);
            $pl   = (int) ($s->plays ?? 0);
            return [
                'id'                  => $ad->id,
                'title'               => $ad->title,
                'status'              => $ad->status,
                'campaign_type'       => $ad->campaign_type,
                'impressions'         => $impr,
                'plays'               => $pl,
                'completion_rate_pct' => $pl > 0 ? round(((int) ($s->completed ?? 0)) / $pl * 100, 1) : 0,
                'matches'             => (int) ($s->matches ?? 0),
            ];
        })->sortByDesc('impressions')->take(5)->values()->all();

        // Bids
        $bids = MatchBid::where('user_id', $user->id)
            ->selectRaw('status, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total')
            ->groupBy('status')->get()->keyBy('status');
        $bidCount  = (int) $bids->sum('n');
        $wonCount  = (int) ($bids['won']->n ?? 0);
        $lostCount = (int) ($bids['lost']->n ?? 0);
        $decided   = $wonCount + $lostCount;

        // Slots he's won on matches still to come
        $upcoming = MatchBid::with(['match.homeClub:id,name', 'match.awayClub:id,name'])
            ->where('user_id', $user->id)
            ->where('status', 'won')
            ->whereHas('match', fn ($q) => $q->whereIn('status', ['scheduled', 'live']))
            ->get()
            ->sortBy(fn ($b) => $b->match?->match_date)
            ->take(5)
            ->map(fn ($b) => [
                'match_id'  => $b->match_id,
                'home'      => $b->match?->homeClub?->name,
                'away'      => $b->match?->awayClub?->name,
                'date'      => $b->match?->match_date?->toIso8601String(),
                'period'    => $b->period,
                'slot_rank' => $b->slot_rank,
                'amount'    => (int) $b->amount,
            ])->values()->all();

        // Money
        $paid = Payment::where('user_id', $user->id)->where('type', '!=', 'subscription');
        $spent        = (int) (clone $paid)->where('status', 'completed')->sum('amount');
        $pendingPays  = (int) (clone $paid)->where('status', 'pending')->count();

        // Things that need him
        $attention = [];
        foreach ($ads->where('status', 'pending') as $ad) {
            $attention[] = ['type' => 'awaiting_payment', 'ad_id' => $ad->id, 'title' => $ad->title];
        }

        return [
            'summary' => [
                'ads_total'     => $ads->count(),
                'ads_active'    => (int) ($byStatus['active'] ?? 0),
                'ads_pending'   => (int) ($byStatus['pending'] ?? 0),
                'ads_paused'    => (int) ($byStatus['paused'] ?? 0),
                'ads_expired'   => (int) ($byStatus['expired'] ?? 0),
                'impressions'   => $impressions,
                'plays'         => $plays,
                'completed'     => $completed,
                'play_rate_pct'       => $impressions > 0 ? round($plays / $impressions * 100, 1) : 0,
                'completion_rate_pct' => $plays > 0 ? round($completed / $plays * 100, 1) : 0,
                'watch_time_secs'     => $playSecs,
                'matches_reached'     => $matchesReached,
                'impressions_7d'      => $last7,
                'impressions_change_pct' => $prev7 > 0 ? round(($last7 - $prev7) / $prev7 * 100, 1) : ($last7 > 0 ? 100.0 : 0.0),
                'total_spent'    => $spent,
                'pending_payments' => $pendingPays,
                'currency'       => 'KES',
            ],
            'bids' => [
                'total'           => $bidCount,
                'won'             => $wonCount,
                'lost'            => $lostCount,
                'pending'         => (int) ($bids['pending']->n ?? 0),
                'pending_payment' => (int) ($bids['pending_payment']->n ?? 0),
                'refunded'        => (int) ($bids['refunded']->n ?? 0),
                'win_rate_pct'    => $decided > 0 ? round($wonCount / $decided * 100, 1) : 0,
                'won_value'       => (int) ($bids['won']->total ?? 0),
            ],
            'trend'            => $trend,
            'by_period'        => $byPeriod,
            'top_ads'          => $topAds,
            'upcoming_slots'   => $upcoming,
            'attention'        => $attention,
        ];
    }

    /* ───────────────────────── Broadcaster ───────────────────────── */

    public function broadcaster(User $user): array
    {
        $mine = fn () => MatchModel::where('author_id', $user->id);

        $byStatus = $mine()->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
        $monthStart = Carbon::now()->startOfMonth();

        $upcoming = $mine()->with(['homeClub:id,name', 'awayClub:id,name', 'league:id,name,short_name'])
            ->whereIn('status', ['scheduled', 'live'])
            ->orderByRaw("CASE WHEN status = 'live' THEN 0 ELSE 1 END")
            ->orderBy('match_date')
            ->limit(5)->get();

        $recent = $mine()->with(['homeClub:id,name', 'awayClub:id,name', 'league:id,name,short_name'])
            ->where('status', 'completed')
            ->orderByDesc('match_date')
            ->limit(8)->get();

        // Viewers per match for everything we're about to show, plus the author's recent history.
        $viewIds = $upcoming->pluck('id')->merge($recent->pluck('id'))->unique()->values()->all();
        $views   = $this->viewerTotals($viewIds);

        $allIds     = $mine()->orderByDesc('match_date')->limit(500)->pluck('id')->all();
        $allViews   = $this->viewerTotals($allIds);
        $totalViews = (int) array_sum($allViews);

        $topIds = collect($allViews)->sortDesc()->take(5)->keys()->all();
        $top = $topIds === [] ? collect() : MatchModel::with(['homeClub:id,name', 'awayClub:id,name'])
            ->whereIn('id', $topIds)->get()
            ->sortByDesc(fn ($m) => $allViews[$m->id] ?? 0);

        $row = fn (MatchModel $m, array $viewMap) => [
            'id'      => $m->id,
            'slug'    => $m->slug,
            'status'  => $m->status,
            'home'    => $m->homeClub?->name,
            'away'    => $m->awayClub?->name,
            'league'  => $m->league?->short_name ?? $m->league?->name,
            'date'    => $m->match_date?->toIso8601String(),
            'score'   => $m->status === 'scheduled' ? null : ['home' => (int) $m->home_score, 'away' => (int) $m->away_score],
            'views'   => (int) ($viewMap[$m->id] ?? 0),
        ];

        // Ad earnings
        $rev = MatchAdRevenue::where('broadcaster_id', $user->id);
        $earned      = (int) (clone $rev)->sum('broadcaster_amount');
        $earnedMonth = (int) (clone $rev)->where('created_at', '>=', $monthStart)->sum('broadcaster_amount');

        // Plan
        $sub  = $this->subscriptions->current($user);
        $plan = null;
        if ($sub) {
            $expires = ! empty($sub['expires_at']) ? Carbon::parse($sub['expires_at']) : null;
            $plan = [
                'name'      => $sub['plan']['name'] ?? null,
                'quality'   => $sub['quality'] ?? null,
                'expires_at' => $expires?->toIso8601String(),
                'days_left' => $expires ? max(0, (int) now()->diffInDays($expires, false)) : null,
            ];
        }

        return [
            'summary' => [
                'matches_total'     => (int) $byStatus->sum(),
                'live'              => (int) ($byStatus['live'] ?? 0),
                'scheduled'         => (int) ($byStatus['scheduled'] ?? 0),
                'completed'         => (int) ($byStatus['completed'] ?? 0),
                'cancelled'         => (int) ($byStatus['cancelled'] ?? 0),
                'matches_this_month' => $mine()->where('created_at', '>=', $monthStart)->count(),
                'total_views'       => $totalViews,
                'clubs'             => Club::where('author_id', $user->id)->count(),
                'leagues'           => League::where('author_id', $user->id)->count(),
                'rank_points'       => (float) (BroadcasterRank::where('broadcaster_id', $user->id)->value('points') ?? 0),
            ],
            'earnings' => [
                'enabled'       => (bool) config('ads.revenue_sharing_enabled', true),
                'total_earned'  => $earned,
                'earned_this_month' => $earnedMonth,
                'currency'      => 'KES',
            ],
            'plan'               => $plan,
            'upcoming'           => $upcoming->map(fn ($m) => $row($m, $views))->values()->all(),
            'recent_results'     => $recent->map(fn ($m) => $row($m, $views))->values()->all(),
            'top_matches'        => $top->map(fn ($m) => $row($m, $allViews))->values()->all(),
            'recent_performance' => $recent->reverse()->values()->map(fn ($m) => [
                'id' => $m->id, 'label' => trim(($m->homeClub?->name ?? '') . ' v ' . ($m->awayClub?->name ?? '')),
                'date' => $m->match_date?->toDateString(), 'views' => (int) ($views[$m->id] ?? 0),
            ])->all(),
        ];
    }

    /**
     * Latest viewer count per match: for each (match, platform) take the newest sample, then sum.
     * One query for any number of matches.
     *
     * @param  array<int,string>  $matchIds
     * @return array<string,int>  match_id => viewers
     */
    private function viewerTotals(array $matchIds): array
    {
        if ($matchIds === []) {
            return [];
        }

        $in = implode(',', array_fill(0, count($matchIds), '?'));

        $rows = DB::select("
            SELECT mv.match_id, SUM(mv.view_count) AS total
            FROM match_views mv
            JOIN (
                SELECT match_id, platform, MAX(created_at) AS latest
                FROM match_views
                WHERE match_id IN ($in)
                GROUP BY match_id, platform
            ) l ON l.match_id = mv.match_id AND l.platform <=> mv.platform AND l.latest = mv.created_at
            GROUP BY mv.match_id
        ", $matchIds);

        $out = [];
        foreach ($rows as $r) {
            $out[$r->match_id] = (int) $r->total;
        }

        return $out;
    }
}
