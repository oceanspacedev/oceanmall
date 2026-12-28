<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\Shipping\NormalizeShipmentStatus;
use Illuminate\Support\Collection;
use Shopper\Core\Models\Order;

/** The courier labels of several orders, and which of the orders have none to print. */
final readonly class BulkShipmentLabels
{
    public function __construct(private OrderShipmentOpsPresenter $presenter) {}

    /**
     * @param  Collection<int, covariant Order>  $orders
     * @return array{labels: list<array{order: Order, shipment: array<string, mixed>}>, skipped: list<string>, refusal: string|null}
     */
    public function handle(Collection $orders): array
    {
        $labels = [];
        $skipped = [];
        $hasCancelledShipments = false;
        $hasActiveShipments = false;

        foreach ($orders as $order) {
            $printed = count($labels);

            foreach ($this->presenter->shipments($order) as $shipment) {
                if (strtolower((string) ($shipment['status'] ?? '')) === NormalizeShipmentStatus::CANCELLED) {
                    $hasCancelledShipments = true;

                    continue;
                }

                if ((bool) ($shipment['is_superseded'] ?? false)) {
                    continue;
                }

                $hasActiveShipments = true;

                if (($shipment['can_print_label'] ?? false) === true
                    && trim((string) ($shipment['awb'] ?: $shipment['tracking_number'] ?: '')) !== '') {
                    $labels[] = ['order' => $order, 'shipment' => $shipment];
                }
            }

            if (count($labels) === $printed) {
                $skipped[] = (string) $order->number;
            }
        }

        return [
            'labels' => $labels,
            'skipped' => $skipped,
            'refusal' => match (true) {
                $labels !== [] => null,
                ! $hasActiveShipments && $hasCancelledShipments => 'Stiker resi tidak tersedia untuk pengiriman yang sudah dibatalkan.',
                default => 'Belum ada paket dengan nomor resi (AWB) valid yang siap dicetak.',
            },
        ];
    }
}
