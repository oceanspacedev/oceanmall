<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use App\Support\CustomerCart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\AddressType;
use Shopper\Core\Models\Address;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * A-SF-03: web checkout took no phone, "abc" or "+62 812-3456-7890" and any
 * postal code, while the app's checkout required a phone. The courier booking
 * refuses a receiver phone that does not start with 0 or 62, so a paid order
 * could not be booked. Web and app checkout and both address books now share
 * one rule and store the phone as the booking takes it.
 */
final class ShippingAddressRulesTest extends TestCase
{
    use RefreshDatabase;

    private Country $country;

    private Currency $currency;

    private CarrierOption $option;

    private PaymentMethod $payment;

    private Inventory $inventory;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $manifest = public_path('build/manifest.json');
        $this->withHeader('X-Inertia-Version', file_exists($manifest) ? hash_file('xxh128', $manifest) : '');

        $this->currency = Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $this->country = Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $this->currency->id]);
        $zone->countries()->attach($this->country->id);

        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $this->option = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $this->payment = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->paymentMethods()->attach($this->payment->id);
        $this->inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $this->country->id]);

        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $this->currency->id]);
        Cache::flush();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function phonesTheBookingTakes(): array
    {
        return [
            'international with separators' => ['+62 812-3456-7890', '081234567890'],
            'country code without plus' => ['6281234567890', '081234567890'],
            'country code then trunk zero' => ['+62 0812 3456 7890', '081234567890'],
            'local with brackets and dots' => ['(0231) 123.4567', '02311234567'],
        ];
    }

    #[DataProvider('phonesTheBookingTakes')]
    public function test_web_checkout_stores_the_phone_as_the_courier_booking_takes_it(string $typed, string $stored): void
    {
        $this->actingAs(User::factory()->create())->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $this->stockedProduct()->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-address'), [...$this->address(['phone_number' => $typed]), 'cart_id' => $this->shownCartId()])
            ->assertSessionHasNoErrors();

        $this->assertSame($stored, data_get($this->cartCheckout(), 'shipping_address.phone_number'));
        $this->assertSame($stored, Address::query()->sole()->phone_number);
    }

    #[DataProvider('phonesTheBookingTakes')]
    public function test_app_checkout_stores_the_phone_as_the_courier_booking_takes_it(string $typed, string $stored): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/checkout/shipping-address', $this->address(['phone_number' => $typed]))
            ->assertOk()
            ->assertJsonPath('data.shipping_address.phone_number', $stored);
    }

    /**
     * @return array<string, array{array<string, string|null>, string}>
     */
    public static function addressesTheCourierCannotTake(): array
    {
        return [
            'no phone' => [['phone_number' => null], 'phone_number'],
            'letters for a phone' => [['phone_number' => 'abc'], 'phone_number'],
            'foreign phone' => [['phone_number' => '+1 415 555 0100'], 'phone_number'],
            'too short' => [['phone_number' => '0812'], 'phone_number'],
            'letters for a postal code' => [['postal_code' => 'abc'], 'postal_code'],
            'four digit postal code' => [['postal_code' => '4515'], 'postal_code'],
        ];
    }

    /**
     * @param  array<string, string|null>  $override
     */
    #[DataProvider('addressesTheCourierCannotTake')]
    public function test_web_and_app_checkout_refuse_the_same_addresses(array $override, string $field): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->withSession(['zone_country_code' => 'ID'])
            ->post(route('shop.checkout.shipping-address'), [...$this->address($override), 'cart_id' => $this->shownCartId()])
            ->assertSessionHasErrors($field);

        Sanctum::actingAs($user);
        $this->postJson('/api/v1/checkout/shipping-address', $this->address($override))
            ->assertStatus(422)
            ->assertJsonValidationErrors($field);

        $this->assertSame(0, Address::query()->count());
    }

    public function test_both_address_books_store_a_shipping_phone_as_the_booking_takes_it(): void
    {
        $user = User::factory()->create();
        $address = $this->address(['phone_number' => '+62 812-3456-7890', 'country_id' => $this->country->id, 'type' => AddressType::Shipping->value]);

        $this->actingAs($user)->post(route('account.addresses.store'), $address)->assertSessionHasNoErrors();

        Sanctum::actingAs($user);
        $this->postJson('/api/v1/addresses', $address)->assertCreated();

        $this->assertSame(['081234567890', '081234567890'], Address::query()->pluck('phone_number')->all());

        $this->postJson('/api/v1/addresses', [...$address, 'phone_number' => 'abc'])->assertJsonValidationErrors('phone_number');
        $this->postJson('/api/v1/addresses', [...$address, 'postal_code' => '4515'])->assertJsonValidationErrors('postal_code');
    }

    public function test_the_app_address_book_needs_a_receiver_phone_on_a_shipping_address(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $shipping = [...$this->address(), 'country_id' => $this->country->id, 'type' => AddressType::Shipping->value];

        $this->postJson('/api/v1/addresses', [...$shipping, 'phone_number' => null])->assertJsonValidationErrors('phone_number');
        $this->postJson('/api/v1/addresses', Arr::except($shipping, 'phone_number'))->assertJsonValidationErrors('phone_number');
        $id = $this->postJson('/api/v1/addresses', $shipping)->assertCreated()->json('data.id');

        // An edit that leaves the phone out keeps the stored one.
        $this->patchJson("/api/v1/addresses/{$id}", Arr::except([...$shipping, 'street_address' => 'Jl. Merdeka 2'], 'phone_number'))
            ->assertOk()
            ->assertJsonPath('data.phone_number', '081234567890');

        $this->postJson('/api/v1/addresses', [...$shipping, 'type' => AddressType::Billing->value, 'phone_number' => null])->assertCreated();
    }

    public function test_an_order_waits_for_a_receiver_phone_the_courier_takes(): void
    {
        $user = $this->appCart();
        $saved = $this->savedAddress($user, phone: null);

        $this->postJson('/api/v1/checkout/shipping-address/saved', ['address_id' => $saved->id])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Nomor HP penerima belum valid. Lengkapi alamat pengiriman dengan nomor HP aktif, contoh 081234567890.');

        // A checkout saved before the phone rule.
        CartCheckout::saveAddress(resolve(CustomerCart::class)->current($user), [...$this->address(), 'phone_number' => 'abc', 'country_id' => $this->country->id]);
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 115000])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Nomor HP penerima belum valid. Lengkapi alamat pengiriman dengan nomor HP aktif, contoh 081234567890.');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_saved_phone_written_with_the_country_code_is_booked_as_the_courier_takes_it(): void
    {
        $user = $this->appCart();
        $saved = $this->savedAddress($user, phone: '+62 812-3456-7890');

        $this->postJson('/api/v1/checkout/shipping-address/saved', ['address_id' => $saved->id])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();
        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 115000])->assertCreated();

        $order = Order::query()->sole();
        $this->assertSame('081234567890', $order->shippingAddress->phone);
        $this->assertSame('081234567890', data_get(json_decode((string) $order->getRawOriginal('metadata'), true), 'shipping_address.phone_number'));
    }

    public function test_web_checkout_asks_for_the_address_again_when_the_saved_phone_is_unusable(): void
    {
        $user = User::factory()->create();
        $this->savedAddress($user, phone: null)->update(['shipping_default' => true]);
        $this->actingAs($user)->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $this->stockedProduct()->id, 'quantity' => 1])->assertSessionHasNoErrors();

        $this->get(route('shop.checkout.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('step', 1)->where('shippingAddress', null));
    }

    public function test_an_order_waits_for_a_five_digit_postal_code(): void
    {
        $user = $this->appCart();
        $saved = $this->savedAddress($user, phone: '081234567890', postalCode: 'abc');

        $this->postJson('/api/v1/checkout/shipping-address/saved', ['address_id' => $saved->id])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Kode pos penerima belum valid. Lengkapi alamat pengiriman dengan kode pos 5 angka, contoh 45153.');

        // A checkout saved before the postal code rule.
        CartCheckout::saveAddress(resolve(CustomerCart::class)->current($user), [...$this->address(), 'postal_code' => 'abc', 'country_id' => $this->country->id]);
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 115000])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Kode pos penerima belum valid. Lengkapi alamat pengiriman dengan kode pos 5 angka, contoh 45153.');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_web_checkout_asks_for_the_address_again_when_the_saved_postal_code_is_unusable(): void
    {
        $user = User::factory()->create();
        $this->savedAddress($user, phone: '081234567890', postalCode: 'abc')->update(['shipping_default' => true]);
        $this->actingAs($user)->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $this->stockedProduct()->id, 'quantity' => 1])->assertSessionHasNoErrors();

        $this->get(route('shop.checkout.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('step', 1)->where('shippingAddress', null));
    }

    private function appCart(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->stockedProduct()->id, 'quantity' => 1])->assertOk();

        return $user;
    }

    private function savedAddress(User $user, ?string $phone, string $postalCode = '45153'): Address
    {
        return $user->addresses()->create([...$this->address(), 'phone_number' => $phone, 'postal_code' => $postalCode, 'country_id' => $this->country->id, 'type' => AddressType::Shipping]);
    }

    private function stockedProduct(): Product
    {
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $product->mutateStock($this->inventory->id, 10);
        Price::query()->create(['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'amount' => 100000, 'currency_id' => $this->currency->id]);

        return $product;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function address(array $overrides = []): array
    {
        return array_filter([
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
            'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153',
            'city' => 'Cirebon',
            'state' => 'Jawa Barat',
            'phone_number' => '081234567890',
            ...$overrides,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
