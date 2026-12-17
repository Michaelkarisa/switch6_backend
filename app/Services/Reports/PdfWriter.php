<?php

namespace App\Services\Reports;

/**
 * A small, dependency-free PDF drawing engine (PDF 1.4, A4 landscape, standard Helvetica).
 *
 * It knows how to put text, boxes, lines and polygons on pages and how wide text is (real Helvetica metrics, so
 * right-aligning and truncating are exact). It knows nothing about reports: ReportPdf lays a report out with it.
 *
 * All y values are measured DOWN from the top edge of the page, which is how people lay pages out.
 */
final class PdfWriter
{
    public const W = 842.0;
    public const H = 595.0;
    public const M = 36.0;                 // page margin
    public const CW = 770.0;               // content width (W - 2M)
    private const FOOTER_H = 26.0;         // space kept free at the bottom for the footer

    /** Helvetica advance widths (1/1000 em) for Windows-1252 codes 32..255. */
    public const WIDTHS = [
        'F1' => [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584,761,556,0,222,556,333,1000,556,556,333,1000,667,333,1000,0,611,0,0,222,222,333,333,350,556,1000,333,1000,500,333,944,0,500,667,278,333,556,556,556,556,260,556,333,737,370,556,584,333,737,333,400,584,333,333,333,556,537,278,333,333,365,556,834,834,834,611,667,667,667,667,667,667,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,500,556,556,556,556,278,278,278,278,556,556,556,556,556,556,556,584,611,556,556,556,556,500,556,500],
        'F2' => [278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584,761,556,0,278,556,500,1000,556,556,333,1000,667,333,1000,0,611,0,0,278,278,500,500,350,556,1000,333,1000,556,333,944,0,500,667,278,333,556,556,556,556,280,556,333,737,370,556,584,333,737,333,400,584,333,333,333,611,556,278,333,333,365,556,834,834,834,611,722,722,722,722,722,722,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,556,556,556,556,556,278,278,278,278,611,611,611,611,611,611,611,584,611,611,611,611,611,556,611,556],
    ];

    /** @var string[] finished page content streams */
    private array $pages = [];
    private string $b = '';
    private float $y = self::M;
    private bool $alpha = false;
    private const ICON = __DIR__ . '/../../../resources/images/dimbacast-icon.jpg';

    /** @param string $running text shown small at the top of every page after the first */
    public function __construct(private string $running = '', private string $footerLeft = '')
    {
    }

    /* ── cursor & pages ────────────────────────────────────────── */

    public function y(): float { return $this->y; }
    public function setY(float $y): void { $this->y = $y; }
    public function advance(float $h): void { $this->y += $h; }

    /** Make sure $h points fit on this page; if not, start a new one. Returns true when a page break happened. */
    public function ensure(float $h): bool
    {
        if ($this->y + $h <= self::H - self::M - self::FOOTER_H) {
            return false;
        }
        $this->newPage();

        return true;
    }

    public function newPage(): void
    {
        $this->pages[] = $this->b;
        $this->b = '';
        $this->y = self::M;
        if ($this->running !== '') {
            $this->text(self::M, $this->y + 7, $this->running, 'F1', 7.5, '566880');
            $this->line(self::M, $this->y + 12, self::W - self::M, $this->y + 12, 'E3E6EA', 0.6);
            $this->y += 24;
        }
    }

    /** The header every PDF starts with: icon and brand on the left, a date on the right. */
    public function brand(string $sub, string $rightLabel, string $rightValue): void
    {
        $y = $this->y;
        if (is_file(self::ICON)) {
            $this->b .= sprintf("q %.2f 0 0 %.2f %.2f %.2f cm /Icon Do Q\n", 22, 22, self::M - 1, self::H - $y - 21);
        }
        $this->text(self::M + 28, $y + 9, 'DIMBACAST BROADCAST STUDIO', 'F2', 7.5, '566880');
        $this->text(self::M + 28, $y + 18, $sub, 'F1', 7.5, '8FA3B8');
        $this->text(self::W - self::M, $y + 9, $rightLabel, 'F1', 7.5, '8FA3B8', 'r');
        $this->text(self::W - self::M, $y + 18, $rightValue, 'F2', 8, '283548', 'r');
    }

    /* ── drawing primitives ────────────────────────────────────── */

