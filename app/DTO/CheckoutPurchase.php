<?php

declare(strict_types=1);

namespace App\DTO;

use Illuminate\Support\Arr;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;

/**
 * What a checkout buys: the cart's lines (quantities and unit prices), its
 * coupon and currency, the shipping address and the picked rates, and the
 * total they come to. Two purchases are the same when their hashes are.
 * The payment method is not part of it: a card attempt brings its own.
 */
final readonly class CheckoutPurchase
{
    /**
     * @param  array<string, mixed>  $checkout  The checkout state an order is written from
     */
    public function __construct(
        public string $hash,
        public int $total,
        public string $currency,
        public array $checkout,
    ) {}

    /**
     * @param  array<string, mixed>  $checkout
     * @param  int  $cartTotal  The cart's calculated total, before shipping
     */
    public static function of(Cart $cart, array $checkout, int $cartTotal): self
    {
        $total = $cartTotal + (int) data_get($checkout, 'shipping_option.0.price', 0);
        $currency = strtoupper((string) $cart->currency_code);

        $lines = $cart->lines()->get()
            ->map(static fn (CartLine $line): string => $line->purchasable_type.':'.$line->purchasable_id.':'.$line->quantity.':'.(int) $line->unit_price_amount)
            ->sort()
            ->values()
            ->all();

        $hash = hash('sha256', json_encode([
            'cart' => $cart->id,
            'lines' => $lines,
            'coupon' => mb_strtolower(trim((string) $cart->coupon_code)),
            'shipping_address' => Arr::except((array) data_get($checkout, 'shipping_address', []), 'saved_address_id'),
            'shipping_option' => data_get($checkout, 'shipping_option'),
            'shipping_options_by_shipment' => data_get($checkout, 'shipping_options_by_shipment'),
            'total' => $total,
            'currency' => $currency,
        ], JSON_THROW_ON_ERROR));

        return new self($hash, $total, $currency, $checkout);
    }
}
