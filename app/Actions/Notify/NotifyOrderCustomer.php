<?php

declare(strict_types=1);

namespace App\Actions\Notify;

use App\Enums\OrderNotificationType;
use App\Models\User;
use App\Notifications\OrderStatusMail;
use App\Notifications\OrderStatusNotification;
use App\Payment\PaymentActions;
use App\Shipping\ParcelHandover;
use App\Support\OrderRefunds;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Throwable;

final class NotifyOrderCustomer
{
    /**
     * Tell the customer once per order, type and ref. A staff decision that
     * can happen more than once per order (a rejected proof, a return, a
     * refund) passes the decided record as `$ref`, e.g. "refund:12", and the
     * display-ready `$context` its text needs. Best effort by design:
     * a notification that cannot be stored or mailed is reported and never
     * stops what the caller is doing (placing an order, marking it paid,
     * cancelling it, syncing a shipment). Inside a database transaction it
     * waits for the commit: a failed insert would otherwise leave a
     * PostgreSQL transaction aborted even when the exception is caught, and
     * a mail would be sent for work that is rolled back afterwards.
     *
     * @param  array{reason?: string, notes?: string, return_id?: int, amount?: string, method?: string}  $context
     */
    public function handle(Order $order, OrderNotificationType $type, ?string $ref = null, array $context = []): void
    {
        DB::afterCommit(function () use ($order, $type, $ref, $context): void {
            $claim = null;

            try {
                $customer = $order->customer;

                if (! $customer instanceof User) {
                    return;
                }

                // A booking or a scan may land after the order was cancelled:
                // the buyer was told it is, and reads nothing about a parcel.
                if (in_array($type, [OrderNotificationType::Shipped, OrderNotificationType::Delivered], true)
                    && OrderRefunds::wasCancelled($order->fresh() ?? $order)) {
                    return;
                }

                $context += $this->facts($order, $type);
                // "The resi is out" leaves "it is on its way" to be told once,
                // and is no news after it (a second parcel, a reship).
                $ref ??= ($context['awaiting_pickup'] ?? false) ? 'booked' : null;

                if ($this->alreadySent($customer, $order, $type, $ref === 'booked' ? ['booked', null] : [$ref])) {
                    return;
                }

                // A webhook and a tracking refresh both get here before
                // either has stored its notice: one of them tells it.
                $key = "order-notice:{$order->id}:{$type->value}:{$ref}";
                if (! Cache::add($key, true, 60)) {
                    return;
                }

                $claim = $key;
                $customer->notify(new OrderStatusNotification($order, $type, $ref, $context));
            } catch (Throwable $e) {
                report($e);

                if ($claim !== null) {
                    Cache::forget($claim);
                }

                return;
            }

            // The e-mail goes through the queue (retried there); a queue
            // that cannot take it is reported, never thrown.
            try {
                $customer->notify(new OrderStatusMail($order, $type, $context));
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * What the order itself adds to the text, as it is now: a booked parcel
     * no courier has collected is not on its way, an order that arrived has
     * nothing to confirm, and a cancelled order's VA or QR may still be open.
     *
     * @return array{awaiting_pickup?: bool, arrived?: bool, do_not_pay_until?: string}
     */
    private function facts(Order $order, OrderNotificationType $type): array
    {
        return match ($type) {
            OrderNotificationType::Shipped => [
                'awaiting_pickup' => ParcelHandover::awaitingPickupAmong([$order])[(int) $order->id],
            ],
            OrderNotificationType::Delivered => [
                // The parcels: the notice is sent before the sync writes the order's own status.
                'arrived' => $order->status === OrderStatus::Completed
                    || $order->shipping_status === ShippingStatus::Delivered
                    || ParcelHandover::allDelivered($order),
            ],
            OrderNotificationType::Cancelled => array_filter([
                'do_not_pay_until' => resolve(PaymentActions::class)->openChargeUntil($order)
                    ?->setTimezone('Asia/Jakarta')->locale('id')->translatedFormat('j F Y, H:i \\W\\I\\B'),
            ]),
            default => [],
        };
    }

    /**
     * Each type is sent once per order and ref. `notifications.data` is a TEXT
     * column (Laravel's default migration), so it is never queried with a
     * JSON path: PostgreSQL has no `->>` operator for text and the query
     * would fail there. The customer's notifications since the order exists
     * are few; they are compared in PHP instead, the same on every database.
     *
     * @param  list<string|null>  $refs
     */
    private function alreadySent(User $customer, Order $order, OrderNotificationType $type, array $refs): bool
    {
        $query = $customer->notifications()
            ->where('type', OrderStatusNotification::class);

        if ($order->created_at !== null) {
            $query->where('created_at', '>=', $order->created_at->copy()->subMinute());
        }

        foreach ($query->cursor() as $notification) {
            $data = is_array($notification->data) ? $notification->data : [];

            if ((string) ($data['order_id'] ?? '') === (string) $order->id
                && ($data['type'] ?? null) === $type->value
                && in_array($data['ref'] ?? null, $refs, true)) {
                return true;
            }
        }

        return false;
    }
}
