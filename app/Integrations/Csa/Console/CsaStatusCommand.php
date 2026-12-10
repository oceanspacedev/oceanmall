<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Console;

use App\Integrations\Csa\Csa;
use App\Integrations\Csa\Models\CsaSyncRecord;
use App\Integrations\Csa\Support\CsaSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Shopper\Core\Models\PaymentMethod;

final class CsaStatusCommand extends Command
{
    protected $signature = 'csa:status';

    protected $description = 'Inspect CSA ERP integration status, mappings, and outbox sync counts';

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
                ['Include Shipping in nadj', $settings->includeShipping() ? 'yes' : 'no'],
                ['Shipping Reason (creason)', $settings->shippingReasonCode() ?: '(empty)'],
                ['PPN %', $settings->ppnPercent() !== null ? (string) $settings->ppnPercent() : '(CSA default)'],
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

        if (Schema::hasTable('csa_sync_records')) {
            $counts = CsaSyncRecord::query()
                ->selectRaw('status, count(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status')
                ->all();

            $this->table(
                ['Sync Status', 'Count'],
                [
                    ['synced', (int) ($counts[CsaSyncRecord::STATUS_SYNCED] ?? 0)],
                    ['pending', (int) ($counts[CsaSyncRecord::STATUS_PENDING] ?? 0)],
                    ['failed', (int) ($counts[CsaSyncRecord::STATUS_FAILED] ?? 0)],
                    ['cancel_failed', (int) ($counts[CsaSyncRecord::STATUS_CANCEL_FAILED] ?? 0)],
                    ['cancelled', (int) ($counts[CsaSyncRecord::STATUS_CANCELLED] ?? 0)],
                ],
            );
        }

        return self::SUCCESS;
    }
}
