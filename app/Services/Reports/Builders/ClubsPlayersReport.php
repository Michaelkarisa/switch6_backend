<?php

namespace App\Services\Reports\Builders;

use App\Services\Reports\AbstractReport;
use App\Services\Reports\ReportContext;
use App\Services\Reports\ReportPeriod;

/**
 * Content admins: the clubs and players on the platform: how many, how fast they are growing, who is active,
 * who scores, and which records are incomplete. No money figures.
 */
class ClubsPlayersReport extends AbstractReport
{
    public function key(): string { return 'clubs_players'; }

    public function title(): string { return 'Clubs and players'; }

    public function description(): string
    {
        return 'Every club and player: growth, activity, top scorers and records that need completing.';
    }

    public function roles(): array { return ['admin']; }

    public function adminScopes(): array { return ['content']; }

    protected function kpiDefs(ReportContext $c): array
    {
        return [
            $this->kpi('new_clubs', 'New clubs'),
            $this->kpi('new_players', 'New players'),
            $this->kpi('active_clubs', 'Clubs that played'),
            $this->kpi('matches', 'Matches played'),
            $this->kpi('goals', 'Goals scored'),
        ];
    }

    protected function kpis(ReportPeriod $p, ReportContext $c): array
    {
        $b = $p->range();
        $n = fn (string $sql, ?array $bind = null) => (int) ($this->one($sql, $bind ?? $b)['n'] ?? 0);

        return [
            'new_clubs'    => $n('SELECT COUNT(*) AS n FROM clubs WHERE deleted_at IS NULL AND created_at BETWEEN ? AND ?'),
            'new_players'  => $n('SELECT COUNT(*) AS n FROM players WHERE deleted_at IS NULL AND created_at BETWEEN ? AND ?'),
            'active_clubs' => $n('SELECT COUNT(*) AS n FROM (
                    SELECT home_club_id AS c FROM matches WHERE deleted_at IS NULL AND status = \'completed\' AND match_date BETWEEN ? AND ?
                    UNION
                    SELECT away_club_id AS c FROM matches WHERE deleted_at IS NULL AND status = \'completed\' AND match_date BETWEEN ? AND ?
                ) t WHERE c IS NOT NULL', array_merge($b, $b)),
            'matches'      => $n('SELECT COUNT(*) AS n FROM matches WHERE deleted_at IS NULL AND status = \'completed\' AND match_date BETWEEN ? AND ?'),
            'goals'        => $n('SELECT COUNT(*) AS n FROM scorers s JOIN matches m ON m.id = s.match_id
                WHERE m.deleted_at IS NULL AND s.goal_type <> \'own_goal\' AND m.match_date BETWEEN ? AND ?'),
        ];
    }

