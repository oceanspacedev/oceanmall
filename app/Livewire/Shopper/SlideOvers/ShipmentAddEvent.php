<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use App\Support\OrderPaymentType;
use App\Support\OrderRefunds;
use Filament\Notifications\Notification;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\ShipmentStatus;
use Shopper\Core\Events\Orders\OrderShipmentDelivered;
use Shopper\Livewire\SlideOvers\ShipmentAddEvent as ShopperShipmentAddEvent;

/**
 * Shopper's "add shipment event". A parcel tracked by its provider gets its
 * events from that provider only; manual parcels keep Shopper's form.
 */
final class ShipmentAddEvent extends ShopperShipmentAddEvent
{
    use AuthorizesAsFulfilment;
    use FindsShipmentProvider;

    public function save(): void
    {
        $provider = $this->providerName();

        if ($provider !== null) {
            $this->authorize('manage-order-fulfillment');

            Notification::make()
                ->title("Status kirim hanya dari {$provider}.")
                ->body('Jangan tambah event resi Shopper. Lacak AWB di penyedia pengiriman.')
                ->danger()
                ->send();

            return;
        }

        parent::save();

        $fresh = $this->shipment->fresh(['order']);

        if ($fresh !== null && $fresh->status === ShipmentStatus::Delivered && $fresh->order !== null) {
            $order = $fresh->order;

            // Shopper's RecordShipmentEventAction marks Delivered -> Completed unconditionally.
            // Unpaid COD orders remain Processing until cash remittance is confirmed.
            if (OrderPaymentType::isCod($order) && ! OrderRefunds::holdsMoney($order) && $order->status === OrderStatus::Completed) {
                $order->forceFill(['status' => OrderStatus::Processing])->save();
            }

            event(new OrderShipmentDelivered($order, $fresh));
        }
    }
}
