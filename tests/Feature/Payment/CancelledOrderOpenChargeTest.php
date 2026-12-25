<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\Actions\Orders\CancelOrderWithProviders;
use App\Models\User;
use App\Payment\PaymentActions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;
use Tests\TestCase;

/**
 * Komerce publishes no way to withdraw a charge: the VA or QR of a cancelled
 * order takes money until it expires. The buyer is told so, with the time, on
 * the order page, in the app and in the cancellation notice.
 */
final class CancelledOrderOpenChargeTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->requireModules('Komerce');
        Carbon::setTestNow('2026-12-25 10:00:00');
        config()->set('komerce.payment_api_key', 'test-komerce-key');
        config()->set('komerce.payment_base_url', 'https://payment.example.invalid/user');
        Http::fake(['*/payment/status/*' => Http::response(['success' => true, 'data' => ['payment_id' => 'pay_1', 'status' => 'PENDING', 'amount' => 10000]])]);
        $this->buyer = User::factory()->create();
    }

    public function test_the_buyer_of_a_cancelled_order_is_told_not_to_pay_its_open_va(): void
    {
        $order = $this->order('2026-12-26 09:30:00');
        $this->assertNull(resolve(PaymentActions::class)->openChargeUntil($order), 'An order that still awaits payment is to be paid.');

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $until = Carbon::parse('2026-12-26 09:30:00')->toIso8601String();
        $this->actingAs($this->buyer)->get(route('account.orders.show', $order))
            ->assertInertia(static fn ($page) => $page->where('openChargeUntil', $until));
        Sanctum::actingAs($this->buyer);
        $this->getJson("/api/v1/orders/{$order->number}")->assertOk()->assertJsonPath('data.open_charge_until', $until);
        $this->assertSame(
            "Pesanan {$order->number} telah dibatalkan. Jangan membayar VA atau QR lamanya: masih bisa menerima uang sampai 26 Desember 2026, 09:30 WIB.",
            $this->buyer->notifications()->sole()->data['body'],
        );
    }

    public function test_nothing_is_said_once_the_charge_expired_or_when_the_order_was_paid(): void
    {
        $payments = resolve(PaymentActions::class);
        $order = $this->order('2026-12-26 09:30:00');
        $order->forceFill(['status' => OrderStatus::Cancelled, 'payment_status' => PaymentStatus::Voided])->save();
        $this->assertNotNull($payments->openChargeUntil($order));
        $order->forceFill(['status' => OrderStatus::Archived, 'cancelled_at' => now()])->save();
        $this->assertNotNull($payments->openChargeUntil($order), 'Archiving a cancelled order withdraws nothing.');

        Carbon::setTestNow('2026-12-26 09:31:00');
        $this->assertNull($payments->openChargeUntil($order));

        Carbon::setTestNow('2026-12-25 10:00:00');
        $order->forceFill(['payment_status' => PaymentStatus::Refunded])->save();
        $this->assertNull($payments->openChargeUntil($order));
    }

    public function test_an_expired_order_is_announced_without_the_warning(): void
    {
        $order = $this->order('2026-12-25 09:59:00');

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertSame("Pesanan {$order->number} telah dibatalkan.", $this->buyer->notifications()->sole()->data['body']);
    }

    private function order(string $expiresAt): Order
    {
        $order = Order::factory()->create([
            'customer_id' => $this->buyer->id,
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'price_amount' => 10000,
            'currency_code' => 'IDR',
            'metadata' => json_encode(['komerce' => ['payment_ref' => 'pay_1', 'expiry_date' => $expiresAt]], JSON_THROW_ON_ERROR),
        ]);
        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'reference' => 'pay_1',
            'driver' => 'komerce',
            'type' => TransactionType::Initiate,
            'status' => TransactionStatus::Pending,
            'amount' => 10000,
            'currency_code' => 'IDR',
        ]);

        return $order;
    }
}
