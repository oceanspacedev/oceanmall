<?php

declare(strict_types=1);

namespace App\Support;

/**
 * What staff read of a provider's error. The log and the stored record keep the whole text: a cURL
 * line with the provider's address tells staff neither what happened nor what to do.
 */
final class StaffErrorText
{
    public static function provider(string $message): string
    {
        // Our own sentence may stand in front of the provider's: that one is for staff already.
        $text = trim((string) preg_replace('/^API error from \[[^\]]*\]:\s*/i', '', trim($message)));

        if (preg_match('/^(cURL error \d+|Connection (refused|timed out)|Operation timed out|Could not resolve host)/i', $text) === 1) {
            return 'Server penyedia tidak bisa dihubungi. Coba lagi beberapa menit lagi.';
        }

        return $text;
    }
}
