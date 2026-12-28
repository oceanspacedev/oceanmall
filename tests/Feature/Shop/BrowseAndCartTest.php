<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\CustomerCatalogPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Tests\TestCase;

final class BrowseAndCartTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_and_shop_index_are_ok(): void
    {
        $this->get(route('home'))->assertOk();
        $this->get(route('shop.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('shop/index'));
    }

    public function test_published_product_and_category_and_search_are_ok(): void
    {
        $product = Product::factory()->standard()->create([
            'name' => 'Ocean Tee',
            'slug' => 'ocean-tee',
            'published_at' => now()->subDay(),
        ]);

        $category = Category::query()->create([
            'name' => 'Apparel',
            'slug' => 'apparel',
            'is_enabled' => true,
        ]);

        $this->get(route('shop.product', $product))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('shop/product')
                ->where('product.slug', 'ocean-tee'));

        $this->get(route('shop.category', $category))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('shop/category'));

        $this->get(route('shop.search', ['q' => 'Ocean']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('shop/search'));
    }

    public function test_a_pasted_title_longer_than_the_search_field_is_searched_by_its_start(): void
    {
        $name = str_repeat('Kopi Susu Gula Aren ', 5).'Asli';
        Product::factory()->standard()->create(['name' => $name, 'published_at' => now()->subDay()]);
        $pasted = $name.' Kemasan Botol 1 Liter Tahan Lama Siap Minum Kirim Hari Ini';

        $this->get(route('shop.search', ['q' => $pasted]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('shop/search')->has('products.data', 1));

        $this->getJson('/api/v1/catalog/search?'.http_build_query(['q' => $pasted]))
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_add_update_and_remove_cart_line(): void
    {
        $currencyCode = shopper_currency();
        $currency = Currency::query()->where('code', $currencyCode)->first()
            ?? Currency::factory()->create(['code' => $currencyCode, 'name' => $currencyCode, 'symbol' => $currencyCode, 'format' => '1,234.56']);
        $inventory = Inventory::factory()->create(['is_default' => true]);
        $product = Product::factory()->standard()->create([
            'name' => 'Cart Item',
            'published_at' => now()->subDay(),
        ]);
        Price::query()->create([
            'priceable_type' => $product->getMorphClass(),
            'priceable_id' => $product->id,
            'amount' => 50_000,
            'currency_id' => $currency->id,
        ]);
        $product->mutateStock($inventory->id, 5);

        $this->from(route('shop.product', $product))
            ->post(route('shop.cart.add'), [
                'product_id' => $product->id,
                'quantity' => 1,
            ])
            ->assertRedirect();

        $cart = resolve(CartSessionManager::class)->current();
        $this->assertNotNull($cart);
        $line = $cart->lines()->first();
        $this->assertNotNull($line);
        $this->assertSame(1, (int) $line->quantity);

        $this->from(route('shop.cart'))
            ->patch(route('shop.cart.update', $line->id), ['quantity' => 2])
            ->assertRedirect();

        $this->assertSame(2, (int) $line->fresh()->quantity);

        $this->from(route('shop.cart'))
            ->delete(route('shop.cart.destroy', $line->id))
            ->assertRedirect();

        $this->assertSame(0, $cart->fresh()->lines()->count());
    }

    public function test_cart_update_rejects_insufficient_stock(): void
    {
        $inventory = Inventory::factory()->create(['is_default' => true]);
        $product = Product::factory()->standard()->create([
            'published_at' => now()->subDay(),
        ]);
        $product->mutateStock($inventory->id, 1);

        $cart = resolve(CartSessionManager::class)->create(['currency_code' => 'IDR']);
        $line = CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'quantity' => 1,
            'unit_price_amount' => 50_000,
        ]);

        $this->from(route('shop.cart'))
            ->patch(route('shop.cart.update', $line->id), ['quantity' => 5])
            ->assertRedirect(route('shop.cart'))
            ->assertSessionHasErrors('cart');

        $this->assertSame(1, (int) $line->fresh()->quantity);
    }

    public function test_guest_checkout_redirects_to_login_then_returns_after_auth(): void
    {
        $this->get(route('shop.checkout.index'))
            ->assertRedirect();

        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('shop.checkout.index'))
            ->assertRedirect(route('shop.cart')); // empty cart redirects to cart
    }

    public function test_variant_without_own_media_falls_back_to_parent_product_thumbnail_on_cart_checkout_and_api(): void
    {
        $disk = (string) config('shopper.media.storage.disk_name', 'public');
        Storage::fake($disk);

        $thumbnailCollection = (string) config('shopper.media.storage.thumbnail_collection', 'thumbnail');
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

        $product = Product::factory()->create([
            'name' => 'RAPAtech Hybrid MagSafe Case',
            'slug' => 'rapatech-hybrid-case',
            'type' => ProductType::Variant,
            'is_visible' => true,
            'published_at' => now()->subDay(),
        ]);
        $product->addMedia(UploadedFile::fake()->createWithContent('parent-thumb.png', (string) $pngBytes))
            ->toMediaCollection($thumbnailCollection, $disk);

        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'name' => 'Clear - ip 15',
            'sku' => 'RAPA-CLR-15',
        ]);

        // Variant without own media must expose null thumbnail (not cPanel placeholder.jpg).
        $variant->load(['media', 'product.media']);
        $this->assertNull($variant->thumbnail);
        $this->assertNotNull($product->fresh()->thumbnail);
        $this->assertStringNotContainsString('placeholder.jpg', (string) $product->fresh()->thumbnail);

        // Mobile/API presenter falls back to parent product's real thumbnail.
        $apiThumb = resolve(CustomerCatalogPresenter::class)->purchasableThumbnail($variant);
        $this->assertSame($product->fresh()->thumbnail, $apiThumb);

        // Web Cart & Checkout must eager-load parent product + media so UI shows real thumbnail & parent name.
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($user);

        $cart = resolve(CartSessionManager::class)->create([
            'currency_code' => 'IDR',
            'customer_id' => $user->id,
        ]);
        CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $variant->getMorphClass(),
            'purchasable_id' => $variant->id,
            'quantity' => 1,
            'unit_price_amount' => 179_000,
        ]);

        $this->get(route('shop.cart'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('shop/cart')
                ->where('cart.lines.0.purchasable.thumbnail', null)
                ->where('cart.lines.0.purchasable.product.name', 'RAPAtech Hybrid MagSafe Case')
                ->where('cart.lines.0.purchasable.product.thumbnail', $product->fresh()->thumbnail)
            );

        $this->get(route('shop.checkout.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('shop/checkout')
                ->where('cart.lines.0.purchasable.thumbnail', null)
                ->where('cart.lines.0.purchasable.product.name', 'RAPAtech Hybrid MagSafe Case')
                ->where('cart.lines.0.purchasable.product.thumbnail', $product->fresh()->thumbnail)
            );
    }
}
