<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use App\Models\User;
use App\Support\CustomerCart;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Zone;
use Tests\PostgresRaceTestCase;

/**
 * A login adopting the guest cart while another request of the same
 * customer (the app's cart) finds no open cart, on PostgreSQL with two real
 * sessions (PostgresRaceTestCase; the second one is cart-race-actor.php).
 *
 * Choosing or creating the customer's open cart holds the customer first,
 * so the other request waits for the login, sees the adopted cart and
 * returns it: one open cart, the one both requests show. Before, the other
 * request created a second cart beside the adopted one and returned it, and
 * the guest items were in a cart the app did not show.
 */
final class CustomerCartPostgresTest extends PostgresRaceTestCase
{
    public function test_a_cart_requested_while_a_login_adopts_the_guest_cart_is_the_adopted_one(): void
    {
        Http::preventStrayRequests();
        $currency = Currency::query()->where('code', shopper_currency())->first()
            ?? Currency::factory()->create(['code' => shopper_currency(), 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id])->countries()->attach($country->id);
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);

        $buyer = User::factory()->create();
        $guest = Cart::query()->create(['currency_code' => shopper_currency(), 'metadata' => ['guest_token' => $token = (string) Str::uuid()]]);
        $guest->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'quantity' => 2, 'unit_price_amount' => 50000]);

        $login = $this->backendPid();
        $other = $this->actor(['current-cart', (string) $buyer->id]);
        $connection = DB::getDefaultConnection();
        $paused = false;
        $waitedAt = null;

        // The login looked for the customer's open cart and found none; the
        // app asks for the customer's cart before the login adopts the guest.
        DB::listen(function (QueryExecuted $query) use ($other, $login, $connection, &$paused, &$waitedAt): void {
            if ($paused || $query->connectionName !== $connection || ! str_contains($query->sql, 'exists (select 1 from')) {
                return;
            }

            $paused = true;
            $other->start();
            $waitedAt = $this->lockWaitOf($other, $login);
        });

        $adopted = resolve(CustomerCart::class)->current($buyer, $token);
        $other->wait();
        $shown = $this->lastJsonLine($other->getOutput());

        $this->assertTrue($paused, 'The login looked for the customer\'s open cart.');
        $this->assertSame($guest->id, $adopted->id, 'The login adopted the guest cart.');
        $this->assertSame($guest->id, $shown['outcome'] ?? null, 'The other request returned a cart beside the adopted one: '.$other->getOutput().$other->getErrorOutput());
        $this->assertSame([$guest->id], Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->pluck('id')->all(), 'The customer has one open cart.');
        $this->assertMatchesRegularExpression('/^select "id" from "users" where "users"\."id" = (\$1|\d+) limit 1 for no key update$/', (string) $waitedAt, 'The other request waits for the login at the customer.');
    }
}
