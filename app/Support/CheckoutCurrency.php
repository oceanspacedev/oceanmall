<?php

declare(strict_types=1);

namespace App\Support;

use Shopper\Cart\Models\Cart;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The one currency checkout sells in (config shopper.cart.checkout_currency,
 * IDR): the payment rails, the couriers and the PPN rules are rupiah only. A
 * cart in another currency (filled while browsing another zone) can still be
 * browsed and filled; checkout lists no courier and no payment method for
 * it, and prepare-payment, place order (web and app) and CreateOrder refuse
 * it (guard()).
 */
final class CheckoutCurrency
{
    public static function code(): string
    {
        $code = strtoupper(trim((string) config('shopper.cart.checkout_currency', 'IDR')));

        return $code !== '' ? $code : 'IDR';
    }

    public static function accepts(?string $currency): bool
    {
        return strtoupper(trim((string) $currency)) === self::code();
    }

    public static function message(): string
    {
        return __('Checkout hanya tersedia dalam mata uang :currency. Ganti wilayah belanja ke negara yang memakai :currency untuk melanjutkan.', ['currency' => self::code()]);
    }

    /**
     * @throws HttpException 422 The cart is not in the checkout currency
     */
    public static function guard(Cart $cart): void
    {
        abort_unless(self::accepts($cart->currency_code), 422, self::message());
    }
}
