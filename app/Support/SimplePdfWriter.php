<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Minimal zero-dependency PDF 1.4 writer using standard Type-1 Helvetica & Courier fonts.
 * Coordinates use a top-down origin in points (1 mm = 2.83465 pt).
 */
final class SimplePdfWriter
{
    public const A4_WIDTH = 595.28;

    public const A4_HEIGHT = 841.89;

    public const THERMAL_WIDTH = 283.46; // 100 mm

    public const THERMAL_HEIGHT = 425.20; // 150 mm

    /**
     * Standard Adobe AFM glyph widths (in 1/1000 em) for ASCII 32..126 in Helvetica.
     *
     * @var array<int, int>
     */
    private const HELVETICA_WIDTHS = [
        32 => 278, 33 => 278, 34 => 355, 35 => 556, 36 => 556, 37 => 889, 38 => 667, 39 => 191,
        40 => 333, 41 => 333, 42 => 389, 43 => 584, 44 => 278, 45 => 333, 46 => 278, 47 => 278,
        48 => 556, 49 => 556, 50 => 556, 51 => 556, 52 => 556, 53 => 556, 54 => 556, 55 => 556,
        56 => 556, 57 => 556, 58 => 278, 59 => 278, 60 => 584, 61 => 584, 62 => 584, 63 => 556,
        64 => 1015, 65 => 667, 66 => 667, 67 => 722, 68 => 722, 69 => 667, 70 => 611, 71 => 778,
        72 => 722, 73 => 278, 74 => 500, 75 => 667, 76 => 556, 77 => 833, 78 => 722, 79 => 778,
        80 => 667, 81 => 778, 82 => 722, 83 => 667, 84 => 611, 85 => 722, 86 => 667, 87 => 944,
        88 => 667, 89 => 667, 90 => 611, 91 => 278, 92 => 278, 93 => 278, 94 => 469, 95 => 556,
        96 => 333, 97 => 556, 98 => 556, 99 => 500, 100 => 556, 101 => 556, 102 => 278, 103 => 556,
        104 => 556, 105 => 222, 106 => 222, 107 => 500, 108 => 222, 109 => 833, 110 => 556, 111 => 556,
        112 => 556, 113 => 556, 114 => 333, 115 => 500, 116 => 278, 117 => 556, 118 => 500, 119 => 722,
        120 => 500, 121 => 500, 122 => 500, 123 => 334, 124 => 260, 125 => 334, 126 => 584,
    ];

    /** @var list<array{width: float, height: float, ops: list<string>}> */
    private array $pages = [];

    private int $currentPage = -1;

    public function addPage(float $width = self::A4_WIDTH, float $height = self::A4_HEIGHT): self
    {
        $this->pages[] = [
            'width' => $width,
            'height' => $height,
            'ops' => [],
        ];
        $this->currentPage = count($this->pages) - 1;

        return $this;
    }

    public function pageWidth(): float
    {
        return $this->pages[$this->currentPage]['width'];
    }

    public function pageHeight(): float
    {
        return $this->pages[$this->currentPage]['height'];
    }

