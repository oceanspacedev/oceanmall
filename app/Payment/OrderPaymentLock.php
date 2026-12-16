<?php

declare(strict_types=1);

namespace App\Payment;

use App\Payment\Contracts\ServicesIssuedPayments;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;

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
    /** Floor lock duration when an order has at most a couple of attempts. */
    public const SECONDS = 120;

    /** Default per-attempt HTTP read budget (a provider call may take 30 s). */
    private const PER_ATTEMPT_SECONDS = 35;

    public static function for(Order $order): Lock
    {
        return Cache::lock('order-payment:'.$order->getKey(), self::secondsFor($order));
    }

    public static function secondsFor(Order $order): int
    {
        $driver = resolve(PaymentActions::class)->driver($order);

        if ($driver instanceof ServicesIssuedPayments && method_exists($driver, 'paymentLockSeconds')) {
            return max(self::SECONDS, (int) $driver->paymentLockSeconds($order));
        }

        $attempts = PaymentTransaction::query()
            ->where('order_id', $order->getKey())
            ->whereIn('type', [TransactionType::Initiate, TransactionType::Authorize, TransactionType::Capture])
            ->count();

        return max(self::SECONDS, ($attempts + 1) * self::PER_ATTEMPT_SECONDS);
    }
}
