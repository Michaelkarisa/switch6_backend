<?php

namespace App\Services\Reports\Builders;

use App\Services\Reports\AbstractReport;
use App\Services\Reports\ReportContext;
use App\Services\Reports\ReportPeriod;
use DateTimeImmutable;

/**
 * How matches performed: did they go ahead, how many goals, how many people watched, what ads earned.
 * Admins see every match; broadcasters see matches they authored.
 */
class MatchPerformanceReport extends AbstractReport
{
    /** @var array<string,array<string,mixed>> */
    private array $memo = [];

    public function key(): string { return 'match'; }

    public function title(): string { return 'Match performance'; }

    public function description(): string
    {
        return 'Matches played and cancelled, goals and audience size, with when matches are most active. Ad earnings are shown to the people who earn them.';
    }

    public function roles(): array { return ['admin', 'broadcaster']; }

    public function adminScopes(): array { return ['content']; }

    public function supportsLeagueFilter(): bool { return true; }

    protected function kpiDefs(ReportContext $c): array
    {
        return array_values(array_filter([
            $this->kpi('matches', 'Matches'),
            $this->kpi('played', 'Played'),
            $this->kpi('cancellation_rate', 'Cancellation rate', 'percent', 'down'),
            $this->kpi('goals_per_match', 'Goals per match', 'decimal'),
            $this->kpi('total_viewers', 'Total audience'),
            $this->kpi('avg_viewers', 'Average audience per match'),
            $this->kpi('ad_plays', 'Ads played'),
            // Money is hidden from content admins: they see how matches performed, not what they earned.
            $c->canSeeMoney() ? $this->kpi('ad_revenue', $c->isAdmin ? 'Ad revenue' : 'Ad earnings', 'currency') : null,
        ]));
    }

    /** @return array<string,mixed> */
    private function facts(ReportPeriod $p, ReportContext $c): array
    {
        $key = $p->startSql() . $p->endSql() . ($c->leagueId ?? '') . $c->userId;

        return $this->memo[$key] ??= $this->load($p, $c);
    }