    /**
     * @param  array{0: float, 1: float, 2: float}|null  $fillRgb
     * @param  array{0: float, 1: float, 2: float}|null  $strokeRgb
     */
    public function rect(
        float $x,
        float $top,
        float $width,
        float $height,
        ?array $fillRgb = null,
        ?array $strokeRgb = null,
        float $lineWidth = 0.75,
    ): self {
        $y = $this->pdfY($top + $height);
        $ops = [];

        if ($fillRgb !== null) {
            $ops[] = sprintf('%.3F %.3F %.3F rg', $fillRgb[0], $fillRgb[1], $fillRgb[2]);
        }

        if ($strokeRgb !== null) {
            $ops[] = sprintf('%.2F w %.3F %.3F %.3F RG', $lineWidth, $strokeRgb[0], $strokeRgb[1], $strokeRgb[2]);
        }

        $paintOp = match (true) {
            $fillRgb !== null && $strokeRgb !== null => 'B',
            $fillRgb !== null => 'f',
            default => 'S',
        };

        $ops[] = sprintf('%.2F %.2F %.2F %.2F re %s', $x, $y, $width, $height, $paintOp);
        $this->appendOps($ops);

        return $this;
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $strokeRgb
     */
    public function line(
        float $x1,
        float $top1,
        float $x2,
        float $top2,
        array $strokeRgb = [0.85, 0.87, 0.90],
        float $lineWidth = 0.75,
    ): self {
        $this->appendOps([
            sprintf(
                '%.2F w %.3F %.3F %.3F RG %.2F %.2F m %.2F %.2F l S',
                $lineWidth,
                $strokeRgb[0],
                $strokeRgb[1],
                $strokeRgb[2],
                $x1,
                $this->pdfY($top1),
                $x2,
                $this->pdfY($top2),
            ),
        ]);

        return $this;
    }

    /**
     * Draw single-line text positioned from the top of the page.
     *
     * @param  array{0: float, 1: float, 2: float}  $rgb
     */
    public function text(
        float $x,
        float $top,
        string $text,
        float $size = 10.0,
        bool $bold = false,
        array $rgb = [0.067, 0.094, 0.153],
        string $align = 'left',
        float $boxWidth = 0.0,
        bool $mono = false,
    ): self {
        $fontRef = match (true) {
            $mono && $bold => 'F4',
            $mono => 'F3',
            $bold => 'F2',
            default => 'F1',
        };

        $normalized = self::normalizeText($text);

        if ($align !== 'left' && $boxWidth > 0) {
            $textWidth = $this->measureText($normalized, $size, $bold, $mono);

            if ($align === 'right') {
                $x = $x + $boxWidth - $textWidth;
            } elseif ($align === 'center') {
                $x = $x + max(0.0, ($boxWidth - $textWidth) / 2.0);
            }
        }

        // Baseline sits roughly 0.78 * fontSize below top edge of text line.
        $baselineY = $this->pdfY($top + ($size * 0.78));
        $escaped = self::escapePdfString($normalized);

        $this->appendOps([
            sprintf(
                'BT %.3F %.3F %.3F rg /%s %.2F Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET',
                $rgb[0],
                $rgb[1],
                $rgb[2],
                $fontRef,
                $size,
                $x,
                $baselineY,
                $escaped,
            ),
        ]);

        return $this;
    }

    /**
     * Draw wrapped paragraph and return total height consumed in points.
     *
     * @param  array{0: float, 1: float, 2: float}  $rgb
     */
    public function wrappedText(
        float $x,
        float $top,
        float $maxWidth,
        string $text,
        float $size = 9.0,
        bool $bold = false,
        array $rgb = [0.067, 0.094, 0.153],
        float $lineHeight = 0.0,
        string $align = 'left',
    ): float {
        $effectiveLineHeight = $lineHeight > 0 ? $lineHeight : ($size * 1.35);
        $lines = $this->wrapText($text, $maxWidth, $size, $bold);

        foreach ($lines as $idx => $line) {
            $this->text($x, $top + ($idx * $effectiveLineHeight), $line, $size, $bold, $rgb, $align, $maxWidth);
        }

        return max(1, count($lines)) * $effectiveLineHeight;
    }

    public function barcodeCode128(float $x, float $top, float $width, float $height, string $value): self
    {
        ['totalWidth' => $totalModules, 'bars' => $bars] = Code128Svg::encodeRuns($value);

        if ($totalModules <= 0) {
            return $this;
        }

        $unit = $width / $totalModules;
        $y = $this->pdfY($top + $height);

        $ops = ['0.000 0.000 0.000 rg'];
        foreach ($bars as $bar) {
            $barX = $x + ($bar['x'] * $unit);
            $barW = $bar['w'] * $unit;
            $ops[] = sprintf('%.2F %.2F %.2F %.2F re f', $barX, $y, $barW, $height);
        }

        $this->appendOps($ops);

        return $this;
    }

    public function measureText(string $text, float $size, bool $bold = false, bool $mono = false): float
    {
        $normalized = self::normalizeText($text);
        $len = strlen($normalized);

        if ($mono) {
            return $len * 0.60 * $size;
        }

        $units = 0;
        for ($i = 0; $i < $len; $i++) {
            $ord = ord($normalized[$i]);
            $units += self::HELVETICA_WIDTHS[$ord] ?? 556;
        }

        // Bold Helvetica glyphs are slightly wider (~5% average).
        $factor = $bold ? 1.05 : 1.0;

        return ($units / 1000.0) * $size * $factor;
    }

    /**
     * @return list<string>
     */
    public function wrapText(string $text, float $maxWidth, float $size, bool $bold = false, bool $mono = false): array
    {
        $normalized = self::normalizeText($text);
        $paragraphs = preg_split("/\r\n|\n|\r/", $normalized) ?: [$normalized];
        $lines = [];

        foreach ($paragraphs as $paragraph) {
            $trimmed = trim($paragraph);
            if ($trimmed === '') {
                if (count($paragraphs) > 1) {
                    $lines[] = '';
                }

                continue;
            }

            $words = preg_split('/\s+/', $trimmed) ?: [$trimmed];
            $current = '';

            foreach ($words as $word) {
                if ($current === '') {
                    if ($this->measureText($word, $size, $bold, $mono) <= $maxWidth) {
                        $current = $word;
                    } else {
                        foreach ($this->breakLongWord($word, $maxWidth, $size, $bold, $mono) as $chunk) {
                            if ($current !== '') {
                                $lines[] = $current;
                            }
                            $current = $chunk;
                        }
                    }

                    continue;
                }

                $candidate = $current.' '.$word;
                if ($this->measureText($candidate, $size, $bold, $mono) <= $maxWidth) {
                    $current = $candidate;
                } else {
                    $lines[] = $current;
                    if ($this->measureText($word, $size, $bold, $mono) <= $maxWidth) {
                        $current = $word;
                    } else {
                        $current = '';
                        foreach ($this->breakLongWord($word, $maxWidth, $size, $bold, $mono) as $chunk) {
                            if ($current !== '') {
                                $lines[] = $current;
                            }
                            $current = $chunk;
                        }
                    }
                }
            }

            if ($current !== '') {
                $lines[] = $current;
            }
        }

        return $lines === [] ? [''] : $lines;
    }

    public function output(): string
    {
        if ($this->pages === []) {
            $this->addPage();
        }

        $objects = [];

        // 1: Catalog, 2: Pages, 3..6: Fonts, then per page (Content + Page).
        $pageObjectIds = [];
        $fontIds = [
            'F1' => 3,
            'F2' => 4,
            'F3' => 5,
            'F4' => 6,
        ];

        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objects[5] = '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>';
        $objects[6] = '<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold /Encoding /WinAnsiEncoding >>';

        $nextId = 7;
        foreach ($this->pages as $page) {
            $stream = implode("\n", $page['ops']);
            $contentId = $nextId++;
            $pageId = $nextId++;
            $pageObjectIds[] = $pageId;

            $objects[$contentId] = sprintf("<< /Length %d >>\nstream\n%s\nendstream", strlen($stream), $stream);
            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 %d 0 R /F2 %d 0 R /F3 %d 0 R /F4 %d 0 R >> >> /Contents %d 0 R >>',
                $page['width'],
                $page['height'],
                $fontIds['F1'],
                $fontIds['F2'],
                $fontIds['F3'],
                $fontIds['F4'],
                $contentId,
            );
        }

        $kids = implode(' ', array_map(static fn (int $id): string => $id.' 0 R', $pageObjectIds));
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', $kids, count($pageObjectIds));

        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id." 0 obj\n".$body."\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n";
        $pdf .= "0000000000 65535 f \n";

        for ($id = 1; $id <= count($objects); $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }

        $pdf .= "trailer\n";
        $pdf .= sprintf("<< /Size %d /Root 1 0 R >>\n", $count);
        $pdf .= "startxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }

    private function pdfY(float $top): float
    {
        return $this->pages[$this->currentPage]['height'] - $top;
    }

    /**
     * @param  list<string>  $ops
     */
    private function appendOps(array $ops): void
    {
        foreach ($ops as $op) {
            $this->pages[$this->currentPage]['ops'][] = $op;
        }
    }

    /**
     * @return list<string>
     */
    private function breakLongWord(string $word, float $maxWidth, float $size, bool $bold, bool $mono): array
    {
        $chunks = [];
        $buf = '';

        // A SKU breaks after a hyphen, slash or underscore ("RAPA-AR-" over
        // "TEMPERED-GLASS-31"), inside a part only when that part alone is
        // wider than the line.
        foreach (preg_split('/(?<=[-\/_])/', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [$word] as $part) {
            if ($this->measureText($buf.$part, $size, $bold, $mono) <= $maxWidth) {
                $buf .= $part;

                continue;
            }

            if ($buf !== '' && $this->measureText($part, $size, $bold, $mono) <= $maxWidth) {
                $chunks[] = $buf;
                $buf = $part;

                continue;
            }

            $len = strlen($part);
            for ($i = 0; $i < $len; $i++) {
                $ch = $part[$i];
                if ($buf !== '' && $this->measureText($buf.$ch, $size, $bold, $mono) > $maxWidth) {
                    $chunks[] = $buf;
                    $buf = $ch;
                } else {
                    $buf .= $ch;
                }
            }
        }

        if ($buf !== '') {
            $chunks[] = $buf;
        }

        return $chunks === [] ? [''] : $chunks;
    }

    private static function normalizeText(string $text): string
    {
        // Already converted (wrapText() hands back converted lines): converting
        // again reads them as UTF-8 and drops every letter outside ASCII.
        if (! mb_check_encoding($text, 'UTF-8')) {
            return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text) ?? $text;
        }

        $replaced = str_replace(
            ["\u{00A0}", "\u{202F}", '—', '–', '·', '•', '“', '”', '‘', '’', '…'],
            [' ', ' ', '-', '-', '|', '-', '"', '"', "'", "'", '...'],
            $text,
        );

        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $replaced);
            if ($converted !== false) {
                return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $converted) ?? $converted;
            }
        }

        return preg_replace('/[^\x20-\x7E\r\n]/', '', $replaced) ?? $replaced;
    }

    private static function escapePdfString(string $text): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }
}
