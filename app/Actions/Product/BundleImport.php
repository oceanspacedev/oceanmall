<?php

declare(strict_types=1);

namespace App\Actions\Product;

/** What a bundle CSV changes, or why it changes nothing (App\Actions\Product\ImportBundles). */
final readonly class BundleImport
{
    /** The bundles whose contents the file replaces, listed one by one at most. */
    public const int LISTED = 500;

    /**
     * @param  list<array{rows: list<int>, message: string}>  $errors  By first row; rows empty for the file as a whole
     * @param  list<array{sku: ?string, name: string, units: int}>  $cleared  Own stock of the SKUs that become bundles
     * @param  string  $fingerprint  The SKUs, contents and own stock it was read against
     * @param  list<array{sku: ?string, name: string, before: list<string>, after: list<string>}>  $changes  The first LISTED bundles whose contents the file replaces: what each holds now and will hold, per bundle
     */
    public function __construct(
        public array $errors,
        public int $new = 0,
        public int $changed = 0,
        public int $unchanged = 0,
        public array $cleared = [],
        public string $fingerprint = '',
        public bool $applied = false,
        public array $changes = [],
    ) {}

    public function failed(): bool
    {
        return $this->errors !== [];
    }

    public function clearedUnits(): int
    {
        return array_sum(array_column($this->cleared, 'units'));
    }

    /** "Baris 2–4, 9" */
    public static function rows(array $rows): string
    {
        $ranges = [];

        foreach ($rows as $row) {
            $last = array_key_last($ranges);

            if ($last !== null && $ranges[$last][1] === $row - 1) {
                $ranges[$last][1] = $row;
            } else {
                $ranges[] = [$row, $row];
            }
        }

        return 'Baris '.implode(', ', array_map(
            static fn (array $range): string => $range[0] === $range[1] ? (string) $range[0] : $range[0].'–'.$range[1],
            $ranges,
        ));
    }
}
