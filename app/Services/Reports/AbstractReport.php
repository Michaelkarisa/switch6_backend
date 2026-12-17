<?php

namespace App\Services\Reports;

use Illuminate\Support\Facades\DB;

/**
 * Base class for every report. A report is built from:
 *   • summary     KPI cards, each compared with the previous period of the same length
 *   • trends      time series (bucketed by day / week / month)
 *   • breakdowns  how a total splits up (by type, status, platform…)
 *   • tables      ranked rows (top matches, league table…)
 *   • highlights  a few plain-English observations
 *
 * All queries are plain, portable SQL (DATE(), CASE, COALESCE; soft-deleted rows filtered explicitly), so they run the
 * same on MySQL, PostgreSQL and SQLite, and a report never loads Eloquent models just to add them up.
 */
abstract class AbstractReport
{
    /** Match statuses that count as "played". */
    protected const DONE = "('completed','finished')";

    abstract public function key(): string;

    abstract public function title(): string;

    abstract public function description(): string;

    /** Roles that may run it: any of 'admin', 'broadcaster', 'advertiser'. */
    abstract public function roles(): array;

    /**
     * Which admin panels may run it: 'finance' and/or 'content'. Super admins always may.
     * Content admins never see money reports and finance admins never see match or league performance.
     * @return list<string>
     */
    public function adminScopes(): array
    {
        return [];
    }

    /** Whether the report can be narrowed to one league (the UI then shows a league picker). */
    public function supportsLeagueFilter(): bool
    {
        return false;
    }

    /** @return list<array{key:string,label:string,format:string,better:string}>  better: up | down | neutral */
    abstract protected function kpiDefs(ReportContext $c): array;

    /** @return array<string,int|float|null> KPI key => value for $p */
    abstract protected function kpis(ReportPeriod $p, ReportContext $c): array;

    /** @return array{trends?:array,breakdowns?:array,tables?:array,highlights?:array,options?:array} */
    abstract protected function sections(ReportContext $c): array;

    public function allowedFor(ReportContext $c): bool
    {
        return ($c->isAdmin && in_array('admin', $this->roles(), true) && $this->adminAllowed($c))
            || ($c->isBroadcaster && in_array('broadcaster', $this->roles(), true))
            || ($c->isAdvertiser && in_array('advertiser', $this->roles(), true));
    }

    private function adminAllowed(ReportContext $c): bool
    {
        if ($c->isSuperAdmin) {
            return true;
        }
        $scopes = $this->adminScopes();

        return ($c->isFinanceAdmin && in_array('finance', $scopes, true))
            || ($c->isContentAdmin && in_array('content', $scopes, true));
    }

