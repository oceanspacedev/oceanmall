<?php

declare(strict_types=1);

namespace App;

use App\Models\CartCheckout;
use Illuminate\Contracts\Session\Session;
use Shopper\Cart\Models\Cart;

/**
 * The web checkout. Where the order ships and the delivery picked for it
 * live in the cart's CartCheckout; the session keeps only the payment
 * method the buyer picked, which every submit names again.
 */
final class CheckoutSession
{
    public const string KEY = 'checkout';

    public const string PAYMENT = 'checkout.payment';

    /** Request attribute: the id of the stored session the request started with. */
    private const string STORED_AT_START = 'checkout.session_stored_at_start';

    /**
     * The checkout of the session's cart: its stored delivery, and the
     * payment method this session picked.
     *
     * @return array<string, mixed>
     */
    public static function of(Cart $cart, ?CartCheckout $delivery = null): array
    {
        $payment = session()->get(self::PAYMENT);

        return [
            ...($delivery ?? CartCheckout::of($cart))->checkout(),
            ...(is_array($payment) && $payment !== [] ? ['payment' => $payment] : []),
        ];
    }

    /**
     * Notes, as a checkout request starts, which session the store holds for
     * it: none when the request opened one (no cookie, or one naming a
     * session the store no longer has).
     */
    public static function noteStored(): void
    {
        $store = session()->driver();
        $stored = request()->cookies->get($store->getName()) === $store->getId() && self::read($store) !== [];

        request()->attributes->set(self::STORED_AT_START, $stored ? $store->getId() : null);
    }

    /**
     * Whether the store lost the session this request started with while
     * the request ran: signed out in another tab, expired or evicted. A
     * session the request opened or replaced itself never counts.
     */
    public static function ended(): bool
    {
        $store = session()->driver();
        $startedWith = request()->attributes->get(self::STORED_AT_START);

        return $startedWith !== null && $startedWith === $store->getId() && self::read($store) === [];
    }

    /**
     * The session as the store holds it now, through the store's own read
     * (handler, serialization, encryption), without touching this request's
     * copy. A cookie session is the one the request brought.
     *
     * @return array<string, mixed>
     */
    private static function read(Session $store): array
    {
        return (fn (): array => $this->readFromHandler())->call($store);
    }
}
