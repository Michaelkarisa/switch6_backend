<?php

namespace App\Services\Reports\Pdf;

use DateTimeImmutable;

/**
 * Lays a finished report (the array ReportService::generate() returns) out as an A4 PDF: header, highlights,
 * summary cards, trend charts, breakdowns and tables, with page numbers. It only reads the report array, so it
 * works for every report type.
 */
final class ReportPdfRenderer
{
    private const MARGIN = 40.0;
    private const BOTTOM = 52.0;          // space kept free at the foot of each page

    private const INK    = [0.07, 0.09, 0.15];
    private const MUTED  = [0.42, 0.45, 0.50];
    private const BORDER = [0.88, 0.90, 0.92];
    private const SHADE  = [0.96, 0.97, 0.98];
    private const GOOD   = [0.08, 0.50, 0.24];
    private const BAD    = [0.72, 0.11, 0.11];
    private const BRAND  = [0.09, 0.64, 0.29];
    private const SERIES = [[0.09, 0.64, 0.29], [0.15, 0.39, 0.92], [0.85, 0.47, 0.02], [0.49, 0.23, 0.93]];

    private PdfDocument $pdf;
    private float $y = 0;
    private float $w;
    private array $r = [];

    public function render(array $report): string
    {
        $this->r   = $report;
        $this->pdf = new PdfDocument($report['title'] ?? 'Report', 'Switch6');
        $this->w   = PdfDocument::WIDTH - 2 * self::MARGIN;

        $this->newPage();
        $this->header();
        $this->highlights();
        $this->summary();

        foreach ($report['trends'] ?? [] as $trend) {
            $this->trend($trend);
        }
        $this->breakdowns($report['breakdowns'] ?? []);
        foreach ($report['tables'] ?? [] as $table) {
            $this->table($table);
        }

        $this->footers();

        return $this->pdf->output();
    }

    // ── page furniture ──────────────────────────────────────────────────

    private function newPage(): void
    {
        $this->pdf->addPage();
        $this->y = self::MARGIN;
    }

    /** Start a new page unless $h points still fit. */
    private function ensure(float $h): void
    {
        if ($this->y + $h > PdfDocument::HEIGHT - self::BOTTOM) {
            $this->newPage();
        }
    }

    private function header(): void
    {
        $p = $this->r['period'];
        $this->pdf->rect(0, 0, PdfDocument::WIDTH, 7, self::BRAND);

        $this->y = 52;
        foreach ($this->pdf->wrap($this->r['title'], 20, $this->w, true) as $line) {
            $this->pdf->text(self::MARGIN, $this->y + 16, $line, 20, true, self::INK);
            $this->y += 24;
        }

        foreach ($this->pdf->wrap((string) ($this->r['description'] ?? ''), 9.5, $this->w) as $line) {
            $this->pdf->text(self::MARGIN, $this->y + 6, $line, 9.5, false, self::MUTED);
            $this->y += 13;
        }
        $this->y += 6;

        $meta = [
            sprintf('Period: %s to %s (%d days, by %s)', $this->date($p['from']), $this->date($p['to']), $p['days'], $p['interval']),
            sprintf('Compared with: %s to %s', $this->date($p['previous_from']), $this->date($p['previous_to'])),
            ($this->r['scope'] === 'mine' ? 'Your data only' : 'Platform-wide') . ' · Generated ' . $this->when($this->r['generated_at'] ?? 'now'),
        ];
        foreach ($meta as $line) {
            $this->pdf->text(self::MARGIN, $this->y + 6, $line, 8.5, false, self::MUTED);
            $this->y += 12;
        }
        $this->y += 6;
        $this->pdf->line(self::MARGIN, $this->y, self::MARGIN + $this->w, $this->y, self::BORDER);
        $this->y += 14;
    }

