<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Jobs;

use App\Integrations\Csa\Actions\CancelOrderInCsa;
use App\Integrations\Csa\Csa;
use App\Integrations\Csa\Exceptions\CsaApiException;
use App\Integrations\Csa\Exceptions\CsaNotConfiguredException;
use App\Integrations\Csa\Models\CsaSyncRecord;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Shopper\Core\Models\Order;

final class CancelOrderInCsaJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly int $orderId,
        public readonly ?int $recordId = null,
    ) {}

    public function uniqueId(): string
    {
        return $this->recordId !== null
            ? 'csa-cancel-record-'.$this->recordId
            : 'csa-cancel-order-'.$this->orderId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 300, 900];
    }

    public function handle(CancelOrderInCsa $cancel): void
    {
        if (! Csa::configured()) {
            return;
        }

        $order = Order::query()->find($this->orderId);

        if (! $order instanceof Order) {
            return;
        }

        try {
            $target = $this->recordId !== null
                ? CsaSyncRecord::query()->find($this->recordId)
                : null;
            $cancel->handle($order, $target);
        } catch (CsaNotConfiguredException) {
            return;
        } catch (CsaApiException $e) {
            if ($e->retryable) {
                throw $e;
            }
        }
    }
}
