<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Shopper\Core\Enum\OrderRefundStatus;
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

    /** @return Builder<OrderRefund> */
    private static function paidBack(): Builder
    {
        return OrderRefund::query()
            ->whereIn('status', [OrderRefundStatus::Refunded->value, OrderRefundStatus::Partial_Refund->value]);
    }
}