    private function footers(): void
    {
        $n = $this->pdf->pageCount();
        for ($i = 0; $i < $n; $i++) {
            $this->pdf->goToPage($i);
            $y = PdfDocument::HEIGHT - 28;
            $this->pdf->line(self::MARGIN, $y - 10, self::MARGIN + $this->w, $y - 10, self::BORDER);
            $this->pdf->text(self::MARGIN, $y, 'Switch6 · ' . $this->r['title'], 7.5, false, self::MUTED);
            $this->pdf->text(self::MARGIN + $this->w, $y, sprintf('Page %d of %d', $i + 1, $n), 7.5, false, self::MUTED, 'right');
        }
    }

    private function heading(string $text): void
    {
        $this->ensure(30);
        $this->pdf->text(self::MARGIN, $this->y + 10, $text, 11, true, self::INK);
        $this->y += 18;
    }

    // ── sections ────────────────────────────────────────────────────────

    private function highlights(): void
    {
        $items = $this->r['highlights'] ?? [];
        if (! $items) {
            return;
        }

        $lines = [];
        foreach ($items as $item) {
            foreach ($this->pdf->wrap($item, 9, $this->w - 34) as $i => $l) {
                $lines[] = [$i === 0, $l];
            }
        }
        $h = 28 + count($lines) * 12.5;
        $this->ensure($h + 10);

        $this->pdf->rect(self::MARGIN, $this->y, $this->w, $h, self::SHADE, self::BORDER);
        $this->pdf->text(self::MARGIN + 12, $this->y + 16, 'HIGHLIGHTS', 7.5, true, self::MUTED);
        $y = $this->y + 31;
        foreach ($lines as [$first, $l]) {
            if ($first) {
                $this->pdf->text(self::MARGIN + 12, $y, '•', 9, false, self::BRAND);
            }
            $this->pdf->text(self::MARGIN + 24, $y, $l, 9, false, self::INK);
            $y += 12.5;
        }
        $this->y += $h + 14;
    }

    private function summary(): void
    {
        $cards = $this->r['summary'] ?? [];
        if (! $cards) {
            return;
        }

        $cols = 3;
        $gap  = 8;
        $cw   = ($this->w - $gap * ($cols - 1)) / $cols;
        $ch   = 58;

        foreach (array_chunk($cards, $cols) as $row) {
            $this->ensure($ch + $gap);
            foreach ($row as $i => $k) {
                $x = self::MARGIN + $i * ($cw + $gap);
                $this->pdf->rect($x, $this->y, $cw, $ch, null, self::BORDER);
                $this->pdf->text($x + 10, $this->y + 15, $this->pdf->fit(strtoupper($k['label']), 7, $cw - 20, true), 7, true, self::MUTED);
                $this->pdf->text($x + 10, $this->y + 34, $this->pdf->fit($this->fmt($k['value'], $k['format']), 15, $cw - 20, true), 15, true, self::INK);

                [$text, $color] = $this->change($k);
                $this->pdf->text($x + 10, $this->y + 48, $this->pdf->fit($text, 7.5, $cw - 20), 7.5, false, $color);
            }
            $this->y += $ch + $gap;
        }
        $this->y += 8;
    }

    /** @return array{0:string,1:array{0:float,1:float,2:float}} */
    private function change(array $k): array
    {
        $was = 'was ' . $this->fmt($k['previous'], $k['format']);
        if (($k['direction'] ?? 'flat') === 'flat' || $k['change'] === null) {
            return ['No change · ' . $was, self::MUTED];
        }

        $color = $k['tone'] === 'good' ? self::GOOD : ($k['tone'] === 'bad' ? self::BAD : self::MUTED);

        if ($k['format'] !== 'percent' && $k['change_pct'] === null) {
            return ['New this period · ' . $was, $color];      // nothing before it, so a percentage would be meaningless
        }

        $word = $k['direction'] === 'up' ? 'Up' : 'Down';
        $amount = $k['format'] === 'percent'
            ? number_format(abs((float) $k['change']), 1) . ' pts'
            : $this->trim(number_format(abs((float) $k['change_pct']), 1)) . '%';

        return ["{$word} {$amount} · {$was}", $color];
    }

