<?php

namespace App\Services\Reports;

use App\Models\User;
use App\Services\Reports\Builders\AdvertisingReport;
use App\Services\Reports\Builders\AudienceReport;
use App\Services\Reports\Builders\ClubsPlayersReport;
use App\Services\Reports\Builders\FinancialReport;
use App\Services\Reports\Builders\LeaguePerformanceReport;
use App\Services\Reports\Builders\MatchPerformanceReport;
use App\Services\Reports\Builders\PlatformReport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Reports a signed-in user can generate. Each report is a builder (see Builders/) returning the same shape
 * (summary KPIs with previous-period comparison, trends, breakdowns, tables, highlights), so the UI and the CSV
 * export work for all of them.
 *
 *   super admin    everything, platform-wide
 *   finance admin  financial + advertising only (no match / league / club content)
 *   content admin  match, league, audience, clubs & players only (no money)
 *   broadcaster  financial, league, match, advertising, audience: their own matches and earnings
 *   advertiser   financial, advertising: their own campaigns
 */
class ReportService
{
    private const CACHE_SECONDS = 120;

    /** @return list<AbstractReport> */
    private function reports(): array
    {
        return [
            new FinancialReport(),
            new LeaguePerformanceReport(),
            new MatchPerformanceReport(),
            new AdvertisingReport(),
            new AudienceReport(),
            new ClubsPlayersReport(),
            new PlatformReport(),
        ];
    }

    private function context(User $user, ReportPeriod $period, ?string $leagueId = null): ReportContext
    {
        return new ReportContext(
            userId: (string) $user->id,
            isAdmin: $user->isAnyAdmin(),
            isBroadcaster: $user->hasRole('broadcaster'),
            isAdvertiser: $user->hasRole('advertiser'),
            period: $period,
            leagueId: $leagueId ?: null,
            isSuperAdmin: $user->isSuperAdmin(),
            isFinanceAdmin: $user->hasRole('admin_finance'),
            isContentAdmin: $user->hasRole('admin_content'),
        );
    }

    /** The reports this user may run. */
    public function catalogue(User $user): array
    {
        $c = $this->context($user, ReportPeriod::make(null, null, null));

        $out = [];
        foreach ($this->reports() as $r) {
            if ($r->allowedFor($c)) {
                $out[] = [
                    'key'                  => $r->key(),
                    'title'                => $r->title(),
                    'description'          => $r->description(),
                    'supports_league_filter' => $r->supportsLeagueFilter(),
                ];
            }
        }

        return $out;
    }

    /**
     * @param  array{from?:?string,to?:?string,interval?:?string,league_id?:?string}  $params
     */
    public function generate(User $user, string $type, array $params): array
    {
        $report = null;
        foreach ($this->reports() as $candidate) {
            if ($candidate->key() === $type) {
                $report = $candidate;
                break;
            }
        }
        if (! $report) {
            abort(response()->json(['success' => false, 'message' => 'Unknown report', 'data' => null], 404));
        }

        try {
            $period = ReportPeriod::make($params['from'] ?? null, $params['to'] ?? null, $params['interval'] ?? null);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['from' => [$e->getMessage()]]);
        }

        $context = $this->context($user, $period, $params['league_id'] ?? null);
        if (! $report->allowedFor($context)) {
            abort(response()->json(['success' => false, 'message' => 'Your account cannot run this report', 'data' => null], 403));
        }

        $key = 'report:' . $type . ':' . $user->id . ':' . md5(json_encode([$period->toArray(), $context->leagueId]));

        return Cache::remember($key, self::CACHE_SECONDS, fn () => $report->build($context));
    }

    /** The whole report as a spreadsheet-friendly CSV: summary, then each trend, breakdown and table. */
    public function csv(array $r): string
    {
        $h = fopen('php://temp', 'r+');
        $put = fn (array $row) => fputcsv($h, $row, ',', '"', '\\');

        $put([$r['title']]);
        $put(['Period', $r['period']['from'] . ' to ' . $r['period']['to']]);
        $put(['Compared with', $r['period']['previous_from'] . ' to ' . $r['period']['previous_to']]);
        $put(['Generated', $r['generated_at']]);
        $put([]);

        $put(['Summary']);
        $put(['Metric', 'Value', 'Previous period', 'Change', 'Change %']);
        foreach ($r['summary'] as $s) {
            $put([$s['label'], $s['value'], $s['previous'], $s['change'], $s['change_pct']]);
        }

        foreach ($r['trends'] as $t) {
            $put([]);
            $put(['Trend: ' . $t['label'] . ' (per ' . $r['period']['interval'] . ')']);
            $put(array_merge(['Date'], array_map(fn ($s) => $s['label'], $t['series'])));
            $dates = array_map(fn ($pt) => $pt['date'], $t['series'][0]['points'] ?? []);
            foreach ($dates as $i => $date) {
                $put(array_merge([$date], array_map(fn ($s) => $s['points'][$i]['value'] ?? '', $t['series'])));
            }
        }

        foreach ($r['breakdowns'] as $b) {
            $put([]);
            $put([$b['label']]);
            $put(['Item', 'Value', 'Share %']);
            foreach ($b['rows'] as $row) {
                $put([$row['label'], $row['value'], $row['share']]);
            }
        }

        foreach ($r['tables'] as $t) {
            $put([]);
            $put([$t['label']]);
            $put(array_map(fn ($c) => $c['label'], $t['columns']));
            foreach ($t['rows'] as $row) {
                $put(array_map(fn ($c) => $row[$c['key']] ?? '', $t['columns']));
            }
        }

        if ($r['highlights']) {
            $put([]);
            $put(['Highlights']);
            foreach ($r['highlights'] as $line) {
                $put([$line]);
            }
        }

        rewind($h);
        $csv = stream_get_contents($h);
        fclose($h);

        return "\xEF\xBB\xBF" . $csv;   // BOM so Excel reads UTF-8
    }

    /** The same report as a real PDF document, laid out like the Reports page (see ReportPdf). */
    public function pdf(array $r): string
    {
        return ReportPdf::render($r);
    }
}
