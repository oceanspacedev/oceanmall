<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Zero-dependency Code 128B linear barcode SVG generator for thermal labels.
 */
final class Code128Svg
{
    /**
     * Standard ISO/IEC 15417 Code 128 bar/space width patterns (indices 0..106).
     *
     * @var list<string>
     */
    private const PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    public static function render(string $value, int $height = 46): string
    {
        ['sanitized' => $sanitized, 'totalWidth' => $totalWidth, 'bars' => $bars] = self::encodeRuns($value);

        $rects = array_map(
            static fn (array $bar): string => sprintf(
                '<rect x="%d" y="0" width="%d" height="%d" fill="#000"/>',
                $bar['x'],
                $bar['w'],
                $height,
            ),
            $bars,
        );

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" width="100%%" height="%d" role="img" aria-label="%s" shape-rendering="crispEdges"><rect width="%d" height="%d" fill="#fff"/>%s</svg>',
            $totalWidth,
            $height,
            $height,
            htmlspecialchars($sanitized, ENT_QUOTES, 'UTF-8'),
            $totalWidth,
            $height,
            implode('', $rects),
        );
    }

    /**
     * @return array{sanitized: string, totalWidth: int, bars: list<array{x: int, w: int}>}
     */
    public static function encodeRuns(string $value): array
    {
        $sanitized = preg_replace('/[^\x20-\x7E]/', '', trim($value)) ?: 'ORDER';

        $codes = [104]; // Start Code B
        $checksum = 104;
        $len = strlen($sanitized);

        for ($i = 0; $i < $len; $i++) {
            $code = ord($sanitized[$i]) - 32;
            $codes[] = $code;
            $checksum += $code * ($i + 1);
        }

        $codes[] = $checksum % 103;
        $codes[] = 106; // Stop

        $x = 10; // Quiet zone left
        $bars = [];

        foreach ($codes as $code) {
            $pattern = self::PATTERNS[$code] ?? self::PATTERNS[0];
            $pLen = strlen($pattern);

            for ($j = 0; $j < $pLen; $j++) {
                $width = (int) $pattern[$j];

                if ($j % 2 === 0) {
                    $bars[] = ['x' => $x, 'w' => $width];
                }

                $x += $width;
            }
        }

        return [
            'sanitized' => $sanitized,
            'totalWidth' => $x + 10,
            'bars' => $bars,
        ];
    }
}
