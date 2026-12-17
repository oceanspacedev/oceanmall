<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Support;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Integrations\Csa\Models\CsaSyncRecord;
use App\Models\OrderReturnRequest;
use App\Models\OrderShipment;
use App\Shipping\ShipmentMetadata;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\Product;
use Shopper\Core\Models\ProductVariant;

/**
 * Builds spec-compliant JSON payloads for Complete Group's CSA Core API
 * (`bjual_x` and `bso_x`, actions `add` and `cancel`, plus `bjual_x` returns
 * with negative `nqjual` per spec page 4).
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
    public function buildAddPayload(Order $order, ?string $apiType = null, ?string $posReference = null): array
    {
        $type = $apiType ?: $this->settings->apiType();

        return $type === CsaSyncRecord::API_BSO
            ? $this->buildBsoAdd($order, $posReference)
            : $this->buildBjualAdd($order, $posReference);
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
    public function buildBjualAdd(Order $order, ?string $posReference = null): array
    {
        $ctx = $this->prepareOrderContext($order, requireUom: true, posReference: $posReference);
        $this->assertReasonCodes($ctx);
        $bankCode = $this->requireBankCode($order);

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
                'namount' => $this->formatPaymentAmount($expectedPayment),
                'namtchg' => $this->formatPaymentAmount(0),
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
    public function buildBsoAdd(Order $order, ?string $posReference = null): array
    {
        $ctx = $this->prepareOrderContext($order, requireUom: false, posReference: $posReference);
        $this->assertReasonCodes($ctx);
        $ppn = $this->resolveEffectivePpnPercent($order);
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
            $bankCode = $this->requireBankCode($order);
            $expectedPayment = $ctx['items_net'] - $ctx['header_discount'] + $ctx['nadj'] + $ctx['nadj2'];

            $payload['paymentInfo'] = [
                [
                    'nline' => 1,
                    'cbnkid' => $bankCode,
                    'ccrdnum' => '',
                    'namount' => $this->formatPaymentAmount($expectedPayment),
                ],
            ];
        }

        return $payload;
    }

    /**
     * Builds a `bjual_x` sales return payload using negative `nqjual` per CSA
     * spec page 4 ("qty jual. Jika minus, ini adalah retur penjualan.").
     *
     * Net tax-inclusive unit value is placed in `nhrgjua` without `nrpdisc` so
     * CSA's crosscheck (`sum(nhrgjua * (-qty)) === paymentInfo[].namount`) is
     * exact and free of negative-discount sign ambiguity.
     *
     * @return array<string, mixed>
     */
    public function buildBjualReturn(Order $order, OrderReturnRequest $returnRequest, ?string $posReference = null): array
    {
        if ((int) $returnRequest->order_id !== (int) $order->id) {
            throw new InvalidArgumentException("Retur #{$returnRequest->id} tidak termasuk dalam pesanan #{$order->number}.");
        }

        $order->loadMissing(['items', 'customer', 'shippingAddress', 'paymentMethod']);
        $uom = $this->settings->defaultUom();
        if ($uom === '') {
            throw new InvalidArgumentException('Satuan default CSA (cuom) wajib diisi untuk posting retur bjual_x.');
        }

        $bankCode = $this->requireBankCode($order);
        $taxExclusive = $this->isOrderTaxExclusive($order);
        $itemTaxById = $taxExclusive ? $this->allocateExclusiveItemTax($order) : [];
        $orderItemsById = $order->items->keyBy('id');

        $rawReturnItems = is_array($returnRequest->items) ? $returnRequest->items : [];
        $lineItems = [];
        $returnNetTotal = 0;

        foreach ($rawReturnItems as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $itemId = (int) ($entry['order_item_id'] ?? 0);
            $returnQty = (int) ($entry['qty'] ?? 0);
            if ($itemId <= 0 || $returnQty <= 0) {
                continue;
            }

            /** @var OrderItem|null $orderItem */
            $orderItem = $orderItemsById->get($itemId);
            if (! $orderItem instanceof OrderItem) {
                continue;
            }

            $origQty = max(1, (int) $orderItem->quantity);
            $origGross = (int) $orderItem->unit_price_amount * $origQty;
            $origDisc = min(max(0, (int) ($orderItem->discount_amount ?? 0)), $origGross);
            $origNetTaxIncl = ($origGross - $origDisc) + ($itemTaxById[$orderItem->id] ?? 0);

            $netUnitPrice = (int) round($origNetTaxIncl / $origQty);
            $returnNetTotal -= ($netUnitPrice * $returnQty);

            $lineItems[] = [
                'nline' => count($lineItems) + 1,
                'cstocode' => $this->resolveItemCode($orderItem),
                'cstoname' => mb_substr(trim((string) $orderItem->name), 0, 120),
                'csize' => $this->resolveItemBarcode($orderItem),
                'nqjual' => -$returnQty,
                'cuom' => $uom,
                'nhrgjua' => $netUnitPrice,
            ];
        }

        if ($lineItems === []) {
            throw new InvalidArgumentException("Retur #{$returnRequest->id} tidak memiliki item valid untuk dikirim ke CSA.");
        }

        $restockInventory = $returnRequest->restock_inventory_id
            ? Inventory::query()->find($returnRequest->restock_inventory_id)
            : null;
        if (! $restockInventory instanceof Inventory) {
            $shipments = OrderShipment::query()->where('order_id', $order->id)->with('inventory')->orderBy('id')->get();
            $restockInventory = $shipments
                ->reject(static fn (OrderShipment $s): bool => strtolower((string) $s->status) === NormalizeShipmentStatus::CANCELLED)
                ->first()?->inventory
                ?? Inventory::query()->where('is_default', true)->first();
        }

        $date = Carbon::parse($returnRequest->restocked_at ?? $returnRequest->reviewed_at ?? $returnRequest->created_at ?? now())
            ->timezone((string) config('app.timezone', 'Asia/Jakarta'));
        $address = $this->resolveShippingAddress($order);

        $resolvedPosRef = ($posReference !== null && trim($posReference) !== '')
            ? trim($posReference)
            : trim((string) $order->number).'-RMA-'.$returnRequest->id;

        $header = [
            'ccusid' => $this->resolveCustomerId($order),
            'cwhseid' => $this->settings->resolveWarehouseCode($restockInventory),
            'ctrxnum_pos' => $resolvedPosRef,
            'cconum' => $this->settings->docNumberPrefix(),
            'dcodate' => $date->format('Ymd'),
        ];

        $ppn = $this->settings->ppnPercent();
        if ($ppn !== null) {
            $header['npctppn'] = $ppn;
        }

        $header['cjlfoot1'] = mb_substr("Retur RMA #{$returnRequest->id} / OceanMall #{$order->number}", 0, 100);
        $header['cjlfoot2'] = mb_substr('Alasan: '.trim((string) $returnRequest->reason), 0, 100);
        $header['cjlfoot3'] = mb_substr(trim((string) ($returnRequest->resolution_notes ?? $returnRequest->description ?? '')), 0, 100);
        $header['cshptoname'] = $address['name'];
        $header['cshptoadr1'] = $address['addr1'];
        $header['cshptoadr2'] = $address['addr2'];
        $header['cshptokota'] = $address['city'];
        $header['cshptoup'] = $address['up'];

        return [
            'action' => 'add',
            'bjualHeaderInfo' => $header,
            'paymentInfo' => [
                [
                    'nline' => 1,
                    'cbnkid' => $bankCode,
                    'ccrdnum' => '',
                    'namount' => $this->formatPaymentAmount($returnNetTotal),
                    'namtchg' => $this->formatPaymentAmount(0),
                ],
            ],
            'lineItemsInfo' => $lineItems,
        ];
    }

    /**
     * Returns distinct mapped CSA warehouse codes (or inventory codes when unmapped)
     * across active shipments of an order; > 1 indicates a split-warehouse order.
     *
     * @return list<string>
     */
    public function splitWarehouseCodes(Order $order): array
    {
        $shipments = OrderShipment::query()
            ->where('order_id', $order->id)
            ->with('inventory')
            ->orderBy('id')
            ->get()
            ->reject(static fn (OrderShipment $s): bool => strtolower((string) $s->status) === NormalizeShipmentStatus::CANCELLED);

        return $shipments
            ->map(function (OrderShipment $s): string {
                $mapped = $this->settings->resolveWarehouseCode($s->inventory);

                return $mapped !== '' ? $mapped : (string) ($s->inventory?->name ?? $s->inventory?->code ?? "WH#{$s->inventory_id}");
            })
            ->filter(static fn (string $v): bool => $v !== '')
            ->unique()
            ->values()
            ->all();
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
     *     line_items: list<array<string, mixed>>,
     *     split_warehouses: list<string>
     * }
     */
    private function prepareOrderContext(Order $order, bool $requireUom, ?string $posReference = null): array
    {
        $order->loadMissing(['items', 'customer', 'shippingAddress', 'shippingOption.carrier', 'paymentMethod']);

        if ($order->items->isEmpty()) {
            throw new InvalidArgumentException("Order #{$order->number} tidak memiliki item untuk dikirim ke CSA.");
        }

        $uom = $this->settings->defaultUom();
        if ($requireUom && $uom === '') {
            throw new InvalidArgumentException(
                'Satuan Default CSA (cuom) wajib diisi untuk mode bjual_x (mis. PCS atau GR). Atur di cPanel → Integrasi CSA.',
            );
        }

        $taxExclusive = $this->isOrderTaxExclusive($order);
        $itemTaxById = $taxExclusive ? $this->allocateExclusiveItemTax($order) : [];

        $lineItems = [];
        $itemsNet = 0;

        foreach ($order->items->values() as $idx => $item) {
            /** @var OrderItem $item */
            $qty = (int) $item->quantity;
            $unitPrice = (int) $item->unit_price_amount;
            $lineDisc = max(0, (int) ($item->discount_amount ?? 0));
            $gross = $unitPrice * $qty;
            $lineDisc = min($lineDisc, $gross);

            // CSA spec pages 2, 5 & 9: nhrgjua and nrpdisc MUST be tax-inclusive.
            // If an order was placed under a tax-exclusive zone, gross up the line
            // using its exact stored tax so PPN is included in line pricing and
            // never leaks into untaxed `nadj2`.
            $addedTax = $itemTaxById[$item->id] ?? 0;
            if ($addedTax > 0 && $qty > 0) {
                $targetLineNet = ($gross - $lineDisc) + $addedTax;
                $unitPrice = (int) ceil(($gross + $addedTax) / $qty);
                $lineDisc = max(0, ($unitPrice * $qty) - $targetLineNet);
                $itemsNet += $targetLineNet;
            } else {
                $itemsNet += ($gross - $lineDisc);
            }

            $line = [
                'nline' => $idx + 1,
                'cstocode' => $this->resolveItemCode($item),
                'cstoname' => mb_substr(trim((string) $item->name), 0, 120),
                'csize' => $this->resolveItemBarcode($item),
                'nqjual' => $qty,
            ];

            // On bjual_x `cuom` is always sent (required); on bso_x omitting it lets CSA use Master Item UOM.
            if ($uom !== '') {
                $line['cuom'] = $uom;
            }

            $line['nhrgjua'] = $unitPrice;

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

        $activeShipments = $shipments
            ->reject(static fn (OrderShipment $s): bool => strtolower((string) $s->status) === NormalizeShipmentStatus::CANCELLED);

        $primaryInventory = $activeShipments->first()?->inventory
            ?? $shipments->first()?->inventory
            ?? Inventory::query()->where('is_default', true)->first();

        $splitWarehouses = $activeShipments
            ->map(function (OrderShipment $s): string {
                $mapped = $this->settings->resolveWarehouseCode($s->inventory);

                return $mapped !== '' ? $mapped : (string) ($s->inventory?->name ?? $s->inventory?->code ?? "WH#{$s->inventory_id}");
            })
            ->filter(static fn (string $v): bool => $v !== '')
            ->unique()
            ->values()
            ->all();

        if (count($splitWarehouses) > 1) {
            Log::warning('CSA payload built for multi-warehouse split shipment; CSA header accepts one cwhseid', [
                'order_id' => $order->id,
                'order_number' => $order->number,
                'primary_warehouse' => $this->settings->resolveWarehouseCode($primaryInventory),
                'warehouses' => $splitWarehouses,
            ]);
        }

        $date = Carbon::parse($order->paid_at ?? $order->created_at ?? now())
            ->timezone((string) config('app.timezone', 'Asia/Jakarta'));

        $address = $this->resolveShippingAddress($order);

        $invoiceRef = is_string($order->invoice_number) && trim($order->invoice_number) !== ''
            ? " / {$order->invoice_number}"
            : '';
        $carrierLabel = $shipments->pluck('carrier_name')->filter()->unique()->implode(', ')
            ?: ($order->shippingOption?->carrier?->name ?? '');
        $paymentLabel = $order->paymentMethod?->title ?? '';

        $foot3Base = trim((string) ($order->notes ?? ''));
        if (count($splitWarehouses) > 1) {
            $splitTag = 'Split WH: '.implode(', ', $splitWarehouses);
            $foot3Base = $foot3Base !== '' ? "{$splitTag} | {$foot3Base}" : $splitTag;
        }

        return [
            'pos_reference' => ($posReference !== null && trim($posReference) !== '') ? trim($posReference) : trim((string) $order->number),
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
            'foot3' => mb_substr($foot3Base, 0, 100),
            'ship_name' => $address['name'],
            'ship_addr1' => $address['addr1'],
            'ship_addr2' => $address['addr2'],
            'ship_city' => $address['city'],
            'ship_up' => $address['up'],
            'line_items' => $lineItems,
            'split_warehouses' => $splitWarehouses,
        ];
    }

    /**
     * @param  array{nadj: int, creason: string, nadj2: int, creason2: string}  $ctx
     */
    private function assertReasonCodes(array $ctx): void
    {
        if (! $this->settings->requireReasonCode()) {
            return;
        }

        if ($ctx['nadj'] !== 0 && $ctx['creason'] === '') {
            throw new InvalidArgumentException(
                'Kode Reason Ongkir CSA (creason) belum diatur padahal ongkir dimasukkan ke nadj. Isi creason sesuai Master Kode Reason Penjualan CSA atau matikan "Masukkan Ongkir ke Field nadj" di cPanel → Integrasi CSA.',
            );
        }

        if ($ctx['nadj2'] !== 0 && $ctx['creason2'] === '') {
            throw new InvalidArgumentException(
                'Kode Reason Biaya Lain 2 CSA (creason2) belum diatur padahal terdapat penyesuaian nadj2 sebesar Rp'.number_format($ctx['nadj2'], 0, ',', '.').'. Lengkapi creason2 di cPanel → Integrasi CSA.',
            );
        }
    }

    private function requireBankCode(Order $order): string
    {
        $bankCode = $this->settings->resolveBankCode($order->paymentMethod);

        if ($bankCode === '') {
            $methodLabel = $order->paymentMethod?->title ?? $order->paymentMethod?->slug ?? 'tanpa metode';

            throw new InvalidArgumentException(
                "Kode Bank CSA (cbnkid) untuk metode pembayaran '{$methodLabel}' belum diatur. Lengkapi mapping bank di cPanel → Integrasi CSA.",
            );
        }

        return $bankCode;
    }

    private function formatPaymentAmount(int $amount): int|string
    {
        return $this->settings->paymentAmountAsString() ? (string) $amount : $amount;
    }

    private function isOrderTaxExclusive(Order $order): bool
    {
        if ((int) ($order->tax_amount ?? 0) <= 0) {
            return false;
        }

        $metadata = $this->decodeMetadata($order->getAttribute('metadata'));
        $flag = data_get($metadata, 'checkout_totals.tax_inclusive');

        return $flag === false;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeMetadata(mixed $metadata): array
    {
        if (is_array($metadata)) {
            return $metadata;
        }

        if (! is_string($metadata) || trim($metadata) === '') {
            return [];
        }

        $decoded = json_decode($metadata, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array<int, int>
     */
    private function allocateExclusiveItemTax(Order $order): array
    {
        $totalTax = max(0, (int) ($order->tax_amount ?? 0));
        if ($totalTax === 0) {
            return [];
        }

        $allocated = [];
        $sumItemTax = 0;

        foreach ($order->items as $item) {
            $t = max(0, (int) ($item->tax_amount ?? 0));
            $allocated[$item->id] = $t;
            $sumItemTax += $t;
        }

        if ($sumItemTax === $totalTax) {
            return $allocated;
        }

        // Fallback: allocate order tax proportionally across item net amounts.
        $nets = [];
        $netSum = 0;
        foreach ($order->items as $item) {
            $gross = (int) $item->unit_price_amount * (int) $item->quantity;
            $disc = min(max(0, (int) ($item->discount_amount ?? 0)), $gross);
            $net = max(0, $gross - $disc);
            $nets[$item->id] = $net;
            $netSum += $net;
        }

        if ($netSum <= 0) {
            return [];
        }

        $remaining = $totalTax;
        $ids = array_keys($nets);
        $lastId = end($ids);

        foreach ($nets as $id => $net) {
            if ($id === $lastId) {
                $allocated[$id] = max(0, $remaining);
            } else {
                $share = (int) round($totalTax * ($net / $netSum));
                $share = min($share, max(0, $remaining));
                $allocated[$id] = $share;
                $remaining -= $share;
            }
        }

        return $allocated;
    }

    private function resolveEffectivePpnPercent(Order $order): float
    {
        $configured = $this->settings->ppnPercent();
        if ($configured !== null) {
            return $configured;
        }

        if ((int) ($order->tax_amount ?? 0) <= 0) {
            return 0.0;
        }

        $taxLinesTable = shopper_table('order_tax_lines');
        if (Schema::hasTable($taxLinesTable)) {
            $itemIds = $order->items->pluck('id')->all();
            if ($itemIds !== []) {
                $rate = DB::table($taxLinesTable)
                    ->where('taxable_type', (new OrderItem)->getMorphClass())
                    ->whereIn('taxable_id', $itemIds)
                    ->value('rate');

                if (is_numeric($rate) && (float) $rate >= 0) {
                    return (float) $rate;
                }
            }
        }

        return 11.0;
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
        $meta = (array) data_get($this->decodeMetadata($order->getAttribute('metadata')), 'shipping_address', []);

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
