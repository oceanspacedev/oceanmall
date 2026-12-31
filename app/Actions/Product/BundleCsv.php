<?php

declare(strict_types=1);

namespace App\Actions\Product;

/**
 * The bundle CSV: a header row naming sku_bundle, sku_isi and jumlah in any
 * order, one row per component; other columns are ignored. Comma or
 * semicolon separated (Excel set to Indonesian writes semicolons), UTF-8
 * with or without a byte order mark.
 *
 * A cell a spreadsheet would run as a formula is written with a leading
 * apostrophe and read back without it.
 */
final class BundleCsv
{
    public const array COLUMNS = ['sku_bundle', 'sku_isi', 'jumlah'];

    public const array EXPORT_COLUMNS = ['sku_bundle', 'nama_bundle', 'sku_isi', 'nama_isi', 'jumlah'];

    public const int MAX_ROWS = 5000;

    private const string BOM = "\xEF\xBB\xBF";

    /** What starts a formula, and the apostrophe that escapes one. */
    private const string FORMULA = "=+-@\t\r'";

    /**
     * The rows by their number in a spreadsheet (the header is row 1), empty
     * rows left out; or why the file cannot be read at all.
     *
     * @return array{rows: array<int, array{bundle: string, component: string, quantity: string}>, error: ?string}
     */
    public static function read(string $contents): array
    {
        if (str_starts_with($contents, self::BOM)) {
            $contents = substr($contents, strlen(self::BOM));
        }

        if (! mb_check_encoding($contents, 'UTF-8')) {
            return self::refused('Berkas bukan teks UTF-8. Simpan ulang sebagai "CSV UTF-8".');
        }

        if (trim($contents) === '') {
            return self::refused('Berkasnya kosong.');
        }

        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $contents);
        rewind($stream);

        $firstLine = (string) strtok($contents, "\r\n");
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
        $header = array_map(static fn (?string $name): string => mb_strtolower(trim((string) $name)), fgetcsv($stream, null, $delimiter, '"', '') ?: []);
        $columns = [];

        foreach (self::COLUMNS as $column) {
            $found = array_keys($header, $column, true);

            if (count($found) > 1) {
                fclose($stream);

                return self::refused("Kolom {$column} ada lebih dari satu di baris judul.");
            }

            $columns[$column] = $found[0] ?? null;
        }

        if (in_array(null, $columns, true)) {
            fclose($stream);
            $missing = implode(', ', array_keys(array_filter($columns, static fn (?int $index): bool => $index === null)));

            return self::refused("Baris judul tidak punya kolom {$missing}. Baris pertama harus berisi sku_bundle, sku_isi dan jumlah.");
        }

        $rows = [];
        $number = 1;

        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $number++;
            $row = [
                'bundle' => self::value($cells[$columns['sku_bundle']] ?? ''),
                'component' => self::value($cells[$columns['sku_isi']] ?? ''),
                'quantity' => trim((string) ($cells[$columns['jumlah']] ?? '')),
            ];

            if (implode('', $row) === '') {
                continue;
            }

            if (count($rows) === self::MAX_ROWS) {
                fclose($stream);

                return self::refused('Berkasnya lebih dari '.number_format(self::MAX_ROWS, 0, ',', '.').' baris. Bagi menjadi beberapa berkas.');
            }

            $rows[$number] = $row;
        }

        fclose($stream);

        if ($rows === []) {
            return self::refused('Berkasnya tidak berisi baris di bawah baris judul.');
        }

        return ['rows' => $rows, 'error' => null];
    }

    /**
     * The export: UTF-8 with a byte order mark, so Excel reads the names.
     *
     * @param  iterable<list<string|int|null>>  $rows  In the order of EXPORT_COLUMNS
     */
    public static function write(iterable $rows): string
    {
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, self::BOM);
        fputcsv($stream, self::EXPORT_COLUMNS, ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($stream, array_map(static fn (string|int|null $cell): string|int => is_string($cell) ? self::cell($cell) : ($cell ?? ''), $row), ',', '"', '');
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /** A text cell as written: one a spreadsheet would run as a formula gets a leading apostrophe. */
    public static function cell(string $text): string
    {
        return $text !== '' && str_contains(self::FORMULA, $text[0]) ? "'".$text : $text;
    }

    /** A cell as read: trimmed, and the apostrophe cell() wrote taken off again. */
    public static function value(?string $cell): string
    {
        $text = trim((string) $cell);

        return strlen($text) > 1 && $text[0] === "'" && str_contains(self::FORMULA, $text[1]) ? substr($text, 1) : $text;
    }

    /** @return array{rows: array{}, error: string} */
    private static function refused(string $error): array
    {
        return ['rows' => [], 'error' => $error];
    }
}
