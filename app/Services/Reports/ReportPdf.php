<?php

namespace App\Services\Reports;

/**
 * Lays a report out as a PDF so it reads like the Reports page in the app: title and period, highlights, KPI cards
 * with change arrows, trend charts, breakdown bars and tables, in the same colours.
 */
final class ReportPdf
{
    private const TEXT = '0C1623', TEXT2 = '283548', MUTED = '566880', FAINT = '8FA3B8';
    private const GREEN = '0A8F52', BLUE = '1A5FD4', GOLD = '8F6500', RED = 'C0291D', PURPLE = 'A78BFA';
    private const BORDER = 'E3E6EA', SURFACE2 = 'F6F8FB', SURFACE3 = 'EDF0F5';
    private const SERIES = [self::GREEN, self::BLUE, self::GOLD, self::PURPLE];
    private const GAP = 10.0;

    private PdfWriter $w;

    /** @param array<string,mixed> $r a report as built by ReportService::generate() */
    public static function render(array $r): string
    {
        return (new self())->build($r);
    }

    private function build(array $r): string
    {
        $title = (string) $r['title'];
        $this->w = new PdfWriter('DimbaCast Broadcast Studio  |  ' . $title, 'DimbaCast Broadcast Studio  |  ' . $title);

        $this->header($r);
        if (! empty($r['highlights'])) {
            $this->highlights($r['highlights']);
        }
        $this->kpis($r['summary'] ?? []);
        $this->trends($r['trends'] ?? [], (string) $r['period']['interval']);
        $this->breakdowns($r['breakdowns'] ?? []);
        foreach ($r['tables'] ?? [] as $t) {
            $this->table($t);
        }

        $this->w->ensure(20);
        $this->w->advance(6);
        $this->w->text(PdfWriter::M, $this->w->y() + 8, 'Generated ' . $this->fmtDateTimeFull($r['generated_at'] ?? 'now') . '. Reports are refreshed every couple of minutes.', 'F1', 7.5, self::MUTED);

        return $this->w->output();
    }

    /* ── header ────────────────────────────────────────────────── */

    private function header(array $r): void
    {
        $w = $this->w;
        $y = $w->y();
        $x = PdfWriter::M;

        $w->brand(($r['scope'] ?? '') === 'mine' ? 'Your data only' : 'Platform-wide', 'Generated', $this->fmtDateTimeFull($r['generated_at'] ?? 'now'));

        $y += 44;
        $w->text($x, $y, (string) $r['title'], 'F2', 22, self::TEXT, 'l', PdfWriter::CW);
        $y += 15;
        if (! empty($r['description'])) {
            $w->text($x, $y, (string) $r['description'], 'F1', 9.5, self::MUTED, 'l', PdfWriter::CW);
            $y += 14;
        }
        $p = $r['period'];
        $line = $this->niceDate($p['from']) . ' - ' . $this->niceDate($p['to']) . " ({$p['days']} days, by {$p['interval']})"
            . '   |   compared with ' . $this->niceDate($p['previous_from']) . ' - ' . $this->niceDate($p['previous_to']);
        $w->text($x, $y, $line, 'F1', 8.5, self::MUTED, 'l', PdfWriter::CW);
        $y += 10;
        $w->rect($x, $y, 56, 2.5, self::GREEN);
        $w->line($x + 56, $y + 1.2, PdfWriter::W - $x, $y + 1.2, self::BORDER, 0.8);
        $w->setY($y + 16);
    }

    private function highlights(array $lines): void
    {
        $w = $this->w;
        $inner = PdfWriter::CW - 28;
        $wrapped = [];
        foreach ($lines as $l) {
            $wrapped[] = $w->wrap((string) $l, 'F1', 9, $inner - 12);
        }
        $h = 34 + array_sum(array_map(fn ($ls) => count($ls) * 12.5 + 2, $wrapped));
        $w->ensure($h);
        $x = PdfWriter::M;
        $y = $w->y();
        $w->rect($x, $y, PdfWriter::CW, $h, self::SURFACE2, self::BORDER, 6);
        $w->text($x + 14, $y + 17, 'HIGHLIGHTS', 'F2', 7.5, self::MUTED);
        $cy = $y + 31;
        foreach ($wrapped as $ls) {
            $w->rect($x + 15, $cy - 6, 3, 3, self::GREEN, null, 1.5);
            foreach ($ls as $i => $l) {
                $w->text($x + 24, $cy, $l, 'F1', 9, self::TEXT);
                $cy += 12.5;
            }
            $cy += 2;
        }
        $w->setY($y + $h + 14);
    }

