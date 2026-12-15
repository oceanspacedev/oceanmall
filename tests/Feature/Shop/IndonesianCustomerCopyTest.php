<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Actions\CreateOrder;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class IndonesianCustomerCopyTest extends TestCase
{
    use RefreshDatabase;

    public function test_unverified_user_on_a_verified_route_is_told_to_verify_in_indonesian(): void
    {
        // Stands in for the staff routes that keep `verified` (routes/web.php, /cpanel).
        Route::middleware(['api', 'auth:sanctum', 'verified'])->get('/api/__verified-only', static fn (): string => 'ok');

        Sanctum::actingAs(User::factory()->unverified()->create());

        $this->getJson('/api/__verified-only')
            ->assertForbidden()
            ->assertJsonPath('message', 'Verifikasi alamat emailmu terlebih dahulu sebelum melanjutkan.');
    }

    public function test_place_order_with_an_unpublished_product_is_refused_in_indonesian(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $product = Product::factory()->standard()->create(['is_visible' => false]);
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $user->id]);
        CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'quantity' => 1,
            'unit_price_amount' => 10_000,
        ]);

        try {
            resolve(CreateOrder::class)->handle([
                'shipping_address' => ['city' => 'Cirebon', 'phone_number' => '081234567890', 'postal_code' => '45153'],
                'shipping_option' => 1,
                'payment' => ['method_id' => 1],
            ], $cart);
            $this->fail('An order with an unpublished product was created.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertSame(
                'Sebagian produk di keranjangmu sudah tidak dijual. Perbarui keranjang lalu coba lagi.',
                $e->getMessage(),
            );
        }
    }

    public function test_destination_search_outage_is_reported_in_indonesian(): void
    {
        $this->requireModules('Komerce');

        config()->set('komerce.shipping_cost_api_key', 'test-komerce-key');
        config()->set('komerce.enabled', true);
        config()->set('komerce.rajaongkir.cost_base_url', 'https://shipping.example.invalid');
        Http::fake(['https://shipping.example.invalid/*' => Http::response(['meta' => ['code' => 500]], 500)]);

        $this->actingAs(User::factory()->create())
            ->getJson(route('shop.checkout.destinations', ['q' => 'cirebon']))
            ->assertStatus(502)
            ->assertJsonPath('message', 'Pencarian alamat tujuan sedang bermasalah. Coba lagi sebentar.');
    }
}