    protected function sections(ReportContext $c): array
    {
        $p = $c->period;
        $b = $p->range();

        $newClubs   = $this->daily('SELECT DATE(created_at) AS d, COUNT(*) AS v FROM clubs WHERE deleted_at IS NULL AND created_at BETWEEN ? AND ? GROUP BY DATE(created_at)', $b);
        $newPlayers = $this->daily('SELECT DATE(created_at) AS d, COUNT(*) AS v FROM players WHERE deleted_at IS NULL AND created_at BETWEEN ? AND ? GROUP BY DATE(created_at)', $b);

        $named = fn (array $rows) => array_map(fn ($r) => ['label' => $this->nice($r['label'], 'Not set'), 'value' => (int) $r['total']], $rows);

        $byPosition = $this->rows('SELECT position AS label, COUNT(*) AS total FROM players WHERE deleted_at IS NULL GROUP BY position ORDER BY total DESC LIMIT 12');
        $byCity     = $this->rows('SELECT city AS label, COUNT(*) AS total FROM clubs WHERE deleted_at IS NULL AND city IS NOT NULL AND city <> \'\' GROUP BY city ORDER BY total DESC LIMIT 10');

        $scorers = $this->rows('SELECT p.name AS player, c.name AS club, COUNT(*) AS goals
            FROM scorers s JOIN matches m ON m.id = s.match_id JOIN players p ON p.id = s.player_id LEFT JOIN clubs c ON c.id = s.club_id
            WHERE m.deleted_at IS NULL AND s.goal_type <> \'own_goal\' AND m.match_date BETWEEN ? AND ?
            GROUP BY p.id, p.name, c.name ORDER BY goals DESC, p.name LIMIT 10', $b);

        $activeClubs = $this->rows('SELECT c.name AS club, COUNT(*) AS played FROM (
                SELECT home_club_id AS cid FROM matches WHERE deleted_at IS NULL AND status = \'completed\' AND match_date BETWEEN ? AND ?
                UNION ALL
                SELECT away_club_id AS cid FROM matches WHERE deleted_at IS NULL AND status = \'completed\' AND match_date BETWEEN ? AND ?
            ) t JOIN clubs c ON c.id = t.cid GROUP BY c.id, c.name ORDER BY played DESC, c.name LIMIT 10', array_merge($b, $b));

        $incomplete = $this->rows('SELECT c.name AS club, c.city, (c.logo_url IS NULL OR c.logo_url = \'\') AS no_logo,
                (SELECT COUNT(*) FROM players p WHERE p.club_id = c.id AND p.deleted_at IS NULL) AS players
            FROM clubs c WHERE c.deleted_at IS NULL
              AND ((c.logo_url IS NULL OR c.logo_url = \'\') OR NOT EXISTS (SELECT 1 FROM players p WHERE p.club_id = c.id AND p.deleted_at IS NULL))
            ORDER BY players ASC, c.name LIMIT 15');

        $clubs   = (int) ($this->one('SELECT COUNT(*) AS n FROM clubs WHERE deleted_at IS NULL')['n'] ?? 0);
        $players = (int) ($this->one('SELECT COUNT(*) AS n FROM players WHERE deleted_at IS NULL')['n'] ?? 0);
        $noLogo  = (int) ($this->one("SELECT COUNT(*) AS n FROM clubs WHERE deleted_at IS NULL AND (logo_url IS NULL OR logo_url = '')")['n'] ?? 0);
        $empty   = (int) ($this->one('SELECT COUNT(*) AS n FROM clubs c WHERE c.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM players p WHERE p.club_id = c.id AND p.deleted_at IS NULL)')['n'] ?? 0);

        $highlights = [sprintf('%s clubs and %s players are on the platform.', number_format($clubs), number_format($players))];
        if ($noLogo > 0) $highlights[] = sprintf('%s club%s no logo.', number_format($noLogo), $noLogo === 1 ? ' has' : 's have');
        if ($empty > 0)  $highlights[] = sprintf('%s club%s no players yet.', number_format($empty), $empty === 1 ? ' has' : 's have');

        return [
            'trends' => [
                $this->trend('growth_trend', 'New clubs and players', 'number', [
                    $this->series('clubs', 'New clubs', $p->bucketize($newClubs)),
                    $this->series('players', 'New players', $p->bucketize($newPlayers)),
                ]),
            ],
            'breakdowns' => array_values(array_filter([
                $this->breakdown('players_by_position', 'Players by position (now)', 'number', $named($byPosition)),
                $this->breakdown('clubs_by_city', 'Clubs by city (now)', 'number', $named($byCity)),
            ], fn ($x) => $x['rows'] !== [])),
            'tables' => [
                $this->table('top_scorers', 'Top scorers in this period', [$this->col('player', 'Player'), $this->col('club', 'Club'), $this->col('goals', 'Goals', 'number')],
                    array_map(fn ($r) => ['player' => $r['player'], 'club' => $r['club'] ?? '—', 'goals' => (int) $r['goals']], $scorers)),
                $this->table('active_clubs', 'Most active clubs in this period', [$this->col('club', 'Club'), $this->col('played', 'Matches played', 'number')],
                    array_map(fn ($r) => ['club' => $r['club'], 'played' => (int) $r['played']], $activeClubs)),
                $this->table('incomplete_clubs', 'Clubs that need completing', [$this->col('club', 'Club'), $this->col('city', 'City'), $this->col('logo', 'Logo'), $this->col('players', 'Players', 'number')],
                    array_map(fn ($r) => ['club' => $r['club'], 'city' => $r['city'] ?? '—', 'logo' => ((int) $r['no_logo']) ? 'Missing' : 'Yes', 'players' => (int) $r['players']], $incomplete)),
            ],
            'highlights' => $highlights,
        ];
    }
}
