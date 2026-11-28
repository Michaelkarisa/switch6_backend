<?php

namespace App\Services\Reports\Pdf;

/**
 * A very small PDF writer: A4 pages, the standard Helvetica fonts, text, lines, rectangles and polylines.
 * No library or extension needed (zlib is used for compression when it is available). Coordinates are in points
 * with the origin at the TOP-left of the page, which is how layouts are written; they are flipped for PDF here.
 */
final class PdfDocument
{
    public const WIDTH  = 595.28;
    public const HEIGHT = 841.89;

    /** Helvetica glyph widths (1000 units per em) for Windows-1252 codes 32..255. */
    private const W_REGULAR = [
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584, 761,
        556, 0, 222, 556, 333, 1000, 556, 556, 333, 1000, 667, 333, 1000, 0, 611, 0,
        0, 222, 222, 333, 333, 350, 556, 1000, 333, 1000, 500, 333, 944, 0, 500, 667,
        278, 333, 556, 556, 556, 556, 260, 556, 333, 737, 370, 556, 584, 333, 737, 333,
        400, 584, 333, 333, 333, 556, 537, 278, 333, 333, 365, 556, 834, 834, 834, 611,
        667, 667, 667, 667, 667, 667, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278,
        722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611,
        556, 556, 556, 556, 556, 556, 889, 500, 556, 556, 556, 556, 278, 278, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 584, 611, 556, 556, 556, 556, 500, 556, 500,
    ];

    /** Helvetica-Bold glyph widths for codes 32..255. */
    private const W_BOLD = [
        278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
        975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
        333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
        611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584, 761,
        556, 0, 278, 556, 500, 1000, 556, 556, 333, 1000, 667, 333, 1000, 0, 611, 0,
        0, 278, 278, 500, 500, 350, 556, 1000, 333, 1000, 556, 333, 944, 0, 500, 667,
        278, 333, 556, 556, 556, 556, 280, 556, 333, 737, 370, 556, 584, 333, 737, 333,
        400, 584, 333, 333, 333, 611, 556, 278, 333, 333, 365, 556, 834, 834, 834, 611,
        722, 722, 722, 722, 722, 722, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278,
        722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611,
        556, 556, 556, 556, 556, 556, 889, 556, 556, 556, 556, 556, 278, 278, 278, 278,
        611, 611, 611, 611, 611, 611, 611, 584, 611, 611, 611, 611, 611, 556, 611, 556,
    ];

    /** @var list<string> page content streams */
    private array $pages = [];
    private int $current = -1;
    /** @var array<string,string> */
    private array $meta;

    public function __construct(string $title = '', string $author = '')
    {
        $this->meta = ['Title' => $title, 'Author' => $author, 'Creator' => 'Switch6'];
    }

    public function addPage(): int
    {
        $this->pages[] = '';

        return $this->current = count($this->pages) - 1;
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    public function goToPage(int $index): void
    {
        $this->current = $index;
    }

    // ── text ────────────────────────────────────────────────────────────

    /** UTF-8 to the single-byte Windows-1252 the standard fonts use. Anything it cannot represent becomes ?. */
    public static function encode(string $text): string
    {
        $text = strtr($text, [
            "\u{2192}" => '->', "\u{2190}" => '<-', "\u{25B2}" => '+', "\u{25BC}" => '-', "\u{2212}" => '-',
            "\u{2009}" => ' ', "\u{00A0}" => ' ', "\u{2007}" => ' ',
        ]);
        if (function_exists('mb_convert_encoding')) {
            $prev = mb_substitute_character();
            mb_substitute_character(0x3F);
            $out = mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
            mb_substitute_character($prev);

            return $out;
        }

        return (string) iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
    }

    public function width(string $text, float $size, bool $bold = false): float
    {
        $table = $bold ? self::W_BOLD : self::W_REGULAR;
        $sum = 0;
        foreach (str_split(self::encode($text)) as $ch) {
            $code = ord($ch);
            $sum += $code >= 32 ? ($table[$code - 32] ?? 556) : 0;
        }

        return $sum * $size / 1000;
    }

    /** Longest prefix that fits $max wide, with an ellipsis when it had to be cut. */
    public function fit(string $text, float $size, float $max, bool $bold = false): string
    {
        if ($this->width($text, $size, $bold) <= $max) {
            return $text;
        }
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        while ($chars && $this->width(implode('', $chars) . '…', $size, $bold) > $max) {
            array_pop($chars);
        }

        return implode('', $chars) . '…';
    }

    /** @return list<string> */
    public function wrap(string $text, float $size, float $max, bool $bold = false): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [''] as $para) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($para), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $try = $line === '' ? $word : $line . ' ' . $word;
                if ($line !== '' && $this->width($try, $size, $bold) > $max) {
                    $lines[] = $line;
                    $line = $word;
                } else {
                    $line = $try;
                }
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Draw one line of text. $y is the baseline measured from the top. $align: left | right | center (around $x).
     *
     * @param  array{0:float,1:float,2:float}  $color  rgb 0..1
     */
    public function text(float $x, float $y, string $text, float $size = 10, bool $bold = false, array $color = [0, 0, 0], string $align = 'left'): void
    {
        if ($text === '') {
            return;
        }
        $w = $this->width($text, $size, $bold);
        $x = match ($align) {
            'right'  => $x - $w,
            'center' => $x - $w / 2,
            default  => $x,
        };

        $this->emit(sprintf(
            "BT /%s %s Tf %s rg %s %s Td (%s) Tj ET\n",
            $bold ? 'F2' : 'F1', $this->n($size), $this->rgb($color), $this->n($x), $this->n(self::HEIGHT - $y), $this->escape($text),
        ));
    }

