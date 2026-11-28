<?php

namespace App\Services\Reports\Builders;

use App\Services\Reports\AbstractReport;
use App\Services\Reports\ReportContext;
use App\Services\Reports\ReportPeriod;

/**
 * How leagues are performing: how many matches went ahead, goals, results, discipline, and (for one league) the
 * table and top scorers. Admins see every league; broadcasters see matches they authored.
 */
class LeaguePerformanceReport extends AbstractReport
{
    public function key(): string { return 'league'; }

    public function title(): string { return 'League performance'; }

    public function description(): string
    {
        return 'Matches played, goals, results and discipline by league, with the table and top scorers for a single league.';
    }

    public function roles(): array { return ['admin', 'broadcaster']; }

    public function adminScopes(): array { return ['content']; }

    /**
     * League totals count each real league match once. Platform-wide (admins) that is the league's fixture plus any match
     * that isn't linked to one; the broadcasters' linked matches are already represented by the fixture's averaged score.
     * A broadcaster sees only their own streamed matches.
     */
    protected function matchWhere(ReportPeriod $p, ReportContext $c, string $m = 'm'): array
    {
        if (! $c->isAdmin) {
            return parent::matchWhere($p, $c, $m);
        }
        [$league, $leagueB] = $c->leagueFilter($m);

        return [
            "{$m}.deleted_at IS NULL AND {$m}.league_match_id IS NULL AND {$m}.match_date BETWEEN ? AND ?{$league}",
            array_merge($p->range(), $leagueB),
        ];
    }

    public function supportsLeagueFilter(): bool { return true; }

    protected function kpiDefs(ReportContext $c): array
    {
        return [
            $this->kpi('leagues', 'Leagues with matches'),
            $this->kpi('matches', 'Matches'),
            $this->kpi('completion_rate', 'Matches that went ahead', 'percent'),
            $this->kpi('goals', 'Goals'),
            $this->kpi('goals_per_match', 'Goals per match', 'decimal'),
            $this->kpi('home_win_rate', 'Home win rate', 'percent', 'neutral'),
            $this->kpi('draw_rate', 'Draw rate', 'percent', 'neutral'),
            $this->kpi('cards_per_match', 'Cards per match', 'decimal', 'neutral'),
        ];
    }

