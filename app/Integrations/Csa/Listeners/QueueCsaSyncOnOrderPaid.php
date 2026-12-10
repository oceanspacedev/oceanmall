<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Listeners;

use App\Integrations\Csa\Csa;
use App\Integrations\Csa\Jobs\SyncOrderToCsaJob;
use App\Integrations\Csa\Support\CsaSettings;
use Shopper\Core\Events\Orders\OrderPaid;

final readonly class QueueCsaSyncOnOrderPaid
{
    public function __construct(private CsaSettings $settings) {}

    public function handle(OrderPaid $event): void
    {
        if (! Csa::enabled() || $this->settings->trigger() !== 'on_paid') {
            return;
        }

        $orderId = (int) ($event->order->id ?? 0);
        if ($orderId <= 0) {
            return;
        }

        SyncOrderToCsaJob::dispatch($orderId)->afterCommit();
    }
}
