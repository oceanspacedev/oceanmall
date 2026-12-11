<?php

declare(strict_types=1);

namespace App\Payment;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Shopper\Core\Models\Order;

/**
 * One process at a time may open or close an order's payment: "pay again"
 * (RetryOrderPayment), a staff / customer cancel (CancelOrderWithProviders)
 * and orders:expire-unpaid. Without it a retry that read the order as open
 * opens a new provider charge after a cancel voided it, and a cancel that
 * read the old charge leaves the new one payable on a voided order.
 *
 * The holder re-reads the order after taking the lock and decides on that.
 */
final class OrderPaymentLock
{
    /** Longer than the provider calls it covers (a Komerce call may take 30 s). */
    public const SECONDS = 120;

    public static function for(Order $order): Lock
    {
        return Cache::lock('order-payment:'.$order->getKey(), self::SECONDS);
    }
}
