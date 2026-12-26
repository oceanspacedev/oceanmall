<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\Warehouse\OverrideAllocation;
use App\Enums\OrderNotificationType;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\User;
use App\Notifications\OrderStatusMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderAddress;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;
use Tests\TestCase;

/**
 * Staff move a line of an order whose money is settled (paid, or a charge
 * issued) to another warehouse: the parcels now cost the store more, the
 * total stays what the buyer was charged (OverrideAllocation). The buyer's
 * page, the app, the mail and the invoice show the freight the total
 * charged, so goods - discount + freight (+ PPN on top) adds up to it.
 */
final class MovedOrderTotalsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return iterable<string, array{0: PaymentStatus, 1: bool, 2: bool, 3: int}>
     */
    public static function settledOrders(): iterable
    {
        // payment status, a pending charge issued, PPN inside the prices, PPN
        yield 'paid, PPN inside the prices' => [PaymentStatus::Paid, false, true, 19820];
        yield 'paid, PPN added on top' => [PaymentStatus::Paid, false, false, 22000];
        yield 'awaiting payment of an issued charge' => [PaymentStatus::Pending, true, true, 19820];
    }

    #[DataProvider('settledOrders')]
    public function test_the_buyer_reads_the_freight_the_total_charged_after_a_staff_move(PaymentStatus $payment, bool $charge, bool $inside, int $tax): void
    {
        $total = 200000 + 11000 + ($inside ? 0 : $tax);
        ['order' => $order, 'customer' => $customer] = $this->movedOrder($payment, $charge, $inside, $tax, $total);

        $this->assertSame($total, (int) $order->price_amount);
        $this->assertSame(20450, (int) OrderShipment::query()->where('order_id', $order->id)->sum('cost'));

        $this->actingAs($customer)->get(route('account.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.shipping', 11000)
                ->where('summary.subtotal', 200000)
                ->where('summary.tax_inclusive', $inside)
                ->where('summary.total', $total));

        Sanctum::actingAs($customer);
        $this->getJson("/api/v1/orders/{$order->number}")
            ->assertOk()
            ->assertJsonPath('data.breakdown.shipping', 11000)
            ->assertJsonPath('data.breakdown.tax_inclusive', $inside)
            ->assertJsonPath('data.totals.shipping', 11000)
            ->assertJsonPath('data.totals.adjustment', $inside ? 0 : $tax)
            ->assertJsonPath('data.breakdown.total', $total);

        $mail = (new OrderStatusMail($order, OrderNotificationType::Paid))->toMail($customer)->viewData;
        $this->assertSame('Rp11.000', $mail['totals']['Ongkos kirim']);
        $this->assertSame('Rp'.number_format($total, 0, ',', '.'), $mail['total']);

        $invoice = $this->actingAs($customer)->get(route('account.orders.invoice', $order))
            ->assertOk()
            ->assertViewHas('shippingAmount', 11000)
            ->assertViewHas('taxOnTop', $inside ? 0 : $tax);
        if (! $inside) {
            $invoice->assertSeeInOrder(['Ongkos Kirim', 'Rp11.000', 'PPN', 'Rp22.000', 'Total Tagihan', 'Rp233.000']);
        }
    }

    public function test_a_move_before_any_charge_moves_the_total_with_the_freight(): void
    {
        ['order' => $order, 'customer' => $customer] = $this->movedOrder(PaymentStatus::Pending, false, true, 19820, 211000);

        $this->assertSame(220450, (int) $order->price_amount);

        $this->actingAs($customer)->get(route('account.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.shipping', 20450)
                ->where('summary.total', 220450));
        $this->actingAs($customer)->get(route('account.orders.invoice', $order))
            ->assertOk()
            ->assertViewHas('shippingAmount', 20450);
    }

    /**
     * Review 3 finding 3: the first move repriced the unpaid order to
     * Rp220.450 (freight Rp20.450), the buyer paid that, and staff then moved
     * the other unit: one Bandung parcel of Rp9.450, the total kept.
     */
    public function test_a_move_before_any_charge_then_paid_then_moved_again_shows_the_freight_the_buyer_paid(): void
    {
        ['order' => $order, 'customer' => $customer, 'product' => $product, 'cirebon' => $cirebon, 'bandung' => $bandung]
            = $this->movedOrder(PaymentStatus::Pending, false, true, 19820, 211000);
        $order->forceFill(['payment_status' => PaymentStatus::Paid, 'paid_at' => now()])->save();
        $line = OrderShipment::query()->where('order_id', $order->id)->where('inventory_id', $cirebon->id)->sole()->lines()->sole();

        resolve(OverrideAllocation::class)->handle($order, [[
            'shipment_line_id' => $line->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'qty' => 1,
            'from_inventory_id' => $cirebon->id,
            'to_inventory_id' => $bandung->id,
        ]], User::factory()->create());

        $this->assertSame(220450, (int) $order->refresh()->price_amount);
        $this->assertSame(9450, (int) OrderShipment::query()->where('order_id', $order->id)->sum('cost'));
        $this->actingAs($customer)->get(route('account.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.subtotal', 200000)
                ->where('summary.shipping', 20450)
                ->where('summary.tax_inclusive', true)
                ->where('summary.total', 220450));
        Sanctum::actingAs($customer);
        $this->getJson("/api/v1/orders/{$order->number}")
            ->assertOk()
            ->assertJsonPath('data.breakdown.shipping', 20450)
            ->assertJsonPath('data.breakdown.total', 220450);
    }

    /**
     * Two units bought from Cirebon at Rp100.000, freight Rp11.000; staff
     * move one unit to Bandung, whose parcel costs Rp9.450.
     *
     * @return array{order: Order, customer: User, product: Product, cirebon: Inventory, bandung: Inventory}
     */
    private function movedOrder(PaymentStatus $payment, bool $charge, bool $inside, int $tax, int $total): array
    {
        $customer = User::factory()->create(['email_verified_at' => now()]);
        $cirebon = Inventory::factory()->create(['name' => 'OceanMall Cirebon', 'is_default' => true]);
        $bandung = Inventory::factory()->create(['name' => 'Gudang Bandung', 'is_default' => false]);
        $product = Product::factory()->standard()->create();
        $product->mutateStock($cirebon->id, 5);
        $product->mutateStock($bandung->id, 5);
        $product->decreaseStock($cirebon->id, 2);

        $address = OrderAddress::query()->create([
            'customer_id' => $customer->id,
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
            'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '10110',
            'city' => 'Jakarta',
            'state' => 'DKI Jakarta',
            'phone' => '081234567890',
            'country_name' => 'Indonesia',
        ]);
        $order = Order::factory()->create([
            'number' => 'ORD-MOVED-TOTALS',
            'customer_id' => $customer->id,
            'shipping_address_id' => $address->id,
            'shipping_option_id' => null,
            'status' => OrderStatus::Processing,
            'payment_status' => $payment,
            'paid_at' => $payment === PaymentStatus::Paid ? now() : null,
            'price_amount' => $total,
            'tax_amount' => $tax,
            'currency_code' => 'IDR',
            'metadata' => json_encode(['checkout_totals' => ['shipping' => 11000, 'tax_inclusive' => $inside]]),
        ]);
        $order->items()->create([
            'name' => 'Jam Tangan', 'sku' => 'JAM-1', 'quantity' => 2, 'unit_price_amount' => 100000, 'tax_amount' => $tax,
            'product_type' => $product->getMorphClass(), 'product_id' => $product->id,
        ]);
        if ($charge) {
            PaymentTransaction::query()->create([
                'order_id' => $order->id,
                'driver' => 'manual',
                'type' => TransactionType::Authorize,
                'status' => TransactionStatus::Pending,
                'amount' => $total,
                'currency_code' => 'IDR',
                'reference' => 'VA-MOVED-TOTALS',
            ]);
        }
        $parcel = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $cirebon->id,
            'carrier_code' => 'jnt',
            'carrier_name' => 'J&T Express',
            'service_code' => 'EZ',
            'service_name' => 'EZ',
            'cost' => 11000,
            'currency_code' => 'IDR',
            'status' => 'pending',
        ]);
        $line = $parcel->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 2]);

        $this->app->instance(FetchDeliveryRates::class, new class($cirebon->id)
        {
            public function __construct(private readonly int $cirebon) {}

            /** @return list<array<string, mixed>> */
            public function handle(array $shippingAddress, array $packages, ?int $originInventoryId = null): array
            {
                $amount = $originInventoryId === $this->cirebon ? 11000 : 9450;

                return [['carrier_code' => 'jnt', 'carrier_name' => 'J&T Express', 'service_code' => 'EZ', 'service_name' => 'EZ', 'amount' => $amount, 'currency' => 'IDR']];
            }
        });

        resolve(OverrideAllocation::class)->handle($order, [[
            'shipment_line_id' => $line->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'qty' => 1,
            'from_inventory_id' => $cirebon->id,
            'to_inventory_id' => $bandung->id,
        ]], User::factory()->create());

        return ['order' => $order->fresh(), 'customer' => $customer, 'product' => $product, 'cirebon' => $cirebon, 'bandung' => $bandung];
    }
}
