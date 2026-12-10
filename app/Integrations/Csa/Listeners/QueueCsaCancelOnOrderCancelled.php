<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Listeners;

use App\Integrations\Csa\Csa;
use App\Integrations\Csa\Jobs\CancelOrderInCsaJob;
use App\Integrations\Csa\Models\CsaSyncRecord;
use App\Integrations\Csa\Support\CsaSettings;
use Shopper\Core\Events\Orders\OrderCancelled;

final readonly class QueueCsaCancelOnOrderCancelled
{
    public function __construct(private CsaSettings $settings) {}

    public function handle(OrderCancelled $event): void
    {
        if (! Csa::configured() || ! $this->settings->autoCancel()) {
            return;
        }

        $orderId = (int) ($event->order->id ?? 0);
        if ($orderId <= 0) {
            return;
        }

        $hasRecord = CsaSyncRecord::query()
            ->where('order_id', $orderId)
            ->where('document_kind', CsaSyncRecord::KIND_SALE)
            ->whereNotIn('status', [CsaSyncRecord::STATUS_CANCELLED])
            ->exists();

        if (! $hasRecord) {
            return;
        }

        CancelOrderInCsaJob::dispatch($orderId)->afterCommit();
    }
}
