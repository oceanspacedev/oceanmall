<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Arr;

/**
 * The names, addresses and contacts this request or job has handled, so that an error repeating one can
 * be cut before it is reported: a courier refusing a parcel likes to quote its receiver. Bound as scoped,
 * so it is forgotten with the request or job.
 */
final class PersonalWords
{
    private const string PERSONAL = '~name|nama|addr|alamat|street|phone|email|note|contact|receiver|recipient|search|keyword|password~i';

    private const string GOODS = '~item|product|(?:courier|carrier|service|bank|brand|channel|platform|country|display|(?<!pro)file)(?:[^.]*|\.name)$~i';

    private const int LIMIT = 500;

    /** @var array<string, true> */
    private array $words = [];

    /** @param array<array-key, mixed> $data what was typed in a form or sent to a provider */
    public function hear(array $data): void
    {
        foreach (Arr::dot($data) as $path => $value) {
            if (! is_string($value) || preg_match(self::PERSONAL, (string) $path) !== 1 || preg_match(self::GOODS, (string) $path) === 1) {
                continue;
            }

            $value = trim(mb_substr($value, 0, 250));

            // Each word as well: a provider shortens an address or repeats a first name.
            foreach ([$value, ...(preg_split('~[\s,;]+~u', $value) ?: [])] as $word) {
                if (preg_match('~\pL.*\pL.*\pL|\d{8}~u', $word) === 1) {
                    unset($this->words[$word]);
                    $this->words[$word] = true;
                }
            }
        }

        // A command works through many orders: the latest matter.
        $this->words = array_slice($this->words, -self::LIMIT, null, true);
    }

    /** A pattern for all of them, the longest first; null when none was heard. */
    public function pattern(): ?string
    {
        $words = array_map(strval(...), array_keys($this->words));

        if ($words === []) {
            return null;
        }

        usort($words, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return '~(?<![\pL\pN])(?:'.implode('|', array_map(static fn (string $word): string => preg_quote($word, '~'), $words)).')(?![\pL\pN])~iu';
    }
}