    /* ── KPI cards ─────────────────────────────────────────────── */

    private function kpis(array $kpis): void
    {
        $cols = 4;
        $cw = (PdfWriter::CW - self::GAP * ($cols - 1)) / $cols;
        $h = 60.0;
        foreach (array_chunk($kpis, $cols) as $row) {
            $this->w->ensure($h);
            $y = $this->w->y();
            foreach ($row as $i => $k) {
                $this->kpiCard($k, PdfWriter::M + $i * ($cw + self::GAP), $y, $cw, $h);
            }
            $this->w->setY($y + $h + self::GAP);
        }
        $this->w->advance(4);
    }

    private function kpiCard(array $k, float $x, float $y, float $cw, float $h): void
    {
        $w = $this->w;
        $w->rect($x, $y, $cw, $h, 'FFFFFF', self::BORDER, 7);
        $w->text($x + 12, $y + 17, strtoupper((string) $k['label']), 'F2', 7, self::MUTED, 'l', $cw - 24);
        $w->text($x + 12, $y + 38, $this->fmt($k['value'] ?? null, $k['format'] ?? 'number'), 'F2', 17, self::TEXT, 'l', $cw - 24);

        $tone = $k['tone'] ?? 'neutral';
        $color = $tone === 'good' ? self::GREEN : ($tone === 'bad' ? self::RED : self::MUTED);
        $dir = $k['direction'] ?? 'flat';
        $delta = null;
        if ($dir !== 'flat' && ($k['change'] ?? null) !== null) {
            if (($k['format'] ?? '') === 'percent') {
                $delta = number_format(abs((float) $k['change']), 1) . ' pts';
            } elseif (($k['change_pct'] ?? null) !== null) {
                $delta = number_format(abs((float) $k['change_pct']), 1) . '%';
            } else {
                $delta = 'new';
            }
        }

        $by = $y + $h - 11;
        $cx = $x + 12;
        if ($delta !== null) {
            $tri = $dir === 'up'
                ? [[$cx, $by], [$cx + 7, $by], [$cx + 3.5, $by - 6]]
                : [[$cx, $by - 6], [$cx + 7, $by - 6], [$cx + 3.5, $by]];
            $w->polygon($tri, $color);
            $w->text($cx + 11, $by, $delta, 'F2', 8, $color);
            $cx += 11 + $w->width($delta, 'F2', 8) + 5;
        } else {
            $label = $dir === 'flat' ? 'No change' : '-';
            $w->text($cx, $by, $label, 'F2', 8, $color);
            $cx += $w->width($label, 'F2', 8) + 5;
        }
        $w->text($cx, $by, 'was ' . $this->fmt($k['previous'] ?? null, $k['format'] ?? 'number'), 'F1', 8, self::MUTED, 'l', $x + $cw - 8 - $cx);
    }

    /* ── trend charts ──────────────────────────────────────────── */

    private function trends(array $trends, string $interval): void
    {
        $cw = (PdfWriter::CW - self::GAP) / 2;
        $h = 176.0;
        foreach (array_chunk($trends, 2) as $pair) {
            $this->w->ensure($h);
            $y = $this->w->y();
            foreach ($pair as $i => $t) {
                $this->trendCard($t, $interval, PdfWriter::M + $i * ($cw + self::GAP), $y, $cw, $h);
            }
            $this->w->setY($y + $h + self::GAP);
        }
    }