    private function trend(array $t): void
    {
        $series = $t['series'];
        $dates  = array_map(fn ($p) => $p['date'], $series[0]['points'] ?? []);
        $n      = count($dates);
        $legend = count($series) > 1;
        $plotH  = 96.0;
        $total  = 22 + ($legend ? 14 : 0) + $plotH + 26;

        $this->ensure($total + 10);

        $this->pdf->text(self::MARGIN, $this->y + 10, $t['label'], 10, true, self::INK);
        $y = $this->y + 18;

        if ($legend) {
            $x = self::MARGIN;
            foreach ($series as $i => $s) {
                $this->pdf->rect($x, $y + 1, 7, 7, self::SERIES[$i % 4]);
                $this->pdf->text($x + 11, $y + 8, $s['label'], 7.5, false, self::MUTED);
                $x += 11 + $this->pdf->width($s['label'], 7.5) + 14;
            }
            $y += 14;
        }

        $max = 0.0;
        foreach ($series as $s) {
            foreach ($s['points'] as $p) {
                $max = max($max, (float) $p['value']);
            }
        }

        $x0 = self::MARGIN + 44;
        $pw = $this->w - 44;

        if ($max <= 0 || $n === 0) {
            $this->pdf->rect(self::MARGIN, $y, $this->w, $plotH, self::SHADE);
            $this->pdf->text(self::MARGIN + $this->w / 2, $y + $plotH / 2 + 3, 'Nothing to show for this period', 8.5, false, self::MUTED, 'center');
            $this->y += $total;

            return;
        }

        foreach ([0, 0.5, 1] as $f) {
            $gy = $y + $plotH * (1 - $f);
            $this->pdf->line($x0, $gy, $x0 + $pw, $gy, self::BORDER, 0.5, $f > 0 ? [2, 2] : null);
            // No "0.5 payments" on a count axis: skip a mid-way label that isn't a whole number.
            $half = $f == 0.5 && $t['format'] === 'number' && floor($max * 0.5) != $max * 0.5;
            if (! $half) {
                $this->pdf->text($x0 - 5, $gy + 2.5, $f == 0 ? '0' : $this->compact($max * $f, $t['format']), 7, false, self::MUTED, 'right');
            }
        }

        $slot = $pw / max(1, $n);
        $barW = max(0.8, ($slot * 0.7) / count($series));

        foreach ($series as $si => $s) {
            $color = self::SERIES[$si % 4];
            if (($t['kind'] ?? 'line') === 'bar') {
                foreach ($s['points'] as $i => $p) {
                    $h = $plotH * ((float) $p['value'] / $max);
                    if ($h > 0.2) {
                        $this->pdf->rect($x0 + $i * $slot + $slot * 0.15 + $si * $barW, $y + $plotH - $h, $barW, $h, $color);
                    }
                }
                continue;
            }

            $pts = [];
            foreach ($s['points'] as $i => $p) {
                $pts[] = [$n <= 1 ? $x0 + $pw / 2 : $x0 + ($i / ($n - 1)) * $pw, $y + $plotH * (1 - (float) $p['value'] / $max)];
            }
            if ($n === 1) {
                $pts = [[$pts[0][0] - 3, $pts[0][1]], [$pts[0][0] + 3, $pts[0][1]]];
            }
            $this->pdf->polyline($pts, $color, 1.4, (count($series) === 1 && $n > 1) ? [0.86, 0.96, 0.90] : null);
        }

        $ticks = $n <= 1 ? [0] : ($n <= 3 ? [0, $n - 1] : [0, intdiv($n - 1, 2), $n - 1]);
        foreach ($ticks as $k => $i) {
            $tx = $n <= 1 ? $x0 + $pw / 2 : $x0 + ($i / ($n - 1)) * $pw;
            $this->pdf->text($tx, $y + $plotH + 11, $this->bucket($dates[$i]), 7, false, self::MUTED, $k === 0 ? 'left' : ($k === count($ticks) - 1 ? 'right' : 'center'));
        }

        $this->y += $total;
    }

