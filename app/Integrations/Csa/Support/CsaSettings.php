<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Support;

use App\Integrations\Csa\Models\CsaSyncRecord;
use Illuminate\Support\Facades\Schema;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Setting;
use Throwable;

/**
 * Runtime CSA configurator: merges env/config defaults (`config/csa.php`) with
 * staff-managed overrides persisted in Shopper's `sh_settings` (`csa_settings`).
 *
 * Sensitive credentials (`CSA_BASE_URL`, `CSA_SECRET_KEY`) remain env-only;
 * operational mappings (mode, trigger, bank codes, warehouse codes, PPN, UOM,
 * shipping adjustment reason) are configurable right inside `/cpanel`.
 */
final class CsaSettings
{
    public const SETTING_KEY = 'csa_settings';

    /** @var array<string, mixed>|null */
    private ?array $memo = null;

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }

        $defaults = $this->defaults();
        $stored = $this->readStored();

        $merged = array_replace($defaults, $stored);
        $merged['bank_map'] = array_replace(
            is_array($defaults['bank_map']) ? $defaults['bank_map'] : [],
            is_array($stored['bank_map'] ?? null) ? $stored['bank_map'] : [],
        );
        $merged['warehouse_map'] = array_replace(
            is_array($defaults['warehouse_map']) ? $defaults['warehouse_map'] : [],
            is_array($stored['warehouse_map'] ?? null) ? $stored['warehouse_map'] : [],
        );

        return $this->memo = $merged;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function save(array $values): void
    {
        $sanitized = [
            'enabled' => (bool) ($values['enabled'] ?? true),
            'api_type' => in_array($values['api_type'] ?? '', [CsaSyncRecord::API_BJUAL, CsaSyncRecord::API_BSO], true)
                ? (string) $values['api_type']
                : CsaSyncRecord::API_BJUAL,
            'trigger' => in_array($values['trigger'] ?? '', ['on_created', 'on_paid', 'on_completed', 'manual'], true)
                ? (string) $values['trigger']
                : 'on_paid',
            'auto_cancel' => (bool) ($values['auto_cancel'] ?? true),
            'customer_mode' => in_array($values['customer_mode'] ?? '', ['context', 'fixed', 'email', 'phone'], true)
                ? (string) $values['customer_mode']
                : 'context',
            'default_customer_id' => trim((string) ($values['default_customer_id'] ?? '')),
            'default_warehouse_id' => trim((string) ($values['default_warehouse_id'] ?? '')),
            'default_bank_code' => trim((string) ($values['default_bank_code'] ?? '')),
            'doc_number_prefix' => trim((string) ($values['doc_number_prefix'] ?? '')),
            'default_uom' => trim((string) ($values['default_uom'] ?? '')),
            'ppn_percent' => ($values['ppn_percent'] === null || trim((string) $values['ppn_percent']) === '')
                ? null
                : (float) $values['ppn_percent'],
            'include_shipping' => (bool) ($values['include_shipping'] ?? true),
            'require_reason_code' => (bool) ($values['require_reason_code'] ?? true),
            'shipping_reason_code' => trim((string) ($values['shipping_reason_code'] ?? '')),
            'shipping_description' => trim((string) ($values['shipping_description'] ?? 'Ongkos Kirim')) ?: 'Ongkos Kirim',
            'other_fee_reason_code' => trim((string) ($values['other_fee_reason_code'] ?? '')),
            'other_fee_description' => trim((string) ($values['other_fee_description'] ?? 'Biaya Lainnya')) ?: 'Biaya Lainnya',
            'bank_map' => $this->cleanMap($values['bank_map'] ?? []),
            'warehouse_map' => $this->cleanMap($values['warehouse_map'] ?? []),
        ];

        Setting::query()->updateOrCreate(
            ['key' => self::SETTING_KEY],
            [
                'display_name' => 'CSA Settings',
                'value' => $sanitized,
                'locked' => true,
            ],
        );

        $this->flush();
    }

    public function flush(): void
    {
        $this->memo = null;
    }

    public function isEnabled(): bool
    {
        return (bool) ($this->all()['enabled'] ?? true);
    }

    public function apiType(): string
    {
        $type = (string) ($this->all()['api_type'] ?? CsaSyncRecord::API_BJUAL);

        return in_array($type, [CsaSyncRecord::API_BJUAL, CsaSyncRecord::API_BSO], true)
            ? $type
            : CsaSyncRecord::API_BJUAL;
    }

    public function trigger(): string
    {
        $trigger = (string) ($this->all()['trigger'] ?? 'on_paid');

        return in_array($trigger, ['on_created', 'on_paid', 'on_completed', 'manual'], true)
            ? $trigger
            : 'on_paid';
    }

    public function autoCancel(): bool
    {
        return (bool) ($this->all()['auto_cancel'] ?? true);
    }

    public function customerMode(): string
    {
        return (string) ($this->all()['customer_mode'] ?? 'context');
    }

    public function defaultCustomerId(): string
    {
        return trim((string) ($this->all()['default_customer_id'] ?? ''));
    }

    public function defaultWarehouseId(): string
    {
        return trim((string) ($this->all()['default_warehouse_id'] ?? ''));
    }

    public function defaultBankCode(): string
    {
        return trim((string) ($this->all()['default_bank_code'] ?? ''));
    }

    public function docNumberPrefix(): string
    {
        return trim((string) ($this->all()['doc_number_prefix'] ?? ''));
    }

    public function defaultUom(): string
    {
        return trim((string) ($this->all()['default_uom'] ?? ''));
    }

    public function requireReasonCode(): bool
    {
        return (bool) ($this->all()['require_reason_code'] ?? true);
    }

    public function paymentAmountAsString(): bool
    {
        return (bool) config('csa.payment_amount_as_string', false);
    }

    public function ppnPercent(): ?float
    {
        $value = $this->all()['ppn_percent'] ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    public function includeShipping(): bool
    {
        return (bool) ($this->all()['include_shipping'] ?? true);
    }

    public function shippingReasonCode(): string
    {
        return trim((string) ($this->all()['shipping_reason_code'] ?? ''));
    }

    public function shippingDescription(): string
    {
        return trim((string) ($this->all()['shipping_description'] ?? 'Ongkos Kirim')) ?: 'Ongkos Kirim';
    }

    public function otherFeeReasonCode(): string
    {
        return trim((string) ($this->all()['other_fee_reason_code'] ?? ''));
    }

    public function otherFeeDescription(): string
    {
        return trim((string) ($this->all()['other_fee_description'] ?? 'Biaya Lainnya')) ?: 'Biaya Lainnya';
    }

    public function resolveBankCode(?PaymentMethod $method): string
    {
        /** @var array<string, string> $map */
        $map = is_array($this->all()['bank_map'] ?? null) ? $this->all()['bank_map'] : [];

        if ($method instanceof PaymentMethod) {
            $slug = strtolower(trim((string) $method->slug));
            if ($slug !== '' && isset($map[$slug]) && trim($map[$slug]) !== '') {
                return trim($map[$slug]);
            }

            $meta = is_array($method->metadata)
                ? $method->metadata
                : (is_string($method->metadata) ? (json_decode($method->metadata, true) ?: []) : []);
            $channel = strtolower(trim((string) ($meta['channel_code'] ?? '')));

            if ($channel !== '' && isset($map[$channel]) && trim($map[$channel]) !== '') {
                return trim($map[$channel]);
            }
        }

        return $this->defaultBankCode();
    }

    public function resolveWarehouseCode(?Inventory $inventory): string
    {
        /** @var array<string, string> $map */
        $map = is_array($this->all()['warehouse_map'] ?? null) ? $this->all()['warehouse_map'] : [];

        if ($inventory instanceof Inventory) {
            $code = strtolower(trim((string) $inventory->code));
            if ($code !== '' && isset($map[$code]) && trim($map[$code]) !== '') {
                return trim($map[$code]);
            }

            $idKey = (string) $inventory->id;
            if (isset($map[$idKey]) && trim($map[$idKey]) !== '') {
                return trim($map[$idKey]);
            }
        }

        return $this->defaultWarehouseId();
    }

    /**
     * @return array<string, mixed>
     */
    private function defaults(): array
    {
        return [
            'enabled' => config('csa.enabled') !== false,
            'api_type' => (string) config('csa.api_type', CsaSyncRecord::API_BJUAL),
            'trigger' => (string) config('csa.trigger', 'on_paid'),
            'auto_cancel' => (bool) config('csa.auto_cancel', true),
            'customer_mode' => (string) config('csa.customer_mode', 'context'),
            'default_customer_id' => (string) config('csa.default_customer_id', ''),
            'default_warehouse_id' => (string) config('csa.default_warehouse_id', ''),
            'default_bank_code' => (string) config('csa.default_bank_code', ''),
            'doc_number_prefix' => (string) config('csa.doc_number_prefix', ''),
            'default_uom' => trim((string) config('csa.default_uom', 'PCS')),
            'ppn_percent' => config('csa.ppn_percent'),
            'include_shipping' => (bool) config('csa.include_shipping', true),
            'require_reason_code' => (bool) config('csa.require_reason_code', true),
            'shipping_reason_code' => (string) config('csa.shipping_reason_code', ''),
            'shipping_description' => (string) config('csa.shipping_description', 'Ongkos Kirim'),
            'other_fee_reason_code' => (string) config('csa.other_fee_reason_code', ''),
            'other_fee_description' => (string) config('csa.other_fee_description', 'Biaya Lainnya'),
            'bank_map' => $this->cleanMap(config('csa.bank_map', [])),
            'warehouse_map' => $this->cleanMap(config('csa.warehouse_map', [])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function readStored(): array
    {
        try {
            if (! Schema::hasTable(shopper_table('settings'))) {
                return [];
            }

            $setting = Setting::query()->where('key', self::SETTING_KEY)->first();

            return is_array($setting?->value) ? $setting->value : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return array<string, string>
     */
    private function cleanMap(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $clean = [];

        foreach ($raw as $key => $val) {
            $k = strtolower(trim((string) $key));
            $v = trim((string) $val);
            if ($k !== '' && $v !== '') {
                $clean[$k] = $v;
            }
        }

        return $clean;
    }
}
