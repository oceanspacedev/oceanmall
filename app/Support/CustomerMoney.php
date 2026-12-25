<?php

declare(strict_types=1);

namespace App\Support;

/**
 * An amount as the buyer reads it: "Rp104.000", as the storefront
 * (resources/js/lib/money.ts) and the app (mobile/lib/format.ts) write it.
 * Shopper's shopper_money_format() puts a space after "Rp"; cpanel keeps that.
 */
final class CustomerMoney
{
    public static function format(int $amount, string $currency): string
    {
        return preg_replace('/Rp[\s\x{00A0}]+/u', 'Rp', shopper_money_format($amount, $currency)) ?? '';
    }
}
