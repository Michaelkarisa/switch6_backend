<?php

namespace App\Services\Reports;

/** Terms and Privacy Policy, laid out like the report PDFs: same header, colours, highlights box and footer. */
final class LegalPdf
{
    private const TEXT = '0C1623', MUTED = '566880', GREEN = '0A8F52', BORDER = 'E3E6EA', SURFACE2 = 'F6F8FB';

    /**
     * @param array<int,string> $summary
     * @param array<int,array{title:string,html:string}> $sections
     */
    public static function render(string $title, string $version, string $effective, array $summary, array $sections): string
    {
        $footer = 'DimbaCast Broadcast Studio  |  ' . $title;
        $w = new PdfWriter($footer, $footer);
        $x = PdfWriter::M;

        $w->brand('Legal', 'Generated', date('j M Y, H:i'));
        $y = $w->y() + 44;
        $w->text($x, $y, $title, 'F2', 22, self::TEXT);
        $y += 15;
        $w->text($x, $y, "Version {$version}   |   Effective {$effective}", 'F1', 8.5, self::MUTED);
        $y += 10;
        $w->rect($x, $y, 56, 2.5, self::GREEN);
        $w->line($x + 56, $y + 1.2, PdfWriter::W - $x, $y + 1.2, self::BORDER, 0.8);
        $w->setY($y + 16);

        if ($summary) {
            self::summary($w, $summary);
        }

        foreach ($sections as $s) {
            $w->ensure(48);                        // never leave a heading alone at the foot of a page
            $w->advance(6);
            $w->text($x, $w->y() + 11, self::clean($s['title']), 'F2', 11, self::TEXT);
            $w->advance(19);
            foreach (self::blocks($s['html']) as [$kind, $text]) {
                $indent = $kind === 'li' ? 14 : 0;
                $font = $kind === 'h' ? 'F2' : 'F1';
                foreach ($w->wrap($text, $font, 9, PdfWriter::CW - $indent) as $i => $line) {
                    $w->ensure(12.5);
                    if ($kind === 'li' && $i === 0) {
                        $w->rect($x + 4, $w->y() + 3, 3, 3, self::GREEN, null, 1.5);
                    }
                    $w->text($x + $indent, $w->y() + 9, $line, $font, 9, self::TEXT);
                    $w->advance(12.5);
                }
                $w->advance($kind === 'li' ? 2 : 5);
            }
        }

        return $w->output();
    }

    private static function summary(PdfWriter $w, array $summary): void
    {
        $wrapped = array_map(fn ($l) => $w->wrap(self::clean($l), 'F1', 9, PdfWriter::CW - 40), $summary);
        $h = 28 + array_sum(array_map(fn ($ls) => count($ls) * 12.5 + 2, $wrapped));
        $w->ensure($h);
        $x = PdfWriter::M;
        $y = $w->y();
        $w->rect($x, $y, PdfWriter::CW, $h, self::SURFACE2, self::BORDER, 6);
        $w->text($x + 14, $y + 17, 'SUMMARY', 'F2', 7.5, self::MUTED);
        $cy = $y + 31;
        foreach ($wrapped as $ls) {
            $w->rect($x + 15, $cy - 6, 3, 3, self::GREEN, null, 1.5);
            foreach ($ls as $line) {
                $w->text($x + 24, $cy, $line, 'F1', 9, self::TEXT);
                $cy += 12.5;
            }
            $cy += 2;
        }
        $w->setY($y + $h + 10);
    }

    /** Section HTML as plain blocks: [p|li|h, text]. */
    private static function blocks(string $html): array
    {
        $html = preg_replace(
            ['/<li[^>]*>/i', '/<h\d[^>]*>/i', '/<\/(td|th)>\s*(?=<(td|th))/i', '/<\/(p|li|div|ul|ol|h\d|button|tr|table)>|<br\s*\/?>/i'],
            ["\n\x01", "\n\x02", ' | ', "\n"],
            $html
        );
        $blocks = [];
        $pending = '';
        foreach (explode("\n", strip_tags($html)) as $line) {
            $kind = str_starts_with($line, "\x01") ? 'li' : (str_starts_with($line, "\x02") ? 'h' : $pending);
            $text = self::clean(str_replace(["\x01", "\x02"], '', $line));
            if ($text === '') {
                $pending = $kind;      // e.g. <li><p>…: the marker belongs to the next line
                continue;
            }
            $blocks[] = [$kind ?: 'p', $text];
            $pending = '';
        }

        return $blocks;
    }

    private static function clean(string $s): string
    {
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/', ' ', str_replace(['→', '✓'], ['>', '-'], $s)));
    }
}
