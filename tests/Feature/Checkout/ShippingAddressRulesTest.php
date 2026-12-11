<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\CheckoutSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\AddressType;
use Shopper\Core\Models\Address;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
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

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $currency = Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $this->country = Country::factory()->create(['cca2' => 'ID']);
        Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id])->countries()->attach($this->country->id);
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
        $this->actingAs(User::factory()->create())->withSession(['zone_country_code' => 'ID'])
            ->post(route('shop.checkout.shipping-address'), $this->address(['phone_number' => $typed]))
            ->assertSessionHasNoErrors();

        $this->assertSame($stored, session(CheckoutSession::SHIPPING_ADDRESS.'.phone_number'));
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
            ->post(route('shop.checkout.shipping-address'), $this->address($override))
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
