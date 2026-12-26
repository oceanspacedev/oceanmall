<?php

declare(strict_types=1);

namespace App\Actions\Stock;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Models\OrderNote;
use App\Models\OrderShipment;
use App\Shipping\Contracts\CancelsShipments;
use App\Shipping\ParcelHandover;
use App\Shipping\ReservedUnits;
use App\Shipping\ShipmentMetadata;
use App\Shipping\ShippingCapabilities;
use App\Support\OrderRefunds;
use Shopper\Core\Models\Order;

/**
 * Tells staff which parcels of a cancelled order their stock and their
 * provider disagree about, from the parcels as they stand: units still out
 * (the provider refused, was too busy, could not be asked, or has not
 * confirmed yet; the courier has the parcel; or nothing says whether it had),
 * and a booking the provider still holds for units already back in stock (it
 * landed while the order was being cancelled). Each is noted once.
 */
final readonly class NoteStockStillOut
{
    public function __construct(private ShippingCapabilities $capabilities) {}

    public function handle(int $orderId): void
    {
        $order = Order::query()->find($orderId);

        if (! $order instanceof Order || ! OrderRefunds::wasCancelled($order)) {
            return;
        }

        $parcels = OrderShipment::query()->with('lines')->where('order_id', $order->id)->get();
        $live = ParcelHandover::live($parcels);
        $held = ReservedUnits::heldBy($parcels);

        foreach ($parcels as $parcel) {
            $isLive = $live->contains('id', $parcel->id);
            $released = ReleaseOrderShipmentStock::released($order, $parcel);
            $resi = ReturnWithdrawnParcelStock::resi($parcel);

            if ($released && $isLive && ParcelHandover::awaitsPickup($parcel)) {
                $this->note($order, $parcel, sprintf('Stok paket resi %s sudah kembali, tetapi bookingnya masih ada di penyedia pengiriman. Pastikan di dasbor penyedia bahwa booking itu batal, dan jangan serahkan paketnya ke kurir.', $resi));
            }

            $why = $released || ! isset($held[(int) $parcel->id]) ? null : $this->whyStillOut($parcel, $isLive, ShipmentMetadata::isSupersededByReship($parcel, $parcels));

            if ($why !== null) {
                $this->note($order, $parcel, sprintf('Stok paket resi %s belum kembali ke %s: %s', $resi, ReservedUnits::warehouses($held[(int) $parcel->id]), $why));
            }
        }
    }

    private function whyStillOut(OrderShipment $parcel, bool $isLive, bool $replaced): ?string
    {
        return match (true) {
            $isLive && strtolower(trim((string) $parcel->status)) === NormalizeShipmentStatus::RETURNED => 'paketnya sudah dikirim balik ke toko. Tambahkan stoknya bila barangnya sudah diterima dan masih layak dijual.',
            $isLive && NormalizeShipmentStatus::isTerminal((string) $parcel->status) => null,
            $isLive && ParcelHandover::awaitsPickup($parcel) => $this->capabilities->forShipmentSupporting($parcel, CancelsShipments::class) !== null
                ? 'penyedia pengiriman belum membatalkan paketnya. Stok kembali sendiri begitu pembatalannya dikonfirmasi. Bila kurir sudah membawa paketnya, tambahkan stoknya setelah paket kembali ke toko.'
                : 'pembatalannya tidak bisa dikirim ke penyedia pengiriman (penyedianya dimatikan atau tidak menerima pembatalan dari sini). Batalkan paketnya di dasbor penyedia. Stok kembali sendiri begitu pembatalannya terbaca.',
            $isLive && (ParcelHandover::withCourier($parcel) || ShipmentMetadata::externalReference($parcel) !== null) => 'kurir sudah membawa paketnya. Tambahkan stoknya setelah paket kembali ke toko.',
            $isLive && $parcel->isBooked() => 'resinya diketik staf, jadi paketnya dianggap sudah diserahkan ke kurir. Tambahkan stoknya bila paketnya kembali ke toko.',
            $isLive => null,
            ParcelHandover::withdrawnBeforePickup($parcel) || $replaced => null,
            ParcelHandover::cancelledAfterPickup($parcel) => 'kurir sudah menjemput paketnya sebelum penyedia pengiriman membatalkannya. Tambahkan stoknya setelah paket kembali ke toko.',
            default => 'penyedia pengiriman sudah membatalkannya, tetapi tidak tercatat apakah kurir sudah menjemputnya. Tambahkan stoknya bila barangnya ada di toko.',
        };
    }

    private function note(Order $order, OrderShipment $parcel, string $body): void
    {
        OrderNote::query()->firstOrCreate(
            ['order_id' => $order->id, 'type' => OrderNote::TYPE_AUDIT, 'body' => $body],
            ['metadata' => ['order_shipment_id' => (int) $parcel->id]],
        );
    }
}