    private function trendCard(array $t, string $interval, float $x, float $y, float $cw, float $h): void
    {
        $w = $this->w;
        $series = $t['series'] ?? [];
        $w->rect($x, $y, $cw, $h, 'FFFFFF', self::BORDER, 7);
        $w->text($x + 12, $y + 20, (string) $t['label'], 'F2', 10, self::TEXT, 'l', $cw - 24 - (count($series) > 1 ? 150 : 0));

        if (count($series) > 1) {                            // legend, right-aligned
            $lx = $x + $cw - 12;
            foreach (array_reverse(array_keys($series)) as $si) {
                $label = (string) $series[$si]['label'];
                $tw = $w->width($label, 'F1', 8);
                $w->text($lx, $y + 19, $label, 'F1', 8, self::TEXT2, 'r');
                $w->rect($lx - $tw - 11, $y + 12.5, 7, 7, self::SERIES[$si % 4], null, 1.5);
                $lx -= $tw + 11 + 12;
            }
        }

        $dates = array_map(fn ($p) => $p['date'], $series[0]['points'] ?? []);
        $n = count($dates);
        $max = 0.0;
        foreach ($series as $s) {
            foreach ($s['points'] as $p) {
                $max = max($max, (float) $p['value']);
            }
        }

        $px = $x + 12 + 40;                                   // plot area
        $pw = $cw - 24 - 40;
        $py = $y + 34;
        $ph = $h - 34 - 28;
        if ($max <= 0 || $n === 0) {
            $w->text($x + $cw / 2, $y + $h / 2 + 4, 'Nothing to show for this period', 'F1', 9, self::MUTED, 'c');
            return;
        }

        $fmt = $t['format'] ?? 'number';
        foreach ([0, 0.5, 1] as $f) {                         // gridlines + axis labels
            $gy = $py + $ph * (1 - $f);
            $w->line($px, $gy, $px + $pw, $gy, self::BORDER, 0.6, $f === 0 ? null : '2 3');
            $w->text($px - 6, $gy + 2.6, $this->compact($max * $f, $fmt), 'F1', 7, self::MUTED, 'r');
        }

        if (($t['kind'] ?? 'line') === 'bar') {
            $slot = $pw / $n;
            $bw = max(1.0, ($slot * 0.7) / max(1, count($series)));
            foreach ($series as $si => $s) {
                foreach ($s['points'] as $i => $p) {
                    $bh = $ph * ((float) $p['value'] / $max);
                    if ($bh > 0.2) {
                        $w->rect($px + $i * $slot + $slot * 0.15 + $si * $bw, $py + $ph - $bh, $bw, $bh, self::SERIES[$si % 4], null, min(1.5, $bw / 2));
                    }
                }
            }
        } else {
            foreach ($series as $si => $s) {
                $pts = [];
                foreach ($s['points'] as $i => $p) {
                    $pts[] = [$n <= 1 ? $px + $pw / 2 : $px + ($i / ($n - 1)) * $pw, $py + $ph * (1 - (float) $p['value'] / $max)];
                }
                if (count($series) === 1 && $n > 1) {
                    $w->polygon(array_merge([[$px, $py + $ph]], $pts, [[$px + $pw, $py + $ph]]), self::SERIES[0], 0.18);
                }
                $w->polyline($pts, self::SERIES[$si % 4], 1.6);
                if ($n === 1) {
                    $w->rect($pts[0][0] - 2, $pts[0][1] - 2, 4, 4, self::SERIES[$si % 4], null, 2);
                }
            }
        }

        $ticks = $n <= 1 ? [0] : ($n <= 3 ? [0, $n - 1] : [0, intdiv($n - 1, 2), $n - 1]);
        foreach ($ticks as $k => $i) {
            $tx = $n <= 1 ? $px + $pw / 2 : $px + ($i / ($n - 1)) * $pw;
            $w->text($tx, $y + $h - 10, $this->bucket((string) $dates[$i], $interval), 'F1', 7, self::MUTED, $k === 0 ? 'l' : ($k === count($ticks) - 1 ? 'r' : 'c'));
        }
    }

    /* ── breakdown bars ────────────────────────────────────────── */

    private function breakdowns(array $items): void
    {
        $cols = 2;
        $cw = (PdfWriter::CW - self::GAP) / $cols;
        foreach (array_chunk($items, $cols) as $pair) {
            $h = max(array_map(fn ($b) => 36 + max(1, count($b['rows'])) * 27 + 4, $pair));
            $this->w->ensure(min($h, 300));
            $y = $this->w->y();
            foreach ($pair as $i => $b) {
                $this->breakdownCard($b, PdfWriter::M + $i * ($cw + self::GAP), $y, $cw, $h);
            }
            $this->w->setY($y + $h + self::GAP);
        }
    }

