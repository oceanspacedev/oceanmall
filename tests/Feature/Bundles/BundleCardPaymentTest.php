<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Product\SaveBundle;
use App\DTO\CheckoutPurchase;
use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use App\Payment\ConfirmFirstAttempts;
use App\Stock\BundleContents;
use App\Stock\BundleItem;
use App\Stock\StockRecipes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Events\Orders\OrderPaid;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Shopper\Payment\Facades\Payment;
use Tests\Support\CardPayDriver;
use Tests\TestCase;

/**
 * A card payment prepared for a bundle pays for what the bundle held then
 * (CheckoutPurchase freezes it), never for what staff linked it to since, nor
 * for a courier picked before staff relinked it (the plan's bundles).
 */
final class BundleCardPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const array ADDRESS = [
        'first_name' => 'Budi',
        'last_name' => 'Santoso',
        'street_address' => 'Jl. Merdeka 1',
        'postal_code' => '45153',
        'city' => 'Cirebon',
        'phone_number' => '081234567890',
    ];

    private CardPayDriver $driver;

    private PaymentMethod $card;

    private CarrierOption $option;

    private Inventory $inventory;

    private Product $glass;

    private Product $privacy;

    private Product $set;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
        Event::fake([OrderPaid::class]);

        $this->driver = new CardPayDriver;
        $driver = $this->driver;
        Payment::extend('cardpay', static fn (): CardPayDriver => $driver);
        config()->set('shopper.payment.drivers.cardpay.enabled', true);

        $manifest = public_path('build/manifest.json');
        $this->withHeader('X-Inertia-Version', file_exists($manifest) ? hash_file('xxh128', $manifest) : '');

        $currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);

        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $this->option = CarrierOption::query()->create([
            'carrier_id' => $carrier->id,
            'zone_id' => $zone->id,
            'name' => 'Reguler',
            'price' => 15000,
            'is_enabled' => true,
        ]);

        $this->card = PaymentMethod::factory()->create(['title' => 'Kartu', 'slug' => 'kartu', 'driver' => 'cardpay', 'is_enabled' => true]);
        $zone->paymentMethods()->attach($this->card->id);

        $this->inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);

        $this->glass = $this->product('Tempered Glass', 10000);
        $this->privacy = $this->product('Glass Privacy', 9000);
        $this->set = $this->product('Set Pelindung', 50000);
        resolve(SaveBundle::class)->handle($this->set, [['type' => 'product', 'id' => $this->glass->id, 'quantity' => 2]]);
    }

    public function test_a_card_payment_prepared_for_a_bundle_pays_for_what_it_held_then(): void
    {
        $this->checkoutUntilPayment();
        $this->post(route('shop.checkout.prepare-payment'), ['cart_id' => $this->shownCartId(), 'payment_method_id' => $this->card->id])->assertSessionHasNoErrors();

        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))->assertSessionHasNoErrors();

        $order = Order::query()->sole();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertEquals(
            [new BundleItem('product', $this->glass->id, 'Tempered Glass', $this->glass->sku, 2)],
            BundleContents::stored($order->items()->sole()->getAttribute(BundleContents::COLUMN)),
        );
        $this->assertSame(8, $this->glass->fresh()->stock);
    }

    public function test_a_bundle_relinked_after_its_card_payment_was_prepared_gets_the_payment_back(): void
    {
        $this->driver->refunds = true;
        $this->checkoutUntilPayment();
        $this->post(route('shop.checkout.prepare-payment'), ['cart_id' => $this->shownCartId(), 'payment_method_id' => $this->card->id])->assertSessionHasNoErrors();
        $this->assertSame([65000], $this->driver->preparedAmounts);

        // Same price, other contents.
        resolve(SaveBundle::class)->handle($this->set, [['type' => 'product', 'id' => $this->privacy->id, 'quantity' => 3]]);

        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))
            ->assertRedirect(route('shop.checkout.index', ['step' => 3]))
            ->assertSessionHasErrors(['payment' => 'Isi checkout berubah setelah pembayaran kartu ini disiapkan. Pembayaran Rp65.000 tidak dipakai untuk pesanan: sudah kami batalkan dan dananya kembali ke kartumu sesuai waktu proses bank. Periksa checkout lalu bayar lagi.']);
        $this->assertSame(['card_1' => 65000], $this->driver->refunded);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(10, $this->glass->fresh()->stock);
        $this->assertSame(10, $this->privacy->fresh()->stock);
    }

    public function test_a_card_payment_prepared_after_a_relink_for_a_courier_picked_before_gets_the_payment_back(): void
    {
        $this->driver->refunds = true;
        $this->checkoutUntilPayment();
        $picked = StockRecipes::fingerprint(StockRecipes::forModels([$this->set]));

        // Same price, other contents, while the page the buyer pays from is open.
        resolve(SaveBundle::class)->handle($this->set, [['type' => 'product', 'id' => $this->privacy->id, 'quantity' => 3]]);
        $this->post(route('shop.checkout.prepare-payment'), ['cart_id' => $this->shownCartId(), 'payment_method_id' => $this->card->id])->assertSessionHasNoErrors();
        $this->assertSame([65000], $this->driver->preparedAmounts);
        $this->assertSame($picked, data_get(ConfirmFirstAttempts::find('cardpay', 'card_1')?->purchase?->checkout, 'allocation_plan.bundles'), 'The payment froze the plan made for the bundle as it was at the courier pick.');

        // The return sends no checkout version: the plan's bundles still refuse it.
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))
            ->assertRedirect(route('shop.cart'))
            ->assertSessionHasErrors(['order' => 'Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman. Pembayaran Rp65.000 tidak dipakai untuk pesanan: sudah kami batalkan dan dananya kembali ke kartumu sesuai waktu proses bank. Periksa checkout lalu bayar lagi.']);
        $this->assertSame(['card_1' => 65000], $this->driver->refunded);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(10, $this->glass->fresh()->stock);
        $this->assertSame(10, $this->privacy->fresh()->stock);
    }

    /**
     * The courier was picked for a charger sold on its own; staff then make
     * it a bundle of three privacy glasses, at the same price, before the
     * card payment is prepared. The plan recorded that no line was a bundle:
     * the return orders nothing and pays the card back.
     */
    public function test_a_card_payment_for_a_sku_made_a_bundle_after_the_courier_pick_gets_the_payment_back(): void
    {
        $this->driver->refunds = true;
        $charger = $this->product('Charger 20W', 50000);
        $this->checkoutUntilPayment($charger);

        resolve(SaveBundle::class)->handle($charger, [['type' => 'product', 'id' => $this->privacy->id, 'quantity' => 3]]);
        $this->post(route('shop.checkout.prepare-payment'), ['cart_id' => $this->shownCartId(), 'payment_method_id' => $this->card->id])->assertSessionHasNoErrors();
        $this->assertSame([65000], $this->driver->preparedAmounts);

        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))
            ->assertRedirect(route('shop.cart'))
            ->assertSessionHasErrors(['order' => 'Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman. Pembayaran Rp65.000 tidak dipakai untuk pesanan: sudah kami batalkan dan dananya kembali ke kartumu sesuai waktu proses bank. Periksa checkout lalu bayar lagi.']);
        $this->assertSame(['card_1' => 65000], $this->driver->refunded);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(10, $this->privacy->fresh()->stock);
    }

    /**
     * A plan stored by a release before plans recorded their bundles, for a
     * bundle nobody relinked since: the card pays for the order.
     */
    public function test_a_card_payment_for_a_plan_stored_before_plans_recorded_bundles_is_ordered(): void
    {
        $this->checkoutUntilPayment();
        $stored = CartCheckout::query()->sole();
        $plan = $stored->allocation_plan;
        $this->assertIsString($plan['bundles'] ?? null);
        unset($plan['bundles']);
        $stored->forceFill(['allocation_plan' => $plan])->save();

        $this->post(route('shop.checkout.prepare-payment'), ['cart_id' => $this->shownCartId(), 'payment_method_id' => $this->card->id])->assertSessionHasNoErrors();
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))->assertSessionHasNoErrors();

        $this->assertSame(PaymentStatus::Paid, Order::query()->sole()->payment_status);
        $this->assertSame(8, $this->glass->fresh()->stock);
    }

    public function test_only_a_bundle_line_carries_its_contents_and_the_order_item_is_matched_by_them(): void
    {
        $plain = $this->product('Charger 20W', 20000);
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => User::factory()->create()->id]);
        $this->line($cart, $this->set, 50000);
        $this->line($cart, $plain, 20000);

        $purchase = CheckoutPurchase::of($cart, [], 70000);

        $lines = ["product:{$this->set->id}:1:50000|product:{$this->glass->id}*2", "product:{$plain->id}:1:20000"];
        sort($lines);
        $this->assertSame($lines, $purchase->lines, 'A line that is no bundle reads as it always did.');

        $order = Order::factory()->create(['customer_id' => $cart->customer_id, 'currency_code' => 'IDR']);
        $set = $this->item($order, $this->set, 50000);
        $this->item($order, $plain, 20000);
        $this->assertTrue($purchase->linesMatch($order));

        $set->forceFill([BundleContents::COLUMN => json_encode([['type' => 'product', 'id' => $this->glass->id, 'name' => 'Tempered Glass', 'sku' => null, 'quantity' => 3]])])->save();
        $this->assertFalse($purchase->linesMatch($order->refresh()), 'The order item holds three glasses a bundle, the payment two.');
    }

    private function product(string $name, int $amount): Product
    {
        $product = Product::factory()->standard()->create(['name' => $name, 'published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $product->mutateStock($this->inventory->id, 10);
        Price::query()->create([
            'priceable_type' => $product->getMorphClass(),
            'priceable_id' => $product->id,
            'amount' => $amount,
            'currency_id' => Currency::query()->where('code', 'IDR')->value('id'),
        ]);

        return $product;
    }

    private function line(Cart $cart, Product $product, int $price): void
    {
        CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'quantity' => 1,
            'unit_price_amount' => $price,
        ]);
    }

    private function item(Order $order, Product $product, int $price): OrderItem
    {
        return OrderItem::query()->create([
            'order_id' => $order->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'product_type' => $product->getMorphClass(),
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price_amount' => $price,
        ]);
    }

    /** The buyer picks the courier for one of the product (the bundle by default) and reaches the payment step. */
    private function checkoutUntilPayment(?Product $product = null): void
    {
        $user = User::factory()->create();
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $user->id]);
        $this->line($cart, $product ?? $this->set, 50000);

        $this->actingAs($user)->withSession([
            config('shopper.cart.session.key', 'shopper_cart') => $cart->id,
            'zone_country_code' => 'ID',
        ]);

        $this->post(route('shop.checkout.shipping-address'), [...self::ADDRESS, 'cart_id' => $this->shownCartId()])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $this->checkoutRevision(), 'service_code' => (string) $this->option->id])
            ->assertSessionHasNoErrors();
    }
}
