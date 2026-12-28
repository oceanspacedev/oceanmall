<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Enums\OrderNotificationType;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\User;
use App\Notifications\OrderStatusMail;
use App\Payment\Contracts\ProvidesPaymentAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Queue;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderAddress;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Setting;
use Shopper\Payment\DataTransferObjects\PaymentResult;
use Shopper\Payment\DataTransferObjects\WebhookResult;
use Shopper\Payment\Drivers\Driver;
use Shopper\Payment\Facades\Payment;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

final class OrderStatusMailTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Payment::extend('va_test', static fn (): VaInstructionsDriver => new VaInstructionsDriver);
        config()->set('shopper.payment.drivers.va_test.enabled', true);
        $this->customer = User::factory()->create(['first_name' => 'Sari']);
        Setting::query()->create(['key' => 'legal_name', 'value' => 'CV Top Selular', 'display_name' => 'Legal name', 'locked' => true]);
    }

    private function order(PaymentStatus $paymentStatus): Order
    {
        $address = OrderAddress::query()->create([
            'first_name' => 'Sari',
            'last_name' => 'Wulandari',
            'street_address' => 'Jl. Kesambi Raya No. 5',
            'postal_code' => '45134',
            'city' => 'Kota Cirebon',
            'phone' => '081234567890',
        ]);
        $order = Order::factory()->create([
            'number' => 'ORD-MAIL-1',
            'customer_id' => $this->customer->id,
            'price_amount' => 112_000,
            'tax_amount' => 0,
            'currency_code' => 'IDR',
            'status' => OrderStatus::New,
            'payment_status' => $paymentStatus,
            'shipping_address_id' => $address->id,
            'payment_method_id' => PaymentMethod::factory()->create(['driver' => 'va_test', 'title' => 'BCA Virtual Account'])->id,
        ]);
        $product = Product::factory()->standard()->create(['name' => 'Kopi Cirebon 500 g']);
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_type' => $product->getMorphClass(),
            'product_id' => $product->id,
            'name' => 'Kopi Cirebon 500 g',
            'sku' => 'KOPI-500',
            'quantity' => 2,
            'unit_price_amount' => 50_000,
        ]);
        OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => Inventory::factory()->create()->id,
            'driver' => 'manual',
            'carrier_code' => 'jne',
            'carrier_name' => 'JNE',
            'service_name' => 'Reguler',
            'cost' => 12_000,
            'currency_code' => 'IDR',
            'status' => 'pending',
            'awb' => 'JNE0012345678',
        ]);

        return $order;
    }

    private function sentHtml(): string
    {
        $messages = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages->first()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);

        // Without the inlined CSS, so the assertions read like the mail.
        return html_entity_decode((string) preg_replace('/ style="[^"]*"/', '', (string) $email->getHtmlBody()));
    }

    public function test_awaiting_payment_mail_lists_items_totals_and_how_to_pay(): void
    {
        $this->customer->notify(new OrderStatusMail($this->order(PaymentStatus::Pending), OrderNotificationType::AwaitingPayment));

        $html = $this->sentHtml();
        foreach ([
            'Halo Sari,',
            'Kopi Cirebon 500 g',
            'BCA Virtual Account',
            'Nomor Virtual Account BCA: <strong>8808001234567890</strong>',
            'Bayar sebelum <strong>13 Desember 2026, 10:00 WIB</strong>',
            'Jl. Kesambi Raya No. 5',
            'Penjual: CV Top Selular',
        ] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
        // Items 2 × Rp50.000, shipping Rp12.000, total Rp112.000.
        $this->assertMatchesRegularExpression('/Rp\s?100\.000/u', $html);
        $this->assertMatchesRegularExpression('/Ongkos kirim.*Rp\s?12\.000/su', $html);
        $this->assertMatchesRegularExpression('/Total.*Rp\s?112\.000/su', $html);
    }

    public function test_the_plain_text_part_keeps_the_address_on_lines_of_its_own(): void
    {
        $this->customer->notify(new OrderStatusMail($this->order(PaymentStatus::Paid), OrderNotificationType::Shipped));

        $email = app('mailer')->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertMatchesRegularExpression('/^Jl\. Kesambi Raya No\. 5$/m', str_replace("\r", '', (string) $email->getTextBody()));
    }

    public function test_shipped_mail_names_the_courier_and_awb_and_has_no_payment_block(): void
    {
        $this->customer->notify(new OrderStatusMail($this->order(PaymentStatus::Paid), OrderNotificationType::Shipped));

        $html = $this->sentHtml();
        $this->assertStringContainsString('JNE Reguler: No. resi <strong>JNE0012345678</strong>', $html);
        $this->assertStringNotContainsString('Cara bayar', $html);
    }

    public function test_awaiting_payment_mail_waits_a_minute_for_the_payment_to_exist(): void
    {
        Queue::fake();

        $this->customer->notify(new OrderStatusMail($this->order(PaymentStatus::Pending), OrderNotificationType::AwaitingPayment));

        Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->delay !== null
            && now()->diffInSeconds($job->delay) >= 55);
    }

    public function test_awaiting_payment_mail_is_not_sent_once_the_order_is_paid(): void
    {
        $order = $this->order(PaymentStatus::Pending);
        $order->update(['payment_status' => PaymentStatus::Paid]);

        $this->customer->notify(new OrderStatusMail($order, OrderNotificationType::AwaitingPayment));

        $this->assertCount(0, app('mailer')->getSymfonyTransport()->messages());
    }

    /** The queue sends it later: the order was cancelled meanwhile. */
    public function test_a_waiting_mail_about_a_parcel_is_not_sent_for_a_cancelled_order(): void
    {
        $order = $this->order(PaymentStatus::Paid);
        $order->update(['status' => OrderStatus::Cancelled, 'cancelled_at' => now()]);

        $this->customer->notify(new OrderStatusMail($order, OrderNotificationType::Shipped));
        $this->customer->notify(new OrderStatusMail($order, OrderNotificationType::Delivered));
        $this->assertCount(0, app('mailer')->getSymfonyTransport()->messages());

        $this->customer->notify(new OrderStatusMail($order, OrderNotificationType::Cancelled));
        $this->assertCount(1, app('mailer')->getSymfonyTransport()->messages());
    }
}

/** A gateway that answers with a virtual account, as the neutral payment action describes it. */
final class VaInstructionsDriver extends Driver implements ProvidesPaymentAction
{
    public function code(): string
    {
        return 'va_test';
    }

    public function name(): string
    {
        return 'VA Test';
    }

    public function logo(): ?string
    {
        return null;
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function supportsWebhooks(): bool
    {
        return false;
    }

    public function supportsRefunds(): bool
    {
        return false;
    }

    public function initiatePayment(int $amount, string $currency, array $context = []): PaymentResult
    {
        return new PaymentResult(success: true, status: 'pending', reference: 'va', amount: $amount);
    }

    public function handleWebhook(array $payload, array $headers = []): WebhookResult
    {
        return WebhookResult::ignored();
    }

    public function afterPaymentInitiated(Order $order, PaymentResult $result): void {}

    public function paymentAction(Order $order): ?array
    {
        return ['kind' => 'instructions', 'data' => [
            'payment_id' => 'pay-1',
            'payment_type' => 'bank_transfer',
            'virtual_account_number' => '8808001234567890',
            'bank_code' => 'BCA',
            'expiry_date' => '2026-12-13T10:00:00+07:00',
            'amount' => (int) $order->price_amount,
            'currency_code' => 'IDR',
        ]];
    }
}
