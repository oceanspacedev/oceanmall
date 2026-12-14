<?php

declare(strict_types=1);

namespace App\Integrations\Komerce\Actions\Payment;

use App\Actions\Notify\NotifyOrderCustomer;
use App\Actions\Orders\CancelOrderWithProviders;
use App\Actions\Stock\ReleaseOrderShipmentStock;
use App\Console\Commands\ExpireUnpaidOrders;
use App\Integrations\Komerce\Payment\KomerceDriver;
use App\Integrations\Komerce\Support\KomercePaymentProvider;
use App\Payment\Contracts\ExpiresPayments;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Facades\Payment;
use Shopper\Payment\Models\PaymentTransaction;

final readonly class CancelUnpaidKomerceOrder
{
    public function __construct(
        private ReleaseOrderShipmentStock $releaseStock,
        private NotifyOrderCustomer $notifyOrderCustomer,
        private SyncKomercePaymentStatus $syncPaymentStatus,
        private CancelOrderWithProviders $cancelWithProviders,
    ) {}

    /**
     * @throws RuntimeException when Komerce cannot confirm the payment is still unpaid;
     *                          the order is left untouched so the next run retries.
     */
    public function handle(Order $order, string $reason = 'Payment expired', bool $onlyWhileAwaitingPayment = true): Order
    {
        if ($order->payment_status === PaymentStatus::Paid) {
            return $order;
        }

        if ($order->status === OrderStatus::Cancelled) {
            return $order;
        }

        $latestChargeBefore = KomercePaymentProvider::latestAttemptId($order);
        $driver = Payment::driver(KomerceDriver::CODE);
        $expiryWasFuture = $onlyWhileAwaitingPayment
            && $driver instanceof ExpiresPayments
            && ($driver->paymentExpiresAt($order)?->isFuture() ?? false);
        $attempts = KomercePaymentProvider::attemptsToVerify($order);

        // Expiry reads only charges whose sub-provider is ready (key set and
        // entitled) and waits out the local grace for unreadable ones. Staff /
        // customer cancel reads every charge whose key is still configured,
        // even if the plan probe flagged it unentitled.
        $checkable = array_values(array_filter(
            $attempts,
            static fn (array $attempt): bool => $onlyWhileAwaitingPayment
                ? KomercePaymentProvider::statusReady($attempt['provider'])
                : KomercePaymentProvider::statusConfigured($attempt['provider']),
        ));

        $unreadable = $onlyWhileAwaitingPayment && count($checkable) < count($attempts);

        // A VA/QRIS transfer can land minutes before expiry while its webhook
        // is still in flight: settle it instead of cancelling a paid order.
        // Any failure to verify a checkable charge (5xx, timeout, paid with
        // unreadable amount) ALWAYS fails closed, even past the local grace.
        if ($checkable !== []) {
            $verdict = $this->syncPaymentStatus->reconcile($order, verifyEvenIfUnentitled: ! $onlyWhileAwaitingPayment);

            if ($verdict === 'lookup_failed') {
                throw new RuntimeException("Could not verify Komerce payment for order {$order->number}; not cancelling.");
            }

            // Paid (now settled) or paid with the wrong amount (already reported): a human decides.
            if (in_array($verdict, ['handled', 'already_processed', 'amount_mismatch'], true)) {
                return $order->refresh();
            }
        }

        if ($unreadable && $this->withinLocalGrace($order)) {
            return $order;
        }

        if ($onlyWhileAwaitingPayment && ! CancelOrderWithProviders::eligibleForExpiry($order->refresh())) {
            return $order;
        }

        // Neither the Payment API nor QRISLY publishes a cancel endpoint: the
        // charge is closed here and left to expire at Komerce. A payment that
        // still lands afterwards becomes a paid-after-cancellation dispute.
        $order->refresh();

        if ($order->payment_status === PaymentStatus::Paid || $order->status === OrderStatus::Cancelled) {
            return $order;
        }

        // If a concurrent "pay again" committed a fresh charge while the reads
        // above ran (e.g. a cache lock lapsed or was evicted), abort under the
        // order row lock so we never void an order with a live charge on screen.
        $abortIf = static function (Order $locked) use ($latestChargeBefore, $onlyWhileAwaitingPayment, $expiryWasFuture): bool {
            if (KomercePaymentProvider::latestAttemptId($locked) > $latestChargeBefore) {
                return true;
            }

            if ($onlyWhileAwaitingPayment && ! $expiryWasFuture) {
                $driver = Payment::driver(KomerceDriver::CODE);
                $expiresAt = $driver instanceof ExpiresPayments ? $driver->paymentExpiresAt($locked) : null;

                if ($expiresAt !== null && $expiresAt->isFuture()) {
                    return true;
                }
            }

            return false;
        };

        $cancelled = $onlyWhileAwaitingPayment
            ? $this->cancelWithProviders->expireLocally($order, $reason, $abortIf)
            : $this->cancelWithProviders->handle($order, throughPaymentProvider: false, reason: $reason, abortIf: $abortIf);

        if ($cancelled->status === OrderStatus::Cancelled) {
            PaymentTransaction::query()
                ->where('order_id', $cancelled->id)
                ->where('driver', 'komerce')
                ->where('id', '<=', $latestChargeBefore)
                ->where('status', TransactionStatus::Pending)
                ->update(['status' => TransactionStatus::Failed]);
        }

        return $cancelled->refresh();
    }

    /** Until LOCAL_GRACE_HOURS past the payment's stored expiry (else a day after the order). */
    private function withinLocalGrace(Order $order): bool
    {
        $driver = Payment::driver(KomerceDriver::CODE);
        $expiresAt = ($driver instanceof ExpiresPayments ? $driver->paymentExpiresAt($order) : null)
            ?? $order->created_at?->copy()->addDay();

        return $expiresAt === null || $expiresAt->copy()->addHours(ExpireUnpaidOrders::LOCAL_GRACE_HOURS)->isFuture();
    }
}
