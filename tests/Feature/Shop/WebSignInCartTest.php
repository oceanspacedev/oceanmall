<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Tests\TestCase;

/**
 * D-L1-001 (production readiness, lane L1). Signing in on the web took the
 * customer's open cart only when the guest session already had one: a
 * customer who left items in the cart and signed in again (new device, new
 * browser session) found it empty, and every later add started another cart.
 */
final class WebSignInCartTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $manifest = public_path('build/manifest.json');
        $this->withHeader('X-Inertia-Version', file_exists($manifest) ? hash_file('xxh128', $manifest) : '');
    }

    public function test_signing_in_brings_back_the_cart_the_customer_left(): void
    {
        $customer = User::factory()->create(['email_verified_at' => now()]);
        $cart = $this->cartWith($this->stockedProduct(), $customer->id);

        $this->post('/login', ['email' => $customer->email, 'password' => 'password'])->assertRedirect();

        $this->assertSame($cart->id, session(config('shopper.cart.session.key', 'shopper_cart')));
        $this->get(route('shop.cart'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('cart.id', $cart->id)->has('cart.lines', 1));
    }

    public function test_a_guest_cart_is_merged_into_the_cart_the_customer_left(): void
    {
        $customer = User::factory()->create(['email_verified_at' => now()]);
        $left = $this->cartWith($this->stockedProduct(), $customer->id);
        $guest = $this->cartWith($this->stockedProduct(), null);
        $this->withSession([config('shopper.cart.session.key', 'shopper_cart') => $guest->id]);

        $this->post('/login', ['email' => $customer->email, 'password' => 'password'])->assertRedirect();

        $this->assertSame($left->id, session(config('shopper.cart.session.key', 'shopper_cart')));
        $this->assertSame(2, CartLine::query()->where('cart_id', $left->id)->count());
    }

    private function stockedProduct(): Product
    {
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $product->mutateStock(Inventory::query()->firstOrCreate(['is_default' => true], Inventory::factory()->make()->toArray())->id, 10);
        Price::query()->create([
            'priceable_type' => $product->getMorphClass(),
            'priceable_id' => $product->id,
            'amount' => 104000,
            'currency_id' => Currency::query()->where('code', 'IDR')->value('id')
                ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234'])->id,
        ]);

        return $product;
    }

    private function cartWith(Product $product, ?int $customerId): Cart
    {
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $customerId]);
        CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'quantity' => 1,
            'unit_price_amount' => 104000,
        ]);

        return $cart;
    }
}
