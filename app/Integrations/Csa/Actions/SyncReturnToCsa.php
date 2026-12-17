<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Actions;

use App\Integrations\Csa\Csa;
use App\Integrations\Csa\Exceptions\CsaApiException;
use App\Integrations\Csa\Exceptions\CsaNotConfiguredException;
use App\Integrations\Csa\Models\CsaSyncRecord;
use App\Integrations\Csa\Services\CsaClient;
use App\Integrations\Csa\Support\CsaPayloadBuilder;
use App\Models\OrderReturnRequest;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Shopper\Core\Models\Order;
use Throwable;

/**
 * Posts an approved/restocked/refunded OrderReturnRequest to CSA ERP via
 * `bjual_x` `action:add` with negative `nqjual` (CSA spec page 4).
 *
 * Uses `document_kind = "rma-{id}"` and `pos_reference = "{order->number}-RMA-{id}"`
 * so multiple partial returns on one order are each tracked idempotently in
 * `csa_sync_records` without colliding with the original sale document.
 */
final readonly class SyncReturnToCsa
{
    public function __construct(
        private CsaPayloadBuilder $builder,
        private CsaClient $client,
    ) {}

    public function handle(OrderReturnRequest $returnRequest, bool $forceWhenDisabled = false): CsaSyncRecord
    {
        if (! $forceWhenDisabled && ! Csa::enabled()) {
            throw CsaNotConfiguredException::make('Integrasi CSA sedang nonaktif atau belum dikonfigurasi.');
        }

        if (! Csa::configured()) {
            throw CsaNotConfiguredException::make('CSA_BASE_URL dan CSA_SECRET_KEY belum diisi di .env.');
        }

        $eligibleStatuses = [
            OrderReturnRequest::STATUS_APPROVED,
            OrderReturnRequest::STATUS_RESTOCKED,
            OrderReturnRequest::STATUS_REFUNDED,
        ];

        if (! in_array((string) $returnRequest->status, $eligibleStatuses, true)) {
            throw new InvalidArgumentException("Retur #{$returnRequest->id} belum disetujui sehingga tidak dapat dikirim ke CSA.");
        }

        $order = Order::query()->findOrFail($returnRequest->order_id);
        $kind = 'rma-'.$returnRequest->id;
        $posRef = trim((string) $order->number).'-RMA-'.$returnRequest->id;

        $lock = Cache::lock("csa.sync.return.{$returnRequest->id}", 60);

        try {
            $lock->block(5);
        } catch (LockTimeoutException $e) {
            throw new CsaApiException(
                message: "Sinkronisasi retur CSA #{$returnRequest->id} sedang diproses oleh worker lain; coba lagi sebentar.",
                httpStatus: null,
                responsePayload: null,
                retryable: true,
                previous: $e,
            );
        }

        try {
            $record = CsaSyncRecord::query()->firstOrCreate(
                ['order_id' => $order->id, 'document_kind' => $kind],
                [
                    'api_type' => CsaSyncRecord::API_BJUAL,
                    'pos_reference' => $posRef,
                    'status' => CsaSyncRecord::STATUS_PENDING,
                ],
            );

            if ($record->isSynced() || $record->isCancelled()) {
                return $record;
            }

            $record->forceFill([
                'api_type' => CsaSyncRecord::API_BJUAL,
                'status' => CsaSyncRecord::STATUS_PROCESSING,
                'last_action' => 'add',
                'attempts' => $record->attempts + 1,
                'last_attempted_at' => now(),
            ])->save();

            try {
                $payload = $this->builder->buildBjualReturn($order, $returnRequest, $record->pos_reference);
            } catch (InvalidArgumentException $e) {
                $record->forceFill([
                    'status' => CsaSyncRecord::STATUS_FAILED,
                    'last_error' => $e->getMessage(),
                ])->save();

                throw $e;
            }

            $record->forceFill(['request_payload' => $payload])->save();

            try {
                $result = $this->client->send(CsaSyncRecord::API_BJUAL, $payload);
                $onsuccess = $result['onsuccess'];
                $docNumber = trim((string) ($onsuccess['cconum'] ?? ''));

                if ($docNumber === '') {
                    throw new CsaApiException(
                        message: 'CSA mengembalikan result=true untuk retur tetapi nomor dokumen (cconum) kosong.',
                        httpStatus: $result['http_status'],
                        responsePayload: $result['body'],
                        retryable: false,
                    );
                }

                $record->forceFill([
                    'status' => CsaSyncRecord::STATUS_SYNCED,
                    'csa_site_id' => $this->nullableString($onsuccess['csiteid'] ?? null),
                    'csa_customer_id' => $this->nullableString($onsuccess['ccusid'] ?? ($payload['bjualHeaderInfo']['ccusid'] ?? null)),
                    'csa_customer_name' => $this->nullableString($onsuccess['ccusnam'] ?? null),
                    'csa_warehouse_id' => $this->nullableString($onsuccess['cwhseid'] ?? null),
                    'csa_document_number' => $docNumber,
                    'last_http_status' => $result['http_status'],
                    'last_error' => null,
                    'response_payload' => $result['body'],
                    'synced_at' => now(),
                ])->save();

                return $record->refresh();
            } catch (CsaApiException $e) {
                $record->forceFill([
                    'status' => CsaSyncRecord::STATUS_FAILED,
                    'last_http_status' => $e->httpStatus,
                    'last_error' => $e->getMessage(),
                    'response_payload' => $e->responsePayload,
                ])->save();

                Log::warning('CSA ERP return sync failed', [
                    'order_id' => $order->id,
                    'return_request_id' => $returnRequest->id,
                    'http_status' => $e->httpStatus,
                    'error' => $e->getMessage(),
                ]);

                throw $e;
            } catch (Throwable $e) {
                $record->forceFill([
                    'status' => CsaSyncRecord::STATUS_FAILED,
                    'last_error' => $e->getMessage(),
                ])->save();

                throw $e;
            }
        } finally {
            $lock->release();
        }
    }

    private function nullableString(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed !== '' ? $trimmed : null;
    }
}
