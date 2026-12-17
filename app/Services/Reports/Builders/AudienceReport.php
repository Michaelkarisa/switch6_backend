<?php

namespace App\Services\Reports\Builders;

use App\Services\Reports\AbstractReport;
use App\Services\Reports\ReportContext;
use App\Services\Reports\ReportPeriod;

/**
 * Who watched: audience size over time, by platform and by point in the match, and the most watched matches.
 * Audience for a match = the highest sample on each platform, added together.
 */
class AudienceReport extends AbstractReport
{
    /** @var array<string,array<int,array<string,mixed>>> */
    private array $memo = [];

    public function key(): string { return 'audience'; }

    public function title(): string { return 'Audience report'; }

    public function description(): string
    {
        return 'How many people watched, on which platforms, and when during a match the audience peaks.';
    }

    public function roles(): array { return ['admin', 'broadcaster']; }

    public function adminScopes(): array { return ['content']; }

    protected function kpiDefs(ReportContext $c): array
    {
        return [
            $this->kpi('total_viewers', 'Total audience'),
            $this->kpi('matches', 'Matches with an audience'),
            $this->kpi('avg_viewers', 'Average per match'),
            $this->kpi('peak_match', 'Biggest match audience'),
        ];
    }

    /** @return array<int,array<string,mixed>> one row per (match, platform) */
    private function samples(ReportPeriod $p, ReportContext $c): array
    {
        $key = $p->startSql() . $p->endSql() . $c->userId;
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        [$scope, $sb] = $c->matchScope();

        return $this->memo[$key] = $this->rows("SELECT v.match_id AS match_id, v.platform AS platform, MAX(v.view_count) AS peak, MIN(DATE(v.created_at)) AS d
            FROM match_views v JOIN matches m ON m.id = v.match_id
            WHERE m.deleted_at IS NULL AND v.metric = 'concurrent' AND v.created_at BETWEEN ? AND ?{$scope}
            GROUP BY v.match_id, v.platform", array_merge($p->range(), $sb));
    }

    /** @return array<string,array{total:int,day:string}> */
    private function perMatch(array $samples): array
    {
        $out = [];
        foreach ($samples as $r) {
            $id = $r['match_id'];
            $d = substr((string) $r['d'], 0, 10);
            $out[$id] ??= ['total' => 0, 'day' => $d];
            $out[$id]['total'] += (int) $r['peak'];
            if ($d < $out[$id]['day']) {
                $out[$id]['day'] = $d;
            }
        }

        return $out;
    }

    protected function kpis(ReportPeriod $p, ReportContext $c): array
    {
        $per = array_filter($this->perMatch($this->samples($p, $c)), fn ($m) => $m['total'] > 0);
        $total = array_sum(array_column($per, 'total'));

        return [
            'total_viewers' => $total,
            'matches'       => count($per),
            'avg_viewers'   => $this->div($total, count($per)),
            'peak_match'    => $per ? max(array_column($per, 'total')) : 0,
        ];
    }

    protected function sections(ReportContext $c): array
    {
        $p = $c->period;
        $samples = $this->samples($p, $c);
        $per = array_filter($this->perMatch($samples), fn ($m) => $m['total'] > 0);

        $viewers = $count = [];
        foreach ($per as $m) {
            $viewers[$m['day']] = ($viewers[$m['day']] ?? 0) + $m['total'];
            $count[$m['day']]   = ($count[$m['day']] ?? 0) + 1;
        }

        $platforms = [];
        foreach ($samples as $r) {
            $k = $this->nice($r['platform']);
            $platforms[$k] = ($platforms[$k] ?? 0) + (int) $r['peak'];
        }
        arsort($platforms);

        [$scope, $sb] = $c->matchScope();
        $bands = $this->rows("SELECT CASE WHEN v.minute <= 15 THEN 1 WHEN v.minute <= 30 THEN 2 WHEN v.minute <= 45 THEN 3
                WHEN v.minute <= 60 THEN 4 WHEN v.minute <= 75 THEN 5 WHEN v.minute <= 90 THEN 6 ELSE 7 END AS band,
                AVG(v.view_count) AS avg_views
            FROM match_views v JOIN matches m ON m.id = v.match_id
            WHERE m.deleted_at IS NULL AND v.metric = 'concurrent' AND v.created_at BETWEEN ? AND ?{$scope}
            GROUP BY CASE WHEN v.minute <= 15 THEN 1 WHEN v.minute <= 30 THEN 2 WHEN v.minute <= 45 THEN 3
                WHEN v.minute <= 60 THEN 4 WHEN v.minute <= 75 THEN 5 WHEN v.minute <= 90 THEN 6 ELSE 7 END
            ORDER BY band", array_merge($p->range(), $sb));
        $labels = [1 => "0–15'", 2 => "16–30'", 3 => "31–45'", 4 => "46–60'", 5 => "61–75'", 6 => "76–90'", 7 => "90+'"];

        uasort($per, fn ($a, $b) => $b['total'] <=> $a['total']);
        $topIds = array_slice(array_keys($per), 0, 10);
        $top = [];
        if ($topIds) {
            $info = [];
            foreach ($this->rows('SELECT m.id AS id, m.match_date AS match_date, hc.name AS home, ac.name AS away, l.name AS league
                FROM matches m LEFT JOIN clubs hc ON hc.id = m.home_club_id LEFT JOIN clubs ac ON ac.id = m.away_club_id
                LEFT JOIN leagues l ON l.id = m.league_id WHERE m.id IN (' . $this->marks($topIds) . ')', $topIds) as $r) {
                $info[$r['id']] = $r;
            }
            foreach ($topIds as $id) {
                $r = $info[$id] ?? null;
                $top[] = [
                    'match' => $r ? $this->label($r['home'], $r['away']) : 'Match', 'league' => $r['league'] ?? null,
                    'date' => $r['match_date'] ?? null, 'viewers' => $per[$id]['total'],
                ];
            }
        }

        $highlights = [];
        $sum = array_sum($platforms);
        if ($sum > 0) {
            $name = array_key_first($platforms);
            $highlights[] = sprintf('%s brought %s%% of the audience.', $name, $this->pct($platforms[$name], $sum));
        }
        if ($bands) {
            $best = $bands[0];
            foreach ($bands as $b) {
                if ((float) $b['avg_views'] > (float) $best['avg_views']) {
                    $best = $b;
                }
            }
            $highlights[] = sprintf('The live audience is usually largest around minute %s.', $labels[(int) $best['band']]);
        }

        return [
            'trends' => [
                $this->trend('audience_trend', 'Audience', 'number', [$this->series('viewers', 'Viewers', $p->bucketize($viewers))]),
                $this->trend('matches_trend', 'Matches with an audience', 'number', [$this->series('matches', 'Matches', $p->bucketize($count))], 'bar'),
            ],
            'breakdowns' => array_values(array_filter([
                $this->breakdown('by_platform', 'Audience by platform', 'number',
                    array_map(fn ($k, $v) => ['label' => $k, 'value' => $v], array_keys($platforms), array_values($platforms))),
                $this->breakdown('by_minute', 'Average live audience by match minute', 'number',
                    array_map(fn ($r) => ['label' => $labels[(int) $r['band']], 'value' => round((float) $r['avg_views'])], $bands)),
            ], fn ($x) => $x['rows'] !== [])),
            'tables' => [
                $this->table('top_matches', 'Most watched matches', [
                    $this->col('match', 'Match'), $this->col('league', 'League'), $this->col('date', 'Date', 'date'), $this->col('viewers', 'Audience', 'number'),
                ], $top),
            ],
            'highlights' => $highlights,
        ];
    }
}
