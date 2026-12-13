<?php

declare(strict_types=1);

namespace App\Payment;

use App\DTO\CheckoutPurchase;

/**
 * A payment prepared in an embedded form before the order exists
 * (ConfirmsBeforeOrder), with the purchase it pays for frozen when it was
 * prepared: the checkout the order is written from, its payment method
 * included. Its return places that order only while the session's checkout
 * is still the same purchase.
 *
 * An attempt without a purchase (a form the release before frozen attempts
 * prepared, dropped before it could be matched) pays for nothing: its
 * return is read and the payment reversed.
 */
final readonly class ConfirmFirstAttempt
{
    public function __construct(
        public string $driver,
        public string $reference,
        public int $amount,
        public string $currency,
        public ?CheckoutPurchase $purchase = null,
    ) {}

    public static function prepared(string $driver, string $reference, CheckoutPurchase $purchase): self
    {
        return new self($driver, $reference, $purchase->total, $purchase->currency, $purchase);
    }

    /**
     * @param  array<string, mixed>  $stored
     */
    public static function fromSession(array $stored): ?self
    {
        if (! is_string($stored['driver'] ?? null) || ! is_string($stored['reference'] ?? null) || ! is_numeric($stored['amount'] ?? null)) {
            return null;
        }

        $attempt = new self($stored['driver'], $stored['reference'], (int) $stored['amount'], strtoupper((string) ($stored['currency'] ?? '')));

        return is_string($stored['purchase'] ?? null) && is_array($stored['checkout'] ?? null) && is_array($stored['lines'] ?? null)
            ? self::prepared($attempt->driver, $attempt->reference, new CheckoutPurchase(
                $stored['purchase'],
                $attempt->amount,
                $attempt->currency,
                $stored['checkout'],
                array_values($stored['lines']),
                is_numeric($stored['cart_id'] ?? null) ? (int) $stored['cart_id'] : null,
            ))
            : $attempt;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSession(): array
    {
        return [
            'driver' => $this->driver,
            'reference' => $this->reference,
            'amount' => $this->amount,
            'currency' => $this->currency,
            ...($this->purchase === null ? [] : ['purchase' => $this->purchase->hash, 'checkout' => $this->purchase->checkout, 'lines' => $this->purchase->lines, 'cart_id' => $this->purchase->cartId]),
        ];
    }

    public function paysFor(?CheckoutPurchase $live): bool
    {
        return $this->purchase !== null && $live !== null && hash_equals($this->purchase->hash, $live->hash);
    }
}
