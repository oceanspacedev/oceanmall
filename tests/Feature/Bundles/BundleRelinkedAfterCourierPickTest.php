<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Product\SaveBundle;
use App\Models\CartCheckout;
use App\Models\ProductVariant;
use App\Models\User;
use App\Stock\BundleContents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;
use Tests\TestCase;

/**
 * The buyer picked the courier for a bundle of a case and a clear glass;
 * staff swap the glass for a privacy glass before the buyer pays. The order
 * the buyer confirmed is not the one the store would ship: nothing is
 * ordered, and the checkout asks for the courier again. Picked again, the
 * order holds what the bundle holds then.
 */
final class BundleRelinkedAfterCourierPickTest extends TestCase
{
    use BundleStore;
    use RefreshDatabase;

    private const string CHANGED = 'Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman.';

    private ProductVariant $privacy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->privacy = $this->variant('Glass Privacy', 'SET-28', 30000, 10000);

        foreach ([$this->case, $this->glass, $this->privacy] as $sku) {
            $this->stockIn($sku, $this->cirebon, 10);
        }

        $this->linkBundle();
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function addingOrders(): array
    {
        return ['bundle first' => [true], 'glass first' => [false]];
    }

    #[DataProvider('addingOrders')]
    public function test_a_bundle_relinked_after_the_courier_pick_is_not_ordered_with_contents_the_buyer_never_confirmed(bool $bundleFirst): void
    {
        $this->buyer();
        $this->checkoutOf($bundleFirst ? [[$this->bundle, 1], [$this->glass, 1]] : [[$this->glass, 1], [$this->bundle, 1]]);
        $shown = $this->getJson('/api/v1/checkout')->assertOk()->json('data.checkout_revision');
        $rows = InventoryHistory::query()->count();

        $this->relink();

        $this->placeOrderFor($shown)->assertStatus(422)->assertJsonPath('message', self::CHANGED);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame($rows, InventoryHistory::query()->count(), 'Nothing was reserved.');

        // The checkout read again asks for the courier again, for the bundle as it is now.
        $checkout = $this->getJson('/api/v1/checkout')->assertOk();
        $this->assertNull($checkout->json('data.shipping_option'));
        $this->assertNotSame($shown, $checkout->json('data.checkout_revision'));

        $this->postJson('/api/v1/checkout/shipping-option', [
            'service_code' => (string) $this->courier->id,
            'checkout_revision' => $checkout->json('data.checkout_revision'),
        ])->assertOk();
        $this->placeOrderFor($this->getJson('/api/v1/checkout')->json('data.checkout_revision'))->assertCreated();

        $order = Order::query()->sole();
        $contents = BundleContents::ofOrders([$order->id])[$order->id]['variant:'.$this->bundle->id];
        $this->assertSame([['SET-19', 1], ['SET-28', 1]], array_map(static fn ($item): array => [$item->sku, $item->quantity], $contents));
        $this->assertSame([9, 0], $this->own($this->case));
        $this->assertSame([9, 0], $this->own($this->privacy), 'The bundle took a privacy glass.');
        $this->assertSame([9, 0], $this->own($this->glass), 'Only the glass sold on its own.');
    }

    public function test_the_web_checkout_refuses_it_too_and_asks_for_the_courier_again(): void
    {
        $this->withoutVite();
        $buyer = User::factory()->create();
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $buyer->id]);
        CartLine::query()->create([
            'cart_id' => $cart->id, 'purchasable_type' => $this->bundle->getMorphClass(), 'purchasable_id' => $this->bundle->id,
            'quantity' => 1, 'unit_price_amount' => 70000,
        ]);
        $this->actingAs($buyer, 'web')->withSession([
            config('shopper.cart.session.key', 'shopper_cart') => $cart->id,
            'zone_country_code' => 'ID',
        ]);
        $this->post(route('shop.checkout.shipping-address'), [
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'phone_number' => '081234567890', 'cart_id' => $this->shownCartId(),
        ])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $this->checkoutRevision(), 'service_code' => (string) $this->courier->id])
            ->assertSessionHasNoErrors();
        $shown = $this->checkoutRevision();
        $total = $this->checkoutTotal();

        $this->relink();

        $this->post(route('shop.checkout.place-order'), ['checkout_revision' => $shown, 'payment_method_id' => $this->transfer->id, 'expected_total' => $total])
            ->assertSessionHasErrors(['order' => self::CHANGED]);
        $this->assertSame(0, Order::query()->count());

        $this->get(route('shop.checkout.index'))->assertOk();
        $this->assertNull(CartCheckout::query()->sole()->shipping_option, 'The page asks for the courier again.');
    }

    public function test_a_cart_without_a_bundle_is_ordered_while_staff_relink_a_bundle(): void
    {
        $this->buyer();
        $this->checkoutOf([[$this->glass, 1]]);
        $shown = $this->getJson('/api/v1/checkout')->assertOk()->json('data.checkout_revision');

        $this->relink();

        $this->placeOrderFor($shown)->assertCreated();
        $this->assertSame([9, 0], $this->own($this->glass));
    }

    /** Staff swap the clear glass for a privacy glass: same price, other goods. */
    private function relink(): void
    {
        resolve(SaveBundle::class)->handle($this->bundle, [
            ['type' => 'variant', 'id' => $this->case->id, 'quantity' => 1],
            ['type' => 'variant', 'id' => $this->privacy->id, 'quantity' => 1],
        ]);
    }

    private function placeOrderFor(mixed $revision): TestResponse
    {
        return $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->transfer->id, 'checkout_revision' => $revision]);
    }
}
