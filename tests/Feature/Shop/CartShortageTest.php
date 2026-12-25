<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * What the cart tells the buyer before they pay: a line another buyer bought
 * out meanwhile, and why a coupon is not applied.
 */
final class CartShortageTest extends TestCase
{
    use RefreshDatabase;

    private Inventory $inventory;

    private Currency $currency;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $manifest = public_path('build/manifest.json');
        $this->withHeader('X-Inertia-Version', file_exists($manifest) ? hash_file('xxh128', $manifest) : '');

        $this->currency = $this->sellInRupiah();
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        Zone::factory()->create(['is_enabled' => true, 'currency_id' => $this->currency->id])->countries()->attach($country->id);
        $this->inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
    }

    public function test_the_web_cart_marks_what_sold_out(): void
    {
        $gone = $this->product('Kabel Data', 3);
        $few = $this->product('Casing HP', 3);
        $enough = $this->product('Charger', 3);
        $this->actingAs(User::factory()->create())->withSession(['zone_country_code' => 'ID']);

        foreach ([$gone, $few, $enough] as $product) {
            $this->post(route('shop.cart.add'), ['product_id' => $product->id, 'quantity' => 3])->assertSessionHasNoErrors();
        }

        $this->get(route('shop.cart'))->assertInertia(fn (Assert $page): Assert => $page->where('shortages', []));

        $gone->decreaseStock($this->inventory->id, 3);
        $few->decreaseStock($this->inventory->id, 1);

        $this->get(route('shop.cart'))->assertOk()->assertInertia(function (Assert $page) use ($gone, $few): Assert {
            $lines = collect($page->toArray()['props']['cart']['lines'])->pluck('id', 'purchasable_id');

            return $page
                ->has('shortages', 2)
                ->where('shortages.'.$lines[$gone->id], 0)
                ->where('shortages.'.$lines[$few->id], 2)
                ->missing('cart.lines.0.purchasable.real_stock');
        });
    }

    public function test_a_product_sold_on_backorder_is_never_short(): void
    {
        $product = $this->product('Pre-order', 1);
        $this->actingAs(User::factory()->create())->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $product->id, 'quantity' => 1])->assertSessionHasNoErrors();

        $product->decreaseStock($this->inventory->id, 1);
        $product->update(['allow_backorder' => true]);

        $this->get(route('shop.cart'))->assertInertia(fn (Assert $page): Assert => $page->where('shortages', []));
    }

    public function test_the_app_cart_says_how_many_are_left(): void
    {
        $product = $this->product('Kabel Data', 3);
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 3])->assertOk()->assertJsonPath('data.lines.0.stock_left', null);

        $product->decreaseStock($this->inventory->id, 2);

        $this->getJson('/api/v1/cart')->assertOk()->assertJsonPath('data.lines.0.stock_left', 1);
    }

    public function test_a_refused_coupon_says_why_on_web_and_app_alike(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $product = $this->product('Kabel Data', 5);
        $this->coupon('BESOK', ['start_at' => now()->addDays(3)]);
        $this->coupon('LEWAT', ['start_at' => now()->subDays(9), 'end_at' => now()->subDay()]);
        $this->coupon('HABIS', ['usage_limit' => 1, 'total_use' => 1]);
        $this->coupon('MATI', ['is_active' => false]);
        $this->coupon('MIN500', ['min_required' => DiscountRequirement::Price->value, 'min_required_value' => 500000]);
        $this->coupon('MIN3', ['min_required' => DiscountRequirement::Quantity->value, 'min_required_value' => 3]);
        $why = [
            'BESOK' => 'Kupon ini baru berlaku mulai ',
            'LEWAT' => 'Masa berlaku kupon ini sudah berakhir.',
            'HABIS' => 'Kuota kupon sudah habis.',
            'MATI' => 'Kode kupon tidak valid.',
            'MIN500' => 'Kupon ini berlaku untuk belanja minimal '.shopper_money_format(500000, 'IDR').'.',
            'MIN3' => 'Kupon ini berlaku untuk pembelian minimal 3 barang.',
        ];

        $buyer = User::factory()->create();
        $this->actingAs($buyer)->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $product->id, 'quantity' => 1])->assertSessionHasNoErrors();

        foreach ($why as $code => $message) {
            $this->from(route('shop.cart'))
                ->post(route('shop.cart.coupon.store'), ['cart_id' => $this->shownCartId(), 'code' => $code])
                ->assertRedirect(route('shop.cart'));
            $this->get(route('shop.cart'))->assertInertia(fn (Assert $page): Assert => $page->where('errors.code', fn (string $shown): bool => str_contains($shown, $message)));
        }

        Sanctum::actingAs($buyer);

        foreach ($why as $code => $message) {
            $answer = $this->postJson('/api/v1/cart/coupon', ['code' => $code])->assertUnprocessable();
            $this->assertStringContainsString($message, $answer->json('message'), $code);
        }
    }

    public function test_a_guest_is_told_to_sign_in_for_a_coupon_used_once_per_customer(): void
    {
        $product = $this->product('Kabel Data', 5);
        $this->coupon('SEKALI', ['usage_limit_per_user' => true]);
        $this->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $product->id, 'quantity' => 1])->assertSessionHasNoErrors();

        $this->from(route('shop.cart'))
            ->post(route('shop.cart.coupon.store'), ['cart_id' => $this->shownCartId(), 'code' => 'SEKALI'])
            ->assertSessionHasErrors(['code' => 'Masuk ke akunmu dulu untuk memakai kupon ini.']);
    }

    public function test_a_signed_in_buyer_uses_a_once_per_customer_coupon(): void
    {
        $product = $this->product('Kabel Data', 5);
        $this->coupon('SEKALI', ['usage_limit_per_user' => true]);
        $this->actingAs($buyer = User::factory()->create())->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $product->id, 'quantity' => 1])->assertSessionHasNoErrors();

        $this->from(route('shop.cart'))
            ->post(route('shop.cart.coupon.store'), ['cart_id' => $this->shownCartId(), 'code' => 'SEKALI'])
            ->assertSessionHasNoErrors();

        Sanctum::actingAs($buyer);
        $this->deleteJson('/api/v1/cart/coupon')->assertOk();
        $this->postJson('/api/v1/cart/coupon', ['code' => 'SEKALI'])->assertOk()->assertJsonPath('data.coupon_code', 'SEKALI');
    }

    public function test_a_coupon_of_another_zone_or_customer_names_no_minimum(): void
    {
        $product = $this->product('Kabel Data', 5);
        $abroad = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $this->currency->id]);
        $minimum = ['min_required' => DiscountRequirement::Price->value, 'min_required_value' => 500000];
        $this->coupon('LUAR', [...$minimum, 'zone_id' => $abroad->id]);
        $this->coupon('VIP', [...$minimum, 'eligibility' => DiscountEligibility::Customers->value]);
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1])->assertOk();

        $this->postJson('/api/v1/cart/coupon', ['code' => 'LUAR'])->assertUnprocessable()->assertJsonPath('message', 'Kupon ini tidak berlaku di wilayah belanjamu.');
        $this->postJson('/api/v1/cart/coupon', ['code' => 'VIP'])->assertUnprocessable()->assertJsonPath('message', 'Kupon ini tidak berlaku untuk akunmu.');
    }

    public function test_two_lines_of_one_product_share_its_stock(): void
    {
        $product = $this->product('Kabel Data', 4);
        $this->actingAs($buyer = User::factory()->create())->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $product->id, 'quantity' => 2])->assertSessionHasNoErrors();
        $line = Cart::query()->where('customer_id', $buyer->id)->sole()->lines->sole()->replicate();
        $line->metadata = ['warna' => 'lain'];
        $line->save();

        $product->decreaseStock($this->inventory->id, 1);

        $this->get(route('shop.cart'))->assertInertia(fn (Assert $page): Assert => $page->has('shortages', 1)->where('shortages.'.$line->id, 1));
    }

    /** @param array<string, mixed> $attributes */
    private function coupon(string $code, array $attributes): void
    {
        Discount::query()->create([
            'code' => $code,
            'is_active' => true,
            'type' => DiscountType::Percentage,
            'value' => 10,
            'apply_to' => DiscountApplyTo::Order->value,
            'min_required' => DiscountRequirement::None->value,
            'eligibility' => DiscountEligibility::Everyone->value,
            'usage_limit_per_user' => false,
            'total_use' => 0,
            'start_at' => now()->subDay(),
            'end_at' => now()->addYear(),
            ...$attributes,
        ]);
    }

    private function product(string $name, int $stock): Product
    {
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'name' => $name, 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $product->mutateStock($this->inventory->id, $stock);
        Price::query()->create([
            'priceable_type' => $product->getMorphClass(),
            'priceable_id' => $product->id,
            'amount' => 100000,
            'currency_id' => $this->currency->id,
        ]);

        return $product;
    }
}