    // ── shapes ──────────────────────────────────────────────────────────

    /** @param array{0:float,1:float,2:float}|null $fill  @param array{0:float,1:float,2:float}|null $stroke */
    public function rect(float $x, float $y, float $w, float $h, ?array $fill = null, ?array $stroke = null, float $lineWidth = 0.6): void
    {
        $op = ($fill && $stroke) ? 'B' : ($fill ? 'f' : 'S');

        $ops = $this->n($lineWidth) . ' w ';
        if ($fill) {
            $ops .= $this->rgb($fill) . ' rg ';
        }
        if ($stroke) {
            $ops .= $this->rgb($stroke) . ' RG ';
        }
        $ops .= sprintf("%s %s %s %s re %s\n", $this->n($x), $this->n(self::HEIGHT - $y - $h), $this->n($w), $this->n($h), $op);

        $this->emit($ops);
    }

    /** @param array{0:float,1:float,2:float} $color  @param list<float>|null $dash */
    public function line(float $x1, float $y1, float $x2, float $y2, array $color = [0, 0, 0], float $width = 0.6, ?array $dash = null): void
    {
        $dashOn  = $dash ? '[' . implode(' ', array_map(fn ($d) => $this->n($d), $dash)) . '] 0 d ' : '';
        $dashOff = $dash ? ' [] 0 d' : '';

        $this->emit(sprintf(
            "%s w %s RG %s%s %s m %s %s l S%s\n",
            $this->n($width), $this->rgb($color), $dashOn,
            $this->n($x1), $this->n(self::HEIGHT - $y1), $this->n($x2), $this->n(self::HEIGHT - $y2),
            $dashOff,
        ));
    }

    /** @param list<array{0:float,1:float}> $points  @param array{0:float,1:float,2:float}|null $fill */
    public function polyline(array $points, array $color, float $width = 1.2, ?array $fill = null): void
    {
        if (count($points) < 2) {
            return;
        }
        $path = '';
        foreach ($points as $i => [$x, $y]) {
            $path .= sprintf('%s %s %s ', $this->n($x), $this->n(self::HEIGHT - $y), $i === 0 ? 'm' : 'l');
        }

        if ($fill) {
            $first = $points[0];
            $last  = $points[count($points) - 1];
            $base  = max(array_column($points, 1));
            $this->emit(sprintf(
                "%s rg %s%s %s l %s %s l h f\n",
                $this->rgb($fill), $path,
                $this->n($last[0]), $this->n(self::HEIGHT - $base), $this->n($first[0]), $this->n(self::HEIGHT - $base),
            ));
        }

        $this->emit(sprintf("%s w %s RG 1 J 1 j %sS\n", $this->n($width), $this->rgb($color), $path));
    }

    // ── output ──────────────────────────────────────────────────────────

    public function output(): string
    {
        $objects = [];                  // index = object number - 1
        $add = function (string $body) use (&$objects): int {
            $objects[] = $body;

            return count($objects);
        };

        $catalog = $add('');            // 1 (filled below)
        $pagesObj = $add('');           // 2
        $f1 = $add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');
        $f2 = $add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>');

        $kids = [];
        foreach ($this->pages ?: [''] as $content) {
            $data = $content;
            $filter = '';
            if (function_exists('gzcompress')) {
                $data = gzcompress($content, 6);
                $filter = ' /Filter /FlateDecode';
            }
            $stream = $add(sprintf("<< /Length %d%s >>\nstream\n%s\nendstream", strlen($data), $filter, $data));
            $kids[] = $add(sprintf(
                '<< /Type /Page /Parent %d 0 R /MediaBox [0 0 %s %s] /Resources << /Font << /F1 %d 0 R /F2 %d 0 R >> >> /Contents %d 0 R >>',
                $pagesObj, $this->n(self::WIDTH), $this->n(self::HEIGHT), $f1, $f2, $stream,
            ));
        }

        $objects[$catalog - 1] = sprintf('<< /Type /Catalog /Pages %d 0 R >>', $pagesObj);
        $objects[$pagesObj - 1] = sprintf('<< /Type /Pages /Kids [%s] /Count %d >>',
            implode(' ', array_map(fn ($k) => "{$k} 0 R", $kids)), count($kids));

        $info = $add(sprintf('<< /Title (%s) /Author (%s) /Creator (%s) >>',
            $this->escape($this->meta['Title']), $this->escape($this->meta['Author']), $this->escape($this->meta['Creator'])));

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[$i] = strlen($out);
            $out .= ($i + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }

        $xref = strlen($out);
        $out .= 'xref' . "\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $off) {
            $out .= sprintf("%010d 00000 n \n", $off);
        }
        $out .= sprintf("trailer\n<< /Size %d /Root %d 0 R /Info %d 0 R >>\nstartxref\n%d\n%%%%EOF\n", count($objects) + 1, $catalog, $info, $xref);

        return $out;
    }

    // ── internals ───────────────────────────────────────────────────────

    private function emit(string $ops): void
    {
        if ($this->current < 0) {
            $this->addPage();
        }
        $this->pages[$this->current] .= $ops;
    }

    private function n(float|int|string $v): string
    {
        return rtrim(rtrim(sprintf('%.3F', (float) $v), '0'), '.') ?: '0';
    }

    /** @param array{0:float,1:float,2:float} $c */
    private function rgb(array $c): string
    {
        return $this->n($c[0]) . ' ' . $this->n($c[1]) . ' ' . $this->n($c[2]);
    }

    private function escape(string $text): string
    {
        return strtr(self::encode($text), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ']);
    }
}
