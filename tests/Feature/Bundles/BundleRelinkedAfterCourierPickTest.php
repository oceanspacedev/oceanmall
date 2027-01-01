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
 * order holds what the bundle holds then. Swapped for a glass out of stock,
 * the cart cannot ship at all: the checkout drops the courier all the same.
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

    public function test_an_app_build_that_sends_no_checkout_version_is_refused_it_too(): void
    {
        $this->buyer();
        $this->checkoutOf([[$this->bundle, 1]]);
        $rows = InventoryHistory::query()->count();

        $this->relink();

        $this->placeOrder()->assertStatus(422)->assertJsonPath('message', self::CHANGED);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame($rows, InventoryHistory::query()->count(), 'Nothing was reserved.');
    }

    public function test_the_web_checkout_refuses_it_too_and_asks_for_the_courier_again(): void
    {
        $this->pickCourierOnWeb();
        $shown = $this->checkoutRevision();
        $total = $this->checkoutTotal();

        $this->relink();

        $this->post(route('shop.checkout.place-order'), ['checkout_revision' => $shown, 'payment_method_id' => $this->transfer->id, 'expected_total' => $total])
            ->assertSessionHasErrors(['order' => self::CHANGED]);
        $this->assertSame(0, Order::query()->count());

        $this->get(route('shop.checkout.index'))->assertOk();
        $this->assertNull(CartCheckout::query()->sole()->shipping_option, 'The page asks for the courier again.');
    }

    public function test_the_app_checkout_drops_the_courier_once_a_relink_leaves_the_cart_nothing_to_ship(): void
    {
        $this->buyer();
        $this->checkoutOf([[$this->bundle, 1]]);
        $shown = $this->getJson('/api/v1/checkout')->assertOk();
        $this->assertNotNull($shown->json('data.shipping_option'));

        $this->relink($this->variant('Glass Matte', 'SET-29', 30000, 10000));

        $checkout = $this->getJson('/api/v1/checkout')->assertOk();
        $this->assertNull($checkout->json('data.shipping_option'), 'The app asks for the courier again.');
        $this->assertNull(CartCheckout::query()->sole()->shipping_option);
        $this->assertNotSame($shown->json('data.checkout_revision'), $checkout->json('data.checkout_revision'));
        $this->postJson('/api/v1/checkout/shipping-option', [
            'service_code' => (string) $this->courier->id,
            'checkout_revision' => $checkout->json('data.checkout_revision'),
        ])->assertStatus(422);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_the_web_checkout_drops_the_courier_once_a_relink_leaves_the_cart_nothing_to_ship(): void
    {
        $this->pickCourierOnWeb();
        $shown = $this->checkoutRevision();
        $this->assertNotNull(CartCheckout::query()->sole()->shipping_option);

        $this->relink($this->variant('Glass Matte', 'SET-29', 30000, 10000));

        $this->get(route('shop.checkout.index'))->assertOk();
        $this->assertNull(CartCheckout::query()->sole()->shipping_option, 'The page asks for the courier again.');
        $this->assertNotSame($shown, $this->checkoutRevision());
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

    /**
     * @return array<string, array{0: bool}>
     */
    public static function submits(): array
    {
        return ['with the version shown' => [true], 'from an app build that sends none' => [false]];
    }

    /**
     * The buyer picked the courier for a privacy glass sold on its own;
     * staff then make that SKU a bundle of three cases. The plan recorded
     * that no line was a bundle: the order is refused, nothing is reserved,
     * and the checkout asks for the courier again.
     */
    #[DataProvider('submits')]
    public function test_a_sku_made_a_bundle_after_the_courier_pick_is_not_ordered(bool $versioned): void
    {
        $this->buyer();
        $this->checkoutOf([[$this->privacy, 1]]);
        $shown = $this->getJson('/api/v1/checkout')->assertOk()->json('data.checkout_revision');

        $this->makeBundleOfThreeCases($this->privacy);
        $rows = InventoryHistory::query()->count();

        ($versioned ? $this->placeOrderFor($shown) : $this->placeOrder())->assertStatus(422)->assertJsonPath('message', self::CHANGED);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame($rows, InventoryHistory::query()->count(), 'Nothing was reserved.');
        $this->assertSame([10, 0], $this->own($this->case));

        $this->assertNull($this->getJson('/api/v1/checkout')->assertOk()->json('data.shipping_option'), 'The app asks for the courier again.');
    }

    public function test_the_web_checkout_refuses_a_sku_made_a_bundle_after_the_courier_pick_and_asks_for_the_courier_again(): void
    {
        $this->pickCourierOnWeb($this->privacy, 30000);
        $shown = $this->checkoutRevision();
        $total = $this->checkoutTotal();

        $this->makeBundleOfThreeCases($this->privacy);

        $this->post(route('shop.checkout.place-order'), ['checkout_revision' => $shown, 'payment_method_id' => $this->transfer->id, 'expected_total' => $total])
            ->assertSessionHasErrors(['order' => self::CHANGED]);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame([10, 0], $this->own($this->case));

        $this->get(route('shop.checkout.index'))->assertOk();
        $this->assertNull(CartCheckout::query()->sole()->shipping_option, 'The page asks for the courier again.');
    }

    /**
     * @return array<string, array{0: list<string>}>
     */
    public static function unchangedCarts(): array
    {
        return ['a SKU sold on its own' => [['glass']], 'a bundle' => [['bundle']], 'a bundle and a SKU sold on its own' => [['bundle', 'privacy']]];
    }

    /** @param  list<string>  $skus */
    #[DataProvider('unchangedCarts')]
    public function test_an_unchanged_checkout_is_ordered(array $skus): void
    {
        $this->buyer();
        $this->checkoutOf(array_map(fn (string $sku): array => [$this->{$sku}, 1], $skus));

        $this->placeOrderFor($this->getJson('/api/v1/checkout')->assertOk()->json('data.checkout_revision'))->assertCreated();
        $this->assertSame(1, Order::query()->count());
    }

    /**
     * A plan stored by a release before plans recorded their bundles says
     * nothing about them. Nothing changed since: the courier stays, on the
     * app and on web, and the order is placed.
     */
    public function test_the_app_keeps_the_courier_of_a_plan_stored_before_plans_recorded_bundles_and_orders_it(): void
    {
        $this->buyer();
        $this->checkoutOf([[$this->bundle, 1]]);
        $this->forgetThePlansBundles();

        $checkout = $this->getJson('/api/v1/checkout')->assertOk();
        $this->assertNotNull($checkout->json('data.shipping_option'), 'The app keeps the courier.');
        $this->placeOrderFor($checkout->json('data.checkout_revision'))->assertCreated();
        $this->assertSame([9, 0], $this->own($this->case));
        $this->assertSame([9, 0], $this->own($this->glass));
    }

    public function test_the_web_checkout_keeps_the_courier_of_a_plan_stored_before_plans_recorded_bundles_and_orders_it(): void
    {
        $this->pickCourierOnWeb();
        $this->forgetThePlansBundles();

        $this->get(route('shop.checkout.index'))->assertOk();
        $this->assertNotNull(CartCheckout::query()->sole()->shipping_option, 'The page keeps the courier.');
        $this->post(route('shop.checkout.place-order'), ['checkout_revision' => $this->checkoutRevision(), 'payment_method_id' => $this->transfer->id, 'expected_total' => $this->checkoutTotal()])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Order::query()->count());
        $this->assertSame([9, 0], $this->own($this->glass));
    }

    /**
     * A courier stored without a plan (a release before could not make one)
     * is kept for a bundle as for a SKU sold on its own, on the app and on
     * web: the order plans the cart as it is then.
     *
     * @return array<string, array{0: string}>
     */
    public static function skusStoredWithoutAPlan(): array
    {
        return ['a bundle' => ['bundle'], 'a SKU sold on its own' => ['privacy']];
    }

    #[DataProvider('skusStoredWithoutAPlan')]
    public function test_a_courier_stored_without_a_plan_is_kept_for_a_bundle_as_for_any_sku(string $sku): void
    {
        $this->buyer();
        $this->checkoutOf([[$this->{$sku}, 1]]);
        CartCheckout::query()->sole()->forceFill(['allocation_plan' => null])->save();

        $checkout = $this->getJson('/api/v1/checkout')->assertOk();
        $this->assertNotNull($checkout->json('data.shipping_option'), 'The app keeps the courier.');
        $this->placeOrderFor($checkout->json('data.checkout_revision'))->assertCreated();
    }

    #[DataProvider('skusStoredWithoutAPlan')]
    public function test_the_web_checkout_keeps_a_courier_stored_without_a_plan_for_a_bundle_as_for_any_sku(string $sku): void
    {
        $this->pickCourierOnWeb($this->{$sku}, $sku === 'bundle' ? 70000 : 30000);
        CartCheckout::query()->sole()->forceFill(['allocation_plan' => null])->save();

        $this->get(route('shop.checkout.index'))->assertOk();
        $this->assertNotNull(CartCheckout::query()->sole()->shipping_option, 'The page keeps the courier.');
    }

    /** Staff swap the clear glass for another (a privacy glass): same price, other goods. */
    private function relink(?ProductVariant $glass = null): void
    {
        resolve(SaveBundle::class)->handle($this->bundle, [
            ['type' => 'variant', 'id' => $this->case->id, 'quantity' => 1],
            ['type' => 'variant', 'id' => ($glass ?? $this->privacy)->id, 'quantity' => 1],
        ]);
    }

    /** Staff make a SKU sold on its own a bundle of three cases. */
    private function makeBundleOfThreeCases(ProductVariant $sku): void
    {
        resolve(SaveBundle::class)->handle($sku, [['type' => 'variant', 'id' => $this->case->id, 'quantity' => 3]]);
    }

    /** The stored plan as a release before plans recorded their bundles wrote it. */
    private function forgetThePlansBundles(): void
    {
        $stored = CartCheckout::query()->sole();
        $plan = $stored->allocation_plan;
        $this->assertIsString($plan['bundles'] ?? null);
        unset($plan['bundles']);
        $stored->forceFill(['allocation_plan' => $plan])->save();
    }

    /** A signed-in web buyer with the SKU (the bundle by default) in the cart picks the courier. */
    private function pickCourierOnWeb(?ProductVariant $sku = null, int $price = 70000): void
    {
        $sku ??= $this->bundle;
        $this->withoutVite();
        $buyer = User::factory()->create();
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $buyer->id]);
        CartLine::query()->create([
            'cart_id' => $cart->id, 'purchasable_type' => $sku->getMorphClass(), 'purchasable_id' => $sku->id,
            'quantity' => 1, 'unit_price_amount' => $price,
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
    }

    private function placeOrderFor(mixed $revision): TestResponse
    {
        return $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->transfer->id, 'checkout_revision' => $revision]);
    }
}
