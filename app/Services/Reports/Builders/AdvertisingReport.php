<?php

namespace App\Services\Reports\Builders;

use App\Services\Reports\AbstractReport;
use App\Services\Reports\ReportContext;
use App\Services\Reports\ReportPeriod;

/**
 * How ads performed: impressions, plays, completions and where they ran.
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
        return 'Impressions, plays and completions over time, by slot and platform, and your best performing ads.';
    }

    public function roles(): array { return ['admin', 'broadcaster', 'advertiser']; }

    public function adminScopes(): array { return ['finance']; }

    /** @return array{0:string,1:array<int,string>} */
    private function scope(ReportContext $c): array
    {
        if ($c->isAdmin) {
            return ['', []];
        }
        if ($c->isAdvertiser) {
            return [' AND a.user_id = ?', [$c->userId]];
        }

        return [' AND e.match_id IN (SELECT id FROM matches WHERE author_id = ? AND deleted_at IS NULL)', [$c->userId]];
    }

    protected function kpiDefs(ReportContext $c): array
    {
        return [
            $this->kpi('impressions', 'Impressions'),
            $this->kpi('plays', 'Plays'),
            $this->kpi('completions', 'Completed plays'),
            $this->kpi('completion_rate', 'Completion rate', 'percent'),
            $this->kpi('play_time', 'Time on air', 'duration'),
            $this->kpi('matches_reached', 'Matches reached'),
            $this->kpi('active_ads', 'Ads that ran'),
        ];
    }

    protected function kpis(ReportPeriod $p, ReportContext $c): array
    {
        [$scope, $sb] = $this->scope($c);

        $r = $this->one("SELECT
                COALESCE(SUM(CASE WHEN e.event_type = 'injected' THEN 1 ELSE 0 END),0) AS imp,
                COALESCE(SUM(CASE WHEN e.event_type = 'played' THEN 1 ELSE 0 END),0) AS plays,
                COALESCE(SUM(CASE WHEN e.event_type = 'completed' THEN 1 ELSE 0 END),0) AS comps,
                COALESCE(SUM(CASE WHEN e.event_type = 'played' THEN COALESCE(e.play_time,0) ELSE 0 END),0) AS secs,
                COUNT(DISTINCT e.match_id) AS matches,
                COUNT(DISTINCT e.advertisement_id) AS ads
            FROM ad_events e JOIN advertisements a ON a.id = e.advertisement_id
            WHERE e.created_at BETWEEN ? AND ?{$scope}", array_merge($p->range(), $sb));

        return [
            'impressions'     => (int) $r['imp'],
            'plays'           => (int) $r['plays'],
            'completions'     => (int) $r['comps'],
            'completion_rate' => $this->pct((int) $r['comps'], (int) $r['plays']),
            'play_time'       => (int) $r['secs'],
            'matches_reached' => (int) $r['matches'],
            'active_ads'      => (int) $r['ads'],
        ];
    }

    protected function sections(ReportContext $c): array
    {
        $p = $c->period;
        [$scope, $sb] = $this->scope($c);
        $b = array_merge($p->range(), $sb);
        $from = "FROM ad_events e JOIN advertisements a ON a.id = e.advertisement_id WHERE e.created_at BETWEEN ? AND ?{$scope}";

        $imp = $plays = $comps = [];
        foreach ($this->rows("SELECT DATE(e.created_at) AS d, e.event_type AS t, COUNT(*) AS v {$from} GROUP BY DATE(e.created_at), e.event_type", $b) as $r) {
            $d = substr((string) $r['d'], 0, 10);
            match ($r['t']) {
                'injected'  => $imp[$d]   = (float) $r['v'],
                'played'    => $plays[$d] = (float) $r['v'],
                'completed' => $comps[$d] = (float) $r['v'],
                default     => null,
            };
        }

        $breakdown = fn (string $col, string $fallback) => $this->rows(
            "SELECT COALESCE({$col}, '{$fallback}') AS label, COUNT(*) AS total {$from} AND e.event_type = 'played' GROUP BY {$col} ORDER BY total DESC", $b);

        $byPeriod   = $breakdown('e.period', 'unknown');
        $byPlatform = $breakdown('e.platform', 'unknown');
        $byType     = $breakdown('a.file_type', 'unknown');
        $byCampaign = $breakdown('a.campaign_type', 'general');

        $top = $this->rows("SELECT a.id AS id, a.title AS title, a.file_type AS file_type, a.price AS price,
                COALESCE(SUM(CASE WHEN e.event_type = 'injected' THEN 1 ELSE 0 END),0) AS imp,
                COALESCE(SUM(CASE WHEN e.event_type = 'played' THEN 1 ELSE 0 END),0) AS plays,
                COALESCE(SUM(CASE WHEN e.event_type = 'completed' THEN 1 ELSE 0 END),0) AS comps,
                COUNT(DISTINCT e.match_id) AS matches
            {$from} GROUP BY a.id, a.title, a.file_type, a.price ORDER BY plays DESC, imp DESC LIMIT 10", $b);

        $money = $c->isAdmin || $c->isAdvertiser;
        $columns = [
            $this->col('ad', 'Ad'), $this->col('type', 'Type'), $this->col('impressions', 'Impressions', 'number'),
            $this->col('plays', 'Plays', 'number'), $this->col('rate', 'Completion', 'percent'), $this->col('matches', 'Matches', 'number'),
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
                $this->trend('delivery_trend', 'Delivery', 'number', [
                    $this->series('impressions', 'Impressions', $p->bucketize($imp)),
                    $this->series('plays', 'Plays', $p->bucketize($plays)),
                    $this->series('completions', 'Completed', $p->bucketize($comps)),
                ]),
                $this->trend('completion_trend', 'Completion rate', 'percent', [
                    $this->series('rate', 'Completion rate', $p->ratio($comps, $plays, 100)),
                ]),
            ],
            'breakdowns' => array_values(array_filter([
                $this->breakdown('by_slot', 'Plays by ad slot', 'number', $named($byPeriod)),
                $this->breakdown('by_platform', 'Plays by platform', 'number', $named($byPlatform)),
                $this->breakdown('by_type', 'Plays by ad format', 'number', $named($byType)),
                $this->breakdown('by_campaign', 'Plays by campaign type', 'number',
                    $named($byCampaign, fn ($l) => $l === 'bid' ? 'Slot bids' : 'Standard campaigns')),
                $this->breakdown('ads_by_status', 'Ads by status (now)', 'number', $named($statusBreakdown)),
            ], fn ($x) => $x['rows'] !== [])),
            'tables' => [
                $this->table('top_ads', 'Top ads', $columns, array_map(function ($r) use ($money) {
                    $row = [
                        'ad' => $r['title'], 'type' => $this->nice($r['file_type']), 'impressions' => (int) $r['imp'], 'plays' => (int) $r['plays'],
                        'rate' => $this->pct((int) $r['comps'], (int) $r['plays']), 'matches' => (int) $r['matches'],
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
