<?php

namespace App\Services\Reports\Builders;

use App\Models\Advertisement;
use App\Models\MatchModel;
use App\Services\AdPlayService;
use App\Services\Reports\AbstractReport;
use App\Services\Reports\ReportContext;
use App\Services\Reports\ReportPeriod;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * How ads performed: how often they played, the audience while they played, and where they ran.
 * Ads are part of the video stream, so an ad is played or it is not; every number comes from stream events.
 *   admin        every ad
 *   advertiser   their own ads
 *   broadcaster  ads shown on matches they authored
 */
class AdvertisingReport extends AbstractReport
{
    public function key(): string { return 'advertising'; }

    public function title(): string { return 'Advertising performance'; }

    public function description(): string
    {
        return 'How often ads played over time, the audience while they played, by slot and platform, and your best performing ads.';
    }

    public function roles(): array { return ['admin', 'broadcaster', 'advertiser']; }

    public function adminScopes(): array { return ['finance']; }

    /** Ad plays in the period, limited to what this person may see. */
    private function plays(ReportPeriod $p, ReportContext $c): Collection
    {
        [$from, $to] = $p->range();
        $adIds    = $c->isAdvertiser && ! $c->isAdmin ? Advertisement::where('user_id', $c->userId)->pluck('id') : null;
        $matchIds = ! $c->isAdmin && ! $c->isAdvertiser ? MatchModel::where('author_id', $c->userId)->pluck('id') : null;

        return app(AdPlayService::class)->plays($adIds, $matchIds, Carbon::parse($from), Carbon::parse($to));
    }

    protected function kpiDefs(ReportContext $c): array
    {
        return [
            $this->kpi('plays', 'Times played'),
            $this->kpi('reach', 'Viewers reached'),
            $this->kpi('matches_reached', 'Matches reached'),
            $this->kpi('active_ads', 'Ads that ran'),
        ];
    }

    protected function kpis(ReportPeriod $p, ReportContext $c): array
    {
        $plays = $this->plays($p, $c);

        return [
            'plays'           => $plays->count(),
            'reach'           => app(AdPlayService::class)->reach($plays), // not de-duplicated
            'matches_reached' => $plays->pluck('match_id')->filter()->unique()->count(),
            'active_ads'      => $plays->pluck('ad_id')->unique()->count(),
        ];
    }

    protected function sections(ReportContext $c): array
    {
        $p     = $c->period;
        $svc   = app(AdPlayService::class);
        $plays = $this->plays($p, $c);
        $ads   = Advertisement::whereIn('id', $plays->pluck('ad_id')->unique())->get(['id', 'title', 'file_type', 'campaign_type', 'price'])->keyBy('id');

        $perDay = $plays->groupBy(fn ($x) => $x->occurred_at->toDateString())->map->count()->map(fn ($n) => (float) $n)->all();

        $count = fn (Collection $g, callable $key) => $g->groupBy($key)->map->count()->sortDesc()
            ->map(fn ($n, $label) => ['label' => (string) $label, 'total' => $n])->values()->all();

        $byPeriod   = $count($plays, fn ($x) => $x->period ?: 'unknown');
        $byType     = $count($plays, fn ($x) => $ads[$x->ad_id]->file_type ?? 'unknown');
        $byCampaign = $count($plays, fn ($x) => $ads[$x->ad_id]->campaign_type ?? 'general');

        // Audience while ads played, per platform (never added across platforms).
        $byPlatform = collect($svc->audienceByPlatform($plays))
            ->map(fn ($v, $platform) => ['label' => (string) $platform, 'total' => $v['reach']])->sortByDesc('total')->values()->all();

        $top = $plays->groupBy('ad_id')->map(function ($g, $adId) use ($ads, $svc) {
            $ad = $ads[$adId] ?? null;

            return $ad ? [
                'title' => $ad->title, 'file_type' => $ad->file_type, 'price' => $ad->price,
                'plays' => $g->count(), 'reach' => $svc->reach($g), 'matches' => $g->pluck('match_id')->filter()->unique()->count(),
            ] : null;
        })->filter()->sortByDesc('plays')->take(10)->values()->all();

        $money = $c->isAdmin || $c->isAdvertiser;
        $columns = [
            $this->col('ad', 'Ad'), $this->col('type', 'Type'), $this->col('plays', 'Times played', 'number'),
            $this->col('reach', 'Viewers reached', 'number'), $this->col('matches', 'Matches', 'number'),
        ];
        if ($money) {
            $columns[] = $this->col('cpp', 'Cost per play', 'decimal');
        }

        $statusBreakdown = [];
        if ($c->isAdmin || $c->isAdvertiser) {
            $sql = 'SELECT a.status AS label, COUNT(*) AS total FROM advertisements a WHERE a.deleted_at IS NULL' . ($c->isAdmin ? '' : ' AND a.user_id = ?')
                . ' GROUP BY a.status ORDER BY total DESC';
            $statusBreakdown = $this->rows($sql, $c->isAdmin ? [] : [$c->userId]);
        }

        $named = fn (array $rows, ?callable $fmt = null) => array_map(
            fn ($r) => ['label' => $fmt ? $fmt($r['label']) : $this->nice($r['label']), 'value' => $r['total']], $rows);

        $highlights = [];
        if ($byPeriod) {
            $highlights[] = sprintf('Most plays came from the %s slot.', strtolower($this->nice($byPeriod[0]['label'])));
        }
        if ($top && (int) $top[0]['plays'] > 0) {
            $highlights[] = sprintf('Best performing ad: “%s” with %s plays.', $top[0]['title'], number_format((int) $top[0]['plays']));
        }

        return [
            'trends' => [
                $this->trend('delivery_trend', 'Times played', 'number', [
                    $this->series('plays', 'Plays', $p->bucketize($perDay)),
                ]),
            ],
            'breakdowns' => array_values(array_filter([
                $this->breakdown('by_slot', 'Plays by ad slot', 'number', $named($byPeriod)),
                $this->breakdown('by_platform', 'Viewers reached by platform', 'number', $named($byPlatform)),
                $this->breakdown('by_type', 'Plays by ad format', 'number', $named($byType)),
                $this->breakdown('by_campaign', 'Plays by campaign type', 'number',
                    $named($byCampaign, fn ($l) => $l === 'bid' ? 'Slot bids' : 'Standard campaigns')),
                $this->breakdown('ads_by_status', 'Ads by status (now)', 'number', $named($statusBreakdown)),
            ], fn ($x) => $x['rows'] !== [])),
            'tables' => [
                $this->table('top_ads', 'Top ads', $columns, array_map(function ($r) use ($money) {
                    $row = [
                        'ad' => $r['title'], 'type' => $this->nice($r['file_type']), 'plays' => (int) $r['plays'],
                        'reach' => (int) $r['reach'], 'matches' => (int) $r['matches'],
                    ];
                    if ($money) {
                        $row['cpp'] = ((int) $r['plays'] > 0 && $r['price']) ? round((float) $r['price'] / (int) $r['plays'], 2) : null;
                    }

                    return $row;
                }, $top)),
            ],
            'highlights' => $highlights,
        ];
    }
}
