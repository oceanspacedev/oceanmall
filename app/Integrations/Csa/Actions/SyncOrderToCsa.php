<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Actions;

use App\Integrations\Csa\Csa;
use App\Integrations\Csa\Exceptions\CsaApiException;
use App\Integrations\Csa\Exceptions\CsaNotConfiguredException;
use App\Integrations\Csa\Models\CsaSyncRecord;
use App\Integrations\Csa\Services\CsaClient;
use App\Integrations\Csa\Support\CsaPayloadBuilder;
use App\Integrations\Csa\Support\CsaSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Models\Order;
use Throwable;

/**
 * Idempotently posts an OceanMall order to CSA ERP (`bjual_x` or `bso_x` action:add).
 *
 * Protected by a per-order cache lock and a unique DB outbox row so concurrent
 * webhooks, retries, or manual staff clicks never duplicate a transaction in CSA.
 */
final readonly class SyncOrderToCsa
{
    public function __construct(
        private CsaSettings $settings,
        private CsaPayloadBuilder $builder,
        private CsaClient $client,
    ) {}

    public function handle(Order $order, ?string $apiType = null, bool $forceWhenDisabled = false): CsaSyncRecord
    {
        if (! $forceWhenDisabled && ! Csa::enabled()) {
            throw CsaNotConfiguredException::make('Integrasi CSA sedang nonaktif atau belum dikonfigurasi.');
        }

        if (! Csa::configured()) {
            throw CsaNotConfiguredException::make('CSA_BASE_URL dan CSA_SECRET_KEY belum diisi di .env.');
        }

        $lock = Cache::lock("csa.sync.order.{$order->id}", 30);

        if (! $lock->get()) {
            return CsaSyncRecord::query()->firstOrCreate(
                ['order_id' => $order->id, 'document_kind' => CsaSyncRecord::KIND_SALE],
                [
                    'api_type' => $apiType ?: $this->settings->apiType(),
                    'pos_reference' => (string) $order->number,
                    'status' => CsaSyncRecord::STATUS_PROCESSING,
                ],
            );
        }

        try {
            $order = $order->fresh() ?? $order;
            $resolvedApi = $apiType ?: $this->settings->apiType();

            $record = CsaSyncRecord::query()->firstOrCreate(
                ['order_id' => $order->id, 'document_kind' => CsaSyncRecord::KIND_SALE],
                [
                    'api_type' => $resolvedApi,
                    'pos_reference' => (string) $order->number,
                    'status' => CsaSyncRecord::STATUS_PENDING,
                ],
            );

            // Already posted: never post the same ctrxnum_pos / ccustpo twice.
            if ($record->isSynced() || $record->isCancelled()) {
                return $record;
            }

            if ($order->status === OrderStatus::Cancelled) {
                $record->forceFill([
                    'status' => CsaSyncRecord::STATUS_FAILED,
                    'last_error' => 'Pesanan sudah dibatalkan sehingga tidak dikirim ke CSA.',
                    'last_attempted_at' => now(),
                ])->save();

                return $record;
            }

            $activeApi = $apiType ?: ($record->csa_document_number ? $record->api_type : $this->settings->apiType());

            $record->forceFill([
                'api_type' => $activeApi,
                'status' => CsaSyncRecord::STATUS_PROCESSING,
                'last_action' => 'add',
                'attempts' => $record->attempts + 1,
                'last_attempted_at' => now(),
            ])->save();

            try {
                $payload = $this->builder->buildAddPayload($order, $activeApi);
            } catch (InvalidArgumentException $e) {
                $record->forceFill([
                    'status' => CsaSyncRecord::STATUS_FAILED,
                    'last_error' => $e->getMessage(),
                ])->save();

                throw $e;
            }

            $record->forceFill(['request_payload' => $payload])->save();

            try {
                $result = $this->client->send($activeApi, $payload);
                $onsuccess = $result['onsuccess'];

                $docNumber = $activeApi === CsaSyncRecord::API_BSO
                    ? trim((string) ($onsuccess['csonum'] ?? ''))
                    : trim((string) ($onsuccess['cconum'] ?? ''));

                $record->forceFill([
                    'status' => CsaSyncRecord::STATUS_SYNCED,
                    'csa_site_id' => $this->nullableString($onsuccess['csiteid'] ?? null),
                    'csa_customer_id' => $this->nullableString($onsuccess['ccusid'] ?? null),
                    'csa_customer_name' => $this->nullableString($onsuccess['ccusnam'] ?? null),
                    'csa_warehouse_id' => $this->nullableString($onsuccess['cwhseid'] ?? null),
                    'csa_document_number' => $docNumber !== '' ? $docNumber : null,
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

                Log::warning('CSA ERP order sync failed', [
                    'order_id' => $order->id,
                    'order_number' => $order->number,
                    'api_type' => $activeApi,
                    'http_status' => $e->httpStatus,
                    'retryable' => $e->retryable,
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
