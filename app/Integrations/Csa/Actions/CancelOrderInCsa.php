<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Actions;

use App\Integrations\Csa\Csa;
use App\Integrations\Csa\Exceptions\CsaApiException;
use App\Integrations\Csa\Exceptions\CsaNotConfiguredException;
use App\Integrations\Csa\Models\CsaSyncRecord;
use App\Integrations\Csa\Services\CsaClient;
use App\Integrations\Csa\Support\CsaPayloadBuilder;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Shopper\Core\Models\Order;
use Throwable;

/**
 * Cancels a previously posted CSA document (`bjual_x` or `bso_x` action:cancel)
 * using the exact (ccusid, pos_reference, cconum/csonum) triple stored on add.
 *
 * Always acquires the per-order sync lock BEFORE checking `canCancel()` so a
 * concurrent `SyncOrderToCsa` HTTP call in flight finishes first and is never
 * bypassed by an early local cancellation.
 */
final readonly class CancelOrderInCsa
{
    public function __construct(
        private CsaPayloadBuilder $builder,
        private CsaClient $client,
    ) {}

    public function handle(Order $order, ?CsaSyncRecord $targetRecord = null): ?CsaSyncRecord
    {
        $lockKey = $targetRecord instanceof CsaSyncRecord && $targetRecord->isReturn()
            ? "csa.sync.record.{$targetRecord->id}"
            : "csa.sync.order.{$order->id}";

        $lock = Cache::lock($lockKey, 60);

        try {
            $lock->block(5);
        } catch (LockTimeoutException $e) {
            throw new CsaApiException(
                message: "Pembatalan CSA untuk pesanan #{$order->number} menunggu proses sinkronisasi lain selesai; akan dicoba ulang.",
                httpStatus: null,
                responsePayload: null,
                retryable: true,
                previous: $e,
            );
        }

        try {
            $record = $targetRecord instanceof CsaSyncRecord
                ? CsaSyncRecord::query()->find($targetRecord->id)
                : CsaSyncRecord::query()
                    ->where('order_id', $order->id)
                    ->where('document_kind', CsaSyncRecord::KIND_SALE)
                    ->first();

            if (! $record instanceof CsaSyncRecord) {
                return null;
            }

            if ($record->isCancelled()) {
                return $record;
            }

            // Never posted to CSA (verified under the per-order lock): mark
            // cancelled locally with no API call.
            if (! $record->canCancel()) {
                $record->forceFill([
                    'status' => CsaSyncRecord::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'last_error' => null,
                ])->save();

                return $record->refresh();
            }

            if (! Csa::configured()) {
                throw CsaNotConfiguredException::make('CSA_BASE_URL dan CSA_SECRET_KEY belum diisi di .env.');
            }

            $payload = $this->builder->buildCancelPayload($record);

            $record->forceFill([
                'status' => CsaSyncRecord::STATUS_CANCEL_PENDING,
                'last_action' => 'cancel',
                'attempts' => $record->attempts + 1,
                'last_attempted_at' => now(),
                'request_payload' => $payload,
            ])->save();

            try {
                $result = $this->client->send($record->api_type, $payload);

                $record->forceFill([
                    'status' => CsaSyncRecord::STATUS_CANCELLED,
                    'last_http_status' => $result['http_status'],
                    'last_error' => null,
                    'response_payload' => $result['body'],
                    'cancelled_at' => now(),
                ])->save();

                return $record->refresh();
            } catch (CsaApiException $e) {
                $record->forceFill([
                    'status' => CsaSyncRecord::STATUS_CANCEL_FAILED,
                    'last_http_status' => $e->httpStatus,
                    'last_error' => $e->getMessage(),
                    'response_payload' => $e->responsePayload,
                ])->save();

                Log::warning('CSA ERP order cancel failed', [
                    'order_id' => $order->id,
                    'order_number' => $order->number,
                    'api_type' => $record->api_type,
                    'csa_document_number' => $record->csa_document_number,
                    'http_status' => $e->httpStatus,
                    'retryable' => $e->retryable,
                    'error' => $e->getMessage(),
                ]);

                throw $e;
            } catch (Throwable $e) {
                $record->forceFill([
                    'status' => CsaSyncRecord::STATUS_CANCEL_FAILED,
                    'last_error' => $e->getMessage(),
                ])->save();

                throw $e;
            }
        } finally {
            $lock->release();
        }
    }
}
