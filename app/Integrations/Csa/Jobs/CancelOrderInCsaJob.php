<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Jobs;

use App\Integrations\Csa\Actions\CancelOrderInCsa;
use App\Integrations\Csa\Csa;
use App\Integrations\Csa\Exceptions\CsaApiException;
use App\Integrations\Csa\Exceptions\CsaNotConfiguredException;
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

    public function __construct(public readonly int $orderId) {}

    public function uniqueId(): string
    {
        return 'csa-cancel-order-'.$this->orderId;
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
            $cancel->handle($order);
        } catch (CsaNotConfiguredException) {
            return;
        } catch (CsaApiException $e) {
            if ($e->retryable) {
                throw $e;
            }
        }
    }
}
