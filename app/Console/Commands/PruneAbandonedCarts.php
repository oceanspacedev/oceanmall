<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CartCheckout;
use App\Support\CartLock;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Shopper\Cart\Models\Cart;

/**
 * Shopper's shopper:prune-carts, one cart at a time: each abandoned cart is
 * deleted in a transaction that holds only that cart, first (CartLock), and
 * only while it is still open and abandoned. A login merge or an account
 * deletion holds several carts in id order; one statement deleting every
 * abandoned cart locked them in the order the table scan met them, and
 * could deadlock with those.
 *
 * Abandoned: nothing was done to the cart for the whole period. Line and
 * coupon changes touch the cart row (ChangeCartLines, ApplyCartCoupon,
 * RemoveCartCoupon); an address saved or a courier picked writes its
 * checkout row (CartCheckout), which counts too.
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

        self::abandoned(Cart::query(), $before)
            ->select('id')
            ->chunkById(500, function ($carts) use ($before, &$pruned): void {
                foreach ($carts as $cart) {
                    $pruned += DB::transaction(static fn (): int => CartLock::holdIfPresent($cart)
                        ? self::abandoned(Cart::query()->whereKey($cart->getKey()), $before)->delete()
                        : 0);
                }
            });

        $this->components->info("{$pruned} abandoned cart(s) pruned.");

        return self::SUCCESS;
    }

    /**
     * @param  Builder<Cart>  $carts
     * @return Builder<Cart>
     */
    private static function abandoned(Builder $carts, CarbonInterface $before): Builder
    {
        $table = $carts->getModel()->getTable();
        $checkouts = (new CartCheckout)->getTable();

        return $carts
            ->whereNull($table.'.completed_at')
            ->where($table.'.updated_at', '<', $before)
            ->whereNotExists(static fn ($query) => $query->selectRaw('1')
                ->from($checkouts)
                ->whereColumn($checkouts.'.cart_id', $table.'.id')
                ->where($checkouts.'.updated_at', '>=', $before));
    }
}
