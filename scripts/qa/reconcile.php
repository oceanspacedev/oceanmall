<?php

declare(strict_types=1);

/*
 * Read-only consistency check of orders, payments, refunds, stock and
 * coupons, against the database the app is configured for (.env, or the
 * DB_* environment variables). Run it in any lane:
 *
 *   php scripts/qa/reconcile.php [--all] [--order=ORD-...]
 *
 * Prints one line per violation: CHECK subject: what is wrong [promise],
 * then one AMBIGUOUS line per order whose total it could not check (the
 * stored data does not tell how much tax checkout added, or whether it was
 * inside the prices).
 * Exit 1 when something is wrong, else 2 when an order is ambiguous, else 0.
 * Every query runs in a read-only REPEATABLE READ transaction (PostgreSQL,
 * MySQL, MariaDB) that is rolled back.
 *
 * By default it checks orders placed through checkout (they carry metadata);
 * the demo seeder writes orders straight into the table, with random statuses
 * and no payments or stock movements. --all checks every order.
 *
 * Each check names the code that promises it. Stock has no stored counter:
 * HasStock::getStock() defines stock on hand as the sum of the movements in
 * sh_inventory_histories, so the checks are on those movements.
 */

use App\Support\OrderPaymentType;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Product;
use Shopper\Core\Models\ProductVariant;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$all = in_array('--all', $argv, true);
$only = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--order=')) {
        $only = substr($arg, 8);
    }
}

$t = static fn (string $name): string => shopper_table($name);
$violations = [];
$ambiguous = [];
$flag = static function (string $check, string $subject, string $detail, string $promise) use (&$violations): void {
    $violations[] = sprintf('%s %s: %s [%s]', $check, $subject, $detail, $promise);
};

// The formula that computed a stored tax line (SystemTaxProvider::calculateTaxAmount()),
// when only one of the two gives its amount. Checkout taxes a line net of its
// coupon (CartPricing); a pipeline that taxes before the coupon, its full price.
// Every formula that gives the amount on either price counts: when both do on
// one of them, the line proves no mode.
$taxLineMode = static function (object $item, object $line): ?string {
    if ((int) $line->amount <= 0) {
        return null;
    }
    $gross = (int) $item->unit_price_amount * (int) $item->quantity;
    $rate = (float) $line->rate / 100;
    $modes = [];
    foreach (array_unique([$gross, max(0, $gross - (int) $item->discount_amount)]) as $base) {
        $added = (int) round($base * $rate);
        $inside = (int) round($base - $base / (1 + $rate));
        if ((int) $line->amount === $added) {
            $modes[] = 'exclusive';
        }
        if ((int) $line->amount === $inside) {
            $modes[] = 'inclusive';
        }
    }
    $modes = array_values(array_unique($modes));

    return count($modes) === 1 ? $modes[0] : null;
};

const PAID = ['paid', 'partially_refunded', 'refunded'];

$hasOverrideLogsTable = Schema::hasTable('allocation_override_logs');
$driver = DB::getDriverName();
if (in_array($driver, ['mysql', 'mariadb'], true)) {
    // MySQL and MariaDB scope SET TRANSACTION to the next transaction and
    // refuse it once open; REPEATABLE READ + READ ONLY gives one consistent
    // snapshot across orders, shipments, ledger rows and override logs.
    DB::unprepared('set transaction isolation level repeatable read, read only');
}
DB::beginTransaction();
if ($driver === 'pgsql') {
    // A concurrent commit between the orders and ledger queries is not drift.
    DB::statement('set transaction isolation level repeatable read, read only');
}