    public function rect(float $x, float $y, float $w, float $h, ?string $fill = null, ?string $stroke = null, float $r = 0, float $lw = 0.7): void
    {
        if ($fill === null && $stroke === null) {
            return;
        }
        $py = self::H - $y - $h;
        $op = ($fill !== null ? $this->rgb($fill, true) : '') . ($stroke !== null ? $this->rgb($stroke, false) . sprintf("%.2f w\n", $lw) : '');
        $paint = $fill !== null && $stroke !== null ? 'B' : ($fill !== null ? 'f' : 'S');

        if ($r <= 0) {
            $this->b .= $op . sprintf("%.2f %.2f %.2f %.2f re %s\n", $x, $py, $w, $h, $paint);
            return;
        }
        $r = min($r, $w / 2, $h / 2);
        $k = 0.5523 * $r;
        $x2 = $x + $w;
        $y2 = $py + $h;
        $this->b .= $op . sprintf(
            "%.2f %.2f m %.2f %.2f l %.2f %.2f %.2f %.2f %.2f %.2f c %.2f %.2f l %.2f %.2f %.2f %.2f %.2f %.2f c %.2f %.2f l %.2f %.2f %.2f %.2f %.2f %.2f c %.2f %.2f l %.2f %.2f %.2f %.2f %.2f %.2f c %s\n",
            $x + $r, $py,
            $x2 - $r, $py,
            $x2 - $r + $k, $py, $x2, $py + $r - $k, $x2, $py + $r,
            $x2, $y2 - $r,
            $x2, $y2 - $r + $k, $x2 - $r + $k, $y2, $x2 - $r, $y2,
            $x + $r, $y2,
            $x + $r - $k, $y2, $x, $y2 - $r + $k, $x, $y2 - $r,
            $x, $py + $r,
            $x, $py + $r - $k, $x + $r - $k, $py, $x + $r, $py,
            $paint
        );
    }

    public function line(float $x1, float $y1, float $x2, float $y2, string $color = 'E3E6EA', float $lw = 0.6, ?string $dash = null): void
    {
        $this->b .= $this->rgb($color, false) . sprintf("%.2f w\n", $lw) . ($dash ? "[{$dash}] 0 d\n" : '')
            . sprintf("%.2f %.2f m %.2f %.2f l S\n", $x1, self::H - $y1, $x2, self::H - $y2) . ($dash ? "[] 0 d\n" : '');
    }

    /** @param array<int,array{0:float,1:float}> $pts */
    public function polyline(array $pts, string $color, float $lw = 1.4): void
    {
        if (count($pts) < 2) {
            return;
        }
        $path = '';
        foreach ($pts as $i => [$px, $py]) {
            $path .= sprintf('%.2f %.2f %s ', $px, self::H - $py, $i === 0 ? 'm' : 'l');
        }
        $this->b .= $this->rgb($color, false) . sprintf("%.2f w 1 j 1 J\n", $lw) . $path . "S\n";
    }

    /** A filled polygon; $opacity below 1 needs the transparency state registered on the page. */
    public function polygon(array $pts, string $fill, float $opacity = 1.0): void
    {
        if (count($pts) < 3) {
            return;
        }
        $path = '';
        foreach ($pts as $i => [$px, $py]) {
            $path .= sprintf('%.2f %.2f %s ', $px, self::H - $py, $i === 0 ? 'm' : 'l');
        }
        $gs = '';
        if ($opacity < 1.0) {
            $this->alpha = true;
            $gs = '/GS' . (int) round($opacity * 100) . " gs\n";
        }
        $this->b .= "q\n{$gs}" . $this->rgb($fill, true) . $path . "h f\nQ\n";
    }

    /** Text with its baseline at $y. $align: l | r | c (relative to $x). Truncates with ".." when $maxW is given. */
    public function text(float $x, float $y, string $s, string $font = 'F1', float $size = 9, string $color = '0C1623', string $align = 'l', ?float $maxW = null): void
    {
        $s = $this->enc($s);
        if ($s === '') {
            return;
        }
        if ($maxW !== null) {
            $s = $this->fit($s, $font, $size, $maxW);
        }
        $w = $this->rawWidth($s, $font, $size);
        $x = $align === 'r' ? $x - $w : ($align === 'c' ? $x - $w / 2 : $x);
        $this->b .= $this->rgb($color, true) . sprintf("BT /%s %.2f Tf %.2f %.2f Td (%s) Tj ET\n", $font, $size, $x, self::H - $y, $this->esc($s));
    }

    public function width(string $s, string $font = 'F1', float $size = 9): float
    {
        return $this->rawWidth($this->enc($s), $font, $size);
    }