    /** @return array<string,mixed> raw match counts for the period */
    private function counts(ReportPeriod $p, ReportContext $c): array
    {
        [$where, $b] = $this->matchWhere($p, $c);
        $done = self::DONE;

        return $this->one("SELECT COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN m.status IN {$done} THEN 1 ELSE 0 END),0) AS done,
                COALESCE(SUM(CASE WHEN m.status = 'cancelled' THEN 1 ELSE 0 END),0) AS cancelled,
                COALESCE(SUM(CASE WHEN m.status IN {$done} THEN m.home_score + m.away_score ELSE 0 END),0) AS goals,
                COALESCE(SUM(CASE WHEN m.status IN {$done} AND m.home_score > m.away_score THEN 1 ELSE 0 END),0) AS hw,
                COALESCE(SUM(CASE WHEN m.status IN {$done} AND m.home_score = m.away_score THEN 1 ELSE 0 END),0) AS dr,
                COUNT(DISTINCT m.league_id) AS leagues
            FROM matches m WHERE {$where}", $b);
    }

    protected function kpis(ReportPeriod $p, ReportContext $c): array
    {
        [$where, $b] = $this->matchWhere($p, $c);
        [$ew, $eb] = parent::matchWhere($p, $c);   // cards and goals are recorded on the broadcasters' matches, so count those
        $r = $this->counts($p, $c);

        $cards = $this->one("SELECT COUNT(*) AS n FROM player_cards pc JOIN matches m ON m.id = pc.match_id
            WHERE pc.deleted_at IS NULL AND LOWER(pc.card) <> 'none' AND {$ew}", $eb);

        $total = (int) $r['total'];
        $played = (int) $r['done'];

        return [
            'leagues'         => (int) $r['leagues'],
            'matches'         => $total,
            'completion_rate' => $this->pct($played, $played + (int) $r['cancelled']),
            'goals'           => (int) $r['goals'],
            'goals_per_match' => $this->div((int) $r['goals'], $played),
            'home_win_rate'   => $this->pct((int) $r['hw'], $played),
            'draw_rate'       => $this->pct((int) $r['dr'], $played),
            'cards_per_match' => $this->div((int) $cards['n'], $played),
        ];
    }

    protected function sections(ReportContext $c): array
    {
        $p = $c->period;
        [$where, $b] = $this->matchWhere($p, $c);
        [$ew, $eb] = parent::matchWhere($p, $c);   // cards and goals are recorded on the broadcasters' matches, so count those
        $done = self::DONE;

        // Trends (by match date)
        $perDay = $this->rows("SELECT DATE(m.match_date) AS d, COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN m.status IN {$done} THEN 1 ELSE 0 END),0) AS done,
                COALESCE(SUM(CASE WHEN m.status IN {$done} THEN m.home_score + m.away_score ELSE 0 END),0) AS goals
            FROM matches m WHERE {$where} GROUP BY DATE(m.match_date)", $b);
        $matches = $played = $goals = [];
        foreach ($perDay as $r) {
            $d = substr((string) $r['d'], 0, 10);
            $matches[$d] = (float) $r['total'];
            $played[$d]  = (float) $r['done'];
            $goals[$d]   = (float) $r['goals'];
        }

        // Results and statuses
        $cnt     = $this->counts($p, $c);
        $playedN = (int) $cnt['done'];
        $hw      = (int) $cnt['hw'];
        $dr      = (int) $cnt['dr'];
        $results = $playedN > 0 ? [
            ['label' => 'Home wins', 'value' => $hw],
            ['label' => 'Draws', 'value' => $dr],
            ['label' => 'Away wins', 'value' => max(0, $playedN - $hw - $dr)],
        ] : [];

        $byStatus = $this->rows("SELECT m.status AS label, COUNT(*) AS total FROM matches m WHERE {$where} GROUP BY m.status ORDER BY total DESC", $b);

        $cardRows = $this->one("SELECT COALESCE(SUM(CASE WHEN LOWER(pc.card) LIKE 'yellow%' THEN 1 ELSE 0 END),0) AS yellow,
                COALESCE(SUM(CASE WHEN LOWER(pc.card) LIKE 'red%' THEN 1 ELSE 0 END),0) AS red
            FROM player_cards pc JOIN matches m ON m.id = pc.match_id WHERE pc.deleted_at IS NULL AND {$ew}", $eb);

        // League table
        $leagueRows = $this->rows("SELECT m.league_id AS league_id, COALESCE(l.name, 'No league') AS league, COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN m.status IN {$done} THEN 1 ELSE 0 END),0) AS done,
                COALESCE(SUM(CASE WHEN m.status IN {$done} THEN m.home_score + m.away_score ELSE 0 END),0) AS goals,
                COALESCE(SUM(CASE WHEN m.status IN {$done} AND m.home_score > m.away_score THEN 1 ELSE 0 END),0) AS hw,
                COALESCE(SUM(CASE WHEN m.status IN {$done} AND m.home_score = m.away_score THEN 1 ELSE 0 END),0) AS dr,
                COALESCE(SUM(CASE WHEN m.status IN {$done} AND m.home_score < m.away_score THEN 1 ELSE 0 END),0) AS aw
            FROM matches m LEFT JOIN leagues l ON l.id = m.league_id
            WHERE {$where} GROUP BY m.league_id, l.name ORDER BY total DESC LIMIT 25", $b);

        $cardsBy = [];
        foreach ($this->rows("SELECT m.league_id AS league_id,
                COALESCE(SUM(CASE WHEN LOWER(pc.card) LIKE 'yellow%' THEN 1 ELSE 0 END),0) AS yellow,
                COALESCE(SUM(CASE WHEN LOWER(pc.card) LIKE 'red%' THEN 1 ELSE 0 END),0) AS red
            FROM player_cards pc JOIN matches m ON m.id = pc.match_id
            WHERE pc.deleted_at IS NULL AND {$ew} GROUP BY m.league_id", $eb) as $r) {
            $cardsBy[(string) $r['league_id']] = $r;
        }

        $leagueTable = $this->table('leagues', 'Leagues', [
            $this->col('league', 'League'), $this->col('matches', 'Matches', 'number'), $this->col('played', 'Played', 'number'),
            $this->col('goals', 'Goals', 'number'), $this->col('gpm', 'Goals / match', 'decimal'),
            $this->col('home_wins', 'Home wins', 'number'), $this->col('draws', 'Draws', 'number'), $this->col('away_wins', 'Away wins', 'number'),
            $this->col('yellow', 'Yellow', 'number'), $this->col('red', 'Red', 'number'),
        ], array_map(function ($r) use ($cardsBy) {
            $cd = $cardsBy[(string) $r['league_id']] ?? ['yellow' => 0, 'red' => 0];

            return [
                'league' => $r['league'], 'matches' => (int) $r['total'], 'played' => (int) $r['done'], 'goals' => (int) $r['goals'],
                'gpm' => $this->div((int) $r['goals'], (int) $r['done']),
                'home_wins' => (int) $r['hw'], 'draws' => (int) $r['dr'], 'away_wins' => (int) $r['aw'],
                'yellow' => (int) $cd['yellow'], 'red' => (int) $cd['red'],
            ];
        }, $leagueRows));

        $tables = [$leagueTable];
        if ($c->leagueId) {
            $tables = array_merge([$this->standings($where, $b)], [$this->topScorers($ew, $eb)], $tables);
        }

        $highlights = [];
        if ($leagueRows) {
            $busiest = $leagueRows[0];
            $highlights[] = sprintf('%s had the most matches (%d).', $busiest['league'], (int) $busiest['total']);
            $scoring = array_filter($leagueRows, fn ($r) => (int) $r['done'] >= 3);
            usort($scoring, fn ($a, $b2) => $this->div((int) $b2['goals'], (int) $b2['done']) <=> $this->div((int) $a['goals'], (int) $a['done']));
            if ($scoring) {
                $top = $scoring[0];
                $highlights[] = sprintf('%s is the highest scoring league at %s goals per match.', $top['league'], $this->div((int) $top['goals'], (int) $top['done']));
            }
        }

        return [
            'trends' => [
                $this->trend('matches_trend', 'Matches', 'number', [
                    $this->series('matches', 'Scheduled', $p->bucketize($matches)),
                    $this->series('played', 'Played', $p->bucketize($played)),
                ], 'bar'),
                $this->trend('goals_trend', 'Goals per match', 'decimal', [
                    $this->series('gpm', 'Goals per match', $p->ratio($goals, $played)),
                ]),
            ],
            'breakdowns' => array_values(array_filter([
                $this->breakdown('results', 'Results', 'number', $results),
                $this->breakdown('status', 'Matches by status', 'number',
                    array_map(fn ($r) => ['label' => $this->nice($r['label']), 'value' => $r['total']], $byStatus)),
                $this->breakdown('cards', 'Cards shown', 'number', array_values(array_filter([
                    ['label' => 'Yellow', 'value' => (int) $cardRows['yellow']],
                    ['label' => 'Red', 'value' => (int) $cardRows['red']],
                ], fn ($x) => $x['value'] > 0))),
            ], fn ($b2) => $b2['rows'] !== [])),
            'tables'     => $tables,
            'highlights' => $highlights,
            'options'    => ['leagues' => $this->leagueOptions($c)],
        ];
    }

    /** @return array<string,mixed> */
    private function standings(string $where, array $b): array
    {
        $done = self::DONE;
        $rows = $this->rows("SELECT m.home_club_id AS hid, hc.name AS hname, m.away_club_id AS aid, ac.name AS aname,
                m.home_score AS hs, m.away_score AS aws
            FROM matches m
            LEFT JOIN clubs hc ON hc.id = m.home_club_id
            LEFT JOIN clubs ac ON ac.id = m.away_club_id
            WHERE {$where} AND m.status IN {$done}", $b);

        $t = [];
        $add = function (?string $id, ?string $name, int $gf, int $ga) use (&$t) {
            if (! $id) {
                return;
            }
            $t[$id] ??= ['club' => $name ?: 'Unknown', 'p' => 0, 'w' => 0, 'd' => 0, 'l' => 0, 'gf' => 0, 'ga' => 0];
            $t[$id]['p']++;
            $t[$id]['gf'] += $gf;
            $t[$id]['ga'] += $ga;
            $gf > $ga ? $t[$id]['w']++ : ($gf === $ga ? $t[$id]['d']++ : $t[$id]['l']++);
        };
        foreach ($rows as $r) {
            $add($r['hid'], $r['hname'], (int) $r['hs'], (int) $r['aws']);
            $add($r['aid'], $r['aname'], (int) $r['aws'], (int) $r['hs']);
        }

        $list = array_map(fn ($x) => $x + ['gd' => $x['gf'] - $x['ga'], 'pts' => $x['w'] * 3 + $x['d']], array_values($t));
        usort($list, fn ($a, $b2) => [$b2['pts'], $b2['gd'], $b2['gf'], $a['club']] <=> [$a['pts'], $a['gd'], $a['gf'], $b2['club']]);
        foreach ($list as $i => &$row) {
            $row = ['pos' => $i + 1] + $row;
        }
        unset($row);

        return $this->table('standings', 'League table (this period)', [
            $this->col('pos', '#', 'number'), $this->col('club', 'Club'), $this->col('p', 'P', 'number'), $this->col('w', 'W', 'number'),
            $this->col('d', 'D', 'number'), $this->col('l', 'L', 'number'), $this->col('gf', 'GF', 'number'), $this->col('ga', 'GA', 'number'),
            $this->col('gd', 'GD', 'number'), $this->col('pts', 'Pts', 'number'),
        ], $list);
    }

    /** @return array<string,mixed> */
    private function topScorers(string $where, array $b): array
    {
        $rows = $this->rows("SELECT pl.name AS player, cl.name AS club, COUNT(*) AS goals
            FROM scorers s
            JOIN matches m ON m.id = s.match_id
            JOIN players pl ON pl.id = s.player_id
            LEFT JOIN clubs cl ON cl.id = s.club_id
            WHERE {$where} AND LOWER(COALESCE(s.goal_type, 'regular')) NOT LIKE 'own%'
            GROUP BY pl.id, pl.name, cl.name ORDER BY goals DESC, pl.name ASC LIMIT 10", $b);

        return $this->table('top_scorers', 'Top scorers', [
            $this->col('player', 'Player'), $this->col('club', 'Club'), $this->col('goals', 'Goals', 'number'),
        ], array_map(fn ($r) => ['player' => $r['player'], 'club' => $r['club'], 'goals' => (int) $r['goals']], $rows));
    }

    /** Leagues this user can pick in the filter. */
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
