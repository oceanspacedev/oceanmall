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
use App\Shipping\ReservedUnits;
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
 * one the provider has not withdrawn, or cancelled after its courier
 * collected it, gets an order note saying its stock is still out.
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

            if ($driver !== null) {
                $shipment->closeUnbooked();
            }

            if ($shipment->recordNoBookingToWithdraw() || $driver === null) {
                continue;
            }

            $shipment->refresh();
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
     * The provider refused, was too busy, could not be asked (its driver is
     * switched off), or has not confirmed yet: the parcel's units stay out of
     * stock until it does. A parcel cancelled after its courier collected it,
     * or without a record of whether one had (an older release), gives
     * nothing back by itself: staff look.
     *
     * @param  list<int>  $asked  parcels whose driver was asked to cancel
     */
    private function noteStockStillOut(Order $order, array $asked): void
    {
        $order = Order::query()->find($order->id);

        if (! $order instanceof Order || ! OrderRefunds::wasCancelled($order)) {
            return;
        }

        $parcels = OrderShipment::query()->with('lines')->where('order_id', $order->id)->get();
        $live = ParcelHandover::live($parcels);
        $held = ReservedUnits::heldBy($parcels);

        foreach ($parcels as $parcel) {
            if (! isset($held[(int) $parcel->id]) || ReleaseOrderShipmentStock::released($order, $parcel)) {
                continue;
            }

            $isLive = $live->contains('id', $parcel->id);

            $why = match (true) {
                $isLive && strtolower(trim((string) $parcel->status)) === NormalizeShipmentStatus::RETURNED => 'paketnya sudah dikirim balik ke toko. Tambahkan stoknya bila barangnya sudah diterima dan masih layak dijual.',
                $isLive && NormalizeShipmentStatus::isTerminal((string) $parcel->status) => null,
                $isLive && ParcelHandover::awaitsPickup($parcel) && in_array((int) $parcel->id, $asked, true) => 'penyedia pengiriman belum membatalkan paketnya. Stok kembali sendiri begitu pembatalannya dikonfirmasi. Bila kurir sudah membawa paketnya, tambahkan stoknya setelah paket kembali ke toko.',
                $isLive && ParcelHandover::awaitsPickup($parcel) => 'pembatalannya tidak bisa dikirim ke penyedia pengiriman (penyedianya dimatikan atau tidak menerima pembatalan dari sini). Batalkan paketnya di dasbor penyedia. Stok kembali sendiri begitu pembatalannya terbaca.',
                $isLive && (ParcelHandover::withCourier($parcel) || ShipmentMetadata::externalReference($parcel) !== null) => 'kurir sudah membawa paketnya. Tambahkan stoknya setelah paket kembali ke toko.',
                $isLive && $parcel->isBooked() => 'resinya diketik staf, jadi paketnya dianggap sudah diserahkan ke kurir. Tambahkan stoknya bila paketnya kembali ke toko.',
                $isLive => null,
                ParcelHandover::withdrawnBeforePickup($parcel) || ShipmentMetadata::isSupersededByReship($parcel, $parcels) => null,
                ParcelHandover::cancelledAfterPickup($parcel) => 'kurir sudah menjemput paketnya sebelum penyedia pengiriman membatalkannya. Tambahkan stoknya setelah paket kembali ke toko.',
                default => 'penyedia pengiriman sudah membatalkannya, tetapi tidak tercatat apakah kurir sudah menjemputnya. Tambahkan stoknya bila barangnya ada di toko.',
            };

            if ($why === null) {
                continue;
            }

            OrderNote::query()->firstOrCreate([
                'order_id' => $order->id,
                'type' => OrderNote::TYPE_AUDIT,
                'body' => sprintf(
                    'Stok paket resi %s belum kembali ke %s: %s',
                    ReturnWithdrawnParcelStock::resi($parcel),
                    ReservedUnits::warehouses($held[(int) $parcel->id]),
                    $why,
                ),
            ], ['metadata' => ['order_shipment_id' => (int) $parcel->id]]);
        }
    }
}
