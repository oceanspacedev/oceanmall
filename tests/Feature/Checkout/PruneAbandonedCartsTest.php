<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Shopper\Cart\Models\Cart;
use Tests\TestCase;

/**
 * The nightly prune deletes an abandoned cart in a transaction of its own
 * that holds only that cart, first (CartLock), and deletes it only while it
 * is still open and abandoned. A login merge or an account deletion holds
 * two carts in id order: a prune holding one cart and waiting for another
 * never sits between them.
 *
 * Before, Shopper's shopper:prune-carts deleted every abandoned cart in one
 * statement, locking them in the order the table scan met them, which a
 * merge of two abandoned carts could hold the other way round (40P01).
 */
final class PruneAbandonedCartsTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_abandoned_cart_is_deleted_holding_only_itself(): void
    {
        $stale = $this->cart(updatedDaysAgo: 31);
        $stale->addresses()->create(['type' => 'shipping', 'first_name' => 'Budi', 'last_name' => 'Santoso', 'address_1' => 'Jl. Merdeka 1', 'city' => 'Cirebon', 'postal_code' => '45153']);
        $otherStale = $this->cart(updatedDaysAgo: 40, customerId: null);
        $fresh = $this->cart(updatedDaysAgo: 2);
        $ordered = $this->cart(updatedDaysAgo: 60, completed: true);

        $events = [];
        Event::listen(TransactionBeginning::class, static function () use (&$events): void {
            $events[] = 'begin';
        });
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$events): void {
            $events[] = $query->sql;
        });

        $this->artisan('carts:prune')->assertSuccessful();

        $this->assertModelMissing($stale);
        $this->assertModelMissing($otherStale);
        $this->assertModelExists($fresh);
        $this->assertModelExists($ordered);

        $carts = shopper_table('carts');
        $deletions = array_values(array_filter(array_keys($events), static fn (int $i): bool => str_starts_with($events[$i], 'delete from "'.$carts.'"')));
        $this->assertCount(2, $deletions, 'One delete per cart.');

        foreach ($deletions as $i) {
            $this->assertSame('begin', $events[$i - 2], 'Each cart is deleted in a transaction of its own.');
            $this->assertMatchesRegularExpression('/^select "id" from "'.$carts.'" where "'.$carts.'"\."id" = \? limit 1( for update)?$/', $events[$i - 1], 'It holds the cart first, and nothing else.');
        }
    }

    public function test_the_schedule_prunes_with_it(): void
    {
        $commands = collect(resolve(Schedule::class)->events())->map(static fn (ScheduledEvent $event): string => (string) $event->command);

        $this->assertTrue($commands->contains(static fn (string $command): bool => str_ends_with($command, ' carts:prune')));
        $this->assertFalse($commands->contains(static fn (string $command): bool => str_contains($command, 'shopper:prune-carts')));
    }

    private function cart(int $updatedDaysAgo, ?int $customerId = null, bool $completed = false): Cart
    {
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $customerId, 'completed_at' => $completed ? now() : null]);
        $cart->lines()->create(['purchasable_type' => 'product', 'purchasable_id' => 1, 'quantity' => 1, 'unit_price_amount' => 50000]);
        Cart::query()->whereKey($cart->id)->update(['updated_at' => now()->subDays($updatedDaysAgo)]);

        return $cart;
    }
}