try {
    $orders = DB::table($t('orders'))
        ->when(! $all && $only === null, static fn ($q) => $q->whereNotNull('metadata'))
        ->when($only !== null, static fn ($q) => $q->where('number', $only))
        ->orderBy('id')
        ->get(['id', 'number', 'status', 'payment_status', 'price_amount', 'tax_amount', 'discount_id', 'paid_at', 'invoice_number', 'metadata', 'payment_method_id']);
    $ids = $orders->pluck('id')->all();
    if ($only !== null && $orders->isEmpty()) {
        $flag('ORDER_NOT_FOUND', "order {$only}", 'requested order does not exist', '--order');
    }

    $txns = DB::table($t('payment_transactions'))->whereIn('order_id', $ids)->get(['id', 'order_id', 'type', 'status', 'amount', 'currency_code', 'reference', 'driver', 'metadata'])->groupBy('order_id');
    $items = DB::table($t('order_items'))->whereIn('order_id', $ids)->get(['id', 'order_id', 'quantity', 'unit_price_amount', 'discount_amount'])->groupBy('order_id');
    $taxLines = DB::table($t('order_tax_lines'))->where('taxable_type', (new OrderItem)->getMorphClass())
        ->whereIn('taxable_id', $items->flatten()->pluck('id')->all())->get(['taxable_id', 'rate', 'amount'])->groupBy('taxable_id');
    $provinceTaxZones = DB::table($t('tax_zones'))->whereNotNull('province_code')->exists();
    $shipments = DB::table('order_shipments')->whereIn('order_id', $ids)->get(['order_id', 'id', 'cost', 'status', 'awb', 'tracking_number', 'metadata'])->groupBy('order_id');
    $overrideLogs = $hasOverrideLogsTable
        ? DB::table('allocation_override_logs')->whereIn('order_id', $ids)->get(['order_id', 'payload'])->groupBy('order_id')
        : collect();
    $refunds = DB::table($t('order_refunds'))->whereIn('order_id', $ids)->whereIn('status', ['refunded', 'partial_refund'])->get(['id', 'order_id', 'amount', 'currency', 'reference', 'payment_transaction_id', 'payment_dispute_id'])->groupBy('order_id');
    $codMethods = PaymentMethod::query()->get(['id', 'slug', 'metadata'])
        ->filter(static fn (PaymentMethod $method): bool => OrderPaymentType::methodIsCod($method))->keyBy('id');
    $orderMorph = (new Order)->getMorphClass();
    $movements = DB::table($t('inventory_histories'))->where('reference_type', $orderMorph)->whereIn('reference_id', $ids)
        ->get(['reference_id', 'stockable_type', 'stockable_id', 'quantity', 'event'])->groupBy('reference_id');

    foreach ($orders as $order) {
        $subject = "order {$order->number}";
        $orderTxns = $txns->get($order->id, collect());
        $captures = $orderTxns->where('type', 'capture')->where('status', 'success');
        $price = (int) $order->price_amount;
        $paid = in_array($order->payment_status, PAID, true);

        // MarkOrderPaid is the only writer of payment_status = paid; it
        // captures the payment's transaction, or records one, in the same
        // transaction, and OrderPaid fires only on unpaid -> paid.
        if ($paid && $captures->count() !== 1) {
            $flag('PAID_ONE_CAPTURE', $subject, "payment {$order->payment_status} with {$captures->count()} successful captures", 'app/Actions/Orders/MarkOrderPaid.php:100');
        }
        if (! $paid && $captures->isNotEmpty()) {
            $flag('UNPAID_NO_CAPTURE', $subject, "payment {$order->payment_status} but {$captures->count()} successful capture(s)", 'app/Actions/Orders/MarkOrderPaid.php:65');
        }

        // The captured amount matches the order (QRISLY adds a unique
        // suffix of at most 999, MarkOrderPaidFromKomerce.php:103).
        foreach ($captures as $capture) {
            $qrisly = (json_decode((string) $capture->metadata, true)['komerce_provider'] ?? null) === 'qrisly';
            $diff = (int) $capture->amount - $price;
            if ($diff < 0 || $diff > ($qrisly ? 999 : 0)) {
                $flag('CAPTURE_AMOUNT', $subject, "capture {$capture->reference} of {$capture->amount} for an order of {$price}", 'app/Actions/Orders/MarkOrderPaid.php:83');
            }
        }

        // A charge stays open only while the order awaits payment: pay
        // again fails the previous one and the cancel fails them all.
        $open = $orderTxns->where('status', 'pending');
        if ($open->isNotEmpty() && ($order->payment_status !== 'pending' || $order->status === 'cancelled')) {
            $flag('OPEN_CHARGE', $subject, "payment {$order->payment_status}, status {$order->status}, open charge(s) ".$open->pluck('reference')->implode(', '), 'app/Integrations/Komerce/Actions/Payment/CancelUnpaidKomerceOrder.php:70, RetryKomercePayment.php:206');
        }

        // A cancelled order that never took money has its payment voided.
        if ($order->status === 'cancelled' && ! $paid && $order->payment_status !== 'voided') {
            $flag('CANCELLED_VOIDED', $subject, "cancelled with payment {$order->payment_status}", 'app/Actions/Orders/CancelOrderWithProviders.php:150');
        }

        // Every paid order gets paid_at and an invoice number.
        if ($paid && ($order->paid_at === null || trim((string) $order->invoice_number) === '')) {
            $flag('PAID_INVOICED', $subject, 'paid without paid_at or invoice_number', 'app/Listeners/RecordOrderPaidFinancials.php:13');
        }

        // price = items - item discounts + shipping, + the tax when it was
        // added on top: an inclusive zone keeps the tax inside the prices, an
        // exclusive one adds it (vendor/shopper/cart/src/Pipelines/Calculate.php:13).
        // Checkout records the mode in metadata.checkout_totals.tax_inclusive and
        // stores the tax it charged as tax_amount (CreateOrder::storeCheckoutTotals(),
        // read by App\Support\OrderTotals), so such an order's total is known.
        // An older order stores neither the mode nor, while any province has its
        // own tax zone, the tax checkout added: Shopper recomputed tax_amount and
        // the tax lines from the country's zone alone (CreateOrderTaxLinesAction),
        // checkout used the province's. Then only a price below the untaxed sum
        // is provably wrong, since a tax is never negative. Otherwise the items'
        // tax lines tell the mode when exactly one formula gives their amounts,
        // and the zone may have changed since. An order whose total stays
        // unknown is AMBIGUOUS, unless its price matches no possible total.
        $orderShipments = $shipments->get($order->id, collect());
        if ($orderShipments->isNotEmpty()) {
            $orderItems = $items->get($order->id, collect());
            $tax = (int) $order->tax_amount;
            $metadata = json_decode((string) $order->metadata, true);
            $metadata = is_array($metadata) ? $metadata : [];
            $recorded = $metadata['checkout_totals']['tax_inclusive'] ?? null;
            $modes = $orderItems
                ->flatMap(static fn ($item) => $taxLines->get($item->id, collect())->map(static fn ($line): ?string => $taxLineMode($item, $line)))
                ->filter()->unique()->values()->all();
            $mode = match (true) {
                $tax === 0 => 'untaxed',
                is_bool($recorded) => $recorded ? 'inclusive' : 'exclusive',
                count($modes) === 1 => $modes[0],
                default => null,
            };
            // Only two code paths ever write sh_orders.price_amount:
            // CreateOrder (which records checkout_totals.shipping) and
            // OverrideAllocation (which appends price_delta to the separate
            // allocation_override_logs audit table — 0 when frozen,
            // newPrice - oldPrice when unfrozen — immune to concurrent order
            // metadata writes and independent of subsequent parcel cancellations,
            // manual recoveries or chained reshipments).
            // When checkout_totals.shipping is recorded and every override log
            // carries price_delta, charged freight is exact:
            //   checkout_totals.shipping + sum(price_delta).
            // Older orders without checkout_totals.shipping (or with pre-patch
            // override logs lacking price_delta) keep the raw parcel sum when
            // untouched, and are classified AMBIGUOUS once parcels were mutated.
            $goods = (int) $orderItems->sum(static fn ($i): int => (int) $i->unit_price_amount * (int) $i->quantity)
                - (int) $orderItems->sum('discount_amount');
            $shipped = (int) $orderShipments->sum('cost');
            $recordedShipping = $metadata['checkout_totals']['shipping'] ?? null;
            $orderOverrides = $overrideLogs->get($order->id, collect());
            $varianceEntry = $metadata['allocation_shipping_variance'] ?? null;
            $hasShipmentMutations = $orderShipments->contains(static function (object $s): bool {
                $sm = json_decode((string) ($s->metadata ?? ''), true);

                return is_array($sm) && (
                    isset($sm['recovered_from_order_shipping_id'])
                    || isset($sm['reship_of_shipment_id'])
                    || isset($sm['reshipped_to_shipment_id'])
                );
            });
            $freightUnknown = false;

            if (is_int($recordedShipping)) {
                $overrideDelta = 0;
                foreach ($orderOverrides as $log) {
                    $payload = json_decode((string) ($log->payload ?? ''), true);
                    if (! is_array($payload) || ! is_int($payload['price_delta'] ?? null)) {
                        $freightUnknown = true;
                        break;
                    }
                    $overrideDelta += $payload['price_delta'];
                }
                if (! $freightUnknown && $orderOverrides->isEmpty() && is_array($varianceEntry)) {
                    $freightUnknown = true;
                }
                $freight = $freightUnknown ? $shipped : ($recordedShipping + $overrideDelta);
            } elseif ($orderOverrides->isNotEmpty() || is_array($varianceEntry) || $hasShipmentMutations) {
                $freightUnknown = true;
                $freight = $shipped;
            } else {
                $freight = $shipped;
            }
            $inside = $goods + $freight;
            $shipping = $freight === $shipped ? 'shipping' : "shipping {$freight} (parcels re-costed to {$shipped})";
            $sums = [
                'untaxed' => [$inside, "items - discounts + {$shipping} (no tax)"],
                'inclusive' => [$inside, "items - discounts + {$shipping} (tax inside the prices)"],
                'exclusive' => [$inside + $tax, "items - discounts + {$shipping} + tax {$tax}"],
            ];
            if ($freightUnknown) {
                $minTotal = $goods + ($mode === 'exclusive' && (is_bool($recorded) || ! $provinceTaxZones) ? $tax : 0);
                if ($price < $minTotal) {
                    $flag('ORDER_TOTAL', $subject, "price {$price} is below minimum goods total {$minTotal} (parcels re-costed to {$shipped})", 'app/Actions/CreateOrder.php:148');
                } else {
                    $ambiguous[] = "AMBIGUOUS {$subject}: parcels were re-costed to {$shipped} with allocation_shipping_variance that does not uniquely prove the charged freight";
                }
            } elseif (! is_bool($recorded) && $provinceTaxZones && $price < $inside) {
                $flag('ORDER_TOTAL', $subject, "price {$price} is below items - discounts + {$shipping} = {$inside}", 'app/Actions/CreateOrder.php:148');
            } elseif (! is_bool($recorded) && $provinceTaxZones) {
                $ambiguous[] = "AMBIGUOUS {$subject}: price {$price} is items - discounts + {$shipping} = {$inside} plus a tax the order does not store, because checkout may have taxed it by a province zone";
            } elseif ($mode !== null && $sums[$mode][0] !== $price) {
                $flag('ORDER_TOTAL', $subject, "price {$price} but {$sums[$mode][1]} = {$sums[$mode][0]}", 'app/Actions/CreateOrder.php:148');
            } elseif ($mode === null && ! in_array($price, [$inside, $inside + $tax], true)) {
                $flag('ORDER_TOTAL', $subject, "price {$price} is neither {$sums['inclusive'][1]} = {$inside} nor {$sums['exclusive'][1]} = ".($inside + $tax), 'app/Actions/CreateOrder.php:148');
            } elseif ($mode === null) {
                $ambiguous[] = "AMBIGUOUS {$subject}: price {$price} is {$sums['inclusive'][1]} = {$inside} or {$sums['exclusive'][1]} = ".($inside + $tax).', and the stored tax lines do not tell which';
            }
        }

        // Refunds stay within what was paid and match the payment status.
        $orderRefunds = $refunds->get($order->id, collect());
        $refundTxns = $orderTxns->where('type', 'refund')->where('status', 'success')->keyBy('id');
        $linked = [];
        foreach ($orderRefunds as $refund) {
            $id = (int) $refund->payment_transaction_id;
            $entry = $refundTxns->get($id);
            if ($entry === null || isset($linked[$id]) || (int) $entry->amount !== (int) $refund->amount
                || $entry->currency_code !== $refund->currency || $entry->reference !== $refund->reference) {
                $flag('REFUND_LEDGER', $subject, "refund #{$refund->id} does not have its own matching successful refund transaction", 'app/Actions/Orders/RecordOrderRefund.php:106-145');
            }
            $linked[$id] = true;
        }
        foreach ($refundTxns as $id => $entry) {
            if (! isset($linked[$id])) {
                $flag('REFUND_LEDGER', $subject, "refund transaction #{$id} has no processed refund record", 'app/Actions/Orders/RecordOrderRefund.php:125-145');
            }
        }
        $refunded = (int) $orderRefunds->whereNull('payment_dispute_id')->sum('amount');
        $capturedTotal = (int) $captures->sum('amount');
        if ($refunded > min($price, $capturedTotal)) {
            $flag('REFUND_WITHIN_PAID', $subject, "refunded {$refunded} of an order of {$price}, captured {$capturedTotal}, payment {$order->payment_status}", 'app/Actions/Orders/RecordOrderRefund.php:62');
        }
        // A provider (e.g. Stripe) may report a refund without creating a
        // staff refund record. Only derive the status from recorded refunds.
        $statusFromRefunds = $refunded === 0 ? null : ($refunded >= $price ? 'refunded' : 'partially_refunded');
        if ($paid && $statusFromRefunds !== null && $order->payment_status !== $statusFromRefunds) {
            $flag('REFUND_STATUS', $subject, "refunded {$refunded} of {$price} but payment {$order->payment_status}", 'app/Actions/Orders/RecordOrderRefund.php:145');
        }

        // Goods leave only for a paid or cash-on-delivery order.
        $moved = $orderShipments->filter(static fn ($s): bool => trim((string) ($s->awb ?: $s->tracking_number)) !== ''
            || in_array(strtolower((string) $s->status), ['labeled', 'picked_up', 'in_transit', 'delivered'], true));
        $cod = $codMethods->has($order->payment_method_id)
            || strtolower(trim((string) data_get(json_decode((string) $order->metadata, true), 'payment.payment_type'))) === 'cod';
        if ($moved->isNotEmpty() && ! $paid && ! $cod) {
            $flag('SHIPPED_PAID_OR_COD', $subject, 'parcel '.$moved->pluck('id')->implode(', ')." moved with payment {$order->payment_status}", 'app/Support/OrderPaymentType.php:83, app/Shipping/ShipmentFulfillment.php:33');
        }

        // Reserved stock goes back once, and only for a cancelled order.
        $orderMovements = $movements->get($order->id, collect());
        $released = $orderMovements->where('event', 'payment_expired');
        if ($released->isNotEmpty() && $order->status !== 'cancelled') {
            $flag('RELEASE_ONLY_CANCELLED', $subject, "stock released while the order is {$order->status}", 'app/Actions/Orders/CancelOrderWithProviders.php:37');
        }
        foreach ($orderMovements->groupBy(static fn ($m): string => $m->stockable_type.'#'.$m->stockable_id) as $stockable => $rows) {
            $reserved = -(int) $rows->where('quantity', '<', 0)->sum('quantity');
            $back = (int) $rows->where('event', 'payment_expired')->sum('quantity');
            if ($back > $reserved) {
                $flag('RELEASED_ONCE', $subject, "{$stockable}: reserved {$reserved}, released {$back}", 'app/Actions/Stock/ReleaseOrderShipmentStock.php:19');
            }
        }
    }

    // Stock never goes below zero in any warehouse (unless the product
    // allows backorders): the allocator refuses a short line instead.
    $backorder = [];
    foreach (['products' => (new Product)->getMorphClass(), 'product_variants' => (new ProductVariant)->getMorphClass()] as $table => $morph) {
        foreach (DB::table($t($table))->where('allow_backorder', true)->pluck('id') as $id) {
            $backorder[$morph.'#'.$id] = true;
        }
    }
    $lowest = DB::query()->fromSub(
        DB::table($t('inventory_histories'))->selectRaw('stockable_type, stockable_id, inventory_id, sum(quantity) over (partition by stockable_type, stockable_id, inventory_id order by id) as running'),
        'h',
    )->selectRaw('stockable_type, stockable_id, inventory_id, min(running) as lowest')
        ->groupBy('stockable_type', 'stockable_id', 'inventory_id')
        ->havingRaw('min(running) < 0')
        ->get();
    foreach ($lowest as $row) {
        if (! isset($backorder[$row->stockable_type.'#'.$row->stockable_id])) {
            $flag('STOCK_NOT_NEGATIVE', "{$row->stockable_type} #{$row->stockable_id}", "fell to {$row->lowest} in inventory {$row->inventory_id}", 'app/Stock/AllocationPlanStockAllocator.php:26');
        }
    }

    // A coupon's use count is the number of orders holding it, never above
    // its limit; a redemption is open exactly while its order holds it.
    $holding = DB::table($t('orders'))->whereNotNull('discount_id')->selectRaw('discount_id, count(*) as n')->groupBy('discount_id')->pluck('n', 'discount_id');
    foreach (DB::table($t('discounts'))->get(['id', 'code', 'total_use', 'usage_limit']) as $discount) {
        $n = (int) ($holding[$discount->id] ?? 0);
        if ((int) $discount->total_use !== $n) {
            $flag('COUPON_USE', "coupon {$discount->code}", "total_use {$discount->total_use} but {$n} order(s) hold it", 'vendor/shopper/cart/src/Actions/CreateOrderFromCartAction.php:146, app/Listeners/ReleaseDiscountOnOrderCancelled.php:70');
        }
        if ($discount->usage_limit !== null && (int) $discount->total_use > (int) $discount->usage_limit) {
            $flag('COUPON_LIMIT', "coupon {$discount->code}", "total_use {$discount->total_use} above usage_limit {$discount->usage_limit}", 'vendor/shopper/cart/src/Actions/CreateOrderFromCartAction.php:146');
        }
    }
    $orderDiscount = DB::table($t('orders'))->whereNotNull('discount_id')->pluck('discount_id', 'id');
    foreach (DB::table('discount_redemptions')->get(['discount_id', 'order_id', 'released_at']) as $redemption) {
        $held = (int) ($orderDiscount[$redemption->order_id] ?? 0) === (int) $redemption->discount_id;
        if ($held === ($redemption->released_at !== null)) {
            $flag('REDEMPTION', "order #{$redemption->order_id}", ($held ? 'holds' : 'does not hold')." discount {$redemption->discount_id} but its redemption is ".($redemption->released_at ? 'released' : 'open'), 'app/Listeners/ReleaseDiscountOnOrderCancelled.php:75');
        }
    }
} finally {
    DB::rollBack();
}

foreach ([...$violations, ...$ambiguous] as $line) {
    echo $line.PHP_EOL;
}

fwrite(STDERR, sprintf("reconcile: %d order(s) checked on %s, %d violation(s), %d ambiguous\n", count($ids), DB::getDriverName(), count($violations), count($ambiguous)));

exit(match (true) {
    $violations !== [] => 1,
    $ambiguous !== [] => 2,
    default => 0,
});
