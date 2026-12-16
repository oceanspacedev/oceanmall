<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Actions;

use App\Integrations\Csa\Models\CsaSyncRecord;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Manually reconciles an ambiguous CSA outbox record (for example after an HTTP
 * timeout where CSA already committed `action:add` and retries return duplicate
 * `ctrxnum_pos` / `ccustpo`). Storing the exact (ccusid, cconum/csonum) triple
 * restores normal synced state and enables future `action:cancel`.
 */
final readonly class ReconcileCsaRecord
{
    public function handle(
        CsaSyncRecord $record,
        string $csaCustomerId,
        string $csaDocumentNumber,
        ?string $csaSiteId = null,
        ?string $csaWarehouseId = null,
        ?string $csaCustomerName = null,
        ?string $apiType = null,
    ): CsaSyncRecord {
        $customerId = trim($csaCustomerId);
        $docNumber = trim($csaDocumentNumber);

        if ($customerId === '' || $docNumber === '') {
            throw new InvalidArgumentException('Kode Customer CSA (ccusid) dan Nomor Dokumen CSA (cconum/csonum) wajib diisi.');
        }

        $lockKey = $record->isReturn()
            ? "csa.sync.record.{$record->id}"
            : "csa.sync.order.{$record->order_id}";

        $lock = Cache::lock($lockKey, 30);
        $lock->block(5);

        try {
            $fresh = CsaSyncRecord::query()->findOrFail($record->id);

            if (! $fresh->canReconcile()) {
                throw new InvalidArgumentException('Record CSA ini sudah tersinkron atau dibatalkan sehingga tidak perlu rekonsiliasi manual.');
            }

            $resolvedApi = in_array($apiType, [CsaSyncRecord::API_BJUAL, CsaSyncRecord::API_BSO], true)
                ? $apiType
                : $fresh->api_type;

            $fresh->forceFill([
                'api_type' => $resolvedApi,
                'status' => CsaSyncRecord::STATUS_SYNCED,
                'csa_site_id' => $this->nullable($csaSiteId),
                'csa_customer_id' => $customerId,
                'csa_customer_name' => $this->nullable($csaCustomerName),
                'csa_warehouse_id' => $this->nullable($csaWarehouseId),
                'csa_document_number' => $docNumber,
                'last_action' => 'reconcile',
                'last_error' => null,
                'synced_at' => $fresh->synced_at ?? now(),
                'response_payload' => [
                    'reconciled_manually' => true,
                    'reconciled_at' => now()->toIso8601String(),
                    'onsuccess' => array_filter([
                        'csiteid' => $this->nullable($csaSiteId),
                        'ccusid' => $customerId,
                        'ccusnam' => $this->nullable($csaCustomerName),
                        'cwhseid' => $this->nullable($csaWarehouseId),
                        $resolvedApi === CsaSyncRecord::API_BSO ? 'csonum' : 'cconum' => $docNumber,
                    ], static fn (mixed $v): bool => $v !== null),
                ],
            ])->save();

            return $fresh->refresh();
        } finally {
            $lock->release();
        }
    }

    private function nullable(?string $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed !== '' ? $trimmed : null;
    }
}
