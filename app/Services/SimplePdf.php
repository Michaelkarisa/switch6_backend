<?php

namespace App\Services;

use App\Services\Reports\PdfWriter;

/** Dependency-free A4 portrait text PDF, for legal documents and invoices. */
class SimplePdf
{
    /** @param array<int,array{0:string,1?:string}> $blocks [text, 'h1'|'h2'|'p'] */
    public static function render(array $blocks, string $footer): string
    {
        $pages = [''];
        $y = 790.0;
        foreach ($blocks as $block) {
            [$text, $style] = [$block[0], $block[1] ?? 'p'];
            [$font, $size] = match ($style) { 'h1' => ['F2', 18], 'h2' => ['F2', 12], default => ['F1', 10] };
            foreach (self::wrap(self::encode($text), $font, $size, 495) as $line) {
                if ($y < 60) {
                    $pages[] = '';
                    $y = 790.0;
                }
                $pages[count($pages) - 1] .= self::text($line, $font, $size, $y);
                $y -= $size * 1.45;
            }
            $y -= $style === 'p' ? 4 : 8;
        }

        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'];
        $kids = [];
        foreach ($pages as $i => $content) {
            $content .= self::text(self::encode($footer . '  |  Page ' . ($i + 1) . ' of ' . count($pages)), 'F1', 8, 30);
            $n = 5 + $i * 2;
            $kids[] = "{$n} 0 R";
            $objects[$n] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ($n + 1) . ' 0 R >>';
            $objects[$n + 1] = '<< /Length ' . strlen($content) . " >>\nstream\n{$content}\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $xref = 'xref' . "\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($objects as $id => $body) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        return $pdf . $xref . 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . strlen($pdf) . "\n%%EOF";
    }

    private static function encode(string $s): string
    {
        return iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', str_replace(['→', '✓'], ['>', '-'], $s)) ?: '';
    }

    private static function text(string $line, string $font, int $size, float $y): string
    {
        return sprintf("BT /%s %d Tf 50 %.1f Td (%s) Tj ET\n", $font, $size, $y, str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line));
    }

    private static function wrap(string $text, string $font, int $size, float $max): array
    {
        $width = function (string $s) use ($font, $size) {
            $w = 0;
            for ($i = 0, $n = strlen($s); $i < $n; $i++) {
                $w += PdfWriter::WIDTHS[$font][ord($s[$i]) - 32] ?? 556;
            }

            return $w * $size / 1000;
        };
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/', trim($text)) as $word) {
            $try = $line === '' ? $word : "{$line} {$word}";
            if ($line !== '' && $width($try) > $max) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $try;
            }
        }

        return [...$lines, $line];
    }
}
