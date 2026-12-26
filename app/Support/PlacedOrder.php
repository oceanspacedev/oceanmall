<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\CartCheckout;
use Shopper\Core\Models\Order;

/** The order a checkout page became, for a page submitted again. */
final class PlacedOrder
{
    /** Order metadata key: the cart the order was written from (CreateOrder). */
    public const string CART_ID = 'cart_id';

    /**
     * Metadata is TEXT (no JSON path in SQL), so the buyer's latest orders are
     * read: a page submitted again follows its order closely.
     *
     * @param  string  $checkoutVersion  CartCheckout::version() the page showed
     */
    public static function fromCheckout(string $checkoutVersion, int $customerId): ?Order
    {
        $cartId = CartCheckout::cartIdOf($checkoutVersion);

        if ($cartId === null || $customerId <= 0) {
            return null;
        }

        return Order::query()
            ->where('customer_id', $customerId)
            ->latest('id')
            ->limit(20)
            ->get()
            ->first(static function (Order $order) use ($cartId): bool {
                $metadata = is_string($order->metadata) ? json_decode($order->metadata, true) : $order->metadata;

                return is_array($metadata) && ($metadata[self::CART_ID] ?? null) === $cartId;
            });
    }
}