    private function breakdownCard(array $b, float $x, float $y, float $cw, float $h): void
    {
        $w = $this->w;
        $w->rect($x, $y, $cw, $h, 'FFFFFF', self::BORDER, 7);
        $w->text($x + 12, $y + 21, (string) $b['label'], 'F2', 10, self::TEXT, 'l', $cw - 24);
        $max = 1.0;
        foreach ($b['rows'] as $r) {
            $max = max($max, (float) $r['value']);
        }
        $cy = $y + 40;
        if (empty($b['rows'])) {
            $w->text($x + 12, $cy + 4, 'No data for this period', 'F1', 9, self::MUTED);
        }
        foreach ($b['rows'] as $r) {
            $share = (float) $r['share'];
            $val = $this->fmt($r['value'], $b['format'] ?? 'number');
            $right = $val;
            $shareTxt = ' - ' . number_format($share, fmod($share, 1.0) === 0.0 ? 0 : 1) . '%';
            $shareW = $w->width($shareTxt, 'F1', 8);
            $valW = $w->width($right, 'F2', 8.5);
            $w->text($x + $cw - 12, $cy, $shareTxt, 'F1', 8, self::MUTED, 'r');
            $w->text($x + $cw - 12 - $shareW, $cy, $right, 'F2', 8.5, self::TEXT, 'r');
            $w->text($x + 12, $cy, (string) $r['label'], 'F1', 8.5, self::TEXT2, 'l', $cw - 24 - $shareW - $valW - 10);
            $w->rect($x + 12, $cy + 5, $cw - 24, 4, self::SURFACE3, null, 2);
            $w->rect($x + 12, $cy + 5, max(3.0, ($cw - 24) * ((float) $r['value'] / $max)), 4, self::GREEN, null, 2);
            $cy += 27;
        }
    }

    /* ── tables ────────────────────────────────────────────────── */

    private function table(array $t): void
    {
        $w = $this->w;
        $cols = $t['columns'];
        $rows = $t['rows'];
        $isNum = fn ($c) => ! in_array($c['format'], ['text', 'date', 'datetime'], true);
        $pad = 12.0;

        // width each column needs, then fit to the page
        $need = [];
        foreach ($cols as $i => $c) {
            $m = $w->width(strtoupper((string) $c['label']), 'F2', 7);
            foreach (array_slice($rows, 0, 200) as $row) {
                $m = max($m, $w->width($this->fmt($row[$c['key']] ?? null, $c['format']), 'F1', 8.5));
            }
            $need[$i] = min($m + $pad * 2, $isNum($c) ? 120.0 : 230.0);
        }
        $total = array_sum($need);
        if ($total > PdfWriter::CW) {
            $textIdx = array_values(array_filter(array_keys($cols), fn ($i) => ! $isNum($cols[$i])));
            $over = $total - PdfWriter::CW;
            $slack = array_sum(array_map(fn ($i) => max(0, $need[$i] - 60), $textIdx)) ?: 1;
            foreach ($textIdx as $i) {
                $need[$i] -= $over * max(0, $need[$i] - 60) / $slack;
            }
            $total = array_sum($need);
            if ($total > PdfWriter::CW) {                       // still too wide: scale everything
                $need = array_map(fn ($n) => $n * PdfWriter::CW / $total, $need);
                $total = PdfWriter::CW;
            }
        }
        $extra = (PdfWriter::CW - $total) / max(1, count($cols));   // spread what is left evenly
        $need = array_map(fn ($n) => $n + $extra, $need);

        $x0 = PdfWriter::M;
        $rowH = 19.0;
        $head = function () use ($w, $cols, $need, $x0, $isNum, $rowH, $pad) {
            $y = $w->y();
            $w->rect($x0, $y, PdfWriter::CW, $rowH + 2, self::SURFACE2, null);
            $w->line($x0, $y, $x0 + PdfWriter::CW, $y, self::BORDER, 0.7);
            $w->line($x0, $y + $rowH + 2, $x0 + PdfWriter::CW, $y + $rowH + 2, self::BORDER, 0.7);
            $cx = $x0;
            foreach ($cols as $i => $c) {
                $num = $isNum($c);
                $w->text($num ? $cx + $need[$i] - $pad : $cx + $pad, $y + 13.5, strtoupper((string) $c['label']), 'F2', 7, self::MUTED, $num ? 'r' : 'l', $need[$i] - $pad * 2);
                $cx += $need[$i];
            }
            $w->setY($y + $rowH + 2);
        };

        $w->ensure(40 + $rowH * min(3, max(1, count($rows))));
        $w->text($x0, $w->y() + 12, (string) $t['label'], 'F2', 11, self::TEXT);
        $w->advance(22);
        $head();

        if (! $rows) {
            $w->text($x0 + PdfWriter::CW / 2, $w->y() + 17, 'No data for this period', 'F1', 9, self::MUTED, 'c');
            $w->advance(28);
        }
        foreach ($rows as $n => $row) {
            if ($w->ensure($rowH)) {
                $head();
            }
            $y = $w->y();
            if ($n % 2 === 1) {
                $w->rect($x0, $y, PdfWriter::CW, $rowH, 'FAFBFD', null);
            }
            $cx = $x0;
            foreach ($cols as $i => $c) {
                $num = $isNum($c);
                $w->text($num ? $cx + $need[$i] - $pad : $cx + $pad, $y + 13, $this->fmt($row[$c['key']] ?? null, $c['format']), 'F1', 8.5, self::TEXT, $num ? 'r' : 'l', $need[$i] - $pad * 2);
                $cx += $need[$i];
            }
            $w->line($x0, $y + $rowH, $x0 + PdfWriter::CW, $y + $rowH, self::BORDER, 0.5);
            $w->setY($y + $rowH);
        }
        $w->advance(18);
    }

