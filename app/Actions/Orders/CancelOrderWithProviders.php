<?php

declare(strict_types=1);

namespace App\Actions\Orders;

use App\Actions\Notify\NotifyOrderCustomer;
use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Actions\Stock\ReleaseOrderShipmentStock;
use App\Actions\Stock\ReturnWithdrawnParcelStock;
use App\Enums\OrderNotificationType;
use App\Models\OrderNote;
use App\Models\OrderShipment;
use App\Models\User;
use App\Payment\Contracts\ExpiresPayments;
use App\Payment\OrderPaymentLock;
use App\Payment\PaymentActions;
use App\Shipping\Contracts\CancelsShipments;
use App\Shipping\ParcelHandover;
use App\Shipping\ShipmentMetadata;
use App\Shipping\ShippingCapabilities;
use App\Support\CustomerMoney;
use App\Support\OrderRefunds;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Shopper\Core\Enum\OrderRefundStatus;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Events\Orders\OrderCancelled;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderRefund;

/**
 * Staff "cancel order" (every order, provider-routed or manual / COD), routed
 * by the order's own drivers:
 *
 * - unpaid with a payment driver that ExpiresPayments: the driver cancels the
 *   remote payment first (and refuses when the provider reports it paid);
 * - otherwise the order is cancelled here: an unpaid payment is voided and,
 *   unless goods already left the warehouse (hasShipped()), the reserved
 *   stock is released (once) and shipments no provider handles are marked
 *   cancelled. A paid order opens a refund ticket for the money it holds.
 *
 * Shopper's OrderCancelled is then fired after the transaction; its listener
 * CancelShipmentsOnOrderCancelled cancels every provider shipment whose
 * driver CancelsShipments (the single place that does it). A booked parcel
 * no courier collected gets its units back once its provider withdrew it
 * (ReturnWithdrawnParcelStock): here for every parcel withdrawn before the
 * cancel, after it for the rest.
 */
