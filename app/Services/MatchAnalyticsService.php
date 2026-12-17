<?php

namespace App\Services;

use App\Models\MatchModel;
use App\Models\StreamEvent;
use Illuminate\Support\Facades\DB;

/**
 * Per-match analytics for the broadcaster dashboard.
 * Uses only columns confirmed in the migration:
 *   matches:     id, league_id, home_club_id, away_club_id, match_date, home_score, away_score, status
 *   match_views: id, match_id, platform, metric, minute, view_count, created_at
 *   stream_events (type 'ad'): match_id, payload{advertisement_id, period}, match_time, viewers — see AdPlayService
 */
class MatchAnalyticsService
{
    public function forMatch(MatchModel $match): array
    {

            return [
                'overview'     => $this->overview($match),
                'views'        => $this->viewerMetrics($match),
                'timeline'     => $this->viewerTimeline($match),
                'events'       => $this->eventAudience($match),
                'ads'          => $this->adMetrics($match),
                'ad_timeline'  => $this->adTimeline($match),
                'engagement'   => $this->engagementBreakdown($match),
                'peak_minutes' => $this->peakMinutes($match),
                'device_split' => $this->deviceSplit($match),
            ];
    }

    // ──────────────────────────────────────────────────────────────

    /**
     * Audience is always reported PER PLATFORM (facebook, youtube, ...). Platforms are never added together:
     * their numbers are measured differently and the point is to show how the match did on each one.
     *
     * match_views rows are samples: (platform, metric, minute, view_count). Only metric=concurrent is used for the
     * timeline; metric=total (Facebook total views, YouTube view count) is reported on its own.
     *
     * @return \Illuminate\Support\Collection<string, \Illuminate\Support\Collection> platform => [{minute, concurrent}]
     */
    private function perPlatformMinute(MatchModel $match): \Illuminate\Support\Collection
    {
        return DB::table('match_views')
            ->where('match_id', $match->id)
            ->where('metric', 'concurrent')
            ->selectRaw('platform, minute, MAX(view_count) as concurrent')
            ->groupBy('platform', 'minute')
            ->orderBy('minute')
            ->get()
            ->groupBy(fn ($r) => $r->platform ?: 'unknown')
            ->map(fn ($rows) => $rows->map(fn ($r) => ['minute' => (int) $r->minute, 'concurrent' => (int) $r->concurrent])->values());
    }

    /** Latest total-views reading per platform, with its time. */
    private function platformTotals(MatchModel $match): \Illuminate\Support\Collection
    {
        return DB::table('match_views')
            ->where('match_id', $match->id)
            ->where('metric', 'total')
            ->orderBy('created_at')
            ->get(['platform', 'view_count', 'created_at'])
            ->groupBy(fn ($r) => $r->platform ?: 'unknown')
            ->map(fn ($rows) => $rows->last());
    }

    private function overview(MatchModel $match): array
    {

        return [
            'match_id'        => $match->id,
            'status'          => (string) $match->status,
            'home_club'       => $match->homeClub?->name ?? '',
            'away_club'       => $match->awayClub?->name ?? '',
            'league'          => $match->league?->name ?? 'Friendly',
            'match_date'      => $match->match_date?->toDateTimeString() ?? '',
            'home_score'      => (int) $match->home_score,
            'away_score'      => (int) $match->away_score,
            'platforms'       => $this->perPlatformMinute($match)->keys()->values()->all(),
            'ad_plays'        => app(AdPlayService::class)->plays(null, [$match->id])->count(),
        ];
    }

    /** One block per platform: how the match performed there. */
    private function viewerMetrics(MatchModel $match): array
    {
        $totals = $this->platformTotals($match);
        $peakIn = fn ($rows, int $from, int $to) => (int) ($rows->filter(fn ($r) => $r['minute'] >= $from && $r['minute'] <= $to)->max('concurrent') ?? 0);

        $platforms = $this->perPlatformMinute($match)->map(function ($rows, $platform) use ($totals, $peakIn) {
            $peak = $rows->sortByDesc('concurrent')->first();

            return [
                'peak_concurrent'  => (int) ($rows->max('concurrent') ?? 0),
                'peak_minute'      => $peak['minute'] ?? null,
                'avg_concurrent'   => (int) round($rows->avg('concurrent') ?? 0),
                'first_half_peak'  => $peakIn($rows, 0, 45),
                'second_half_peak' => $peakIn($rows, 46, 90),
                'extra_time_peak'  => $peakIn($rows, 91, 999),
                'total_views'      => isset($totals[$platform]) ? (int) $totals[$platform]->view_count : null,
                'total_views_at'   => isset($totals[$platform]) ? (string) $totals[$platform]->created_at : null,
            ];
        });

        return ['platforms' => (object) $platforms->all()];
    }