    /** @return string[] lines that each fit within $maxW */
    public function wrap(string $s, string $font, float $size, float $maxW): array
    {
        $lines = [];
        foreach (explode("\n", $s) as $para) {
            $cur = '';
            foreach (preg_split('/\s+/', trim($para)) ?: [] as $word) {
                $try = $cur === '' ? $word : $cur . ' ' . $word;
                if ($cur !== '' && $this->width($try, $font, $size) > $maxW) {
                    $lines[] = $cur;
                    $cur = $word;
                } else {
                    $cur = $try;
                }
            }
            $lines[] = $cur;
        }

        return $lines;
    }

    /* ── output ────────────────────────────────────────────────── */

    public function output(): string
    {
        $this->pages[] = $this->b;
        $this->b = '';
        $n = count($this->pages);

        $objs = [1 => '<< /Type /Catalog /Pages 2 0 R >>'];
        $kids = [];
        for ($i = 0; $i < $n; $i++) {
            $kids[] = (6 + 2 * $i) . ' 0 R';
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $n . ' >>';
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $gs = '';
        foreach ([10, 12, 15, 18, 20, 25, 30] as $p) {
            $gs .= "/GS{$p} << /ca " . ($p / 100) . ' /CA ' . ($p / 100) . ' >> ';
        }
        $xobject = '';
        if (is_file(self::ICON)) {
            $id = 6 + 2 * $n;                                   // first id after the pages
            $jpg = (string) file_get_contents(self::ICON);
            [$iw, $ih] = getimagesize(self::ICON);
            $objs[$id] = "<< /Type /XObject /Subtype /Image /Width {$iw} /Height {$ih} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($jpg) . " >>\nstream\n{$jpg}\nendstream";
            $xobject = " /XObject << /Icon {$id} 0 R >>";
        }
        $objs[5] = "<< /Font << /F1 3 0 R /F2 4 0 R >> /ExtGState << {$gs}>>{$xobject} >>";

        foreach ($this->pages as $i => $content) {
            $content .= $this->footer($i + 1, $n);
            $id = 6 + 2 * $i;
            $objs[$id]     = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::W . ' ' . self::H . '] /Resources 5 0 R /Contents ' . ($id + 1) . ' 0 R >>';
            $objs[$id + 1] = '<< /Length ' . strlen($content) . " >>\nstream\n{$content}\nendstream";
        }

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        ksort($objs);
        foreach ($objs as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $count = max(array_keys($objs)) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($id = 1; $id < $count; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }

        return $pdf . "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    /* ── internals ─────────────────────────────────────────────── */

    private function footer(int $page, int $of): string
    {
        $saved = $this->b;
        $this->b = '';
        $y = self::H - self::M + 8;
        $this->line(self::M, $y - 11, self::W - self::M, $y - 11, 'E3E6EA', 0.6);
        $this->text(self::M, $y, $this->footerLeft, 'F1', 7.5, '8FA3B8');
        $this->text(self::W - self::M, $y, "Page {$page} of {$of}", 'F1', 7.5, '8FA3B8', 'r');
        $out = $this->b;
        $this->b = $saved;

        return $out;
    }

    private function rgb(string $hex, bool $fill): string
    {
        $hex = ltrim($hex, '#');
        [$r, $g, $b] = [hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255];

        return sprintf("%.3f %.3f %.3f %s\n", $r, $g, $b, $fill ? 'rg' : 'RG');
    }

    private function rawWidth(string $s, string $font, float $size): float
    {
        $table = self::WIDTHS[$font] ?? self::WIDTHS['F1'];
        $w = 0;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = ord($s[$i]);
            $w += $c >= 32 ? ($table[$c - 32] ?? 556) : 0;
        }

        return $w * $size / 1000;
    }

    private function fit(string $s, string $font, float $size, float $maxW): string
    {
        if ($this->rawWidth($s, $font, $size) <= $maxW) {
            return $s;
        }
        $dots = $this->rawWidth('..', $font, $size);
        while ($s !== '' && $this->rawWidth($s, $font, $size) + $dots > $maxW) {
            $s = substr($s, 0, -1);
        }

        return rtrim($s) . '..';
    }

    /** UTF-8 to Windows-1252 (the encoding the standard fonts use); anything the font cannot show becomes "?". */
    private function enc(string $s): string
    {
        $s = str_replace(["\r", "\t"], ['', ' '], $s);
        if (function_exists('mb_convert_encoding')) {
            mb_substitute_character(0x3F);
            $out = mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
        } else {
            $out = function_exists('iconv') ? @iconv('UTF-8', 'Windows-1252//IGNORE', $s) : false;
        }

        return is_string($out) ? $out : (preg_replace('/[^\x20-\x7E]/', '?', $s) ?? '');
    }

    private function esc(string $s): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
    }
}
