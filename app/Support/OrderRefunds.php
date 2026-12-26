<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\PaymentDispute;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Shopper\Core\Enum\OrderRefundStatus;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderRefund;

/**
 * Money paid back to the buyer. A ticket still awaiting processing is not a
 * refund yet. A payment dispute's refund (a second payment, a wrong amount)
 * returns money the order never held: it takes nothing off what the order
 * was paid.
 */
final class OrderRefunds
{
    /** Payment states in which part of what the buyer paid is still with the store. */
    private const array HOLDS_MONEY = [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded];

    /** Whether the buyer's money came in, whatever was paid back since. */
    public static function tookPayment(Order $order): bool
    {
        return self::holdsMoney($order) || $order->payment_status === PaymentStatus::Refunded;
    }

    /** Whether part of what the buyer paid is still with the store. */
    public static function holdsMoney(Order $order): bool
    {
        return in_array($order->payment_status, self::HOLDS_MONEY, true);
    }

    /**
     * What was paid back of each order's own payment.
     *
     * @param  list<int>  $orderIds
     * @return array<int, int>
     */
    public static function byOrder(array $orderIds): array
    {
        $out = [];

        foreach (array_chunk(array_values(array_unique($orderIds)), 1000) as $chunk) {
            $rows = self::paidBack()
                ->whereIn('order_id', $chunk)
                ->whereNull('payment_dispute_id')
                ->selectRaw('order_id, SUM(amount) as total_refund')
                ->groupBy('order_id')
                ->pluck('total_refund', 'order_id');

            foreach ($rows as $orderId => $total) {
                $out[(int) $orderId] = (int) $total;
            }
        }

        return $out;
    }

    /** What was paid back of the order's own payment. */
    public static function of(Order $order): int
    {
        return self::byOrder([(int) $order->id])[(int) $order->id] ?? 0;
    }

    /**
     * What the buyer reads as paid back next to the order's total. A voided
     * order holds no payment of its own: money that arrived for it anyway and
     * went back is all there is to tell.
     */
    public static function shownTo(Order $order): int
    {
        return $order->payment_status === PaymentStatus::Voided
            ? (int) self::paidBack()->where('order_id', $order->id)->sum('amount')
            : self::of($order);
    }

    /** Cancelled, archived since or not. */
    public static function wasCancelled(Order $order): bool
    {
        return $order->status === OrderStatus::Cancelled
            || ($order->status === OrderStatus::Archived && $order->cancelled_at !== null);
    }

    /** What a cancelled order still holds of the buyer's money. */
    public static function owed(Order $order): int
    {
        return self::wasCancelled($order) && self::holdsMoney($order)
            ? max(0, (int) $order->price_amount - self::of($order))
            : 0;
    }

    /**
     * What arrived for an order that could not take it (paid after the cancel,
     * paid twice) until staff settle it, per currency, the order's first: money
     * paid in another currency is never added to the order's. An amount the
     * provider did not name counts as nothing.
     *
     * @return list<array{amount: int, currency: string}>
     */
    public static function unusablePayments(Order $order): array
    {
        $orderCurrency = strtoupper((string) $order->currency_code);
        $byCurrency = [];

        $disputes = PaymentDispute::query()
            ->where('order_id', $order->id)
            ->whereIn('type', [PaymentDispute::TYPE_PAID_AFTER_CANCELLATION, PaymentDispute::TYPE_DOUBLE_PAYMENT])
            ->whereIn('status', [PaymentDispute::STATUS_OPEN, PaymentDispute::STATUS_INVESTIGATING])
            ->where('amount', '>', 0)
            ->get(['amount', 'currency_code']);

        foreach ($disputes as $dispute) {
            $currency = strtoupper((string) $dispute->currency_code);
            $byCurrency[$currency] = ($byCurrency[$currency] ?? 0) + (int) $dispute->amount;
        }

        uksort($byCurrency, static fn (string $a, string $b): int => [$a !== $orderCurrency, $a] <=> [$b !== $orderCurrency, $b]);

        return array_map(
            static fn (string $currency, int $amount): array => ['amount' => $amount, 'currency' => $currency],
            array_keys($byCurrency),
            array_values($byCurrency),
        );
    }

    /**
     * Cancelled orders that still hold the buyer's money, oldest cancel
     * first: staff see them on the dashboard until the refund is recorded.
     *
     * @return Collection<int, Order>
     */
    public static function owing(): Collection
    {
        return Order::query()
            ->where(static fn (Builder $query): Builder => $query
                ->where('status', OrderStatus::Cancelled->value)
                ->orWhere(static fn (Builder $query): Builder => $query
                    ->where('status', OrderStatus::Archived->value)
                    ->whereNotNull('cancelled_at')))
            ->whereIn('payment_status', array_column(self::HOLDS_MONEY, 'value'))
            ->where('price_amount', '>', 0)
            ->orderBy('cancelled_at')
            ->orderBy('id')
            ->get();
    }

    /** @return Builder<OrderRefund> */
    private static function paidBack(): Builder
    {
        return OrderRefund::query()
            ->whereIn('status', [OrderRefundStatus::Refunded->value, OrderRefundStatus::Partial_Refund->value]);
    }
}
