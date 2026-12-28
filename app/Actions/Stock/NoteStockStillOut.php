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
 * and units back in stock whose parcel is not in the store or may still leave
 * it, because its booking landed while the order was being cancelled. Each is
 * noted once.
 */
final readonly class NoteStockStillOut
{
    public function __construct(private ShippingCapabilities $capabilities) {}

    /** @param  int|null  $parcelId  only this parcel; null for every parcel of the order */
    public function handle(int $orderId, ?int $parcelId = null): void
    {
        $order = Order::query()->find($orderId);

        if (! $order instanceof Order || ! OrderRefunds::wasCancelled($order)) {
            return;
        }

        $parcels = OrderShipment::query()->with('lines')->where('order_id', $order->id)->get();
        $live = ParcelHandover::live($parcels);
        $held = ReservedUnits::heldBy($parcels);

        foreach ($parcelId === null ? $parcels : $parcels->whereIn('id', [$parcelId]) as $parcel) {
            $isLive = $live->contains('id', $parcel->id);
            $resi = ReturnWithdrawnParcelStock::resi($parcel);
            $units = $held[(int) $parcel->id] ?? null;

            if (ReleaseOrderShipmentStock::released($order, $parcel)) {
                $why = $this->whyBackTooSoon($parcel, $isLive, $units);
                $text = $why === null ? null : sprintf('Stok paket resi %s sudah kembali, tetapi %s', $resi, $why);
            } else {
                $why = $units === null ? null : $this->whyStillOut($parcel, $isLive, ShipmentMetadata::isSupersededByReship($parcel, $parcels));
                $text = $why === null ? null : sprintf('Stok paket resi %s belum kembali ke %s: %s', $resi, ReservedUnits::warehouses($units), $why);
            }

            if ($text !== null) {
                $this->note($order, $parcel, $text);
            }
        }
    }

    /** @param  array<int, array<string, int>>|null  $units  the units it holds, per warehouse; null when none */
    private function whyBackTooSoon(OrderShipment $parcel, bool $isLive, ?array $units): ?string
    {
        $status = strtolower(trim((string) $parcel->status));

        return match (true) {
            $isLive && ParcelHandover::awaitsPickup($parcel) => 'bookingnya masih ada di penyedia pengiriman. Pastikan di dasbor penyedia bahwa booking itu batal, dan jangan serahkan paketnya ke kurir.',
            $units === null => null,
            $isLive && in_array($status, [NormalizeShipmentStatus::PICKED_UP, NormalizeShipmentStatus::IN_TRANSIT, NormalizeShipmentStatus::DELIVERY_FAILED, NormalizeShipmentStatus::DELIVERED], true),
            ParcelHandover::cancelledAfterPickup($parcel) => sprintf('kurir sudah membawa paketnya. Kurangi stok di %s sampai paketnya kembali ke toko.', ReservedUnits::warehouses($units)),
            default => null,
        };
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
