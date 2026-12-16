<?php

declare(strict_types=1);

namespace App\Payment;

use App\CheckoutSession;
use App\DTO\CheckoutPurchase;
use Illuminate\Support\Arr;
use Shopper\Payment\Contracts\PaymentDriver;
use Throwable;

/**
 * The confirm-first payments a session prepared and has not settled yet
 * (OPEN, by reference), and the one whose embedded form the checkout page
 * shows (FORM). Dropping the form never drops its payment: the form may
 * still be open in another tab, so its return is read and settled. Nothing
 * open is ever forgotten to make room: past MAX_OPEN no payment is prepared.
 */
final class ConfirmFirstAttempts
{
    /** The form on the page: {driver, reference, amount, currency, data}. */
    public const string FORM = 'confirm_payment';

    /**
     * Session keys of the form, including the ones written by releases
     * before ConfirmsBeforeOrder.
     *
     * @var list<string>
     */
    public const array FORM_KEYS = [self::FORM, 'stripe_payment', 'stripe_intent_id'];

    public const string OPEN = 'confirm_payments_open';

    public const int MAX_OPEN = 10;

    public static function full(): bool
    {
        return count(self::open()) >= self::MAX_OPEN;
    }

    /**
     * @param  array<string, mixed>  $data  What the embedded form needs (client_secret...)
     */
    public static function add(ConfirmFirstAttempt $attempt, array $data): void
    {
        self::dropForm();
        self::keep($attempt);
        session()->put(self::FORM, [...Arr::except($attempt->toSession(), ['purchase', 'checkout', 'lines']), 'data' => $data]);
    }

    public static function find(string $driver, string $reference): ?ConfirmFirstAttempt
    {
        $attempt = ConfirmFirstAttempt::fromSession((array) (self::open()[$reference] ?? []));

        return $attempt?->driver === $driver ? $attempt : null;
    }

    /**
     * A form the release before frozen attempts prepared (FORM alone) is
     * kept open: as a payment for the session's purchase when it pays that
     * total, in that currency, with the session's payment driver; as a
     * payment for nothing (reversed on return) otherwise. That release
     * recorded no checkout version with the method, so the method it picked
     * counts here.
     */
    public static function adoptLegacyForm(?CheckoutPurchase $live): void
    {
        $form = session()->get(self::FORM);

        if (! is_array($form) || ! is_string($form['reference'] ?? null) || array_key_exists($form['reference'], self::open())) {
            return;
        }

        $attempt = ConfirmFirstAttempt::fromSession(Arr::only($form, ['driver', 'reference', 'amount', 'currency']));

        if ($attempt === null) {
            return;
        }

        $method = $live !== null ? (data_get($live->checkout, 'payment.0') ?? CheckoutSession::unversionedPayment()) : null;

        if ($live !== null
            && $attempt->amount === $live->total
            && $attempt->currency === $live->currency
            && data_get($method, 'driver') === $attempt->driver) {
            $attempt = ConfirmFirstAttempt::prepared($attempt->driver, $attempt->reference, new CheckoutPurchase(
                $live->hash,
                $live->total,
                $live->currency,
                [...$live->checkout, 'payment' => [$method]],
                $live->lines,
                $live->cartId,
            ));
        }

        self::keep($attempt);
    }

    public static function dropForm(): void
    {
        self::adoptLegacyForm(null);
        session()->forget(self::FORM_KEYS);
    }

    /**
     * The payment became an order or was reversed: its return is not taken
     * again, and its form leaves the page.
     */
    public static function settle(string $reference): void
    {
        $open = self::open();
        unset($open[$reference]);
        session()->put(self::OPEN, $open);

        if (data_get(session()->get(self::FORM), 'reference') === $reference) {
            session()->forget(self::FORM_KEYS);
        }
    }

    /**
     * The cart was ordered through another payment: card payments still open
     * for it would pay for goods already ordered. Each is cancelled at its
     * provider (best effort) and settled only once the provider confirms; one
     * it cannot cancel (already confirmed, processing, provider unreachable)
     * stays open, so its return is still read and the payment reversed.
     */
    public static function cancelForOrderedCart(int $cartId): void
    {
        foreach (self::open() as $stored) {
            $attempt = ConfirmFirstAttempt::fromSession(is_array($stored) ? $stored : []);

            if ($attempt?->purchase?->cartId !== $cartId) {
                continue;
            }

            $driver = PaymentActions::confirmFirstDriver($attempt->driver, servicing: true);

            if (! $driver instanceof PaymentDriver) {
                continue;
            }

            try {
                $cancelled = $driver->cancelPayment($attempt->reference)->success;
            } catch (Throwable $e) {
                report($e);
                $cancelled = false;
            }

            if ($cancelled) {
                self::settle($attempt->reference);
            }
        }
    }

    private static function keep(ConfirmFirstAttempt $attempt): void
    {
        $open = self::open();
        $open[$attempt->reference] = $attempt->toSession();
        session()->put(self::OPEN, $open);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function open(): array
    {
        $open = session()->get(self::OPEN, []);

        return is_array($open) ? $open : [];
    }
}
