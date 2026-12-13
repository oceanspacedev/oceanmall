<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use App\Models\User;
use App\Support\CartGone;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * A cart write that waited for the cart while another device or tab ordered
 * it (CartOwner::write() holds the cart, then finds it completed) changes
 * nothing and gets one answer, whichever route asked: CartGone::ordered(),
 * 409 with its message for the app, the cart page with that message as the
 * `cart` error for the web.
 *
 * SQLite has one session: the order is played right when the write holds
 * the cart (orderedOnceHeld()). CartChangesDuringOrderPostgresTest replays
 * the app's coupon removal against a real order on PostgreSQL.
 *
 * Before (round-25 review, finding 2) CartOwner::write() threw Shopper's
 * CartCompletedException: the coupon routes (app and web) and the country
 * switch did not catch it and answered 500.
 */
final class CartOrderedUnderLockTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    private Cart $cart;

    private Product $shirt;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $currency = $this->sellInRupiah();
        $country = Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        $this->shirt = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        Price::query()->create(['priceable_type' => $this->shirt->getMorphClass(), 'priceable_id' => $this->shirt->id, 'amount' => 50000, 'currency_id' => $currency->id]);
        $this->shirt->mutateStock($inventory->id, 10);

        $this->buyer = User::factory()->create();
        $this->cart = Cart::query()->create(['currency_code' => 'IDR', 'zone_id' => $zone->id, 'customer_id' => $this->buyer->id, 'coupon_code' => 'HEMAT10']);
        $this->cart->lines()->create(['purchasable_type' => $this->shirt->getMorphClass(), 'purchasable_id' => $this->shirt->id, 'quantity' => 1, 'unit_price_amount' => 50000]);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public static function appWrites(): array
    {
        return [
            'add' => ['POST', '/api/v1/cart/items', ['product_id' => '{product}', 'quantity' => 1]],
            'line quantity' => ['PATCH', '/api/v1/cart/items/{line}', ['quantity' => 2]],
            'line removal' => ['DELETE', '/api/v1/cart/items/{line}', []],
            'empty cart' => ['DELETE', '/api/v1/cart', ['cart_id' => '{cart}']],
            'empty cart, legacy build' => ['DELETE', '/api/v1/cart', []],
            'coupon on' => ['POST', '/api/v1/cart/coupon', ['code' => 'HEMAT10', 'cart_id' => '{cart}']],
            'coupon off' => ['DELETE', '/api/v1/cart/coupon', ['cart_id' => '{cart}']],
            'coupon off, legacy build' => ['DELETE', '/api/v1/cart/coupon', []],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('appWrites')]
    public function test_an_app_write_on_a_cart_ordered_while_it_waited_answers_409_cart_ordered(string $method, string $uri, array $payload): void
    {
        Sanctum::actingAs($this->buyer);
        $this->orderedOnceHeld();

        $this->json($method, $this->fill($uri), $this->fillAll($payload))
            ->assertStatus(409)
            ->assertExactJson(['message' => CartGone::ordered()->getMessage()]);

        $this->assertNothingChanged();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public static function webWrites(): array
    {
        return [
            'add' => ['POST', 'shop.cart.add', ['product_id' => '{product}', 'quantity' => 1]],
            'line quantity' => ['PATCH', 'shop.cart.update', ['quantity' => 2]],
            'line removal' => ['DELETE', 'shop.cart.destroy', []],
            'empty cart' => ['DELETE', 'shop.cart.clear', ['cart_id' => '{cart}']],
            'coupon on' => ['POST', 'shop.cart.coupon.store', ['code' => 'HEMAT10', 'cart_id' => '{cart}']],
            'coupon off' => ['DELETE', 'shop.cart.coupon.destroy', ['cart_id' => '{cart}']],
            'country switch' => ['PATCH', 'shop.zone.update', ['country_code' => 'ID', 'cart_id' => '{cart}']],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('webWrites')]
    public function test_a_web_write_on_a_cart_ordered_while_it_waited_goes_to_the_cart_page_with_cart_ordered(string $method, string $route, array $payload): void
    {
        $this->actingAs($this->buyer);
        $this->orderedOnceHeld();
        $line = (int) $this->cart->lines()->value('id');
        $uri = in_array($route, ['shop.cart.update', 'shop.cart.destroy'], true) ? route($route, $line) : route($route);

        $this->withSession(['zone_country_code' => 'ID'])
            ->call($method, $uri, $this->fillAll($payload))
            ->assertRedirect(route('shop.cart'))
            ->assertSessionHasErrors(['cart' => CartGone::ordered()->getMessage()]);

        $this->assertNothingChanged();
    }

    /**
     * Plays the order of $this->cart right when a write holds it
     * (CartLock::hold()), before the write reads it again.
     */
    private function orderedOnceHeld(): void
    {
        $cartId = $this->cart->id;
        $ordered = false;

        DB::listen(static function (QueryExecuted $query) use ($cartId, &$ordered): void {
            if ($ordered || ! str_starts_with($query->sql, 'select "id" from "sh_carts" where "sh_carts"."id" = ?') || (int) ($query->bindings[0] ?? 0) !== $cartId) {
                return;
            }

            $ordered = true;
            Cart::query()->whereKey($cartId)->update(['completed_at' => now()]);
        });
    }

    private function assertNothingChanged(): void
    {
        // SQLite has one session: the stand-in order rolled back with the refused write.
        $cart = $this->cart->fresh();
        $this->assertSame('HEMAT10', $cart->coupon_code, 'The coupon stays.');
        $this->assertSame([$this->shirt->id => 1], $cart->lines()->pluck('quantity', 'purchasable_id')->map(static fn (mixed $quantity): int => (int) $quantity)->all(), 'The lines stay.');
        $this->assertSame(1, Cart::query()->count(), 'No cart is created.');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function fillAll(array $payload): array
    {
        return array_map(fn (mixed $value): mixed => is_string($value) ? $this->fill($value) : $value, $payload);
    }

    private function fill(string $value): string|int
    {
        $filled = strtr($value, [
            '{product}' => (string) $this->shirt->id,
            '{line}' => (string) $this->cart->lines()->value('id'),
            '{cart}' => (string) $this->cart->id,
        ]);

        return $filled !== $value && ctype_digit($filled) ? (int) $filled : $filled;
    }
}