    public function build(ReportContext $c): array
    {
        $current  = $this->kpis($c->period, $c);
        $previous = $this->kpis($c->period->previous(), $c);

        $summary = [];
        foreach ($this->kpiDefs($c) as $def) {
            $summary[] = $this->summaryItem($def, $current[$def['key']] ?? null, $previous[$def['key']] ?? null);
        }

        $sections = $this->sections($c);

        return [
            'type'         => $this->key(),
            'title'        => $this->title(),
            'description'  => $this->description(),
            'scope'        => $c->scopeLabel(),
            'period'       => $c->period->toArray(),
            'league_id'    => $c->leagueId,
            'summary'      => $summary,
            'trends'       => $sections['trends'] ?? [],
            'breakdowns'   => $sections['breakdowns'] ?? [],
            'tables'       => $sections['tables'] ?? [],
            'highlights'   => array_merge($this->genericHighlights($summary, $c->period->days()), $sections['highlights'] ?? []),
            'options'      => $sections['options'] ?? new \stdClass(),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    // ── KPI plumbing ────────────────────────────────────────────────────

    private function summaryItem(array $def, $cur, $prev): array
    {
        $cur  = $cur  === null ? null : (float) $cur;
        $prev = $prev === null ? null : (float) $prev;

        $change = ($cur !== null && $prev !== null) ? round($cur - $prev, 2) : null;
        $pct    = ($cur !== null && $prev !== null && $prev > 0) ? round(($cur - $prev) / $prev * 100, 1) : null;

        $direction = $change === null || abs($change) < 0.005 ? 'flat' : ($change > 0 ? 'up' : 'down');
        $tone = 'neutral';
        if ($direction !== 'flat' && $def['better'] !== 'neutral') {
            $tone = $direction === $def['better'] ? 'good' : 'bad';
        }

        return [
            'key'        => $def['key'],
            'label'      => $def['label'],
            'format'     => $def['format'],
            'value'      => $cur === null ? null : round($cur, 2),
            'previous'   => $prev === null ? null : round($prev, 2),
            'change'     => $change,
            'change_pct' => $pct,
            'direction'  => $direction,
            'tone'       => $tone,
        ];
    }

    /** Up to three plain-English notes on the biggest movements since the previous period. */
    private function genericHighlights(array $summary, int $days): array
    {
        $moves = array_filter($summary, fn ($s) => $s['change_pct'] !== null && abs($s['change_pct']) >= 10 && $s['format'] !== 'percent');
        usort($moves, fn ($a, $b) => abs($b['change_pct']) <=> abs($a['change_pct']));

        $out = [];
        foreach (array_slice($moves, 0, 3) as $m) {
            $out[] = sprintf('%s %s %s%% compared with the previous %d days.',
                $m['label'], $m['change_pct'] > 0 ? 'rose' : 'fell', rtrim(rtrim(number_format(abs($m['change_pct']), 1), '0'), '.'), $days);
        }

        return $out;
    }

    protected function kpi(string $key, string $label, string $format = 'number', string $better = 'up'): array
    {
        return ['key' => $key, 'label' => $label, 'format' => $format, 'better' => $better];
    }

    protected function pct(float|int $part, float|int $whole): float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : 0.0;
    }

    protected function div(float|int $a, float|int $b): float
    {
        return $b > 0 ? round($a / $b, 2) : 0.0;
    }

    // ── Section builders ────────────────────────────────────────────────

    /** @param list<array{date:string,value:float}> $points */
    protected function series(string $key, string $label, array $points): array
    {
        return ['key' => $key, 'label' => $label, 'points' => $points];
    }

    /** @param list<array> $series */
    protected function trend(string $key, string $label, string $format, array $series, string $kind = 'line'): array
    {
        return ['key' => $key, 'label' => $label, 'format' => $format, 'kind' => $kind, 'series' => $series];
    }

    /**
     * @param  list<array{label:string,value:int|float,count?:int}>  $rows
     */
    protected function breakdown(string $key, string $label, string $format, array $rows): array
    {
        $total = array_sum(array_map(fn ($r) => (float) $r['value'], $rows));

        $rows = array_map(function ($r) use ($total) {
            $r['value'] = round((float) $r['value'], 2);
            $r['share'] = $total > 0 ? round($r['value'] / $total * 100, 1) : 0.0;

            return $r;
        }, $rows);

        return ['key' => $key, 'label' => $label, 'format' => $format, 'rows' => array_values($rows)];
    }

    /**
     * @param  list<array{key:string,label:string,format:string}>  $columns
     * @param  list<array<string,mixed>>  $rows
     */
    protected function table(string $key, string $label, array $columns, array $rows): array
    {
        return ['key' => $key, 'label' => $label, 'columns' => $columns, 'rows' => array_values($rows)];
    }

    protected function col(string $key, string $label, string $format = 'text'): array
    {
        return ['key' => $key, 'label' => $label, 'format' => $format];
    }

    // ── Query helpers ───────────────────────────────────────────────────

    /** @return list<array<string,mixed>> */
    protected function rows(string $sql, array $bindings = []): array
    {
        return array_map(fn ($r) => (array) $r, DB::select($sql, $bindings));
    }

    /** @return array<string,mixed> */
    protected function one(string $sql, array $bindings = []): array
    {
        return $this->rows($sql, $bindings)[0] ?? [];
    }

    /**
     * A query returning columns `d` (a date) and `v` (a number), as 'Y-m-d' => float.
     *
     * @return array<string,float>
     */
    protected function daily(string $sql, array $bindings = []): array
    {
        $out = [];
        foreach ($this->rows($sql, $bindings) as $r) {
            $out[substr((string) $r['d'], 0, 10)] = (float) $r['v'];
        }

        return $out;
    }

    /** "?, ?, ?" for an IN list. */
    protected function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    /**
     * Peak concurrent viewers per match: the highest sample on each platform, added up across platforms.
     *
     * @param  list<string>  $matchIds
     * @return array<string,int>  match_id => viewers
     */
    protected function peakViewers(array $matchIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($matchIds)), 500) as $chunk) {
            $rows = $this->rows(
                'SELECT match_id, platform, MAX(view_count) AS peak FROM match_views WHERE metric = \'concurrent\' AND match_id IN (' . $this->marks($chunk) . ') GROUP BY match_id, platform',
                $chunk,
            );
            foreach ($rows as $r) {
                $out[$r['match_id']] = ($out[$r['match_id']] ?? 0) + (int) $r['peak'];
            }
        }

        return $out;
    }

    /**
     * WHERE fragment for matches in the period, limited to what the user may see and the optional league.
     *
     * @return array{0:string,1:array<int,string>}
     */
    protected function matchWhere(ReportPeriod $p, ReportContext $c, string $m = 'm'): array
    {
        [$scope, $scopeB]   = $c->matchScope($m);
        [$league, $leagueB] = $c->leagueFilter($m);

        return [
            // League fixtures aren't streamed (no viewers, no ads); the broadcasters' own matches are what is measured.
            "{$m}.deleted_at IS NULL AND NOT {$m}.is_league_fixture AND {$m}.match_date BETWEEN ? AND ?{$scope}{$league}",
            array_merge($p->range(), $scopeB, $leagueB),
        ];
    }

    protected function label(?string $home, ?string $away): string
    {
        return trim(($home ?: 'TBC') . ' v ' . ($away ?: 'TBC'));
    }

    protected function nice(?string $raw, string $fallback = 'Unknown'): string
    {
        $raw = trim((string) $raw);

        return $raw === '' ? $fallback : ucwords(str_replace(['_', '-'], ' ', $raw));
    }
}
