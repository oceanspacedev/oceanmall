<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Support;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Integrations\Csa\Models\CsaSyncRecord;
use App\Models\OrderShipment;
use App\Shipping\ShipmentMetadata;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\Product;
use Shopper\Core\Models\ProductVariant;

/**
 * Builds spec-compliant JSON payloads for Complete Group's CSA Core API
 * (`bjual_x` and `bso_x`, actions `add` and `cancel`).
 *
 * Guarantees CSA's exact monetary crosscheck invariant on `bjual_x`:
 *   sum(paymentInfo[].namount) === sum(nhrgjua * nqjual - item.nrpdisc)
 *                                  - header.nrpdisc + nadj + nadj2
 */
final readonly class CsaPayloadBuilder
{
    public function __construct(private CsaSettings $settings) {}

    /**
     * @return array<string, mixed>
     */
    public function buildAddPayload(Order $order, ?string $apiType = null): array
    {
        $type = $apiType ?: $this->settings->apiType();

        return $type === CsaSyncRecord::API_BSO
            ? $this->buildBsoAdd($order)
            : $this->buildBjualAdd($order);
    }

    /**
     * @return array<string, mixed>
     */
    public function buildCancelPayload(CsaSyncRecord $record): array
    {
        if (! filled($record->csa_customer_id) || ! filled($record->csa_document_number) || ! filled($record->pos_reference)) {
            throw new InvalidArgumentException(
                'CSA cancel membutuhkan ccusid, nomor referensi POS, dan nomor dokumen CSA (cconum/csonum) dari hasil posting sebelumnya.',
            );
        }

        if ($record->api_type === CsaSyncRecord::API_BSO) {
            $poField = (string) config('csa.bso_cancel_po_field', 'custpo');

            return [
                'action' => 'cancel',
                'soHeaderInfo' => [
                    'ccusid' => (string) $record->csa_customer_id,
                    $poField => (string) $record->pos_reference,
                    'csonum' => (string) $record->csa_document_number,
                ],
            ];
        }

        return [
            'action' => 'cancel',
            'bjualHeaderInfo' => [
                'ccusid' => (string) $record->csa_customer_id,
                'ctrxnum_pos' => (string) $record->pos_reference,
                'cconum' => (string) $record->csa_document_number,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildBjualAdd(Order $order): array
    {
        $ctx = $this->prepareOrderContext($order);
        $bankCode = $this->settings->resolveBankCode($order->paymentMethod);

        if ($bankCode === '') {
            $methodLabel = $order->paymentMethod?->title ?? $order->paymentMethod?->slug ?? 'tanpa metode';

            throw new InvalidArgumentException(
                "Kode Bank CSA (cbnkid) untuk metode pembayaran '{$methodLabel}' belum diatur. Lengkapi mapping bank di cPanel → Integrasi CSA.",
            );
        }

        $header = [
            'ccusid' => $ctx['customer_id'],
            'cwhseid' => $ctx['warehouse_id'],
            'ctrxnum_pos' => $ctx['pos_reference'],
            'cconum' => $this->settings->docNumberPrefix(),
            'dcodate' => $ctx['trx_date'],
        ];

        if ($ctx['header_discount'] > 0) {
            $header['nrpdisc'] = $ctx['header_discount'];
        }

        $ppn = $this->settings->ppnPercent();
        if ($ppn !== null) {
            $header['npctppn'] = $ppn;
        }

        $header['cjlfoot1'] = $ctx['foot1'];
        $header['cjlfoot2'] = $ctx['foot2'];
        $header['cjlfoot3'] = $ctx['foot3'];
        $header['cshptoname'] = $ctx['ship_name'];
        $header['cshptoadr1'] = $ctx['ship_addr1'];
        $header['cshptoadr2'] = $ctx['ship_addr2'];
        $header['cshptokota'] = $ctx['ship_city'];
        $header['cshptoup'] = $ctx['ship_up'];

        if ($ctx['nadj'] !== 0) {
            $header['nadj'] = $ctx['nadj'];
            if ($ctx['creason'] !== '') {
                $header['creason'] = $ctx['creason'];
            }
            $header['cadjdesc'] = $ctx['cadjdesc'];
        }

        if ($ctx['nadj2'] !== 0) {
            $header['nadj2'] = $ctx['nadj2'];
            if ($ctx['creason2'] !== '') {
                $header['creason2'] = $ctx['creason2'];
            }
            $header['cadjdesc2'] = $ctx['cadjdesc2'];
        }

        // Exact CSA crosscheck invariant verification (spec page 4).
        $expectedPayment = $ctx['items_net'] - $ctx['header_discount'] + $ctx['nadj'] + $ctx['nadj2'];

        $paymentInfo = [
            [
                'nline' => 1,
                'cbnkid' => $bankCode,
                'ccrdnum' => '',
                'namount' => $expectedPayment,
                'namtchg' => 0,
            ],
        ];

        return [
            'action' => 'add',
            'bjualHeaderInfo' => $header,
            'paymentInfo' => $paymentInfo,
            'lineItemsInfo' => $ctx['line_items'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildBsoAdd(Order $order): array
    {
        $ctx = $this->prepareOrderContext($order);
        $ppn = $this->settings->ppnPercent() ?? 11.0;
        $prePpnAmount = $ppn > 0
            ? (int) round($ctx['items_net'] / (1 + ($ppn / 100)))
            : $ctx['items_net'];

        $header = [
            'csonum' => $this->settings->docNumberPrefix(),
            'dsodate' => $ctx['trx_date'],
            'ccusid' => $ctx['customer_id'],
            'cwhseid' => $ctx['warehouse_id'],
            'ccustpo' => $ctx['pos_reference'],
            'cremark' => $ctx['foot1'],
        ];

        if ($ctx['header_discount'] > 0) {
            $header['nrpdisc'] = $ctx['header_discount'];
        }

        $header['npctppn'] = $ppn;
        $header['namount'] = $prePpnAmount;
        $header['csofoot1'] = $ctx['foot1'];
        $header['csofoot2'] = $ctx['foot2'];
        $header['csofoot3'] = $ctx['foot3'];
        $header['cshptoname'] = $ctx['ship_name'];
        $header['cshptoadr1'] = $ctx['ship_addr1'];
        $header['cshptoadr2'] = $ctx['ship_addr2'];
        $header['cshptokota'] = $ctx['ship_city'];
        $header['cshptoup'] = $ctx['ship_up'];

        if ($ctx['nadj'] !== 0) {
            $header['nadj'] = $ctx['nadj'];
            if ($ctx['creason'] !== '') {
                $header['creason'] = $ctx['creason'];
            }
            $header['cadjdesc'] = $ctx['cadjdesc'];
        }

        if ($ctx['nadj2'] !== 0) {
            $header['nadj2'] = $ctx['nadj2'];
            if ($ctx['creason2'] !== '') {
                $header['creason2'] = $ctx['creason2'];
            }
            $header['cadjdesc2'] = $ctx['cadjdesc2'];
        }

        $payload = [
            'action' => 'add',
            'soHeaderInfo' => $header,
            'lineItemsInfo' => $ctx['line_items'],
        ];

        // On bso_x, paymentInfo is optional (only included when payment / DP exists).
        if ($order->payment_status === PaymentStatus::Paid) {
            $bankCode = $this->settings->resolveBankCode($order->paymentMethod);

            if ($bankCode === '') {
                $methodLabel = $order->paymentMethod?->title ?? $order->paymentMethod?->slug ?? 'tanpa metode';

                throw new InvalidArgumentException(
                    "Kode Bank CSA (cbnkid) untuk metode pembayaran '{$methodLabel}' belum diatur. Lengkapi mapping bank di cPanel → Integrasi CSA.",
                );
            }

            $expectedPayment = $ctx['items_net'] - $ctx['header_discount'] + $ctx['nadj'] + $ctx['nadj2'];

            $payload['paymentInfo'] = [
                [
                    'nline' => 1,
                    'cbnkid' => $bankCode,
                    'ccrdnum' => '',
                    'namount' => $expectedPayment,
                ],
            ];
        }

        return $payload;
    }

    /**
     * @return array{
     *     pos_reference: string,
     *     trx_date: string,
     *     customer_id: string,
     *     warehouse_id: string,
     *     items_net: int,
     *     header_discount: int,
     *     nadj: int,
     *     creason: string,
     *     cadjdesc: string,
     *     nadj2: int,
     *     creason2: string,
     *     cadjdesc2: string,
     *     foot1: string,
     *     foot2: string,
     *     foot3: string,
     *     ship_name: string,
     *     ship_addr1: string,
     *     ship_addr2: string,
     *     ship_city: string,
     *     ship_up: string,
     *     line_items: list<array<string, mixed>>
     * }
     */
    private function prepareOrderContext(Order $order): array
    {
        $order->loadMissing(['items', 'customer', 'shippingAddress', 'shippingOption.carrier', 'paymentMethod']);

        if ($order->items->isEmpty()) {
            throw new InvalidArgumentException("Order #{$order->number} tidak memiliki item untuk dikirim ke CSA.");
        }

        $uom = $this->settings->defaultUom();
        $lineItems = [];
        $itemsNet = 0;

        foreach ($order->items->values() as $idx => $item) {
            /** @var OrderItem $item */
            $qty = (int) $item->quantity;
            $unitPrice = (int) $item->unit_price_amount;
            $lineDisc = max(0, (int) ($item->discount_amount ?? 0));
            $gross = $unitPrice * $qty;
            $lineDisc = min($lineDisc, $gross);
            $itemsNet += ($gross - $lineDisc);

            $line = [
                'nline' => $idx + 1,
                'cstocode' => $this->resolveItemCode($item),
                'cstoname' => mb_substr(trim((string) $item->name), 0, 120),
                'csize' => $this->resolveItemBarcode($item),
                'nqjual' => $qty,
                'cuom' => $uom,
                'nhrgjua' => $unitPrice,
            ];

            if ($lineDisc > 0) {
                $line['nrpdisc'] = $lineDisc;
            }

            $lineItems[] = $line;
        }

        $shipments = OrderShipment::query()
            ->where('order_id', $order->id)
            ->with('inventory')
            ->orderBy('id')
            ->get();

        $shippingAmount = $this->resolveShippingAmount($order, $shipments, $itemsNet);
        $grandTotal = (int) ($order->price_amount ?? ($itemsNet + $shippingAmount));

        $includeShipping = $this->settings->includeShipping();
        $nadj = $includeShipping ? $shippingAmount : 0;
        $creason = $this->settings->shippingReasonCode();
        $cadjdesc = $this->settings->shippingDescription();

        $targetTotal = $includeShipping ? $grandTotal : max(0, $grandTotal - $shippingAmount);
        $delta = $targetTotal - ($itemsNet + $nadj);

        $headerDiscount = 0;
        $nadj2 = 0;

        if ($delta < 0) {
            $headerDiscount = abs($delta);
        } elseif ($delta > 0) {
            $nadj2 = $delta;
        }

        $primaryInventory = $shipments
            ->reject(static fn (OrderShipment $s): bool => strtolower((string) $s->status) === NormalizeShipmentStatus::CANCELLED)
            ->first()?->inventory
            ?? $shipments->first()?->inventory
            ?? Inventory::query()->where('is_default', true)->first();

        $date = Carbon::parse($order->paid_at ?? $order->created_at ?? now())
            ->timezone((string) config('app.timezone', 'Asia/Jakarta'));

        $address = $this->resolveShippingAddress($order);

        $invoiceRef = is_string($order->invoice_number) && trim($order->invoice_number) !== ''
            ? " / {$order->invoice_number}"
            : '';
        $carrierLabel = $shipments->pluck('carrier_name')->filter()->unique()->implode(', ')
            ?: ($order->shippingOption?->carrier?->name ?? '');
        $paymentLabel = $order->paymentMethod?->title ?? '';

        return [
            'pos_reference' => trim((string) $order->number),
            'trx_date' => $date->format('Ymd'),
            'customer_id' => $this->resolveCustomerId($order),
            'warehouse_id' => $this->settings->resolveWarehouseCode($primaryInventory),
            'items_net' => $itemsNet,
            'header_discount' => $headerDiscount,
            'nadj' => $nadj,
            'creason' => $creason,
            'cadjdesc' => $cadjdesc,
            'nadj2' => $nadj2,
            'creason2' => $this->settings->otherFeeReasonCode(),
            'cadjdesc2' => $this->settings->otherFeeDescription(),
            'foot1' => mb_substr("OceanMall #{$order->number}{$invoiceRef}", 0, 100),
            'foot2' => mb_substr(trim(implode(' | ', array_filter([$paymentLabel, $carrierLabel]))), 0, 100),
            'foot3' => mb_substr(trim((string) ($order->notes ?? '')), 0, 100),
            'ship_name' => $address['name'],
            'ship_addr1' => $address['addr1'],
            'ship_addr2' => $address['addr2'],
            'ship_city' => $address['city'],
            'ship_up' => $address['up'],
            'line_items' => $lineItems,
        ];
    }

    /**
     * @param  Collection<int, OrderShipment>  $shipments
     */
    private function resolveShippingAmount(Order $order, Collection $shipments, int $itemsNet): int
    {
        $liveShipments = $shipments->reject(
            static fn (OrderShipment $s): bool => strtolower(trim((string) $s->status)) === NormalizeShipmentStatus::CANCELLED
                || ShipmentMetadata::isSupersededByReship($s, $shipments),
        );

        $activeCost = (int) $liveShipments->sum(
            static fn (OrderShipment $s): int => ShipmentMetadata::effectiveCost($s, $shipments),
        );

        if ($liveShipments->isNotEmpty() && $activeCost > 0) {
            return $activeCost;
        }

        if ($order->shippingOption?->price !== null) {
            return max(0, (int) $order->shippingOption->price);
        }

        $fallbackShipmentsCost = (int) $shipments
            ->reject(static fn (OrderShipment $s): bool => ShipmentMetadata::isSupersededByReship($s, $shipments))
            ->sum('cost');

        if ($fallbackShipmentsCost > 0) {
            return $fallbackShipmentsCost;
        }

        return max(0, (int) ($order->price_amount ?? 0) - $itemsNet);
    }

    private function resolveCustomerId(Order $order): string
    {
        return match ($this->settings->customerMode()) {
            'fixed' => $this->settings->defaultCustomerId(),
            'email' => trim((string) ($order->customer?->email ?? '')) ?: $this->settings->defaultCustomerId(),
            'phone' => trim((string) ($order->shippingAddress?->phone ?? $order->customer?->phone_number ?? '')) ?: $this->settings->defaultCustomerId(),
            default => '', // Empty => CSA automatically resolves from SecretKey context.
        };
    }

    private function resolveItemCode(OrderItem $item): string
    {
        $sku = trim((string) ($item->sku ?? ''));
        if ($sku !== '') {
            return $sku;
        }

        $model = $this->loadItemProductModel($item);
        $modelSku = trim((string) ($model?->sku ?? ''));

        if ($modelSku !== '') {
            return $modelSku;
        }

        return 'PROD-'.$item->product_id;
    }

    private function resolveItemBarcode(OrderItem $item): string
    {
        $model = $this->loadItemProductModel($item);

        return trim((string) ($model?->barcode ?? ''));
    }

    private function loadItemProductModel(OrderItem $item): Product|ProductVariant|null
    {
        if (! $item->product_id) {
            return null;
        }

        if ($item->product_type === (new ProductVariant)->getMorphClass()) {
            return ProductVariant::query()->select(['id', 'sku', 'barcode'])->find($item->product_id);
        }

        return Product::query()->select(['id', 'sku', 'barcode'])->find($item->product_id);
    }

    /**
     * @return array{name: string, addr1: string, addr2: string, city: string, up: string}
     */
    private function resolveShippingAddress(Order $order): array
    {
        $addr = $order->shippingAddress;
        $meta = (array) data_get($order->metadata, 'shipping_address', []);

        $first = trim((string) ($addr?->first_name ?? $meta['first_name'] ?? $order->customer?->first_name ?? ''));
        $last = trim((string) ($addr?->last_name ?? $meta['last_name'] ?? $order->customer?->last_name ?? ''));
        $fullName = trim("{$first} {$last}") ?: trim((string) ($order->customer?->full_name ?? 'Customer OceanMall'));

        $street = trim((string) ($addr?->street_address ?? $meta['street_address'] ?? ''));
        $streetPlus = trim((string) ($addr?->street_address_plus ?? $meta['street_address_plus'] ?? ''));
        $city = trim((string) ($addr?->city ?? $meta['city'] ?? ''));
        $state = trim((string) ($addr?->state ?? $meta['state'] ?? ''));
        $postal = trim((string) ($addr?->postal_code ?? $meta['postal_code'] ?? ''));
        $phone = trim((string) ($addr?->phone ?? $meta['phone_number'] ?? $order->customer?->phone_number ?? ''));

        $addr2Parts = array_filter([$streetPlus, $state, $postal]);

        return [
            'name' => mb_substr($fullName, 0, 80),
            'addr1' => mb_substr($street, 0, 120),
            'addr2' => mb_substr(implode(', ', $addr2Parts), 0, 120),
            'city' => mb_substr($city, 0, 60),
            'up' => mb_substr(trim($fullName.($phone !== '' ? " ({$phone})" : '')), 0, 80),
        ];
    }
}