    /** @return array<string,mixed> */
    private function load(ReportPeriod $p, ReportContext $c): array
    {
        [$where, $b] = $this->matchWhere($p, $c);

        $rows = $this->rows("SELECT m.id AS id, m.match_date AS match_date, m.status AS status, m.home_score AS hs, m.away_score AS aws,
                hc.name AS home, ac.name AS away, l.name AS league
            FROM matches m
            LEFT JOIN clubs hc ON hc.id = m.home_club_id
            LEFT JOIN clubs ac ON ac.id = m.away_club_id
            LEFT JOIN leagues l ON l.id = m.league_id
            WHERE {$where} ORDER BY m.match_date DESC LIMIT 5000", $b);

        $done = ['completed', 'finished'];
        $played = array_values(array_filter($rows, fn ($r) => in_array($r['status'], $done, true)));

        $viewers = $this->peakViewers(array_column($rows, 'id'));

        // Ad plays in these matches, from stream events (ads are part of the stream: played or not).
        $ads = ['n' => app(\App\Services\AdPlayService::class)->plays(null, array_column($rows, 'id'))->count()];
        $rev = $this->one("SELECT COALESCE(SUM(r.gross_amount),0) AS gross, COALESCE(SUM(r.broadcaster_amount),0) AS bc
            FROM match_ad_revenues r JOIN matches m ON m.id = r.match_id WHERE r.deleted_at IS NULL AND {$where}", $b);

        return compact('rows', 'played', 'viewers', 'ads', 'rev');
    }

    protected function kpis(ReportPeriod $p, ReportContext $c): array
    {
        $f = $this->facts($p, $c);
        $rows = $f['rows'];
        $played = count($f['played']);
        $cancelled = count(array_filter($rows, fn ($r) => $r['status'] === 'cancelled'));
        $goals = array_sum(array_map(fn ($r) => (int) $r['hs'] + (int) $r['aws'], $f['played']));
        $withViews = count(array_filter($f['viewers'], fn ($v) => $v > 0));
        $total = array_sum($f['viewers']);

        return [
            'matches'           => count($rows),
            'played'            => $played,
            'cancellation_rate' => $this->pct($cancelled, $played + $cancelled),
            'goals_per_match'   => $this->div($goals, $played),
            'total_viewers'     => $total,
            'avg_viewers'       => $this->div($total, $withViews),
            'ad_plays'          => (int) $f['ads']['n'],
            'ad_revenue'        => (float) ($c->isAdmin ? $f['rev']['gross'] : $f['rev']['bc']),
        ];
    }

    protected function sections(ReportContext $c): array
    {
        $p = $c->period;
        $f = $this->facts($p, $c);
        [$where, $b] = $this->matchWhere($p, $c);

        $played = $cancelled = $goals = $views = [];
        $status = $result = $weekday = $slot = [];
        $bestViews = [];
        foreach ($f['rows'] as $r) {
            $day = substr((string) $r['match_date'], 0, 10);
            $isDone = in_array($r['status'], ['completed', 'finished'], true);
            $status[$r['status']] = ($status[$r['status']] ?? 0) + 1;

            if ($isDone) {
                $played[$day] = ($played[$day] ?? 0) + 1;
                $goals[$day]  = ($goals[$day] ?? 0) + (int) $r['hs'] + (int) $r['aws'];
                $k = (int) $r['hs'] > (int) $r['aws'] ? 'Home wins' : ((int) $r['hs'] === (int) $r['aws'] ? 'Draws' : 'Away wins');
                $result[$k] = ($result[$k] ?? 0) + 1;
            } elseif ($r['status'] === 'cancelled') {
                $cancelled[$day] = ($cancelled[$day] ?? 0) + 1;
            }

            $v = (int) ($f['viewers'][$r['id']] ?? 0);
            if ($v > 0) {
                $views[$day] = ($views[$day] ?? 0) + $v;
            }
            $bestViews[$r['id']] = $v;

            if ($r['match_date']) {
                $dt = new DateTimeImmutable((string) $r['match_date']);
                $wd = $dt->format('l');
                $weekday[$wd] = ($weekday[$wd] ?? 0) + 1;
                $h = (int) $dt->format('G');
                $sl = $h < 12 ? 'Morning (before 12:00)' : ($h < 17 ? 'Afternoon (12:00–16:59)' : ($h < 21 ? 'Evening (17:00–20:59)' : 'Night (21:00 on)'));
                $slot[$sl] = ($slot[$sl] ?? 0) + 1;
            }
        }

        $g = $this->one("SELECT
                COALESCE(SUM(CASE WHEN s.minute <= 15 THEN 1 ELSE 0 END),0) AS b1,
                COALESCE(SUM(CASE WHEN s.minute BETWEEN 16 AND 30 THEN 1 ELSE 0 END),0) AS b2,
                COALESCE(SUM(CASE WHEN s.minute BETWEEN 31 AND 45 THEN 1 ELSE 0 END),0) AS b3,
                COALESCE(SUM(CASE WHEN s.minute BETWEEN 46 AND 60 THEN 1 ELSE 0 END),0) AS b4,
                COALESCE(SUM(CASE WHEN s.minute BETWEEN 61 AND 75 THEN 1 ELSE 0 END),0) AS b5,
                COALESCE(SUM(CASE WHEN s.minute BETWEEN 76 AND 90 THEN 1 ELSE 0 END),0) AS b6,
                COALESCE(SUM(CASE WHEN s.minute > 90 THEN 1 ELSE 0 END),0) AS b7
            FROM scorers s JOIN matches m ON m.id = s.match_id WHERE {$where}", $b);
        $bands = ["0–15'", "16–30'", "31–45'", "46–60'", "61–75'", "76–90'", "90+'"];
        $goalBands = [];
        foreach ($bands as $i => $label) {
            $goalBands[] = ['label' => $label, 'value' => (int) ($g['b' . ($i + 1)] ?? 0)];
        }
        $goalBands = array_sum(array_column($goalBands, 'value')) > 0 ? $goalBands : [];

        $named = fn (array $m) => array_map(fn ($k, $v) => ['label' => $k, 'value' => $v], array_keys($m), array_values($m));
        $order = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $weekRows = [];
        foreach ($order as $d) {
            if (isset($weekday[$d])) {
                $weekRows[] = ['label' => $d, 'value' => $weekday[$d]];
            }
        }

        $byViews = $f['rows'];
        usort($byViews, fn ($a, $b2) => ($bestViews[$b2['id']] ?? 0) <=> ($bestViews[$a['id']] ?? 0));
        $topViewed = array_values(array_filter(array_slice($byViews, 0, 10), fn ($r) => ($bestViews[$r['id']] ?? 0) > 0));

        $byGoals = $f['played'];
        usort($byGoals, fn ($a, $b2) => ((int) $b2['hs'] + (int) $b2['aws']) <=> ((int) $a['hs'] + (int) $a['aws']));
        $topGoals = array_slice($byGoals, 0, 10);

        $highlights = [];
        if ($weekRows) {
            usort($weekRows, fn ($a, $b2) => $b2['value'] <=> $a['value']);
            $highlights[] = sprintf('%s is the busiest match day (%d matches).', $weekRows[0]['label'], $weekRows[0]['value']);
        }
        if ($topViewed) {
            $t = $topViewed[0];
            $highlights[] = sprintf('Most watched: %s with %s viewers.', $this->label($t['home'], $t['away']), number_format((int) $bestViews[$t['id']]));
        }
        $weekRows = [];
        foreach ($order as $d) {
            if (isset($weekday[$d])) {
                $weekRows[] = ['label' => $d, 'value' => $weekday[$d]];
            }
        }

        return [
            'trends' => [
                $this->trend('matches_trend', 'Matches', 'number', [
                    $this->series('played', 'Played', $p->bucketize($played)),
                    $this->series('cancelled', 'Cancelled', $p->bucketize($cancelled)),
                ], 'bar'),
                $this->trend('goals_trend', 'Goals per match', 'decimal', [
                    $this->series('gpm', 'Goals per match', $p->ratio($goals, $played)),
                ]),
                $this->trend('audience_trend', 'Audience', 'number', [
                    $this->series('viewers', 'Viewers', $p->bucketize($views)),
                ]),
            ],
            'breakdowns' => array_values(array_filter([
                $this->breakdown('status', 'Matches by status', 'number',
                    array_map(fn ($k, $v) => ['label' => $this->nice($k), 'value' => $v], array_keys($status), array_values($status))),
                $this->breakdown('results', 'Results', 'number', $named($result)),
                $this->breakdown('goal_minutes', 'When goals are scored', 'number', $goalBands),
                $this->breakdown('weekday', 'Matches by day of the week', 'number', $weekRows),
                $this->breakdown('kickoff', 'Matches by kick-off time', 'number', $named($slot)),
            ], fn ($x) => $x['rows'] !== [])),
            'tables' => [
                $this->table('most_watched', 'Most watched matches', [
                    $this->col('match', 'Match'), $this->col('league', 'League'), $this->col('date', 'Date', 'date'), $this->col('viewers', 'Peak viewers', 'number'),
                ], array_map(fn ($r) => [
                    'match' => $this->label($r['home'], $r['away']), 'league' => $r['league'], 'date' => $r['match_date'], 'viewers' => (int) $bestViews[$r['id']],
                ], $topViewed)),
                $this->table('highest_scoring', 'Highest scoring matches', [
                    $this->col('match', 'Match'), $this->col('league', 'League'), $this->col('date', 'Date', 'date'),
                    $this->col('score', 'Score'), $this->col('goals', 'Goals', 'number'),
                ], array_map(fn ($r) => [
                    'match' => $this->label($r['home'], $r['away']), 'league' => $r['league'], 'date' => $r['match_date'],
                    'score' => (int) $r['hs'] . ' – ' . (int) $r['aws'], 'goals' => (int) $r['hs'] + (int) $r['aws'],
                ], $topGoals)),
            ],
            'highlights' => $highlights,
            'options'    => ['leagues' => $this->leagueOptions($c)],
        ];
    }

    private function leagueOptions(ReportContext $c): array
    {
        if ($c->isAdmin) {
            $rows = $this->rows('SELECT id, name FROM leagues WHERE deleted_at IS NULL ORDER BY name LIMIT 200');
        } else {
            $rows = $this->rows('SELECT l.id AS id, l.name AS name FROM leagues l
                WHERE l.deleted_at IS NULL AND (l.author_id = ? OR EXISTS (
                    SELECT 1 FROM matches mm WHERE mm.league_id = l.id AND mm.author_id = ? AND mm.deleted_at IS NULL))
                ORDER BY l.name LIMIT 200', [$c->userId, $c->userId]);
        }

        return array_map(fn ($r) => ['id' => $r['id'], 'name' => $r['name'] ?: 'Unnamed league'], $rows);
    }
}
