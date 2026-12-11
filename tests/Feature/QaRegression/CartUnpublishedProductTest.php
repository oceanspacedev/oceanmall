<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Models\Price;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Tests\TestCase;

final class CartUnpublishedProductTest extends TestCase
{
    use RefreshDatabase;

    public function test_web_and_api_cart_refuse_updating_quantity_of_unpublished_or_deleted_product(): void
    {
        $currency = Currency::query()->firstOrCreate(
            ['code' => shopper_currency()],
            ['name' => shopper_currency(), 'symbol' => 'Rp', 'format' => '1,234.56'],
        );
        $inventory = Inventory::factory()->create(['is_default' => true]);

        $product = Product::factory()->standard()->create([
            'is_visible' => true,
            'published_at' => now()->subDay(),
        ]);
        $product->mutateStock($inventory->id, 10);
        Price::query()->create([
            'priceable_type' => $product->getMorphClass(),
            'priceable_id' => $product->id,
            'currency_id' => $currency->id,
            'amount' => 100000,
        ]);

        $customer = User::factory()->create(['email_verified_at' => now()]);
        Sanctum::actingAs($customer);

        $addRes = $this->postJson('/api/v1/cart/items', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertOk();

        $lineId = (int) $addRes->json('data.lines.0.id');
        $this->assertGreaterThan(0, $lineId);

        // Admin unpublishes the product while it is already in customer's cart.
        $product->forceFill(['is_visible' => false])->save();

        // API cart update must refuse increasing quantity on an unpublished product.
        $this->patchJson("/api/v1/cart/items/{$lineId}", ['quantity' => 2])
            ->assertStatus(422);

        // Future published_at must also be refused.
        $product->forceFill(['is_visible' => true, 'published_at' => now()->addDay()])->save();
        $this->patchJson("/api/v1/cart/items/{$lineId}", ['quantity' => 2])
            ->assertStatus(422);

        // Web cart update must also refuse when unpublished or deleted.
        $webCustomer = User::factory()->create(['email_verified_at' => now()]);
        $product->forceFill(['is_visible' => true, 'published_at' => now()->subDay()])->save();

        $this->actingAs($webCustomer)
            ->post(route('shop.cart.add'), [
                'product_id' => $product->id,
                'quantity' => 1,
            ])->assertRedirect();

        $webCart = Cart::query()->where('customer_id', $webCustomer->id)->latest('id')->firstOrFail();
        $webLine = $webCart->lines()->firstOrFail();

        $product->forceFill(['is_visible' => false])->save();

        $this->actingAs($webCustomer)
            ->patch(route('shop.cart.update', $webLine->id), ['quantity' => 2])
            ->assertSessionHasErrors('cart');

        $this->assertSame(1, (int) $webLine->fresh()->quantity);

        // Soft-deleted product must return 422 / validation error (not 500 TypeError) and still allow line removal.
        $product->delete();
        Sanctum::actingAs($customer);
        $this->patchJson("/api/v1/cart/items/{$lineId}", ['quantity' => 2])
            ->assertStatus(422);
        $this->deleteJson("/api/v1/cart/items/{$lineId}")
            ->assertOk();

        $this->actingAs($webCustomer)
            ->patch(route('shop.cart.update', $webLine->id), ['quantity' => 2])
            ->assertSessionHasErrors('cart');
        $this->actingAs($webCustomer)
            ->delete(route('shop.cart.destroy', $webLine->id))
            ->assertRedirect();
    }

    public function test_api_cart_refuses_updating_variant_when_parent_product_is_unpublished(): void
    {
        $currency = Currency::query()->firstOrCreate(
            ['code' => shopper_currency()],
            ['name' => shopper_currency(), 'symbol' => 'Rp', 'format' => '1,234.56'],
        );
        $inventory = Inventory::factory()->create(['is_default' => true]);

        $product = Product::factory()->variant()->create([
            'is_visible' => true,
            'published_at' => now()->subDay(),
        ]);
        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'name' => 'Hitam',
        ]);
        $variant->mutateStock($inventory->id, 5);
        Price::query()->create([
            'priceable_type' => $variant->getMorphClass(),
            'priceable_id' => $variant->id,
            'currency_id' => $currency->id,
            'amount' => 150000,
        ]);

        $customer = User::factory()->create(['email_verified_at' => now()]);
        Sanctum::actingAs($customer);

        $lineId = (int) $this->postJson('/api/v1/cart/items', [
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 1,
        ])->assertOk()->json('data.lines.0.id');

        $product->forceFill(['is_visible' => false])->save();

        $this->patchJson("/api/v1/cart/items/{$lineId}", ['quantity' => 2])
            ->assertStatus(422);
    }
}
