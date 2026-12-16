<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Listeners;

use App\Integrations\Csa\Csa;
use App\Integrations\Csa\Jobs\SyncOrderToCsaJob;
use App\Integrations\Csa\Models\CsaSyncRecord;
use App\Integrations\Csa\Support\CsaSettings;
use Shopper\Core\Events\Orders\OrderCreated;

/**
 * Queues a CSA `bso_x` Sales Order when the operator configures trigger=`on_created`
 * (useful for COD / pre-payment warehouse fulfillment in CSA). Ignored for `bjual_x`
 * because direct sales require settled paymentInfo.
 */
final readonly class QueueCsaSyncOnOrderCreated
{
    public function __construct(private CsaSettings $settings) {}

    public function handle(OrderCreated $event): void
    {
        if (! Csa::enabled()
            || $this->settings->trigger() !== 'on_created'
            || $this->settings->apiType() !== CsaSyncRecord::API_BSO
        ) {
            return;
        }

        $orderId = (int) ($event->order->id ?? 0);
        if ($orderId <= 0) {
            return;
        }

        SyncOrderToCsaJob::dispatch($orderId)->afterCommit();
    }
}
