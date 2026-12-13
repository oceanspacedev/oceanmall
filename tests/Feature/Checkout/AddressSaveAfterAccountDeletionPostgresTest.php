<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Account\DeleteCustomerAccount;
use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use App\Support\CartGone;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Zone;
use Tests\PostgresRaceTestCase;

/**
 * An address save that waits for an account deletion at the cart, on
 * PostgreSQL with two real sessions (PostgresRaceTestCase; the save is
 * cart-race-actor.php): once the deletion commits, the save's hold finds
 * the cart gone and stops there (CartLock::hold(): CartGone, an ended
 * cart), writing nothing.
 *
 * Before, the hold returned without the row and the save inserted the
 * checkout of the deleted cart: 23503 (a foreign key error, a 500).
 * AccountDeletionDuringAddressSavePostgresTest replays the other order.
 */
final class AddressSaveAfterAccountDeletionPostgresTest extends PostgresRaceTestCase
{
    public function test_an_address_save_that_waited_for_the_deletion_ends_at_the_hold(): void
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

        $deletion = $this->backendPid();
        $save = $this->actor(['save-address', (string) $cart->id, (string) $country->id]);
        $connection = DB::getDefaultConnection();
        $carts = shopper_table('carts');
        $paused = false;
        $waitedAt = null;

        // The deletion holds the customer's carts; the address is saved on another device.
        DB::listen(function (QueryExecuted $query) use ($save, $deletion, $connection, $carts, &$paused, &$waitedAt): void {
            if ($paused || $query->connectionName !== $connection || DB::transactionLevel() < 1
                || ! str_starts_with($query->sql, 'select "id" from "'.$carts.'" where "customer_id"') || ! str_ends_with($query->sql, 'for update')) {
                return;
            }

            $paused = true;
            $save->start();
            $waitedAt = $this->lockWaitOf($save, $deletion);
        });

        resolve(DeleteCustomerAccount::class)->handle($buyer);

        $save->wait();
        $saved = $this->lastJsonLine($save->getOutput());

        $this->assertTrue($paused, 'The deletion held the carts.');
        $this->assertMatchesRegularExpression('/^select "id" from "'.$carts.'" where "'.$carts.'"\."id" = (\$1|\d+) limit 1 for update$/', (string) $waitedAt, 'The save waits for the deletion at the cart.');
        $this->assertSame(CartGone::class, $saved['error'] ?? null, 'The save stops as an ended cart: '.$save->getOutput().$save->getErrorOutput());
        $this->assertModelMissing($buyer);
        $this->assertSame(0, Cart::query()->count());
        $this->assertSame(0, CartCheckout::query()->count(), 'Nothing was saved for the deleted cart.');
    }
}
