<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Console;

use App\Integrations\Csa\Csa;
use App\Integrations\Csa\Models\CsaSyncRecord;
use App\Integrations\Csa\Support\CsaSettings;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Shopper\Core\Models\PaymentMethod;

final class CsaStatusCommand extends Command
{
    protected $signature = 'csa:status';

    protected $description = 'Inspect CSA ERP integration status, mappings, readiness warnings, and outbox sync counts';

    public function handle(CsaSettings $settings): int
    {
        $this->table(
            ['Setting', 'Value'],
            [
                ['Configured (URL + SecretKey)', Csa::configured() ? 'yes' : 'no'],
                ['Enabled', Csa::enabled() ? 'yes' : 'no'],
                ['Base URL', Csa::baseUrl() !== '' ? Csa::baseUrl() : '(empty)'],
                ['API Mode', $settings->apiType()],
                ['Auto Trigger', $settings->trigger()],
                ['Auto Cancel on OrderCancelled', $settings->autoCancel() ? 'yes' : 'no'],
                ['Customer Mode (ccusid)', $settings->customerMode().($settings->defaultCustomerId() !== '' ? " ({$settings->defaultCustomerId()})" : ' (SecretKey context)')],
                ['Default Bank Code (cbnkid)', $settings->defaultBankCode() ?: '(empty)'],
                ['Default UOM (cuom)', $settings->defaultUom() !== '' ? $settings->defaultUom() : '(empty: CSA Master Item on bso_x)'],
                ['Include Shipping in nadj', $settings->includeShipping() ? 'yes' : 'no'],
                ['Require Reason Code (creason)', $settings->requireReasonCode() ? 'yes' : 'no'],
                ['Shipping Reason (creason)', $settings->shippingReasonCode() ?: '(empty)'],
                ['Other Fee Reason (creason2)', $settings->otherFeeReasonCode() ?: '(empty)'],
                ['PPN %', $settings->ppnPercent() !== null ? (string) $settings->ppnPercent() : '(CSA default / order tax)'],
                ['Payment Amount Format', $settings->paymentAmountAsString() ? 'string' : 'numeric'],
                ['bso_x Cancel PO Field', (string) config('csa.bso_cancel_po_field', 'custpo')],
            ],
        );

        $unmappedMethods = PaymentMethod::query()
            ->where('is_enabled', true)
            ->orderBy('id')
            ->get()
            ->filter(static fn (PaymentMethod $m): bool => $settings->resolveBankCode($m) === '')
            ->pluck('slug')
            ->all();

        if ($unmappedMethods !== []) {
            $this->warn('Enabled payment methods without CSA bank code (cbnkid): '.implode(', ', $unmappedMethods));
        }

        if ($settings->includeShipping() && $settings->requireReasonCode() && $settings->shippingReasonCode() === '') {
            $this->warn('Shipping is included in nadj, but Shipping Reason Code (creason) is empty. Set creason or disable include_shipping before live sync.');
        }

        if ($settings->apiType() === CsaSyncRecord::API_BJUAL && $settings->defaultUom() === '') {
            $this->warn('API mode is bjual_x, which requires Default UOM (cuom). Set default_uom (e.g. PCS or GR).');
        }

        if (Schema::hasTable(shopper_table('products'))) {
            $missingProdSku = Product::query()
                ->where('is_visible', true)
                ->where('type', '!=', 'variant')
                ->where(static fn ($q) => $q->whereNull('sku')->orWhere('sku', ''))
                ->count();
            $missingVarSku = Schema::hasTable(shopper_table('product_variants'))
                ? ProductVariant::query()->where(static fn ($q) => $q->whereNull('sku')->orWhere('sku', ''))->count()
                : 0;

            if ($missingProdSku > 0 || $missingVarSku > 0) {
                $this->warn("Items missing SKU (cstocode): {$missingProdSku} product(s), {$missingVarSku} variant(s).");
            }
        }

        if (Schema::hasTable('csa_sync_records')) {
            $counts = CsaSyncRecord::query()
                ->selectRaw('status, count(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status')
                ->all();

            $staleCutoff = now()->subSeconds(CsaSyncRecord::STALE_PROCESSING_SECONDS);
            $staleProcessing = CsaSyncRecord::query()
                ->where('status', CsaSyncRecord::STATUS_PROCESSING)
                ->whereNull('csa_document_number')
                ->where(static function ($q) use ($staleCutoff): void {
                    $q->where('last_attempted_at', '<=', $staleCutoff)
                        ->orWhere(static fn ($fb) => $fb->whereNull('last_attempted_at')->where('updated_at', '<=', $staleCutoff));
                })
                ->count();

            $this->table(
                ['Sync Status', 'Count'],
                [
                    ['synced', (int) ($counts[CsaSyncRecord::STATUS_SYNCED] ?? 0)],
                    ['pending', (int) ($counts[CsaSyncRecord::STATUS_PENDING] ?? 0)],
                    ['processing (stale)', ((int) ($counts[CsaSyncRecord::STATUS_PROCESSING] ?? 0))." ({$staleProcessing})"],
                    ['cancel_pending', (int) ($counts[CsaSyncRecord::STATUS_CANCEL_PENDING] ?? 0)],
                    ['failed', (int) ($counts[CsaSyncRecord::STATUS_FAILED] ?? 0)],
                    ['cancel_failed', (int) ($counts[CsaSyncRecord::STATUS_CANCEL_FAILED] ?? 0)],
                    ['cancelled', (int) ($counts[CsaSyncRecord::STATUS_CANCELLED] ?? 0)],
                ],
            );
        }

        return self::SUCCESS;
    }
}
