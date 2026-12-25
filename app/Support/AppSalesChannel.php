<?php

declare(strict_types=1);

namespace App\Support;

use Shopper\Core\Models\Channel;
use Shopper\Core\Models\Order;
use Throwable;

/**
 * The sales channel of orders placed in the phone app. The web store and the
 * app share one cart, whose channel is the web store's, so staff read "Web
 * Store" on every app order. Found by its slug: staff may rename it.
 */
final class AppSalesChannel
{
    public const string SLUG = 'aplikasi-mobile';

    /** A label only: a failure is reported and never fails the order it names. */
    public static function mark(Order $order): void
    {
        try {
            $channel = Channel::query()->firstOrCreate(
                ['slug' => self::SLUG],
                ['name' => 'Aplikasi Mobile', 'is_default' => false, 'is_enabled' => true],
            );

            $order->forceFill(['channel_id' => $channel->id])->save();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
