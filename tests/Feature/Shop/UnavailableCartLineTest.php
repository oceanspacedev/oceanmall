<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * A-SF-02: a product deleted or unpublished in /cpanel left its line in every
 * cart that held it. The line reached the cart and checkout pages with a null
 * purchasable, the Vue pages threw while rendering it, and the buyer could not
 * remove it.
 */
final class UnavailableCartLineTest extends TestCase
{
    use RefreshDatabase;

    private const NOTICE = 'Produk yang sudah tidak tersedia dihapus dari keranjangmu.';

    private Inventory $inventory;

    private Currency $currency;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $manifest = public_path('build/manifest.json');
        $this->withHeader('X-Inertia-Version', file_exists($manifest) ? hash_file('xxh128', $manifest) : '');

        $this->currency = Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::factory()->create(['cca2' => 'ID']);
        Zone::factory()->create(['is_enabled' => true, 'currency_id' => $this->currency->id])->countries()->attach($country->id);
        $this->inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);

        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $this->currency->id]);
        Cache::flush();
    }

    public function test_web_cart_and_checkout_drop_a_deleted_product_and_say_so(): void
    {
        $kept = $this->stockedProduct('Kabel Data');
        $deleted = $this->stockedProduct('Casing HP');
        $this->actingAs(User::factory()->create())->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $kept->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->post(route('shop.cart.add'), ['product_id' => $deleted->id, 'quantity' => 2])->assertSessionHasNoErrors();

        $deleted->delete();

        $this->get(route('shop.cart'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('cart.lines', 1)
                ->where('cart.lines.0.purchasable.id', $kept->id)
                ->where('cartContext.subtotal', 100000)
                ->where('shop.cart_count', 1)
                ->hasFlash('toast', ['type' => 'info', 'message' => self::NOTICE]));

        $kept->update(['is_visible' => false]);

        $this->get(route('shop.checkout.index'))->assertRedirect(route('shop.cart'));
        $this->get(route('shop.cart'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('cart.lines', 0)->where('shop.cart_count', 0));
    }

    public function test_app_cart_drops_an_unpublished_product(): void
    {
        $kept = $this->stockedProduct('Kabel Data');
        $hidden = $this->stockedProduct('Casing HP');
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/v1/cart/items', ['product_id' => $kept->id, 'quantity' => 1])->assertOk();
        $this->postJson('/api/v1/cart/items', ['product_id' => $hidden->id, 'quantity' => 1])->assertOk();

        $hidden->update(['is_visible' => false]);

        $this->getJson('/api/v1/cart')
            ->assertOk()
            ->assertJsonCount(1, 'data.lines')
            ->assertJsonPath('data.lines.0.purchasable_id', $kept->id)
            ->assertJsonPath('data.totals.subtotal', 100000);
    }

    private function stockedProduct(string $name): Product
    {
        $product = Product::factory()->standard()->create([
            'published_at' => now()->subDay(),
            'name' => $name,
            'weight_value' => 0.5,
            'weight_unit' => 'kg',
        ]);
        $product->mutateStock($this->inventory->id, 10);

        Price::query()->create([
            'priceable_type' => $product->getMorphClass(),
            'priceable_id' => $product->id,
            'amount' => 100000,
            'currency_id' => $this->currency->id,
        ]);

        return $product;
    }
}
