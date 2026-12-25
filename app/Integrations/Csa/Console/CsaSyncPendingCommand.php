<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Console;

use App\Integrations\Csa\Actions\CancelOrderInCsa;
use App\Integrations\Csa\Actions\SyncOrderToCsa;
use App\Integrations\Csa\Csa;
use App\Integrations\Csa\Jobs\CancelOrderInCsaJob;
use App\Integrations\Csa\Jobs\SyncOrderToCsaJob;
use App\Integrations\Csa\Models\CsaSyncRecord;
use App\Integrations\Csa\Support\CsaSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Throwable;

final class CsaSyncPendingCommand extends Command
{
    protected $signature = 'csa:sync-pending
        {--order= : Sync one specific order number (e.g. ORD-0001)}
        {--limit=50 : Maximum orders to process per run}
        {--sync : Execute inline immediately instead of queueing}';

    protected $description = 'Retry failed/pending CSA ERP syncs and backfill eligible unsynced orders';

    public function handle(CsaSettings $settings, SyncOrderToCsa $syncAction, CancelOrderInCsa $cancelAction): int
    {
        if (! Csa::enabled()) {
            $this->info('CSA ERP integration is disabled or not configured; nothing to do.');

            return self::SUCCESS;
        }

        if (! Schema::hasTable('csa_sync_records')) {
            $this->warn('Table csa_sync_records does not exist. Run php artisan migrate first.');

            return self::FAILURE;
        }

        $inline = (bool) $this->option('sync');
        $singleNumber = trim((string) $this->option('order'));

        if ($singleNumber !== '') {
            $order = Order::query()->where('number', $singleNumber)->first();
            if (! $order instanceof Order) {
                $this->error("Order {$singleNumber} tidak ditemukan.");

                return self::FAILURE;
            }

            return $this->processOrder($order, $inline, $syncAction);
        }

        $limit = max(1, (int) $this->option('limit'));
        $dispatched = 0;

        // 1. Retry pending/failed cancellations first.
        $cancelRecords = CsaSyncRecord::query()
            ->whereIn('status', [CsaSyncRecord::STATUS_CANCEL_PENDING, CsaSyncRecord::STATUS_CANCEL_FAILED])
            ->whereNotNull('csa_document_number')
            ->limit($limit)
            ->get();

        foreach ($cancelRecords as $record) {
            if ($inline) {
                $order = Order::query()->find($record->order_id);
                if ($order instanceof Order) {
                    try {
                        $cancelAction->handle($order, $record);
                        $this->info("Cancelled in CSA: #{$record->pos_reference}");
                    } catch (Throwable $e) {
                        $this->error("Cancel failed #{$record->pos_reference}: {$e->getMessage()}");
                    }
                }
            } else {
                CancelOrderInCsaJob::dispatch((int) $record->order_id, (int) $record->id);
            }
            $dispatched++;
        }

        // 2. Retry pending, failed, and stale-processing sales.
        $staleCutoff = now()->subSeconds(CsaSyncRecord::STALE_PROCESSING_SECONDS);
        $failedOrderIds = CsaSyncRecord::query()
            ->where('document_kind', CsaSyncRecord::KIND_SALE)
            ->whereNull('csa_document_number')
            ->where(static function ($q) use ($staleCutoff): void {
                $q->whereIn('status', [CsaSyncRecord::STATUS_PENDING, CsaSyncRecord::STATUS_FAILED])
                    ->orWhere(static function ($stale) use ($staleCutoff): void {
                        $stale->where('status', CsaSyncRecord::STATUS_PROCESSING)
                            ->where(static function ($ts) use ($staleCutoff): void {
                                $ts->where('last_attempted_at', '<=', $staleCutoff)
                                    ->orWhere(static function ($fallback) use ($staleCutoff): void {
                                        $fallback->whereNull('last_attempted_at')
                                            ->where('updated_at', '<=', $staleCutoff);
                                    });
                            });
                    });
            })
            ->limit(max(0, $limit - $dispatched))
            ->pluck('order_id');

        foreach ($failedOrderIds as $orderId) {
            $order = Order::query()->find($orderId);
            if (! $order instanceof Order || $order->status === OrderStatus::Cancelled || $order->cancelled_at !== null) {
                continue;
            }

            $this->processOrder($order, $inline, $syncAction);
            $dispatched++;
        }

        // 3. Backfill eligible orders that have no CSA sale record yet.
        $trigger = $settings->trigger();
        $remaining = max(0, $limit - $dispatched);

        if ($remaining > 0 && in_array($trigger, ['on_created', 'on_paid', 'on_completed'], true)) {
            $query = Order::query()
                ->where('status', '!=', OrderStatus::Cancelled->value)
                // Archived since: still a sale that was called off.
                ->whereNull('cancelled_at')
                ->whereNotIn('id', CsaSyncRecord::query()->where('document_kind', CsaSyncRecord::KIND_SALE)->select('order_id'))
                ->orderBy('id')
                ->limit($remaining);

            if ($trigger === 'on_created') {
                // Only bso_x supports unpaid sales orders; bjual_x still requires paid orders.
                if ($settings->apiType() !== CsaSyncRecord::API_BSO) {
                    $query->whereIn('payment_status', [PaymentStatus::Paid->value, PaymentStatus::PartiallyRefunded->value]);
                }
            } else {
                $query->whereIn('payment_status', [PaymentStatus::Paid->value, PaymentStatus::PartiallyRefunded->value]);

                if ($trigger === 'on_completed') {
                    $query->where('status', OrderStatus::Completed->value);
                }
            }

            foreach ($query->get() as $order) {
                $this->processOrder($order, $inline, $syncAction);
                $dispatched++;
            }
        }

        $this->info(($inline ? 'Processed' : 'Queued')." {$dispatched} CSA sync job(s).");

        return self::SUCCESS;
    }

    private function processOrder(Order $order, bool $inline, SyncOrderToCsa $syncAction): int
    {
        if (! $inline) {
            SyncOrderToCsaJob::dispatch((int) $order->id);

            return self::SUCCESS;
        }

        try {
            $record = $syncAction->handle($order);
            $this->info("Synced #{$order->number} → CSA {$record->api_type} doc: {$record->csa_document_number}");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error("Failed #{$order->number}: {$e->getMessage()}");

            return self::FAILURE;
        }
    }
}
