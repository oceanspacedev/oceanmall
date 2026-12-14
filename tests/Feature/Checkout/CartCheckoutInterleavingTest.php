<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\CartCheckout;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\AddressType;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Tests\TestCase;

/**
 * Two requests writing a cart's checkout at once, interleaved step by step.
 *
 * One process cannot hold a row lock against itself, so a request that
 * writes the row while another holds it runs once that one's transaction
 * commits (DB::afterCommit), as a PostgreSQL writer waits on the row lock.
 * A write that holds no lock (an autocommit statement, a read without FOR
 * UPDATE) lets the other request in at once.
 */
final class CartCheckoutInterleavingTest extends TestCase
{
    use RefreshDatabase;

    private Cart $cart;

    private int $countryId;

    protected function setUp(): void
    {
        parent::setUp();

        $currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $this->countryId = Country::factory()->create(['cca2' => 'ID'])->id;
        $this->cart = Cart::query()->create(['currency_code' => $currency->code]);
    }

    /**
     * Re-saving the address the checkout holds keeps the delivery picked for
     * it, also one picked after the save read the row.
     */
    public function test_the_same_address_saved_again_keeps_a_courier_picked_meanwhile(): void
    {
        CartCheckout::saveAddress($this->cart, $this->address('Jl. Merdeka No. 1'));
        $this->assertTrue(CartCheckout::of($this->cart)->pickDelivery([$this->rate(12000)], [], null));

        // The other tab picks the courier again right after the save first reads the row.
        $this->onFirst(CartCheckout::class, fn () => $this->assertTrue(
            CartCheckout::of($this->cart)->pickDelivery([$this->rate(12000, 'picked again')], [], null),
        ));

        $this->assertFalse(CartCheckout::saveAddress($this->cart, $this->address('Jl. Merdeka No. 1')), 'The receiver did not change.');

        $this->assertSame('picked again', data_get(CartCheckout::of($this->cart)->shipping_option, '0.name'), 'The courier picked for this receiver stays.');
    }

    /**
     * Another receiver saved while a pick for the previous one lands still
     * voids that pick.
     */
    public function test_another_address_saved_voids_a_courier_picked_for_the_previous_one_meanwhile(): void
    {
        CartCheckout::saveAddress($this->cart, $this->address('Jl. Merdeka No. 1'));
        $quotedFor = CartCheckout::of($this->cart);

        $this->onFirst(CartCheckout::class, fn () => $quotedFor->pickDelivery([$this->rate(12000)], [], null));

        $this->assertTrue(CartCheckout::saveAddress($this->cart, $this->address('Jl. Baru No. 2')));

        $stored = CartCheckout::of($this->cart);
        $this->assertSame('Jl. Baru No. 2', data_get($stored->shipping_address, 'street_address'));
        $this->assertNull($stored->shipping_option, 'Quoted for the previous receiver.');
        $this->assertFalse($quotedFor->pickDelivery([$this->rate(12000)], [], null), 'A pick for the previous receiver is refused.');
    }

    /**
     * Checkout applying the default address and an explicit save in another
     * tab: the cart's address row (the tax and the order address) ends up
     * saying what the checkout says.
     */
    public function test_an_address_saved_while_the_default_is_applied_is_the_one_the_cart_is_taxed_for(): void
    {
        $page = CartCheckout::of($this->cart);

        $this->onFirstUpdateOf('cart_checkouts', fn () => DB::afterCommit(
            fn () => CartCheckout::saveAddress($this->cart, $this->address('Jl. Explicit No. 3')),
        ));

        $page->applyDefaultAddress($this->cart, $this->address('Jl. Default No. 9'));

        $this->assertSame('Jl. Explicit No. 3', data_get(CartCheckout::of($this->cart)->shipping_address, 'street_address'));
        $this->assertSame('Jl. Explicit No. 3', $this->cart->addresses()->where('type', AddressType::Shipping)->value('address_1'));
    }

    /**
     * An address saved before the default is applied is never replaced by it.
     */
    public function test_the_default_address_never_replaces_one_saved_before_it(): void
    {
        $page = CartCheckout::of($this->cart);
        CartCheckout::saveAddress($this->cart, $this->address('Jl. Explicit No. 3'));

        $this->assertFalse($page->applyDefaultAddress($this->cart, $this->address('Jl. Default No. 9')));

        $this->assertSame('Jl. Explicit No. 3', data_get(CartCheckout::of($this->cart)->shipping_address, 'street_address'));
        $this->assertSame('Jl. Explicit No. 3', $this->cart->addresses()->where('type', AddressType::Shipping)->value('address_1'));
    }

    /**
     * Runs $then once, right after the first model of $class is read from
     * the database.
     *
     * @param  class-string  $class
     */
    private function onFirst(string $class, Closure $then): void
    {
        $pending = true;

        $class::retrieved(static function () use (&$pending, $then): void {
            if ($pending) {
                $pending = false;
                $then();
            }
        });
    }

    /**
     * Runs $then once, right after the first UPDATE of $table.
     */
    private function onFirstUpdateOf(string $table, Closure $then): void
    {
        $pending = true;

        DB::listen(static function (QueryExecuted $query) use (&$pending, $table, $then): void {
            if ($pending && preg_match('/^update\s+["`]?'.preg_quote($table, '/').'["`]?\s/i', $query->sql) === 1) {
                $pending = false;
                $then();
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function address(string $street): array
    {
        return [
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
            'street_address' => $street,
            'postal_code' => '10110',
            'city' => 'Jakarta Pusat',
            'state' => 'DKI Jakarta',
            'phone_number' => '081234567890',
            'country_id' => $this->countryId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rate(int $price, string $name = 'Reguler'): array
    {
        return ['id' => 'jne:REG', 'service_code' => 'jne:REG', 'name' => $name, 'price' => $price, 'amount' => $price];
    }
}