    /** @param list<array> $breakdowns */
    private function breakdowns(array $breakdowns): void
    {
        if (! $breakdowns) {
            return;
        }
        $gap = 16;
        $cw  = ($this->w - $gap) / 2;

        foreach (array_chunk($breakdowns, 2) as $pair) {
            $heights = array_map(fn ($b) => 22 + count($b['rows']) * 17 + 8, $pair);
            $h = max($heights);
            $this->ensure(min($h, 200));

            foreach ($pair as $i => $b) {
                $this->breakdown($b, self::MARGIN + $i * ($cw + $gap), $this->y, $cw);
            }
            $this->y += $h + 6;
        }
    }

    private function breakdown(array $b, float $x, float $y, float $w): void
    {
        $this->pdf->text($x, $y + 10, $this->pdf->fit($b['label'], 10, $w, true), 10, true, self::INK);
        $y += 22;

        $max = max(1.0, ...array_map(fn ($r) => (float) $r['value'], $b['rows']));
        $labelW = $w * 0.36;
        $valueW = $w * 0.30;
        $barX = $x + $labelW + 4;
        $barW = $w - $labelW - $valueW - 8;

        foreach ($b['rows'] as $row) {
            if ($y > PdfDocument::HEIGHT - self::BOTTOM - 8) {
                break;                      // a very long list is cut at the page edge rather than split across pages
            }
            $this->pdf->text($x, $y + 8, $this->pdf->fit((string) $row['label'], 8.5, $labelW), 8.5, false, self::INK);
            $this->pdf->rect($barX, $y + 2, $barW, 6, self::SHADE);
            $this->pdf->rect($barX, $y + 2, max(1.5, $barW * ((float) $row['value'] / $max)), 6, self::BRAND);
            $this->pdf->text($x + $w, $y + 8,
                $this->pdf->fit($this->fmt($row['value'], $b['format']) . ' · ' . $this->trim(number_format((float) $row['share'], 1)) . '%', 8, $valueW, false),
                8, false, self::INK, 'right');
            $y += 17;
        }
    }

    private function table(array $t): void
    {
        $cols = $t['columns'];
        $rows = $t['rows'];
        if (! $cols) {
            return;
        }

        $widths = $this->columnWidths($cols, $rows);
        $rowH = 15;

        $drawHeader = function () use ($cols, $widths, $t) {
            $this->pdf->rect(self::MARGIN, $this->y, $this->w, 17, self::SHADE, self::BORDER);
            $x = self::MARGIN;
            foreach ($cols as $i => $c) {
                $num = $this->isNumeric($c['format']);
                $this->pdf->text($num ? $x + $widths[$i] - 6 : $x + 6, $this->y + 11.5,
                    $this->pdf->fit($c['label'], 7.5, $widths[$i] - 12, true), 7.5, true, self::MUTED, $num ? 'right' : 'left');
                $x += $widths[$i];
            }
            $this->y += 17;
        };

        $this->ensure(22 + 17 + $rowH * 2);
        $this->pdf->text(self::MARGIN, $this->y + 10, $t['label'], 10, true, self::INK);
        $this->y += 18;
        $drawHeader();

        if (! $rows) {
            $this->pdf->text(self::MARGIN + 6, $this->y + 11, 'No data for this period', 8.5, false, self::MUTED);
            $this->y += 26;

            return;
        }

        foreach ($rows as $n => $row) {
            if ($this->y + $rowH > PdfDocument::HEIGHT - self::BOTTOM) {
                $this->newPage();
                $this->pdf->text(self::MARGIN, $this->y + 10, $t['label'] . ' (continued)', 9, true, self::MUTED);
                $this->y += 16;
                $drawHeader();
            }
            if ($n % 2 === 1) {
                $this->pdf->rect(self::MARGIN, $this->y, $this->w, $rowH, [0.985, 0.988, 0.992]);
            }
            $x = self::MARGIN;
            foreach ($cols as $i => $c) {
                $num = $this->isNumeric($c['format']);
                $text = $this->fmt($row[$c['key']] ?? null, $c['format']);
                $this->pdf->text($num ? $x + $widths[$i] - 6 : $x + 6, $this->y + 10.5,
                    $this->pdf->fit($text, 8, $widths[$i] - 12), 8, false, self::INK, $num ? 'right' : 'left');
                $x += $widths[$i];
            }
            $this->y += $rowH;
        }
        $this->pdf->line(self::MARGIN, $this->y, self::MARGIN + $this->w, $this->y, self::BORDER);
        $this->y += 18;
    }

