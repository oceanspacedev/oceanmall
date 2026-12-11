<?php

declare(strict_types=1);

namespace App\Actions\Cart;

use App\Models\ProductVariant;
use App\Support\CustomerCart;
use Shopper\Cart\Models\Cart;

/**
 * A cart line keeps the price of the moment it was added, while an order is
 * charged the live price (CreateOrder). Run before the cart or checkout is
 * shown, so the buyer sees what an order would charge.
 */
final class RefreshCartLines
{
    /**
     * @return list<string> What changed, for the buyer
     */
    public function handle(Cart $cart): array
    {
        $cart->loadMissing('lines.purchasable');
        $notices = [];

        foreach ($cart->lines as $line) {
            if (CustomerCart::unavailableReason($line) !== null) {
                continue;
            }

            $purchasable = $line->purchasable;
            $livePrice = (int) $purchasable->getPrice($cart->currency_code)?->amount;

            if ($livePrice <= 0 || $livePrice === (int) $line->unit_price_amount) {
                continue;
            }

            $line->update(['unit_price_amount' => $livePrice]);

            $name = $purchasable instanceof ProductVariant ? $purchasable->product->name : $purchasable->name;
            $notices[] = __('Harga :product berubah menjadi :price.', [
                'product' => $name,
                'price' => 'Rp'.number_format($livePrice, 0, ',', '.'),
            ]);
        }

        return $notices;
    }
}
