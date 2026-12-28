<?php

declare(strict_types=1);

namespace App\Support;

use Shopper\Payment\Facades\Payment;
use Throwable;

/** What staff read where a record holds only a provider's code. */
final class ProviderNames
{
    public static function payment(?string $code): string
    {
        $code = trim((string) $code);

        if ($code === '' || $code === 'manual') {
            return $code === '' ? '-' : 'Manual';
        }

        try {
            return Payment::driver($code)->name();
        } catch (Throwable) {
            // A driver that is no longer installed: old records keep its code.
            return ucfirst($code);
        }
    }
}