    /** @return list<float> */
    private function columnWidths(array $cols, array $rows): array
    {
        $natural = [];
        foreach ($cols as $c) {
            $w = $this->pdf->width($c['label'], 7.5, true);
            foreach (array_slice($rows, 0, 40) as $row) {
                $w = max($w, $this->pdf->width($this->fmt($row[$c['key']] ?? null, $c['format']), 8));
            }
            $natural[] = min($w, 190) + 14;
        }

        $sum = array_sum($natural);
        if ($sum <= $this->w) {
            $extra = ($this->w - $sum) / count($natural);

            return array_map(fn ($w) => $w + $extra, $natural);
        }

        // Too wide: squeeze the widest columns first so short numeric columns stay readable.
        $widths = $natural;
        $min = 34.0;
        for ($guard = 0; $guard < 50 && array_sum($widths) > $this->w + 0.01; $guard++) {
            $over = array_sum($widths) - $this->w;
            $maxW = max($widths);
            $idx = array_keys(array_filter($widths, fn ($w) => $w >= $maxW - 0.01));
            $cut = min($over / count($idx), max(0.0, $maxW - $min));
            if ($cut <= 0.01) {
                break;
            }
            foreach ($idx as $i) {
                $widths[$i] -= $cut;
            }
        }

        return $widths;
    }

    // ── formatting (mirrors the on-screen report) ───────────────────────

    private function isNumeric(string $format): bool
    {
        return ! in_array($format, ['text', 'date', 'datetime'], true);
    }

    private function fmt(mixed $value, string $format): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        if ($format === 'text') {
            return (string) $value;
        }
        if ($format === 'date' || $format === 'datetime') {
            try {
                $d = new DateTimeImmutable((string) $value);
            } catch (\Exception) {
                return (string) $value;
            }

            return $d->format($format === 'date' ? 'j M Y' : 'j M, H:i');
        }
        if (! is_numeric($value)) {
            return (string) $value;
        }

        $n = (float) $value;

        return match ($format) {
            'currency' => 'KES ' . number_format(round($n)),
            'percent'  => number_format($n, 1) . '%',
            'decimal'  => $this->trim(number_format($n, 2)),
            'duration' => $this->duration($n),
            default    => number_format(round($n)),
        };
    }

    private function trim(string $n): string
    {
        return str_contains($n, '.') ? rtrim(rtrim($n, '0'), '.') : $n;
    }

    private function duration(float $seconds): string
    {
        $s = (int) round($seconds);
        if ($s < 60) {
            return $s . 's';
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
        $body = $abs >= 1_000_000 ? $this->trim(number_format($n / 1_000_000, 1)) . 'M'
              : ($abs >= 10_000 ? $this->trim(number_format($n / 1_000, 1)) . 'k'
              : (floor($n) == $n ? (string) (int) $n : number_format($n, 1)));

        return $format === 'currency' ? 'KES ' . $body : $body;
    }

    private function date(string $ymd): string
    {
        return (new DateTimeImmutable($ymd))->format('j M Y');
    }

    private function when(string $iso): string
    {
        try {
            return (new DateTimeImmutable($iso))->format('j M Y, H:i');
        } catch (\Exception) {
            return $iso;
        }
    }

    private function bucket(string $date): string
    {
        $d = new DateTimeImmutable($date);

        return ($this->r['period']['interval'] ?? 'day') === 'month' ? $d->format("M 'y") : $d->format('j M');
    }
}
