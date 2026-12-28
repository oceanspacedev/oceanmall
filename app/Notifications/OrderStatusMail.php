<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\OrderNotificationType;
use App\Models\OrderShipment;
use App\Payment\PaymentActions;
use App\Support\CustomerMoney;
use App\Support\OrderRefunds;
use App\Support\OrderTotals;
use App\Support\StoreIdentity;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Shopper\Core\Models\Order;
use Throwable;

/**
 * The e-mail that goes with an order status notification, sent by the queue.
 *
 * Placing an order, a paid webhook and a cancellation must not wait for (or
 * fail with) the mail transport: the in-app notification
 * (OrderStatusNotification) is stored at once, the mail is retried by the
 * queue worker. Sent only by App\Actions\Notify\NotifyOrderCustomer, which
 * decides once per order, type and ref.
 *
 * It is the buyer's copy of the order: items, totals, address, the parcels
 * once shipped, how to pay while unpaid, and who sells. It is written when
 * the worker sends it, so it shows the order as it is then.
 */
final class OrderStatusMail extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /**
     * @param  array{reason?: string, notes?: string, return_id?: int, amount?: string, method?: string, awaiting_pickup?: bool, arrived?: bool, do_not_pay_until?: string}  $context
     */
    public function __construct(
        private readonly Order $order,
        private readonly OrderNotificationType $type,
        private readonly array $context = [],
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Checkout asks for the awaiting-payment mail before it initiates the
     * payment: a minute later the VA number and the deadline exist.
     *
     * @return array<string, DateTimeInterface>
     */
    public function withDelay(object $notifiable): array
    {
        return $this->type === OrderNotificationType::AwaitingPayment ? ['mail' => now()->addMinute()] : [];
    }

    /** What happened while the mail waited: paid or cancelled, no "please pay"; cancelled, nothing about a parcel. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return match (true) {
            $this->type === OrderNotificationType::AwaitingPayment => resolve(PaymentActions::class)->awaitingPayment($this->order),
            $this->type->isAboutParcel() => ! OrderRefunds::wasCancelled($this->order),
            default => true,
        };
    }

    public function toMail(object $notifiable): MailMessage
    {
        $order = $this->order->loadMissing(['items', 'shippingAddress', 'shippingOption', 'paymentMethod']);
        $number = (string) $order->number;
        $currency = (string) ($order->currency_code ?: current_currency());
        $money = static fn (int $amount): string => CustomerMoney::format($amount, $currency);
        $shipments = OrderShipment::query()->where('order_id', $order->id)->orderBy('id')->get();
        $totals = OrderTotals::of($order, $shipments);
        $address = $order->shippingAddress;
        $firstName = trim((string) ($notifiable->first_name ?? ''));

        return (new MailMessage)
            ->subject($this->type->title($this->context).' — '.$number)
            ->markdown('mail.order-status', [
                'title' => $this->type->title($this->context),
                'greeting' => $firstName !== '' ? "Halo {$firstName}," : 'Halo,',
                'body' => $this->type->body($number, $this->context),
                'payment' => in_array($this->type, [OrderNotificationType::AwaitingPayment, OrderNotificationType::OrderPlaced, OrderNotificationType::ProofRejected], true)
                    ? $this->paymentPanel($order, $money)
                    : null,
                'items' => $order->items->map(static fn ($item): array => [
                    'name' => (string) $item->name,
                    'quantity' => (int) $item->quantity,
                    'total' => $money((int) $item->unit_price_amount * (int) $item->quantity),
                ])->all(),
                'totals' => array_filter([
                    'Subtotal produk' => $money($totals['subtotal']),
                    'Diskon' => $totals['discount'] > 0 ? '−'.$money($totals['discount']) : null,
                    'Ongkos kirim' => $money($totals['shipping']),
                    ($totals['tax_inclusive'] ? 'PPN (sudah termasuk)' : 'PPN') => $totals['tax'] > 0 ? $money($totals['tax']) : null,
                ]),
                'total' => $money($totals['total']),
                'address' => $address !== null ? array_values(array_filter([
                    trim($address->first_name.' '.$address->last_name),
                    $address->phone,
                    trim($address->street_address.' '.$address->street_address_plus),
                    implode(', ', array_filter([$address->city, $address->state, $address->postal_code])),
                ])) : [],
                'parcels' => $this->type === OrderNotificationType::Shipped
                    ? $shipments
                        ->filter(static fn (OrderShipment $shipment): bool => filled($shipment->awb ?? $shipment->tracking_number))
                        ->map(static fn (OrderShipment $shipment): array => [
                            'courier' => implode(' ', array_filter([$shipment->carrier_name ?? $shipment->carrier_code, $shipment->service_name ?? $shipment->service_code])),
                            'awb' => (string) ($shipment->awb ?? $shipment->tracking_number),
                        ])->values()->all()
                    : [],
                'url' => route('account.orders.show', $order),
                'seller' => StoreIdentity::current(),
            ]);
    }

    /**
     * How to pay an unpaid order: the method, the VA number or the gateway
     * page, the amount and the deadline. Null once nothing is left to pay.
     *
     * @param  callable(int): string  $money
     * @return array{method: string|null, bank: string|null, va: string|null, qris: bool, amount: string, deadline: string|null, instructions: string|null, url: string|null}|null
     */
    private function paymentPanel(Order $order, callable $money): ?array
    {
        $payments = resolve(PaymentActions::class);
        $action = $payments->forOrder($order);

        if ($action === null && ! $payments->awaitingPayment($order)) {
            return null;
        }

        $data = $action['data'] ?? [];
        $text = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;
        $deadline = $text($data['expiry_date'] ?? $data['expires_at'] ?? null);

        try {
            $deadline = $deadline !== null
                ? Carbon::parse($deadline)->setTimezone('Asia/Jakarta')->locale('id')->translatedFormat('j F Y, H:i').' WIB'
                : null;
        } catch (Throwable) {
            $deadline = null;
        }

        return [
            'method' => $text($order->paymentMethod?->title),
            'bank' => $text($data['bank_code'] ?? null),
            'va' => $text($data['virtual_account_number'] ?? null),
            'qris' => $text($data['qris_string'] ?? null) !== null,
            'amount' => $money(is_numeric($data['amount'] ?? null) ? (int) $data['amount'] : (int) $order->price_amount),
            'deadline' => $deadline,
            'instructions' => ($action['kind'] ?? null) === 'none'
                ? $text($data['instructions'] ?? null) ?? $text($data['description'] ?? null)
                : null,
            'url' => $text($data['payment_url'] ?? $data['url'] ?? null),
        ];
    }
}