    /** platform => [{minute, concurrent}] */
    private function viewerTimeline(MatchModel $match): array
    {
        return $this->perPlatformMinute($match)->map(fn ($rows) => $rows->values()->all())->all();
    }

    /** What the audience was on each platform when each logged match event happened (goal, card, ad, ...). */
    private function eventAudience(MatchModel $match): array
    {
        return StreamEvent::where('match_id', $match->id)->whereNotNull('viewers')
            ->orderByRaw('match_time IS NULL')->orderBy('match_time')->orderBy('occurred_at')
            ->get(['type', 'match_time', 'match_period', 'occurred_at', 'viewers'])
            ->map(fn (StreamEvent $e) => [
                'type'         => $e->type,
                'match_period' => $e->match_period,
                'minute'       => $e->minute,
                'minute_label' => $e->minute_label,
                'occurred_at'  => $e->occurred_at?->toIso8601String(),
                'platforms'    => (object) collect($e->viewers['platforms'] ?? [])
                    ->map(fn ($p) => ['concurrent' => $p['concurrent'] ?? null, 'total' => $p['total'] ?? null])->all(),
            ])->values()->all();
    }

    /** Ads on this match. Ads are part of the stream, so an ad is played or it is not. */
    private function adMetrics(MatchModel $match): array
    {
        $svc   = app(AdPlayService::class);
        $plays = $svc->plays(null, [$match->id]);

        return [
            'plays'       => $plays->count(),
            'by_period'   => $plays->whereNotNull('period')->groupBy('period')
                ->map(fn ($g, $period) => ['period' => $period, 'count' => $g->count()])->sortByDesc('count')->values()->all(),
            // Audience while the ads played, per platform (never added together).
            'by_platform' => (object) $svc->audienceByPlatform($plays),
        ];
    }

    /** Ad plays per match minute, from the match clock logged with each play. */
    private function adTimeline(MatchModel $match): array
    {
        return app(AdPlayService::class)->plays(null, [$match->id])
            ->map(function ($p) use ($match) {
                $minute = $p->match_time !== null
                    ? intdiv((int) $p->match_time, 60)
                    : ($match->match_date ? (int) max(0, $match->match_date->diffInMinutes($p->occurred_at)) : 0);

                return min($minute, 120); // cap at 120'
            })
            ->groupBy(fn ($m) => $m)
            ->map(fn ($group, $minute) => ['minute' => (int) $minute, 'plays' => $group->count()])
            ->sortBy('minute')->values()->all();
    }

    private function engagementBreakdown(MatchModel $match): array
    {
        $segments = [
            '0-15' => [0, 15], '16-30' => [16, 30], '31-45' => [31, 45], '46-60' => [46, 60],
            '61-75' => [61, 75], '76-90' => [76, 90], '90+' => [91, 999],
        ];

        return $this->perPlatformMinute($match)->map(fn ($rows) => collect($segments)->map(fn ($range, $label) => [
            'segment'    => $label,
            'concurrent' => (int) ($rows->filter(fn ($r) => $r['minute'] >= $range[0] && $r['minute'] <= $range[1])->max('concurrent') ?? 0),
        ])->values()->all())->all();
    }

    /** platform => its five busiest minutes */
    private function peakMinutes(MatchModel $match): array
    {
        return $this->perPlatformMinute($match)
            ->map(fn ($rows) => $rows->sortByDesc('concurrent')->take(5)->values()->all())->all();
    }

    private function deviceSplit(MatchModel $match): array
    {
        $agents = DB::table('logs')
            ->where('reference_id', $match->id)
            ->whereNotNull('user_agent')
            ->pluck('user_agent');

        $devices  = ['mobile' => 0, 'tablet' => 0, 'desktop' => 0, 'bot' => 0];
        $browsers = [];

        foreach ($agents as $ua) {
            $ua = (string) $ua;
            if (preg_match('/bot|crawl|spider/i', $ua)) {
                $devices['bot']++;
            } elseif (preg_match('/tablet|ipad/i', $ua)) {
                $devices['tablet']++;
            } elseif (preg_match('/mobile|iphone|android(?!.*tablet)/i', $ua)) {
                $devices['mobile']++;
            } else {
                $devices['desktop']++;
            }

            $b = 'Other';
            if (preg_match('/Edg\//i', $ua))         $b = 'Edge';
            elseif (preg_match('/OPR\//i', $ua))     $b = 'Opera';
            elseif (preg_match('/Chrome\//i', $ua))  $b = 'Chrome';
            elseif (preg_match('/Firefox\//i', $ua)) $b = 'Firefox';
            elseif (preg_match('/Safari\//i', $ua))  $b = 'Safari';
            $browsers[$b] = ($browsers[$b] ?? 0) + 1;
        }

        arsort($browsers);

        return ['devices' => (object) $devices, 'browsers' => (object) $browsers];
    }

}