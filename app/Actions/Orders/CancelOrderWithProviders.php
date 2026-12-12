<?php

declare(strict_types=1);

namespace App\Actions\Orders;

use App\Actions\Notify\NotifyOrderCustomer;
use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Actions\Stock\ReleaseOrderShipmentStock;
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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Events\Orders\OrderCancelled;
use Shopper\Core\Models\Order;

/**
 * Staff "cancel order" (every order, provider-routed or manual / COD), routed
 * by the order's own drivers:
 *
 * - unpaid with a payment driver that ExpiresPayments: the driver cancels the
 *   remote payment first (and refuses when the provider reports it paid);
 * - otherwise the order is cancelled here: an unpaid payment is voided and,
 *   unless goods already left the warehouse (hasShipped()), the reserved
 *   stock is released (once) and shipments no provider handles are marked
 *   cancelled.
 *
 * Shopper's OrderCancelled is then fired after the transaction; its listener
 * CancelShipmentsOnOrderCancelled cancels every provider shipment whose
 * driver CancelsShipments (the single place that does it).
 */
final readonly class CancelOrderWithProviders
{
    public function __construct(
        private PaymentActions $payments,
        private ReleaseOrderShipmentStock $releaseStock,
        private NotifyOrderCustomer $notifyOrderCustomer,
        private ShippingCapabilities $shipping,
        private ParcelHandover $handover,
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
    public function handle(
        Order $order,
        bool $throughPaymentProvider = true,
        string $reason = 'Cancelled by staff',
        ?User $actor = null,
    ): Order {
        if (! $throughPaymentProvider) {
            return $this->cancel($order, false, $reason, $actor);
        }

        $lock = OrderPaymentLock::for($order);

        if (! $lock->get()) {
            throw new RuntimeException("Another payment change of order {$order->number} is in progress; try again in a moment.");
        }

        try {
            return $this->cancel($order->refresh(), true, $reason, $actor);
        } finally {
            $lock->release();
        }
    }

    public function expireLocally(Order $order, string $reason = 'Payment expired'): Order
    {
        return $this->cancel($order, false, $reason, null, onlyWhileAwaitingPayment: true);
    }

    /** Snapshot only: recheck after provider reads, then again under the final row lock. */
    public static function eligibleForExpiry(Order $order): bool
    {
        return $order->status === OrderStatus::New && $order->payment_status === PaymentStatus::Pending;
    }

    private function cancel(Order $order, bool $throughPaymentProvider, string $reason, ?User $actor, bool $onlyWhileAwaitingPayment = false): Order
    {
        if (! $onlyWhileAwaitingPayment && $order->status === OrderStatus::Cancelled) {
            event(new OrderCancelled($order));

            return $order;
        }

        $paid = $order->payment_status === PaymentStatus::Paid;

        if (! $paid && $throughPaymentProvider) {
            $driver = $this->payments->driver($order);

            if ($driver instanceof ExpiresPayments && $this->payments->reconciler($order) !== null) {
                $result = $driver->expireUnpaidOrder($order, $reason, onlyWhileAwaitingPayment: false);

                // Not every driver's own cancel closes the parcels no
                // provider ships (manual / zone-option carriers).
                if ($result->status === OrderStatus::Cancelled) {
                    $this->closeUnshippedLocalShipments($result);

                    if (! OrderNote::query()
                        ->where('order_id', $result->id)
                        ->where('type', OrderNote::TYPE_AUDIT)
                        ->where('body', 'like', 'Pesanan dibatalkan:%')
                        ->exists()) {
                        OrderNote::query()->create([
                            'order_id' => $result->id,
                            'user_id' => $actor?->id,
                            'type' => OrderNote::TYPE_AUDIT,
                            'body' => 'Pesanan dibatalkan: '.$reason,
                            'metadata' => ['reason' => $reason],
                        ]);
                    }
                }

                return $result;
            }
        }

        $cancelled = DB::transaction(function () use ($order, $paid, $throughPaymentProvider, $reason, $actor, $onlyWhileAwaitingPayment): ?Order {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($order->status === OrderStatus::Cancelled) {
                return null;
            }

            // A capture does not take OrderPaymentLock. Recheck the scheduler's
            // eligibility under the row lock, not on its earlier candidate.
            if ($onlyWhileAwaitingPayment && ! self::eligibleForExpiry($order)) {
                return null;
            }

            // An automatic expiry never cancels an order paid meanwhile.
            if (! $throughPaymentProvider && ! $paid && $order->payment_status === PaymentStatus::Paid) {
                return null;
            }

            $updates = [
                'status' => OrderStatus::Cancelled,
                'cancelled_at' => now(),
            ];

            if (! $paid && ! in_array($order->payment_status, [
                PaymentStatus::Paid,
                PaymentStatus::PartiallyRefunded,
                PaymentStatus::Refunded,
            ], true)) {
                $updates['payment_status'] = PaymentStatus::Voided;
            }

            $order->forceFill($updates)->save();

            $shipments = OrderShipment::query()->where('order_id', $order->id)->get();
            $activeShipments = ParcelHandover::live($shipments);
            $staleShipments = ParcelHandover::stale($shipments);

            if ($activeShipments->isNotEmpty()) {
                $unshipped = $this->unshippedShipments($order, $activeShipments, $staleShipments);

                if ($unshipped->isNotEmpty()) {
                    $releaseScope = $unshipped->count() === $activeShipments->count() ? null : $unshipped;
                    $this->releaseStock->handle($order->refresh(), $releaseScope);
                    $this->cancelUnshippedLocalShipments($unshipped);
                }
            } elseif ($staleShipments->isNotEmpty() && ! $this->handover->movedShippingExists($order, $staleShipments)) {
                $this->releaseStock->handle($order->refresh());
            }

            OrderNote::query()->create([
                'order_id' => $order->id,
                'user_id' => $actor?->id,
                'type' => OrderNote::TYPE_AUDIT,
                'body' => 'Pesanan dibatalkan: '.$reason,
                'metadata' => ['reason' => $reason],
            ]);

            return $order->refresh();
        });

        if ($cancelled === null) {
            return $order->refresh();
        }

        // Outside the transaction that held the order lock: provider HTTP calls
        // happen in the OrderCancelled listener (CancelShipmentsOnOrderCancelled),
        // once, through each shipment's CancelsShipments driver.
        $this->notifyOrderCustomer->handle($cancelled, OrderNotificationType::Cancelled);
        event(new OrderCancelled($cancelled));

        return $cancelled;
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
            return $this->handover->movedShippingExists(
                $order,
                $shipments->isEmpty() ? null : ParcelHandover::stale($shipments),
            );
        }

        return $this->unshippedShipments($order, $activeShipments, ParcelHandover::stale($shipments))->count() < $activeShipments->count();
    }

    public function closeUnshippedLocalShipments(Order $order): void
    {
        $shipments = OrderShipment::query()->where('order_id', $order->id)->get();
        $activeShipments = ParcelHandover::live($shipments);

        if ($activeShipments->isEmpty()) {
            return;
        }

        $unshipped = $this->unshippedShipments($order, $activeShipments, ParcelHandover::stale($shipments));

        if ($unshipped->isNotEmpty()) {
            $this->cancelUnshippedLocalShipments($unshipped);
        }
    }

    /**
     * Parcels this cancel closes locally and whose stock it releases: still in
     * the warehouse (ParcelHandover) and without a resi. A booked resi stays
     * with its driver (CancelShipmentsOnOrderCancelled).
     *
     * @param  Collection<int, OrderShipment>  $activeShipments
     * @param  Collection<int, OrderShipment>  $staleShipments
     * @return Collection<int, OrderShipment>
     */
    private function unshippedShipments(Order $order, Collection $activeShipments, Collection $staleShipments): Collection
    {
        return $this->handover->atWarehouse($order, $activeShipments, $staleShipments)
            ->reject(static fn (OrderShipment $shipment): bool => trim((string) ($shipment->awb ?: $shipment->tracking_number)) !== '')
            ->values();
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