final readonly class CancelOrderWithProviders
{
    public function __construct(
        private PaymentActions $payments,
        private ReleaseOrderShipmentStock $releaseStock,
        private NotifyOrderCustomer $notifyOrderCustomer,
        private ShippingCapabilities $shipping,
        private ParcelHandover $handover,
        private ReturnWithdrawnParcelStock $returnWithdrawn,
    ) {}

    /**
     * A cancel through the payment provider (staff, customer) holds the
     * order's OrderPaymentLock, so "pay again" cannot open a new charge
     * while it runs; orders:expire-unpaid holds it around its own calls.
     *
     * @param  bool  $throughPaymentProvider  False cancels an unpaid order here
     *                                        without asking its payment driver (orders:expire-unpaid for
     *                                        a driver that is switched off or unconfigured)
     *
     * @throws RuntimeException when another payment change of the order is running
     */
    /**
     * @param  (Closure(Order): bool)|null  $abortIf  Checked under the order row lock before cancelling; true leaves the order open.
     */
    public function handle(
        Order $order,
        bool $throughPaymentProvider = true,
        string $reason = 'Dibatalkan oleh toko',
        ?User $actor = null,
        ?Closure $abortIf = null,
    ): Order {
        if (! $throughPaymentProvider) {
            return $this->cancel($order, false, $reason, $actor, abortIf: $abortIf);
        }

        $lock = OrderPaymentLock::for($order);

        if (! $lock->get()) {
            throw new RuntimeException("Another payment change of order {$order->number} is in progress; try again in a moment.");
        }

        try {
            return $this->cancel($order->refresh(), true, $reason, $actor, abortIf: $abortIf);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  (Closure(Order): bool)|null  $abortIf  Checked under the order row lock before cancelling; true leaves the order open.
     */
    public function expireLocally(Order $order, string $reason = 'Payment expired', ?Closure $abortIf = null): Order
    {
        return $this->cancel($order, false, $reason, null, onlyWhileAwaitingPayment: true, abortIf: $abortIf);
    }

    /** Snapshot only: recheck after provider reads, then again under the final row lock. */
    public static function eligibleForExpiry(Order $order): bool
    {
        return $order->status === OrderStatus::New && $order->payment_status === PaymentStatus::Pending;
    }

    /**
     * @param  (Closure(Order): bool)|null  $abortIf
     */
    private function cancel(
        Order $order,
        bool $throughPaymentProvider,
        string $reason,
        ?User $actor,
        bool $onlyWhileAwaitingPayment = false,
        ?Closure $abortIf = null,
    ): Order {
        if (! $onlyWhileAwaitingPayment && $order->status === OrderStatus::Cancelled) {
            event(new OrderCancelled($order));

            return $order;
        }

        $paid = OrderRefunds::tookPayment($order);

        if (! $paid && $throughPaymentProvider) {
            $driver = $this->payments->driver($order);

            if ($driver instanceof ExpiresPayments && $this->payments->reconciler($order) !== null) {
                $result = $driver->expireUnpaidOrder($order, $reason, onlyWhileAwaitingPayment: false);

                // Not every driver's own cancel closes the parcels no
                // provider ships (manual / zone-option carriers).
                if ($result->status === OrderStatus::Cancelled) {
                    $this->closeUnshippedLocalShipments($result);

                    // The driver cancels without knowing who asked for it.
                    OrderNote::query()->updateOrCreate(
                        [
                            'order_id' => $result->id,
                            'type' => OrderNote::TYPE_AUDIT,
                            'body' => 'Pesanan dibatalkan: '.$reason,
                        ],
                        ['user_id' => $actor?->id, 'metadata' => ['reason' => $reason]],
                    );
                }

                return $result;
            }
        }

        $cancelled = DB::transaction(function () use ($order, $paid, $throughPaymentProvider, $reason, $actor, $onlyWhileAwaitingPayment, $abortIf): ?Order {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($order->status === OrderStatus::Cancelled) {
                return null;
            }

            // A capture does not take OrderPaymentLock. Recheck the scheduler's
            // eligibility under the row lock, not on its earlier candidate.
            if ($onlyWhileAwaitingPayment && ! self::eligibleForExpiry($order)) {
                return null;
            }

            if ($abortIf !== null && $abortIf($order)) {
                return null;
            }

            // An automatic expiry never cancels an order paid meanwhile.
            if (! $throughPaymentProvider && ! $paid && OrderRefunds::tookPayment($order)) {
                return null;
            }

            $updates = [
                'status' => OrderStatus::Cancelled,
                'cancelled_at' => now(),
            ];

            if (! OrderRefunds::tookPayment($order)) {
                $updates['payment_status'] = PaymentStatus::Voided;
            }

            $order->forceFill($updates)->save();

            if ($throughPaymentProvider) {
                self::openRefundTicket($order, $reason, $actor);
            }

            OrderNote::query()->create([
                'order_id' => $order->id,
                'user_id' => $actor?->id,
                'type' => OrderNote::TYPE_AUDIT,
                'body' => 'Pesanan dibatalkan: '.$reason,
                'metadata' => ['reason' => $reason],
            ]);

            $this->returnWithdrawn->forCancelledOrder($order);

            $shipments = OrderShipment::query()->where('order_id', $order->id)->get();
            $activeShipments = ParcelHandover::live($shipments);
            $staleShipments = ParcelHandover::stale($shipments);

            if ($activeShipments->isNotEmpty()) {
                $unshipped = $this->handover->releasable($order, $activeShipments, $staleShipments);

                if ($unshipped->isNotEmpty()) {
                    $releaseScope = $unshipped->count() === $activeShipments->count() ? null : $unshipped;
                    $this->releaseStock->handle($order->refresh(), $releaseScope);
                    $this->cancelUnshippedLocalShipments($unshipped);
                }
            } elseif ($staleShipments->isNotEmpty() && ! $this->handover->movedShippingExists($order, $staleShipments)) {
                $this->releaseStock->handle($order->refresh());
            }

            return $order->refresh();
        });

        if ($cancelled === null) {
            return $order->refresh();
        }

        // Outside the transaction that held the order lock: provider HTTP calls
        // happen in the OrderCancelled listener (CancelShipmentsOnOrderCancelled),
        // once, through each shipment's CancelsShipments driver.
        $owed = OrderRefunds::owed($cancelled);
        $this->notifyOrderCustomer->handle(
            $cancelled,
            OrderNotificationType::Cancelled,
            context: $owed > 0 ? ['amount' => CustomerMoney::format($owed, (string) $cancelled->currency_code)] : [],
        );
        event(new OrderCancelled($cancelled));

        return $cancelled;
    }

    /**
     * The buyer's money a cancelled order still holds, as a refund to pay
     * out: RecordOrderRefund settles this ticket when staff record it.
     */
    private static function openRefundTicket(Order $order, string $reason, ?User $actor): void
    {
        $owed = OrderRefunds::owed($order);

        if ($owed <= 0) {
            return;
        }

        OrderRefund::query()->firstOrCreate(
            [
                'order_id' => $order->id,
                'status' => OrderRefundStatus::Awaiting,
            ],
            [
                'user_id' => $order->customer_id,
                'amount' => $owed,
                'currency' => $order->currency_code,
                'reason' => 'Tiket refund otomatis pembatalan: '.$reason,
                'refunded_by' => $actor?->id,
            ],
        );
    }

    /**
     * Whether goods of this order already left the warehouse, so cancelling
     * it must not put them back into stock.
     */
    public function hasShipped(Order $order): bool
    {
        $shipments = OrderShipment::query()->where('order_id', $order->id)->get();
        $activeShipments = ParcelHandover::live($shipments);

        if ($activeShipments->isEmpty()) {
            return $this->handover->movedShippingExists($order, ParcelHandover::stale($shipments));
        }

        return $this->handover->releasable($order, $activeShipments, ParcelHandover::stale($shipments))->count() < $activeShipments->count();
    }

    public function closeUnshippedLocalShipments(Order $order): void
    {
        $shipments = OrderShipment::query()->where('order_id', $order->id)->get();
        $activeShipments = ParcelHandover::live($shipments);

        if ($activeShipments->isEmpty()) {
            return;
        }

        $unshipped = $this->handover->releasable($order, $activeShipments, ParcelHandover::stale($shipments));

        if ($unshipped->isNotEmpty()) {
            $this->cancelUnshippedLocalShipments($unshipped);
        }
    }

    /**
     * Shipments no configured driver can cancel (manual / zone-option
     * carriers) are closed here, so the customer and the warehouse no longer
     * see a parcel waiting for a label. Provider shipments are left to their
     * driver (CancelShipmentsOnOrderCancelled).
     *
     * @param  Collection<int, OrderShipment>  $shipments
     */
    private function cancelUnshippedLocalShipments(Collection $shipments): void
    {
        foreach ($shipments as $shipment) {
            $status = strtolower(trim((string) $shipment->status));

            if (in_array($status, [NormalizeShipmentStatus::CANCELLED, NormalizeShipmentStatus::DELIVERED], true)) {
                continue;
            }

            if ($this->shipping->forShipmentSupporting($shipment, CancelsShipments::class) !== null
                && ShipmentMetadata::externalReference($shipment) !== null) {
                continue;
            }

            $shipment->forceFill(['status' => NormalizeShipmentStatus::CANCELLED])->save();
        }
    }
}
