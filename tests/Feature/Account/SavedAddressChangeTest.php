<?php

declare(strict_types=1);

namespace Tests\Feature\Account;

use App\Actions\Checkout\PersistUserShippingAddress;
use App\Models\CartCheckout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Address;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * Checkout keeps its own copy of the address it ships to. An address the buyer
 * deleted or corrected in the address book stayed in that copy, so the next
 * order still went there.
 */
final class SavedAddressChangeTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    private Cart $cart;

    private Country $country;

    protected function setUp(): void
    {
        parent::setUp();

        $idr = $this->sellInRupiah();
        $this->country = Country::factory()->create(['cca2' => 'ID', 'cca3' => 'IDN']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $idr->id]);
        $zone->countries()->attach($this->country->id);
        $this->buyer = User::factory()->create();
        $this->cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $this->buyer->id, 'zone_id' => $zone->id]);
    }

    public function test_deleting_the_address_checkout_ships_to_forgets_it_there_on_web_and_app(): void
    {
        $deletes = [
            fn (Address $address) => $this->actingAs($this->buyer)->delete(route('account.addresses.destroy', $address->id))->assertRedirect(),
            function (Address $address): void {
                Sanctum::actingAs($this->buyer);
                $this->deleteJson("/api/v1/addresses/{$address->id}")->assertOk();
            },
        ];

        foreach ($deletes as $delete) {
            $address = $this->shipsTo('Jl. Lama 1');
            $revision = CartCheckout::of($this->cart)->revision;

            $delete($address);

            $checkout = CartCheckout::of($this->cart);
            $this->assertNull($address->fresh());
            $this->assertNull($checkout->shipping_address);
            $this->assertNull($checkout->shipping_option, 'A courier quoted for the deleted address is no longer picked.');
            $this->assertGreaterThan($revision, $checkout->revision, 'A confirmation page that showed it can no longer order.');
        }
    }

    public function test_deleting_another_address_leaves_the_checkout_as_it_is(): void
    {
        $this->shipsTo('Jl. Dipakai 1');
        $other = $this->saved('Jl. Lain 2');
        $before = CartCheckout::of($this->cart)->getAttributes();

        $this->actingAs($this->buyer)->delete(route('account.addresses.destroy', $other->id))->assertRedirect();

        $this->assertSame($before, CartCheckout::of($this->cart)->getAttributes());
    }

    public function test_an_edited_address_is_edited_in_the_checkout_and_its_courier_picked_again(): void
    {
        $address = $this->shipsTo('Jl. Lama 1');
        Sanctum::actingAs($this->buyer);

        $this->patchJson("/api/v1/addresses/{$address->id}", [
            'first_name' => 'Siti', 'last_name' => 'Aminah', 'street_address' => 'Jl. Baru 9', 'city' => 'Bandung', 'state' => 'Jawa Barat',
            'postal_code' => '40111', 'phone_number' => '081234567890', 'country_id' => $this->country->id, 'type' => 'shipping',
        ])->assertOk();

        $checkout = CartCheckout::of($this->cart);
        $this->assertSame('Jl. Baru 9', $checkout->shipping_address['street_address'] ?? null);
        $this->assertNull($checkout->shipping_option);
    }

    public function test_a_cart_ordered_meanwhile_keeps_the_address_it_was_ordered_with(): void
    {
        $address = $this->shipsTo('Jl. Lama 1');
        $this->cart->update(['completed_at' => now()]);

        $this->actingAs($this->buyer)->delete(route('account.addresses.destroy', $address->id))->assertRedirect();

        $this->assertNull($address->fresh());
        $this->assertSame('Jl. Lama 1', CartCheckout::of($this->cart)->shipping_address['street_address'] ?? null);
    }

    /** The address saved in the address book, with a courier picked for it at checkout. */
    private function shipsTo(string $street): Address
    {
        $address = $this->saved($street);
        CartCheckout::saveAddress($this->cart, resolve(PersistUserShippingAddress::class)->toCheckoutShippingAddress($address));
        CartCheckout::of($this->cart)->pickDelivery([['name' => 'JNE REG', 'price' => 10000]], [], null);

        return $address;
    }

    private function saved(string $street): Address
    {
        return resolve(PersistUserShippingAddress::class)->handle($this->buyer, [
            'first_name' => 'Siti', 'last_name' => 'Aminah', 'street_address' => $street, 'city' => 'Bandung', 'state' => 'Jawa Barat',
            'postal_code' => '40111', 'phone_number' => '081234567890', 'country_id' => $this->country->id,
        ]);
    }
}
