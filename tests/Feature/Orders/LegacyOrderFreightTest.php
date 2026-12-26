<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Enums\OrderNotificationType;
use App\Livewire\Shopper\OrderSummary;
use App\Models\Product;
use App\Models\User;
use App\Notifications\OrderStatusMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * An order placed before checkout recorded its totals, with no parcel and no
 * shipping option to read the freight from: the freight is what its total
 * charged beyond the goods (less the PPN when it was added on top), on the
 * buyer's page, in the app, in the mail, on the invoice and on the staff page.
 * Before, every surface but the staff page read Rp0.
 */
final class LegacyOrderFreightTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return iterable<string, array{0: int, 1: int, 2: int, 3: array<string, mixed>|null, 4: int, 5: bool}>
     */
    public static function legacyOrders(): iterable
    {
        // total, discount, PPN, checkout totals, freight, PPN inside the prices
        yield 'no PPN' => [211000, 0, 0, null, 11000, true];
        yield 'PPN inside the prices' => [211000, 0, 19820, null, 11000, true];
        yield 'a discount' => [191000, 20000, 0, null, 11000, true];
        yield 'PPN added on top, its freight not matching the one recorded' => [233000, 0, 22000, ['shipping' => 9000, 'tax_inclusive' => false], 11000, false];
        yield 'a total below the goods' => [190000, 0, 0, null, 0, false];
    }

    /**
     * @param  array<string, mixed>|null  $checkoutTotals
     */
    #[DataProvider('legacyOrders')]
    public function test_every_surface_reads_the_freight_the_total_charged(int $total, int $discount, int $tax, ?array $checkoutTotals, int $freight, bool $inside): void
    {
        $customer = User::factory()->create(['email_verified_at' => now()]);
        $order = Order::factory()->create([
            'number' => 'ORD-LEGACY-1',
            'customer_id' => $customer->id,
            'shipping_option_id' => null,
            'status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => now(),
            'price_amount' => $total,
            'tax_amount' => $tax,
            'currency_code' => 'IDR',
            'metadata' => $checkoutTotals === null ? null : json_encode(['checkout_totals' => $checkoutTotals]),
        ]);
        $product = Product::factory()->standard()->create();
        $order->items()->create([
            'name' => 'Jam Tangan', 'sku' => 'JAM-1', 'quantity' => 2, 'unit_price_amount' => 100000,
            'discount_amount' => $discount, 'tax_amount' => $tax,
            'product_type' => $product->getMorphClass(), 'product_id' => $product->id,
        ]);
        $money = static fn (int $amount): string => 'Rp'.number_format($amount, 0, ',', '.');

        $this->actingAs($customer)->get(route('account.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.shipping', $freight)
                ->where('summary.tax_inclusive', $inside)
                ->where('summary.total', $total));

        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/orders/ORD-LEGACY-1')
            ->assertOk()
            ->assertJsonPath('data.breakdown.shipping', $freight)
            ->assertJsonPath('data.breakdown.tax_inclusive', $inside)
            ->assertJsonPath('data.totals.shipping', $freight);

        $mail = (new OrderStatusMail($order, OrderNotificationType::Paid))->toMail($customer)->viewData;
        $this->assertSame($money($freight), $mail['totals']['Ongkos kirim']);

        $this->actingAs($customer)->get(route('account.orders.invoice', $order))
            ->assertOk()
            ->assertViewHas('shippingAmount', $freight)
            ->assertViewHas('taxOnTop', $inside ? 0 : $tax)
            ->assertSeeInOrder(['Ongkos Kirim', $money($freight), 'Total Tagihan', $money($total)]);
        $pdf = (string) $this->actingAs($customer)->get(route('account.orders.invoice', ['order' => $order, 'download' => 1]))
            ->assertOk()
            ->getContent();
        $this->assertMatchesRegularExpression('/\(Ongkos Kirim\).*?\('.preg_quote($money($freight), '/').'\)/s', $pdf);

        if ($checkoutTotals === null) {
            // The staff page reads the same freight (an estimate there when PPN is stored).
            Livewire::actingAs($this->admin())
                ->test(OrderSummary::class, ['order' => $order->fresh()])
                ->assertViewHas('shippingPrice', $freight);
        }
    }

    private function admin(): User
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }
}
