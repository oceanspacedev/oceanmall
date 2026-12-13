<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\CartLock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Shopper\Cart\Models\Cart;

/**
 * Shopper's shopper:prune-carts, one cart at a time: each abandoned cart is
 * deleted in a transaction that holds only that cart, first (CartLock), and
 * only while it is still open and abandoned. A login merge or an account
 * deletion holds several carts in id order; one statement deleting every
 * abandoned cart locked them in the order the table scan met them, and
 * could deadlock with those.
 */
final class PruneAbandonedCarts extends Command
{
    protected $signature = 'carts:prune
                            {--days= : Number of days after which abandoned carts are pruned}';

    protected $description = 'Delete abandoned carts older than the configured TTL, one cart per transaction';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?? config('shopper.cart.prune_after_days', 30));
        $before = now()->subDays($days);
        $pruned = 0;

        Cart::query()
            ->whereNull('completed_at')
            ->where('updated_at', '<', $before)
            ->select('id')
            ->chunkById(500, function ($carts) use ($before, &$pruned): void {
                foreach ($carts as $cart) {
                    $pruned += DB::transaction(static function () use ($cart, $before): int {
                        CartLock::hold($cart);

                        return Cart::query()
                            ->whereKey($cart->getKey())
                            ->whereNull('completed_at')
                            ->where('updated_at', '<', $before)
                            ->delete();
                    });
                }
            });

        $this->components->info("{$pruned} abandoned cart(s) pruned.");

        return self::SUCCESS;
    }
}