    /* ── formatting: the same rules as the Reports page ────────── */

    private function fmt(mixed $v, string $format): string
    {
        if ($v === null || $v === '') {
            return '-';
        }
        if ($format === 'text') {
            return (string) $v;
        }
        if ($format === 'date' || $format === 'datetime') {
            $ts = strtotime((string) $v);

            return $ts === false ? (string) $v : date($format === 'date' ? 'j M Y' : 'j M, H:i', $ts);
        }
        if (! is_numeric($v)) {
            return (string) $v;
        }
        $n = (float) $v;

        return match ($format) {
            'currency' => 'KES ' . number_format((int) round($n)),
            'percent'  => number_format($n, 1) . '%',
            'decimal'  => rtrim(rtrim(number_format($n, 2, '.', ','), '0'), '.'),
            'duration' => $this->duration($n),
            default    => number_format((int) round($n)),
        };
    }

    private function duration(float $secs): string
    {
        $s = (int) round($secs);
        if ($s < 60) {
            return "{$s}s";
        }
        $h = intdiv($s, 3600);
        $m = intdiv($s % 3600, 60);

        return $h === 0 ? "{$m}m " . ($s % 60) . 's' : "{$h}h {$m}m";
    }

    private function compact(float $n, string $format): string
    {
        if ($format === 'percent') {
            return round($n) . '%';
        }
        if ($format === 'duration') {
            return $this->duration($n);
        }
        $abs = abs($n);
        $body = $abs >= 1_000_000 ? rtrim(rtrim(number_format($n / 1_000_000, 1), '0'), '.') . 'M'
              : ($abs >= 10_000 ? rtrim(rtrim(number_format($n / 1_000, 1), '0'), '.') . 'k'
              : (fmod($n, 1.0) === 0.0 ? (string) (int) $n : number_format($n, 1)));

        return $format === 'currency' ? "KES {$body}" : $body;
    }

    private function bucket(string $date, string $interval): string
    {
        $ts = strtotime($date);

        return $ts === false ? $date : date($interval === 'month' ? "M 'y" : 'j M', $ts);
    }

    private function niceDate(string $d): string
    {
        $ts = strtotime($d);

        return $ts === false ? $d : date('j M Y', $ts);
    }

    private function fmtDateTimeFull(mixed $d): string
    {
        $ts = strtotime((string) $d);

        return $ts === false ? (string) $d : date('j M Y, H:i', $ts);
    }
}
