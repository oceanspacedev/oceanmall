<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Models\CartCheckout;
use Illuminate\Database\Events\QueryExecuted;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Order;
use Tests\PostgresRaceTestCase;

/**
 * One glass left: a buyer orders the bundle (a case and a glass) while
 * another orders the glass on its own, with two real sessions
 * (PostgresRaceTestCase; the second one is cart-race-actor.php). The bundle's
 * order holds the bundle and its components (StockLock), so the single
 * glass's order waits at the glass, holding nothing, and finds it gone once
 * the bundle's order commits: exactly one order gets the glass.
 */
final class BundleLastGlassPostgresTest extends PostgresRaceTestCase
{
    use BundleStore;

    public function test_the_last_glass_goes_to_one_of_a_bundle_order_and_a_single_glass_order(): void
    {
        $this->stockIn($this->case, $this->cirebon, 5);
        $this->stockIn($this->glass, $this->cirebon, 1);
        $this->linkBundle();

        $other = $this->buyer();
        $this->checkoutOf([[$this->glass, 1]]);
        $buyer = $this->buyer();
        $this->checkoutOf([[$this->bundle, 1]]);
        $cart = Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->sole();

        $variants = preg_quote(shopper_table('product_variants'), '/');
        $held = '/^select "id" from "'.$variants.'" where "id" in \(.+\) order by "id" asc for update$/';
        $race = $this->orderWhile(
            static fn (QueryExecuted $query): bool => preg_match($held, $query->sql) === 1,
            $cart,
            [...CartCheckout::of($cart)->checkout(), 'payment' => [['id' => $this->transfer->id, 'driver' => 'manual', 'title' => 'Transfer Bank']]],
            ['place-order', (string) $other->id, (string) $this->transfer->id],
        );

        $this->assertTrue($race['paused'], 'The bundle order held its rows inside its transaction.');
        $this->assertNull($race['error'], 'The bundle order was refused: '.($race['error']?->getMessage() ?? ''));
        $this->assertMatchesRegularExpression($held, (string) $race['waited_at'], 'The single glass order waits at the glass, holding none. Actor: '.$race['actor_output']);
        $this->assertSame(422, $race['actor']['status'] ?? null, 'The single glass order found the glass gone. Actor: '.$race['actor_output']);
        $this->assertNoDeadlock($race['actor'], 'The single glass order was refused, not aborted.');

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(0, $this->glass->fresh()->stock, 'The last glass went once.');
        $this->assertSame(4, $this->case->fresh()->stock);
    }
}
