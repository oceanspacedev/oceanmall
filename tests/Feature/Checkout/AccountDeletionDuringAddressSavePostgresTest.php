<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartAddress;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Zone;
use Tests\PostgresRaceTestCase;
use Throwable;

/**
 * A buyer saves another delivery address on one device while deleting the
 * account on another, on PostgreSQL with two real sessions
 * (PostgresRaceTestCase; the deletion is cart-race-actor.php).
 *
 * The save holds the cart and then writes the cart's address. The deletion
 * holds the customer, then every cart of the customer in id order
 * (CartLock::holdCustomerCarts()), and only then deletes what the carts
 * own: it waits for the save at the cart, holding no address, and both
 * finish. Before, the deletion deleted the cart's addresses first and then
 * waited for the cart the save held, while the save waited for those
 * addresses (40P01).
 */
final class AccountDeletionDuringAddressSavePostgresTest extends PostgresRaceTestCase
{
    public function test_a_deletion_during_an_address_save_waits_for_it_at_the_cart(): void
    {
        Http::preventStrayRequests();
        $currency = Currency::query()->where('code', shopper_currency())->first()
            ?? Currency::factory()->create(['code' => shopper_currency(), 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id])->countries()->attach($country->id);
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);

        $buyer = User::factory()->create();
        $cart = Cart::query()->create(['currency_code' => shopper_currency(), 'customer_id' => $buyer->id]);
        $cart->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'quantity' => 1, 'unit_price_amount' => 50000]);
        CartCheckout::saveAddress($cart, $this->address('Budi', $country->id));
        $this->assertSame(2, CartAddress::query()->where('cart_id', $cart->id)->count(), 'The cart has its shipping and billing address.');

        $save = $this->backendPid();
        $deletion = $this->actor(['delete-account', (string) $buyer->id]);
        $connection = DB::getDefaultConnection();
        $carts = shopper_table('carts');
        $paused = false;
        $waitedAt = null;

        // The save holds the cart; the account is deleted on another device.
        DB::listen(function (QueryExecuted $query) use ($deletion, $save, $connection, $carts, &$paused, &$waitedAt): void {
            if ($paused || $query->connectionName !== $connection || DB::transactionLevel() < 1
                || ! str_starts_with($query->sql, 'select "id" from "'.$carts.'"') || ! str_ends_with($query->sql, 'for update')) {
                return;
            }

            $paused = true;
            $deletion->start();
            $waitedAt = $this->lockWaitOf($deletion, $save);
        });

        $changed = null;
        $error = null;

        try {
            $changed = CartCheckout::saveAddress($cart, $this->address('Siti', $country->id));
        } catch (Throwable $e) {
            $error = $e;
        }

        $deletion->wait();
        $deleted = $this->lastJsonLine($deletion->getOutput());

        $this->assertTrue($paused, 'The save held the cart.');
        $this->assertNull($error, 'The address save was aborted: '.($error?->getMessage() ?? ''));
        $this->assertTrue($changed, 'The save stored the new receiver.');
        $this->assertArrayNotHasKey('error', $deleted, 'The deletion was aborted: '.$deletion->getOutput().$deletion->getErrorOutput());
        $this->assertArrayHasKey('outcome', $deleted, 'The deletion finished: '.$deletion->getOutput().$deletion->getErrorOutput());
        $this->assertMatchesRegularExpression('/^select "id" from "'.$carts.'" where "customer_id" = (\$1|\d+) order by "id" asc for update$/', (string) $waitedAt, 'The deletion waits for the save at the carts, holding no address.');
        $this->assertModelMissing($buyer);
        $this->assertSame(0, Cart::query()->whereKey($cart->id)->count(), 'The account\'s cart went with it.');
        $this->assertSame(0, CartAddress::query()->where('cart_id', $cart->id)->count(), 'And the addresses the save wrote.');
    }

    /**
     * @return array<string, mixed>
     */
    private function address(string $firstName, int $countryId): array
    {
        return [
            'first_name' => $firstName, 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
            'country_id' => $countryId,
        ];
    }
}
