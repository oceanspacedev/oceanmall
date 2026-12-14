<?php

declare(strict_types=1);

namespace App;

use App\Http\Middleware\KeepEndedSessionEnded;
use App\Models\CartCheckout;
use App\Support\SessionLossGuard;
use Shopper\Cart\Models\Cart;

/**
 * The web checkout. Where the order ships and the delivery picked for it
 * live in the cart's CartCheckout; the session keeps only the payment
 * method the buyer picked, for the checkout version it was picked for.
 */
final class CheckoutSession
{
    public const string KEY = 'checkout';

    public const string PAYMENT = 'checkout.payment';

    /** The CartCheckout::version() the payment method was picked for. */
    public const string PAYMENT_FOR = 'checkout.payment_for';

    /**
     * The checkout of the session's cart: its stored delivery, and the
     * payment method this session picked for it. A method picked before the
     * delivery changed (here, in another tab or in the app) is not.
     *
     * @return array<string, mixed>
     */
    public static function of(Cart $cart, ?CartCheckout $delivery = null): array
    {
        $delivery ??= CartCheckout::of($cart);
        $payment = self::payment($delivery);

        return [
            ...$delivery->checkout(),
            ...($payment !== null ? ['payment' => [$payment]] : []),
        ];
    }

    /**
     * The payment method this session picked for the checkout as stored in
     * $delivery.
     *
     * @return array<string, mixed>|null
     */
    public static function payment(CartCheckout $delivery): ?array
    {
        $payment = session()->get(self::PAYMENT.'.0');

        return is_array($payment) && $payment !== [] && session()->get(self::PAYMENT_FOR) === $delivery->version() ? $payment : null;
    }

    /**
     * The payment method a session written before methods were bound to a
     * checkout version holds: picked, with no version recorded. Only a card
     * form that release prepared is matched with it
     * (ConfirmFirstAttempts::adoptLegacyForm); it is never shown as picked.
     *
     * @return array<string, mixed>|null
     */
    public static function unversionedPayment(): ?array
    {
        $payment = session()->get(self::PAYMENT.'.0');

        return is_array($payment) && $payment !== [] && ! session()->has(self::PAYMENT_FOR) ? $payment : null;
    }

    /**
     * @param  array<string, mixed>  $method
     */
    public static function rememberPayment(array $method, CartCheckout $pickedFor): void
    {
        session()->put(self::PAYMENT, [$method]);
        session()->put(self::PAYMENT_FOR, $pickedFor->version());
    }

    /**
     * Whether the store lost the session this checkout request loaded while
     * it ran: signed out in another tab, expired or evicted. A session the
     * request opened or replaced itself never counts.
     */
    public static function ended(): bool
    {
        $guard = request()->attributes->get(KeepEndedSessionEnded::GUARD);

        return $guard instanceof SessionLossGuard && $guard->lost(session()->getId());
    }
}
