<?php

declare(strict_types=1);

namespace App\Support;

use App\Payment\PaymentActions;
use App\Payment\PaymentMethodCatalog;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;

/**
 * Provider-neutral classification of an order's payment mode so fulfillment,
 * COD collection, and manual bank-transfer proof workflows follow clear rules.
 */
final class OrderPaymentType
{
    /** @param  string|null  $driver  The order's driver when a list resolved them all at once */
    public static function isCod(Order $order, ?string $driver = null): bool
    {
        // Only orders owned by Shopper's manual driver can be cash on
        // delivery: a gateway order whose payment method carries stale
        // payment_type=cod metadata must never ship unpaid or remit by hand.
        if (($driver ?? resolve(PaymentActions::class)->driverCode($order)) !== 'manual') {
            return false;
        }

        $orderMeta = self::decode($order->metadata);
        $orderType = strtolower(trim((string) data_get($orderMeta, 'payment.payment_type', '')));

        if ($orderType === 'cod') {
            return true;
        }

        $method = $order->relationLoaded('paymentMethod')
            ? $order->paymentMethod
            : $order->paymentMethod()->first();

        return $method instanceof PaymentMethod && self::methodIsCod($method);
    }

    public static function methodIsCod(PaymentMethod $method): bool
    {
        $slug = strtolower(trim((string) $method->slug));
        $meta = PaymentMethodCatalog::metadata($method);
        $metaType = strtolower(trim((string) ($meta['payment_type'] ?? '')));

        return $slug === 'cod' || $metaType === 'cod';
    }

    public static function isManualBankTransfer(Order $order): bool
    {
        if (self::isCod($order)) {
            return false;
        }

        $method = $order->relationLoaded('paymentMethod')
            ? $order->paymentMethod
            : $order->paymentMethod()->first();

        if (! $method instanceof PaymentMethod) {
            return false;
        }

        // The order's own driver: a method moved to a gateway since never
        // turns a gateway order into a transfer staff confirm by hand.
        if (resolve(PaymentActions::class)->driverCode($order) !== 'manual') {
            return false;
        }

        return self::methodIsBankTransfer($method);
    }

    /** A manual method that is a transfer to the store's own account, not COD. */
    public static function methodIsBankTransfer(PaymentMethod $method): bool
    {
        if (self::methodIsCod($method)) {
            return false;
        }

        $meta = PaymentMethodCatalog::metadata($method);
        $metaType = strtolower(trim((string) ($meta['payment_type'] ?? '')));
        $slug = strtolower(trim((string) $method->slug));

        if (($meta['requires_proof'] ?? false) === true) {
            return true;
        }

        if (in_array($metaType, ['bank_transfer', 'manual_bank_transfer'], true)) {
            return true;
        }

        return str_contains($slug, 'transfer') || str_contains($slug, 'bank') || $metaType === '';
    }

    /**
     * Paid orders are fulfillable, also when part was refunded (an item that
     * was out of stock, freight charged too high) and the rest still ships.
     * COD orders remain fulfillable while still unpaid until cash is
     * collected upon delivery.
     */
    public static function canFulfill(Order $order): bool
    {
        if (in_array($order->status, [OrderStatus::Cancelled, OrderStatus::Completed, OrderStatus::Archived], true)) {
            return false;
        }

        if (OrderRefunds::holdsMoney($order)) {
            return true;
        }

        return self::isCod($order) && $order->payment_status === PaymentStatus::Pending;
    }

    /**
     * Checks whether all selected shipping options in a checkout payload
     * support COD (refuses only when a real-time provider explicitly marks a
     * selected rate as non-COD).
     */
    public static function shippingRatesSupportCod(mixed $checkout): bool
    {
        $rates = [];
        $byShipment = data_get($checkout, 'shipping_options_by_shipment');

        if (is_array($byShipment) && $byShipment !== []) {
            foreach ($byShipment as $option) {
                if (is_array($option)) {
                    $rates[] = $option;
                }
            }
        } else {
            $single = data_get($checkout, 'shipping_option.0');
            if (is_array($single)) {
                $rates[] = $single;
            }
        }

        foreach ($rates as $rate) {
            if (! self::rateSupportsCod($rate)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a shipping rate collects cash on delivery: only a real-time
     * provider marking it non-COD says no.
     *
     * @param  array<string, mixed>  $rate
     */
    public static function rateSupportsCod(array $rate): bool
    {
        foreach (['is_cod', 'kiriminaja_cod', 'available_for_cash_on_delivery'] as $flag) {
            if (array_key_exists($flag, $rate) && $rate[$flag] === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }
}
