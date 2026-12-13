<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Account\DeleteCustomerAccount;
use App\Models\Product;
use App\Models\User;
use App\Support\CustomerGone;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Zone;
use Tests\PostgresRaceTestCase;
use Throwable;

/**
 * A buyer deletes the account on one device while signing in with a guest
 * cart on another, on PostgreSQL with two real sessions
 * (PostgresRaceTestCase; the login merge is cart-race-actor.php).
 *
 * The deletion holds the customer first; the merge waits for it there,
 * holding nothing. When the deletion commits, the merge finds no customer
 * to hold and stops (CustomerGone, answered as signed out): the guest cart
 * stays the guest's. Before, the merge went on and adopted the guest cart
 * for the deleted users row (23503, a foreign key error).
 */
final class LoginMergeAfterAccountDeletionPostgresTest extends PostgresRaceTestCase
{
    public function test_a_login_merge_that_waited_for_a_deletion_stops_and_keeps_the_guest_cart(): void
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

        $deletion = $this->backendPid();
        $login = $this->actor(['login-merge', (string) $buyer->id, $token]);
        $connection = DB::getDefaultConnection();
        $paused = false;
        $waitedAt = null;

        // The deletion holds the customer; the buyer signs in on another device.
        DB::listen(function (QueryExecuted $query) use ($login, $deletion, $connection, &$paused, &$waitedAt): void {
            if ($paused || $query->connectionName !== $connection || ! str_ends_with($query->sql, 'for no key update')) {
                return;
            }

            $paused = true;
            $login->start();
            $waitedAt = $this->lockWaitOf($login, $deletion);
        });

        $error = null;

        try {
            resolve(DeleteCustomerAccount::class)->handle($buyer);
        } catch (Throwable $e) {
            $error = $e;
        }

        $login->wait();
        $merged = $this->lastJsonLine($login->getOutput());

        $this->assertTrue($paused, 'The deletion held the customer.');
        $this->assertNull($error, 'The deletion was aborted: '.($error?->getMessage() ?? ''));
        $this->assertMatchesRegularExpression('/^select "id" from "users" where "users"\."id" = (\$1|\d+) limit 1 for no key update$/', (string) $waitedAt, 'The merge waits for the deletion at the customer, holding nothing.');
        $this->assertModelMissing($buyer);
        $this->assertSame(CustomerGone::class, $merged['error'] ?? null, 'The merge stops for the deleted customer: '.$login->getOutput().$login->getErrorOutput());
        $this->assertArrayNotHasKey('sqlstate', $merged);

        $kept = Cart::query()->findOrFail($guest->id);
        $this->assertNull($kept->customer_id, 'The guest cart is still the guest\'s.');
        $this->assertSame($token, $kept->metadata['guest_token'] ?? null);
        $this->assertSame(2, (int) $kept->lines()->sole()->quantity);
    }
}
