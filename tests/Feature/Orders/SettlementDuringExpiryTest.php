<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Actions\Orders\MarkOrderPaid;
use App\Actions\Orders\RecordOrderRefund;
use App\Integrations\Komerce\Support\KomerceCallbackSignature;
use App\Integrations\Midtrans\Support\MidtransSignature;
use App\Models\OrderShipment;
use App\Models\OrderShipmentLine;
use App\Models\PaymentDispute;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Product;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;
use Tests\TestCase;

class SettlementDuringExpiryTest extends TestCase
{
    use RefreshDatabase;

    public static function interleavings(): iterable
    {
        foreach (['komerce', 'xendit', 'midtrans'] as $driver) {
            yield "$driver unpaid control" => [$driver, 'pending', false];
            foreach (['paid', 'partial', 'full'] as $state) {
                foreach ([false, true] as $remotePaid) {
                    yield "$driver $state read ".($remotePaid ? 'paid' : 'pending') => [$driver, $state, $remotePaid];
                }
                yield "$driver $state different capture" => [$driver, $state, true, true];
            }
        }
        yield 'midtrans settles during second status read' => ['midtrans', 'full', false, false, 2];
    }

    #[DataProvider('interleavings')]
    public function test_money_movement_during_expiry(string $driver, string $state, bool $remotePaid, bool $different = false, int $atRead = 1): void
    {
        [$order, $reference] = $this->candidate($driver);
        $inventory = Inventory::factory()->create();
        $product = Product::factory()->standard()->create();
        $product->mutateStock($inventory->id, 5);
        $shipment = OrderShipment::query()->create([
            'order_id' => $order->id, 'inventory_id' => $inventory->id, 'carrier_code' => 'jne',
            'service_code' => 'REG', 'cost' => 0, 'currency_code' => 'IDR', 'status' => 'pending',
        ]);
        OrderShipmentLine::query()->create([
            'order_shipment_id' => $shipment->id, 'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id, 'qty' => 2,
        ]);
        $product->decreaseStock($inventory->id, 2);
        $coupon = Discount::factory()->create(['total_use' => 1]);
        $order->forceFill(['discount_id' => $coupon->id])->saveQuietly();

        $reads = 0;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($order, $reference, $driver, $state, &$remotePaid, $different, $atRead, &$reads) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $read = $request->method() === 'GET';
            if ($read && ++$reads === $atRead && $state !== 'pending') {
                $this->settle($order, $driver, $different ? 'another-charge' : $reference, $state);
            }

            return match (true) {
                $read && str_ends_with($path, "/payment/status/$reference") => Http::response(['success' => true, 'data' => [
                    'payment_id' => $reference, 'status' => $remotePaid ? 'PAID' : 'PENDING', 'amount' => 150000,
                ]]),
                $read && str_ends_with($path, "/v2/invoices/$reference") => Http::response([
                    'id' => $reference, 'external_id' => $order->number, 'status' => $remotePaid ? 'PAID' : 'PENDING',
                    'amount' => 150000, 'paid_amount' => $remotePaid ? 150000 : 0, 'currency' => 'IDR',
                ]),
                $read && str_ends_with($path, "/$reference/status") => Http::response($this->statusBody($reference, $remotePaid ? 'settlement' : 'pending')),
                ! $read && str_ends_with($path, "/$reference/expire!") => Http::response(['id' => $reference, 'status' => 'EXPIRED']),
                ! $read && str_ends_with($path, "/$reference/expire") => Http::response($this->statusBody($reference, 'expire')),
                default => throw new \LogicException("Unexpected provider request: $path"),
            };
        });

        $unpaid = $state === 'pending';
        $this->artisan('orders:expire-unpaid')->expectsOutputToContain($unpaid
            ? 'Expired 1 order(s); skipped 0.' : 'Expired 0 order(s); skipped 1.')->assertSuccessful();

        $order->refresh();
        $this->assertSame($unpaid ? OrderStatus::Cancelled : OrderStatus::Processing, $order->status);
        $this->assertSame(match ($state) {
            'paid' => PaymentStatus::Paid, 'partial' => PaymentStatus::PartiallyRefunded,
            'full' => PaymentStatus::Refunded, 'pending' => PaymentStatus::Voided,
        }, $order->payment_status);
        $this->assertSame($unpaid ? 5 : 3, $product->fresh()->stockInventory($inventory->id));
        $this->assertSame($unpaid ? 'cancelled' : 'pending', $shipment->fresh()->status);
        $this->assertEquals($unpaid ? null : $coupon->id, $order->discount_id);
        $this->assertSame($unpaid ? 0 : 1, (int) $coupon->fresh()->total_use);
        $success = PaymentTransaction::query()->where('order_id', $order->id)->where('status', TransactionStatus::Success);
        $this->assertSame($unpaid ? [] : [$different ? 'another-charge' : $reference],
            (clone $success)->where('type', TransactionType::Capture)->pluck('reference')->all());
        $this->assertSame(in_array($state, ['partial', 'full'], true) ? 1 : 0, $success->where('type', TransactionType::Refund)->count());
        $this->assertSame($different ? [$reference => PaymentDispute::TYPE_DOUBLE_PAYMENT] : [],
            PaymentDispute::query()->where('order_id', $order->id)->pluck('type', 'reference')->all());
        // Xendit and Midtrans expire the charge remotely; the Komerce Payment
        // API publishes no cancel, so its unpaid charge is closed locally only.
        $this->assertSame($unpaid && $driver !== 'komerce' ? 1 : 0, Http::recorded(fn (Request $request) => $request->method() === 'POST')->count());

        if ($remotePaid || $unpaid) {
            // A verified late payment after actual unpaid expiry is not a duplicate.
            $remotePaid = true;
            $this->deliverPaidCallback($driver, $reference);
            $this->deliverPaidCallback($driver, $reference);
            $expected = match (true) {
                $unpaid => [PaymentDispute::TYPE_PAID_AFTER_CANCELLATION],
                $different => [PaymentDispute::TYPE_DOUBLE_PAYMENT],
                default => [],
            };
            $this->assertSame($expected, PaymentDispute::query()->where('order_id', $order->id)
                ->where('reference', $reference)->pluck('type')->all());
            $this->assertSame($order->payment_status, $order->fresh()->payment_status);
            $this->assertSame($unpaid ? 0 : 1, PaymentTransaction::query()->where('order_id', $order->id)
                ->where('type', TransactionType::Capture)->where('status', TransactionStatus::Success)->count());
        }
    }

    private function deliverPaidCallback(string $driver, string $reference): void
    {
        if ($driver === 'midtrans') {
            $body = $this->statusBody($reference, 'settlement');
            $body['signature_key'] = MidtransSignature::expected($reference, '200', '150000.00', 'SB-Mid-server-test-key');
            $this->postJson('/webhooks/midtrans/notification', $body)->assertOk();
        } elseif ($driver === 'xendit') {
            $this->postJson('/webhooks/xendit/invoice', ['id' => $reference, 'status' => 'PAID'], ['x-callback-token' => 'test-token'])->assertOk();
        } else {
            config(['komerce.webhook_secret' => 'test-secret']);
            $body = ['payment_id' => $reference, 'status' => 'PAID', 'amount' => 150000];
            $signature = KomerceCallbackSignature::sign(json_encode($body, JSON_THROW_ON_ERROR), 'test-secret');
            $this->postJson('/webhooks/komerce/payment', $body, ['X-Callback-Api-Key' => $signature])
                ->assertOk()->assertJsonPath('status', 'handled');
        }
    }

    private function statusBody(string $reference, string $status): array
    {
        return ['order_id' => $reference, 'status_code' => $status === 'pending' ? '201' : '200',
            'transaction_status' => $status, 'transaction_id' => 'trx-'.$reference,
            'gross_amount' => '150000.00', 'currency' => 'IDR', 'fraud_status' => 'accept'];
    }

    protected function settle(Order $order, string $driver, string $reference, string $state): void
    {
        $this->assertSame(MarkOrderPaid::HANDLED, resolve(MarkOrderPaid::class)->handle($order, $driver, $reference, 150000));
        if ($state !== 'paid') {
            resolve(RecordOrderRefund::class)->handle($order->fresh(), $state === 'partial' ? 75000 : 150000, 'Test refund', User::factory()->create());
        }
    }

    private function candidate(string $driver): array
    {
        $expiry = now()->subMinute()->toIso8601String();
        if ($driver === 'midtrans') {
            $this->requireModules('Midtrans');
            config(['midtrans.server_key' => 'SB-Mid-server-test-key', 'midtrans.is_production' => false]);
            $reference = 'ORD-2026-0001';
            $metadata = ['order_id' => $reference, 'expires_at' => $expiry];
        } elseif ($driver === 'xendit') {
            $this->requireModules('Xendit');
            config(['xendit.secret_key' => 'xnd_development_test', 'xendit.callback_token' => 'test-token']);
            $reference = 'inv_1';
            $metadata = ['invoice_id' => $reference, 'expiry_date' => $expiry];
        } else {
            $this->requireModules('Komerce');
            config(['komerce.payment_api_key' => 'test-key', 'komerce.enabled' => true, 'komerce.payment_base_url' => 'https://payment.example.invalid/user']);
            $reference = 'pay_1';
            $metadata = ['payment_ref' => $reference, 'expiry_date' => $expiry];
        }
        config(["shopper.payment.drivers.$driver.enabled" => true]);
        $method = PaymentMethod::query()->create(['title' => $driver, 'slug' => 'race-'.$driver, 'driver' => $driver, 'is_enabled' => true]);
        $order = Order::factory()->create([
            'number' => 'ORD-2026-0001', 'payment_method_id' => $method->id,
            'customer_id' => User::factory()->create()->id, 'status' => OrderStatus::New, 'payment_status' => PaymentStatus::Pending,
            'price_amount' => 150000, 'currency_code' => 'IDR',
            'metadata' => json_encode([$driver => $metadata], JSON_THROW_ON_ERROR),
        ]);
        PaymentTransaction::query()->create([
            'order_id' => $order->id, 'reference' => $reference, 'driver' => $driver, 'type' => TransactionType::Initiate,
            'amount' => 150000, 'currency_code' => 'IDR', 'status' => $driver === 'xendit' ? TransactionStatus::Success : TransactionStatus::Pending,
        ]);

        return [$order, $reference];
    }
}
