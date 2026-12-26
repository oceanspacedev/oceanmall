<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Actions\Shipping\SyncOrderShippingFromShipments;
use App\Actions\Stock\ReleaseOrderShipmentStock;
use App\Actions\Stock\ReturnWithdrawnParcelStock;
use App\Jobs\CancelShipmentBooking;
use App\Models\OrderNote;
use App\Models\OrderShipment;
use App\Shipping\Contracts\CancelsShipments;
use App\Shipping\ParcelHandover;
use App\Shipping\ShipmentMetadata;
use App\Shipping\ShippingCapabilities;
use App\Support\OrderRefunds;
use App\Support\ProviderBusy;
use Shopper\Core\Events\Orders\OrderCancelled;
use Shopper\Core\Models\Order;
use Throwable;

/**
 * A cancelled order cancels the provider orders behind its warehouse
 * shipments, each through the configured driver that can (CancelsShipments).
 * Drivers make this idempotent; manual shipments have nothing to cancel.
 * The order's shipping status is then derived again from its shipments, so a
 * booked parcel that is cancelled no longer reads as shipped. A withdrawn
 * parcel's units go back when it is saved cancelled (OrderShipmentObserver);
 * one the provider has not withdrawn gets an order note saying its stock is
 * still out.
 */
final readonly class CancelShipmentsOnOrderCancelled
{
    public function __construct(
        private ShippingCapabilities $capabilities,
        private SyncOrderShippingFromShipments $syncOrderShipping,
    ) {}

    public function handle(OrderCancelled $event): void
    {
        $order = $event->order instanceof Order
            ? $event->order
            : Order::query()->find($event->order->id);

        if (! $order instanceof Order) {
            return;
        }

        $shipments = OrderShipment::query()->where('order_id', $order->id)->get();
        $asked = [];

        foreach ($shipments as $shipment) {
            $driver = $this->capabilities->forShipmentSupporting($shipment, CancelsShipments::class);

            if ($driver === null) {
                continue;
            }

            $hasAwb = trim((string) ($shipment->awb ?: $shipment->tracking_number)) !== '';

            if (ShipmentMetadata::externalReference($shipment) === null && ! $hasAwb) {
                $status = strtolower(trim((string) $shipment->status));

                if (! in_array($status, [NormalizeShipmentStatus::CANCELLED, NormalizeShipmentStatus::DELIVERED], true)) {
                    $shipment->forceFill(['status' => NormalizeShipmentStatus::CANCELLED])->save();
                }

                continue;
            }

            $asked[] = (int) $shipment->id;

            try {
                $driver->cancelShipment($shipment);
            } catch (Throwable $e) {
                if (ProviderBusy::causedBy($e)) {
                    CancelShipmentBooking::dispatch((int) $shipment->id);
                }

                report($e);
            }
        }

        if ($shipments->isNotEmpty()) {
            $this->syncOrderShipping->handle($order);
            $this->noteStockStillOut($order, $asked);
        }
    }

    /**
     * The provider refused, was too busy, or has not confirmed yet: the
     * parcel's units stay out of stock until it does.
     *
     * @param  list<int>  $asked  parcels whose driver was asked to cancel
     */
    private function noteStockStillOut(Order $order, array $asked): void
    {
        $order = Order::query()->find($order->id);

        if (! $order instanceof Order || ! OrderRefunds::wasCancelled($order)) {
            return;
        }

        $parcels = ParcelHandover::live(OrderShipment::query()->with('inventory')->where('order_id', $order->id)->get());

        foreach ($parcels->whereIn('id', $asked) as $parcel) {
            if (NormalizeShipmentStatus::isTerminal((string) $parcel->status) || ReleaseOrderShipmentStock::released($order, $parcel)) {
                continue;
            }

            OrderNote::query()->firstOrCreate([
                'order_id' => $order->id,
                'type' => OrderNote::TYPE_AUDIT,
                'body' => sprintf(
                    'Stok paket resi %s belum kembali ke %s: penyedia pengiriman belum membatalkan paketnya. Stok kembali sendiri begitu pembatalannya dikonfirmasi. Bila kurir sudah membawa paketnya, tambahkan stoknya setelah paket kembali ke toko.',
                    ReturnWithdrawnParcelStock::resi($parcel),
                    $parcel->inventory?->name ?? 'gudangnya',
                ),
            ], ['metadata' => ['order_shipment_id' => (int) $parcel->id]]);
        }
    }
}
