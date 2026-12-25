<?php

declare(strict_types=1);

namespace App\Shipping;

/**
 * Reads a warehouse pin point as staff type or paste it.
 *
 * The two fields are plain text on purpose. A browser's number field hands over
 * an empty value for text it cannot read as a number (Safari, Firefox) or
 * rewrites it (Chrome glues a pasted "lat, long" into one number and drops a
 * typographic minus), so the server never saw what was typed and saved an empty
 * or a wrong pin point without a word.
 */
final class PinPointInput
{
    private const string NUMBER = '[+-]?\d+(?:[.,]\d+)?';

    /**
     * Decimal degrees for the two fields. A point copied from a map ("lat, long")
     * and pasted into either field fills both. Text that is no coordinate comes
     * back as typed, for the form's rules to refuse.
     *
     * @return array{latitude: ?string, longitude: ?string}
     */
    public static function read(mixed $latitude, mixed $longitude): array
    {
        foreach ([$latitude, $longitude] as $typed) {
            $pair = self::pair(self::cleaned($typed));

            if ($pair !== null) {
                return ['latitude' => $pair[0], 'longitude' => $pair[1]];
            }
        }

        return ['latitude' => self::decimal($latitude), 'longitude' => self::decimal($longitude)];
    }

    /**
     * The text without what people add around a coordinate: a typographic minus
     * or dash for the sign, a degree sign after the number, brackets around a pair.
     */
    private static function cleaned(mixed $value): ?string
    {
        if (! is_scalar($value) || is_bool($value)) {
            return null;
        }

        $text = str_replace(['−', '‒', '–', '—', '°'], ['-', '-', '-', '-', ''], (string) $value);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text), " \t\n\r\0\x0B()[]");

        return $text === '' ? null : $text;
    }

    /**
     * @return array{string, string}|null
     */
    private static function pair(?string $typed): ?array
    {
        // One number first: "-6,7114" is a decimal comma, not latitude -6 and longitude 7114.
        if ($typed === null || self::isNumber($typed)) {
            return null;
        }

        if (preg_match('/^('.self::NUMBER.')(?:\s*[,;]\s*|\s+)('.self::NUMBER.')$/', $typed, $found) !== 1) {
            return null;
        }

        return [str_replace(',', '.', $found[1]), str_replace(',', '.', $found[2])];
    }

    private static function decimal(mixed $value): ?string
    {
        $cleaned = self::cleaned($value);

        if ($cleaned === null) {
            return null;
        }

        return self::isNumber($cleaned) ? str_replace(',', '.', $cleaned) : trim((string) $value);
    }

    private static function isNumber(string $typed): bool
    {
        return preg_match('/^'.self::NUMBER.'$/', $typed) === 1;
    }
}
