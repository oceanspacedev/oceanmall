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
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Tests\PostgresRaceTestCase;
use Throwable;

/**
 * A buyer signs in with a guest cart on one device while deleting the
 * account on another, on PostgreSQL with two real sessions
 * (PostgresRaceTestCase; the deletion is cart-race-actor.php).
 *
 * Both hold the customer's users row first (CartLock::holdCustomer()), so
 * the deletion waits for the merge at the customer, holding nothing, and
 * both finish: the merge, then the deletion of the account and its carts.
 * Before, the deletion deleted the customer's cart and then waited for the
 * customer the merge held, while the merge waited for that cart (40P01).
 */
final class AccountDeletionDuringLoginPostgresTest extends PostgresRaceTestCase
{
    public function test_a_deletion_during_a_login_merge_waits_for_it_at_the_customer(): void
    {
        Http::preventStrayRequests();
        $currency = Currency::query()->where('code', shopper_currency())->first()
            ?? Currency::factory()->create(['code' => shopper_currency(), 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id])->countries()->attach($country->id);
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        // Priced in the carts' currency: the merge moves no line it cannot price.
        Price::query()->create(['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'amount' => 50000, 'currency_id' => $currency->id]);

        $buyer = User::factory()->create();
        $customer = Cart::query()->create(['currency_code' => shopper_currency(), 'customer_id' => $buyer->id]);
        $customer->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'quantity' => 1, 'unit_price_amount' => 50000]);
        $guest = Cart::query()->create(['currency_code' => shopper_currency(), 'metadata' => ['guest_token' => $token = (string) Str::uuid()]]);
        $guest->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'quantity' => 2, 'unit_price_amount' => 50000]);

        $login = $this->backendPid();
        $deletion = $this->actor(['delete-account', (string) $buyer->id]);
        $connection = DB::getDefaultConnection();
        $paused = false;
        $waitedAt = null;

        // The merge holds the customer; the account is deleted on another device.
        DB::listen(function (QueryExecuted $query) use ($deletion, $login, $connection, &$paused, &$waitedAt): void {
            if ($paused || $query->connectionName !== $connection || ! str_ends_with($query->sql, 'for no key update')) {
                return;
            }

            $paused = true;
            $deletion->start();
            $waitedAt = $this->lockWaitOf($deletion, $login);
        });

        $merged = null;
        $error = null;

        try {
            $merged = resolve(CustomerCart::class)->current($buyer, $token);
        } catch (Throwable $e) {
            $error = $e;
        }

        $deletion->wait();
        $deleted = $this->lastJsonLine($deletion->getOutput());

        $this->assertTrue($paused, 'The login merge held the customer.');
        $this->assertNull($error, 'The login merge was aborted: '.($error?->getMessage() ?? ''));
        $this->assertSame($customer->id, $merged?->id, 'The guest cart was merged into the customer\'s cart.');
        $this->assertArrayNotHasKey('error', $deleted, 'The deletion was aborted: '.$deletion->getOutput().$deletion->getErrorOutput());
        $this->assertArrayHasKey('outcome', $deleted, 'The deletion finished: '.$deletion->getOutput().$deletion->getErrorOutput());
        $this->assertMatchesRegularExpression('/^select "id" from "users" where "users"\."id" = (\$1|\d+) limit 1 for no key update$/', (string) $waitedAt, 'The deletion waits for the merge at the customer, holding nothing.');
        $this->assertModelMissing($buyer);
        $this->assertSame(0, Cart::query()->whereKey([$customer->id, $guest->id])->count(), 'The account\'s carts went with it.');
    }
}
