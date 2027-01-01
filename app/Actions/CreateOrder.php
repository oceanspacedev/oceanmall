<?php

declare(strict_types=1);

namespace App\Actions;

use App\Actions\Cart\RefreshCartLines;
use App\Actions\Checkout\AttachCartShippingAddress;
use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\Checkout\SelectedShipmentRates;
use App\Actions\Warehouse\SuggestAllocation;
use App\DTO\AllocationPlan;
use App\DTO\CheckoutPurchase;
use App\Models\CartCheckout;
use App\Models\DiscountRedemption;
use App\Models\OrderShipment;
use App\Models\Price;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Payment\PaymentMethodCatalog;
use App\Shipping\AddressDestination;
use App\Shipping\AddressRules;
use App\Shipping\Contracts\NormalizesSelectedRates;
use App\Shipping\ParcelQuote;
use App\Shipping\PickedRateStatus;
use App\Shipping\ShippingCapabilities;
use App\Stock\AllocationPlanStockAllocator;
use App\Stock\BundleChanged;
use App\Stock\StockRecipe;
use App\Stock\StockRecipes;
use App\Support\CartGone;
use App\Support\CartLock;
use App\Support\CartPricing;
use App\Support\CheckoutAllocationContext;
use App\Support\CheckoutCurrency;
use App\Support\CustomerCart;
use App\Support\CustomerGone;
use App\Support\OrderTotalSplit;
use App\Support\PlacedOrder;
use App\Support\ShipmentItemValue;
use App\Support\StockLock;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LogicException;
use Shopper\Cart\Actions\CreateOrderFromCartAction;
use Shopper\Cart\Exceptions\DiscountLimitReachedException;
use Shopper\Cart\Exceptions\InsufficientStockException;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Contracts\Stockable;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderTaxLine;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;
use Shopper\Shipping\Facades\Shipping;
use Throwable;

final class CreateOrder
{
    /**
     * @param  array<string, mixed>  $checkout  What the buyer confirmed: the cart's checkout as this submit read it (as a card payment froze it), with the payment method
     * @param  int|null  $expectedTotal  The total the buyer confirmed; null from app builds that send none
     * @param  (Closure(): bool)|null  $sessionEnded  Whether the buyer's web session ended while the providers answered
     * @param  string|null  $confirmedVersion  The CartCheckout::version() the buyer's confirmation screen showed; null from app builds that send none
     */
    public function handle(array $checkout, Cart $cart, ?int $expectedTotal = null, ?Closure $sessionEnded = null, ?string $confirmedVersion = null): Order
    {
        abort_unless(
            is_array(data_get($checkout, 'shipping_address'))
            && data_get($checkout, 'shipping_option')
            && data_get($checkout, 'payment'),
            422,
            __('Checkout session is incomplete or expired.'),
        );

        // The receiver and the picked rates the delivery quote below is for.
        $quotedFor = CheckoutPurchase::delivery($checkout);

        // The courier books the parcel with the receiver phone and postal
        // code: a checkout saved before those rules asks for the address again.
        $addressErrors = AddressRules::errors($checkout['shipping_address']);
        abort_if($addressErrors !== [], 422, implode(' ', $addressErrors));
        $checkout['shipping_address']['phone_number'] = AddressRules::phone($checkout['shipping_address']['phone_number']);

        abort_if(
            Auth::check() && $cart->customer_id !== null && $cart->customer_id !== Auth::id(),
            403,
        );

        // Checkout sells in rupiah only (the payment rails, couriers and PPN
        // are IDR): a cart in another currency is never ordered.
        CheckoutCurrency::guard($cart);

        // The goods at today's catalog prices, in memory: each package is
        // quoted for the value the order charges for it, and the order's
        // transaction writes them (a refused order writes nothing).
        $this->priceLinesNow($cart);

        // What the providers answer for the plan's packages now: the answer
        // they still cache, else a new one. Asked before the order lock and
        // transaction, so a slow provider holds neither, and what it caches
        // survives a refused order.
        $plannedForQuotes = rescue(fn (): AllocationPlan => $this->resolveAllocationPlan($cart, $checkout), null, false);
        $asked = $plannedForQuotes instanceof AllocationPlan
            ? resolve(FetchDeliveryRates::class)->askForPlan($plannedForQuotes, $checkout['shipping_address'], $cart)
            : [];

        $lock = Cache::lock('checkout.create-order.'.$cart->id, 10);

        abort_unless($lock->get(), 409, __('A checkout is already in progress.'));

        try {
            return DB::transaction(function () use ($cart, $checkout, $expectedTotal, $plannedForQuotes, $asked, $quotedFor, $sessionEnded, $confirmedVersion): Order {
                // The cart row first (CartLock; the customer before it when
                // the order takes a guest cart), then its coupon as stored
                // once nothing else can change it: a coupon change or address
                // save on this cart waits for the order, holding nothing. A
                // cart deleted meanwhile stops here (CartGone).
                self::hold($cart);
                $cart->refresh();
                // A country switch may have moved the cart to another currency meanwhile.
                CheckoutCurrency::guard($cart);
                $this->takeForBuyer($cart);
                $this->lockCoupon($cart);

                try {
                    // The cart's checkout as stored now: another request (a
                    // second tab, the app) may have saved another address or
                    // delivery option, before this submit or while the
                    // providers were asked, and the order ships only to the
                    // checkout the buyer confirmed and this submit was quoted
                    // for. Held until the order commits: an address saved
                    // meanwhile is written after it.
                    $locked = CartCheckout::lockedFor($cart);
                    $stored = $locked->checkout();

                    abort_if(
                        ($sessionEnded !== null && $sessionEnded())
                        || ($confirmedVersion !== null && $locked->version() !== $confirmedVersion)
                        || CheckoutPurchase::delivery($stored) !== $quotedFor,
                        422,
                        __('Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman.'),
                    );

                    $this->priceLinesNow($cart);
                    $cart->lines->each(static function (CartLine $line): void {
                        $line->save();
                    });
                    $droppedCoupon = $this->sanitizeCouponBeforeOrder($cart, $expectedTotal !== null);

                    $allocationPlan = $plannedForQuotes ?? $this->resolveAllocationPlan($cart, $checkout);

                    // The plan (and the rates picked for it) was made for the
                    // cart as it was then. Every path that changes the cart
                    // should void it, but the order never trusts that: a plan
                    // that no longer lists exactly the cart's products would
                    // ship items at no rate and leave them out of the parcels.
                    abort_unless(
                        $this->planMatches($allocationPlan, $this->cartQuantities($cart)),
                        422,
                        __('Your cart changed. Please select the delivery option again.'),
                    );

                    // Every package of the plan ships at the rate picked for
                    // it; a package without one would ship for Rp0 (a split
                    // cart given a single rate, or a plan that split after
                    // the rate was picked).
                    abort_unless(
                        resolve(SelectedShipmentRates::class)->coverPlan($allocationPlan, $checkout),
                        422,
                        __('Please select a delivery option for all packages.'),
                    );

                    // Each package was quoted for its goods at the prices the
                    // order charges: a price changed while the providers were
                    // asked leaves the freight priced for other goods.
                    abort_unless(
                        $this->quotedForCartPrices($allocationPlan, $asked, $cart),
                        422,
                        __('Harga di keranjangmu berubah. Periksa lagi ongkos kirim dan total pesananmu sebelum membuat pesanan.'),
                    );

                    // The buyer pays only a courier and price checkout offers
                    // now: one the provider withdrew or repriced since its
                    // quote expired, or that staff withdrew (also while the
                    // provider was answering: the store's terms are read
                    // again here), is picked again.
                    $quotes = array_map(resolve(FetchDeliveryRates::class)->offer(...), $asked);
                    $selectedRates = resolve(SelectedShipmentRates::class);
                    $refusal = match ($selectedRates->offeredNow($allocationPlan, $checkout, $quotes, (string) $cart->currency_code)) {
                        PickedRateStatus::Offered => null,
                        PickedRateStatus::Repriced => __('The shipping price changed. Please select the delivery option again.'),
                        PickedRateStatus::Withdrawn => __('Selected option is no longer available.'),
                        // Freight is never added to goods of another currency.
                        PickedRateStatus::OtherCurrency => SelectedShipmentRates::otherCurrencyMessage(),
                    };
                    abort_if($refusal !== null, 422, (string) $refusal);

                    // Each package ships on the terms its quote carries now
                    // (the provider's cashback and fees for the same service
                    // at the same price), which fulfilment books it with.
                    $shipmentRates = $selectedRates->asQuoted($allocationPlan, $checkout, $quotes);

                    // Shopper takes the order address and the tax from the
                    // cart's address row: it says what the stored checkout says.
                    resolve(AttachCartShippingAddress::class)->handle($cart, (array) $stored['shipping_address']);
                    $cart->unsetRelation('addresses');

                    // The coupon's line adjustments, written again from the cart
                    // as this transaction holds it: a row another request left
                    // (or a refused order's rollback put back) never reaches the
                    // order, whose items Shopper prices from these rows.
                    $cartContext = resolve(CartPricing::class)->persistAdjustments($cart);
                    // The lines as that pricing taxed them, each with its own tax lines.
                    $pricedLines = $cartContext->cart->lines;
                    $shippingPrice = $this->shippingTotal($allocationPlan, $checkout, $shipmentRates);

                    // Shopper reserves the stock line by line in cart order,
                    // locking each product row: every row it will lock is held
                    // here first, in one order for every checkout. The plan is
                    // checked against the stock once, as a whole, under those
                    // rows; Shopper then reserves what it says.
                    $recipes = $this->holdStockRows($cart);

                    // The courier was picked for what each bundle held then
                    // (the plan says it, also that no line was one): a bundle
                    // staff relinked since, or a SKU they made a bundle, would
                    // ship goods the buyer never confirmed. App builds that
                    // send no checkout version and card returns still order
                    // the stored checkout, except one whose bundles changed
                    // since. A plan stored before plans recorded bundles says
                    // nothing.
                    abort_if(
                        $allocationPlan->bundles !== null && $allocationPlan->bundles !== StockRecipes::fingerprint($recipes),
                        422,
                        __('Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman.'),
                    );

                    AllocationPlanStockAllocator::check($allocationPlan, $cart->lines, $recipes);

                    $context = resolve(CheckoutAllocationContext::class);
                    $context->set($allocationPlan, $recipes);

                    try {
                        $order = resolve(CreateOrderFromCartAction::class)->execute($cart);
                    } finally {
                        $context->clear();
                    }

                    // Shopper read the cart's lines again to write the items.
                    // Every cart writer holds the cart first (CartLock), so
                    // they are the lines the plan was checked against: an
                    // order never ships items the plan and its rates leave out.
                    abort_unless(
                        $this->planMatches($allocationPlan, $this->orderedQuantities($order)),
                        422,
                        __('Your cart changed. Please select the delivery option again.'),
                    );

                    // Shopper prices the cart again when it writes the order and
                    // reserves the cart's coupon whatever either pricing found:
                    // a coupon that ended after it was checked is missing from
                    // one figure or both. The order commits only a total and a
                    // coupon both pricings agree on; otherwise the buyer is shown
                    // the price without the lapsed coupon, as checkout shows next.
                    $total = (int) $order->price_amount + $shippingPrice;
                    $repriced = (int) $order->price_amount !== (int) $cartContext->total
                        || ($order->discount_id !== null) !== ($cartContext->discountTotal > 0);

                    if ($repriced) {
                        $droppedCoupon ??= resolve(RefreshCartLines::class)->dropLapsedCoupon($cart);
                        $total = (int) resolve(CartPricing::class)->quote($cart)->total + $shippingPrice;
                    }

                    if ($repriced || ($expectedTotal !== null && ($expectedTotal !== $total || $droppedCoupon !== null))) {
                        abort(422, $this->totalChangedMessage($total, $droppedCoupon));
                    }

                    if ($message = PaymentMethodCatalog::amountOutOfRange((array) data_get($checkout, 'payment.0', []), $total)) {
                        abort(422, $message);
                    }
                } catch (InsufficientStockException) {
                    // The stock the plan counted on is gone (sold meanwhile or
                    // lowered by staff): nothing stays reserved, the order is refused.
                    abort(422, __('Some items in your cart are no longer in stock. Please update your cart and try again.'));
                } catch (BundleChanged $changed) {
                    // Staff changed a bundle's components while the order waited
                    // for its stock rows: the rows held are not the ones it takes now.
                    abort(422, $changed->getMessage());
                } catch (DiscountLimitReachedException) {
                    // Another buyer took the coupon's last use between checkout
                    // and this order: the atomic reservation refused it and
                    // nothing was created. Tell the customer, not the error log.
                    abort(422, __('The promo code in your cart has just run out. Remove it from your cart and try again.'));
                }

                $this->storeShipments($order, $allocationPlan, $shipmentRates);

                // Shopper's CreateOrderTaxLinesAction taxed the items again by the
                // country's tax zone, before the coupon, whatever the pipeline;
                // checkout taxed by the province, as the pipeline says. The
                // order, its items and their tax lines keep the tax charged.
                $order->update([
                    'customer_id' => $order->customer_id ?? Auth::id() ?? $cart->customer_id,
                    'shipping_option_id' => $this->shippingOptionId($checkout),
                    'payment_method_id' => data_get($checkout, 'payment.0.id'),
                    'price_amount' => $total,
                    'tax_amount' => $cartContext->taxTotal,
                ]);
                $this->storeItemTax($order, $pricedLines, $cartContext->taxTotal);

                $this->storeCheckoutTotals($order, $cart, $shippingPrice, $cartContext->taxInclusive);
                $this->storeShippingAddressMetadata($order, $checkout);
                $this->storePaymentMetadata($order, $checkout);
                $this->storePaymentReference($order, $checkout);
                $this->snapshotItemCosts($order);

                if ($order->discount_id !== null) {
                    $customerEmail = $order->customer?->email ?? Auth::user()?->email ?? data_get($checkout, 'shipping_address.email');
                    if (is_string($customerEmail) && trim($customerEmail) !== '') {
                        DiscountRedemption::record((int) $order->discount_id, (int) $order->id, $customerEmail);
                    }
                }

                return $order;
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * Holds what an order of this cart writes first, in the global lock
     * order: the signed-in buyer's users row when the cart is still a
     * guest's (the order takes it for the buyer, takeForBuyer()), then the
     * cart. Call it as the first statement of the order's transaction, or
     * of a transaction around it (a card payment's return).
     *
     * @throws CustomerGone The buyer's account was deleted meanwhile
     * @throws CartGone The cart was deleted meanwhile
     */
    public static function hold(Cart $cart): void
    {
        $buyer = Auth::user();

        if ($buyer instanceof User && $cart->customer_id === null) {
            CartLock::holdCustomer($buyer);
        }

        CartLock::hold($cart);
    }

    /**
     * A guest cart a signed-in session orders becomes the buyer's, in the
     * order's transaction, under the locks hold() took: a refused order
     * rolls it back and leaves the cart the guest's. A buyer who has
     * another open cart is refused: the order never adopts a second one
     * (web checkout merges the guest cart first).
     */
    private function takeForBuyer(Cart $cart): void
    {
        $buyer = Auth::user();

        if (! $buyer instanceof User) {
            return;
        }

        abort_if($cart->customer_id !== null && (int) $cart->customer_id !== (int) $buyer->id, 403);

        if ($cart->customer_id !== null) {
            return;
        }

        abort_if(
            resolve(CustomerCart::class)->open($buyer) instanceof Cart,
            409,
            __('Akunmu sudah punya keranjang lain. Muat ulang halaman untuk melihat keranjangmu.'),
        );

        $cart->forceFill(['customer_id' => $buyer->id])->save();
    }

    private function shippingOptionId(mixed $checkout): ?int
    {
        $id = data_get($checkout, 'shipping_option.0.id');

        if (is_int($id) && CarrierOption::query()->whereKey($id)->exists()) {
            return $id;
        }

        if (is_string($id) && ctype_digit($id)) {
            $numericId = (int) $id;
            if (CarrierOption::query()->whereKey($numericId)->exists()) {
                return $numericId;
            }
        }

        return null;
    }

    private function snapshotItemCosts(Order $order): void
    {
        $currencyId = Product::currencyIdFor($order->currency_code ?: shopper_currency());

        if (! $currencyId) {
            return;
        }

        $items = $order->items()->get()->filter(static fn ($item): bool => $item->unit_cost_amount === null);
        if ($items->isEmpty()) {
            return;
        }

        $byType = [];
        foreach ($items as $item) {
            $byType[(string) $item->product_type][(int) $item->product_id] = true;
        }

        $costs = [];
        $priceRows = Price::query()
            ->where('currency_id', $currencyId)
            ->where(static function ($query) use ($byType): void {
                foreach ($byType as $type => $ids) {
                    $query->orWhere(static function ($sub) use ($type, $ids): void {
                        $sub->where('priceable_type', $type)
                            ->whereIn('priceable_id', array_keys($ids));
                    });
                }
            })
            ->get(['priceable_type', 'priceable_id', 'cost_amount']);

        foreach ($priceRows as $row) {
            if ($row->cost_amount !== null) {
                $costs[$row->priceable_type.':'.$row->priceable_id] = $row->cost_amount;
            }
        }

        $variantMorph = (new ProductVariant)->getMorphClass();
        $productMorph = (new Product)->getMorphClass();
        $missingVariantIds = [];

        foreach ($items as $item) {
            $key = $item->product_type.':'.$item->product_id;
            if (! array_key_exists($key, $costs) && $item->product_type === $variantMorph) {
                $missingVariantIds[] = (int) $item->product_id;
            }
        }

        $variantParents = [];
        $parentCosts = [];
        if ($missingVariantIds !== []) {
            $variantParents = ProductVariant::query()
                ->whereIn('id', array_values(array_unique($missingVariantIds)))
                ->pluck('product_id', 'id')
                ->all();

            $parentIds = array_values(array_unique(array_filter(array_map('intval', $variantParents))));
            if ($parentIds !== []) {
                $parentCosts = Price::query()
                    ->where('currency_id', $currencyId)
                    ->where('priceable_type', $productMorph)
                    ->whereIn('priceable_id', $parentIds)
                    ->whereNotNull('cost_amount')
                    ->pluck('cost_amount', 'priceable_id')
                    ->all();
            }
        }

        foreach ($items as $item) {
            $key = $item->product_type.':'.$item->product_id;
            $costAmount = $costs[$key] ?? null;

            if ($costAmount === null && $item->product_type === $variantMorph) {
                $parentId = isset($variantParents[$item->product_id]) ? (int) $variantParents[$item->product_id] : 0;
                $costAmount = $parentId > 0 ? ($parentCosts[$parentId] ?? null) : null;
            }

            if (is_numeric($costAmount)) {
                DB::table(shopper_table('order_items'))
                    ->where('id', $item->id)
                    ->update(['unit_cost_amount' => max(0, (int) $costAmount)]);
            }
        }
    }

    /**
     * Each item's tax and tax lines as checkout charged them: those
     * CartPricing found for the cart line Shopper wrote the item from.
     * Shopper writes one item per line and keeps no line id on it, so an
     * item is matched to an unmatched line with its purchasable, quantity
     * and unit price (two such lines are taxed alike unless a coupon's
     * rounding split them: then the one whose discount is the item's).
     *
     * The order commits only when every item and line matched and the
     * items' tax and their tax lines, as stored, each add up to the tax the
     * order charges.
     *
     * @param  EloquentCollection<int, CartLine>  $lines  The cart lines, with the tax lines the order's pricing found
     */
    private function storeItemTax(Order $order, EloquentCollection $lines, int $taxTotal): void
    {
        $unmatched = $lines->keyBy('id');
        $items = $order->items()->orderBy('id')->get();

        foreach ($items as $item) {
            $candidates = $unmatched->filter(static fn (CartLine $line): bool => $line->purchasable_type === $item->product_type
                && (int) $line->purchasable_id === (int) $item->product_id
                && (int) $line->quantity === (int) $item->quantity
                && (int) $line->unit_price_amount === (int) $item->unit_price_amount);
            $line = $candidates->first(static fn (CartLine $line): bool => (int) $line->adjustments->sum('amount') === (int) $item->discount_amount)
                ?? $candidates->first();

            if (! $line instanceof CartLine) {
                $this->refuseTaxRecords($order, "item {$item->id} matches no cart line");
            }

            $unmatched->forget($line->id);
            OrderTaxLine::query()->where('taxable_type', $item->getMorphClass())->where('taxable_id', $item->getKey())->delete();

            foreach ($line->taxLines as $taxLine) {
                OrderTaxLine::query()->create([
                    'taxable_type' => $item->getMorphClass(),
                    'taxable_id' => $item->getKey(),
                    'code' => $taxLine->code,
                    'name' => $taxLine->name,
                    'rate' => $taxLine->rate,
                    'amount' => $taxLine->amount,
                    'tax_rate_id' => $taxLine->tax_rate_id,
                ]);
            }

            $item->updateQuietly(['tax_amount' => (int) $line->taxLines->sum('amount')]);
        }

        $itemTax = (int) $order->items()->sum('tax_amount');
        $taxLineTotal = (int) OrderTaxLine::query()
            ->where('taxable_type', $order->items()->getRelated()->getMorphClass())
            ->whereIn('taxable_id', $items->modelKeys())
            ->sum('amount');

        if ($unmatched->isNotEmpty() || $itemTax !== $taxTotal || $taxLineTotal !== $taxTotal) {
            $this->refuseTaxRecords($order, "lines left {$unmatched->count()}, item tax {$itemTax}, tax lines {$taxLineTotal}, order tax {$taxTotal}");
        }
    }

    /**
     * The order's tax records would not say what it charges: it is not
     * placed (the transaction rolls back), and the mismatch is reported.
     */
    private function refuseTaxRecords(Order $order, string $mismatch): never
    {
        report(new LogicException("Order {$order->number}: its tax records do not match the tax charged ({$mismatch})."));

        abort(422, __('Pajak pesananmu tidak dapat dicatat. Muat ulang checkout lalu coba lagi.'));
    }

    /**
     * The freight checkout charged and whether its PPN sat inside the prices:
     * the order's tax lines follow the country's zone, not the province's
     * checkout used (OrderTotalSplit). And the cart it was ordered from
     * (PlacedOrder).
     */
    private function storeCheckoutTotals(Order $order, Cart $cart, int $shipping, bool $taxInclusive): void
    {
        $metadata = $this->decodeMetadata($order->getAttribute('metadata'));
        $metadata[PlacedOrder::CART_ID] = (int) $cart->id;
        $metadata[OrderTotalSplit::CHECKOUT_TOTALS] = ['shipping' => $shipping, 'tax_inclusive' => $taxInclusive];

        $order->forceFill(['metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)])->save();
    }

    private function storeShippingAddressMetadata(Order $order, mixed $checkout): void
    {
        $shippingAddress = (array) data_get($checkout, 'shipping_address', []);
        $metadataAddress = [];

        $countryId = data_get($shippingAddress, 'country_id');
        if (is_int($countryId) || (is_string($countryId) && ctype_digit($countryId))) {
            $metadataAddress['country_id'] = (int) $countryId;
        }

        // Neutral destination keys (legacy rajaongkir_* session data is read too).
        foreach (AddressDestination::fromInput($shippingAddress) as $field => $value) {
            $metadataAddress[$field] = $value;
        }

        // Persist full address fields so delivery jobs can populate receiver_name /
        // receiver_address even when the sh_order_addresses row has null columns.
        foreach ([
            'first_name',
            'last_name',
            'street_address',
            'street_address_plus',
            'postal_code',
            'city',
            'state',
            'phone_number',
            'latitude',
            'longitude',
        ] as $field) {
            $value = data_get($shippingAddress, $field);
            if (is_scalar($value) && trim((string) $value) !== '') {
                $metadataAddress[$field] = trim((string) $value);
            }
        }

        if ($metadataAddress === []) {
            return;
        }

        $metadata = $this->decodeMetadata($order->getAttribute('metadata'));
        $existingAddress = data_get($metadata, 'shipping_address');
        $metadata['shipping_address'] = array_merge(
            is_array($existingAddress) ? $existingAddress : [],
            $metadataAddress,
        );

        // Rows written before the neutral keys existed may carry legacy names.
        $metadata['shipping_address'] = AddressDestination::normalize($metadata['shipping_address']);

        // Only what checkout already holds: coordinates the customer sent become
        // the pin point. Geocoding is never done here (no external call inside
        // the order transaction); a driver that RequiresCoordinates resolves
        // them lazily in its fulfilment path (CreateRajaOngkirDeliveryForShipment).
        if (blank($metadata['shipping_address'][AddressDestination::PIN_POINT] ?? null)
            && is_numeric($metadata['shipping_address']['latitude'] ?? null)
            && is_numeric($metadata['shipping_address']['longitude'] ?? null)) {
            $metadata['shipping_address'][AddressDestination::PIN_POINT] = $metadata['shipping_address']['latitude']
                .','.$metadata['shipping_address']['longitude'];
        }

        $order->forceFill([
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
        ])->save();
    }

    /**
     * The customer's payment selection, under the neutral metadata.payment
     * bucket whatever the driver (drivers read their own channel from it).
     */
    private function storePaymentMetadata(Order $order, mixed $checkout): void
    {
        $selectedPayment = (array) data_get($checkout, 'payment.0', []);
        $channelCode = data_get($selectedPayment, 'channel_code');
        $paymentType = data_get($selectedPayment, 'payment_type');
        $slug = strtolower(trim((string) data_get($selectedPayment, 'slug', '')));

        if (! $paymentType && $slug === 'cod') {
            $paymentType = 'cod';
        } elseif (! $paymentType && ($slug === 'bank-transfer' || str_contains($slug, 'transfer'))) {
            $paymentType = 'bank_transfer';
        }

        // The driver is recorded for every order: it stays the order's own
        // (PaymentActions::driverCode()) when the method is moved to another
        // gateway later.
        $metadata = $this->decodeMetadata($order->getAttribute('metadata'));
        $paymentMeta = is_array($metadata['payment'] ?? null) ? $metadata['payment'] : [];
        $paymentMeta['driver'] = $this->paymentDriver($order, $checkout);

        if ($channelCode) {
            $paymentMeta['channel_code'] = (string) $channelCode;
        }
        if ($paymentType) {
            $paymentMeta['payment_type'] = (string) $paymentType;
        }

        $metadata['payment'] = $paymentMeta;

        $order->forceFill([
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
        ])->save();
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
     * Whether every package of the plan was quoted for the goods value of its
     * lines at the cart's prices now.
     *
     * @param  array<int, ParcelQuote>  $asked
     */
    private function quotedForCartPrices(AllocationPlan $plan, array $asked, Cart $cart): bool
    {
        foreach ($plan->shipments as $shipment) {
            $quote = $asked[$shipment->inventory_id] ?? null;

            if ($quote instanceof ParcelQuote && $quote->itemValue !== ShipmentItemValue::forCart($cart, $shipment->lines)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The plan lists exactly these products in exactly these quantities (the
     * cart's lines now, or the items of the order written from them). A
     * product the plan does not know, a product that is not in the plan, or
     * a changed quantity means the plan and the rates picked for it (weight,
     * item value) are stale. A plan is never short: SuggestAllocation
     * allocates the whole cart or refuses.
     *
     * @param  array<string, int>  $quantities  purchasable key => quantity
     */
    private function planMatches(AllocationPlan $plan, array $quantities): bool
    {
        $planned = [];

        foreach ($plan->shipments as $shipment) {
            foreach ($shipment->lines as $line) {
                $key = $line['purchasable_type'].':'.$line['purchasable_id'];
                $planned[$key] = ($planned[$key] ?? 0) + (int) $line['qty'];
            }
        }

        ksort($planned);
        ksort($quantities);

        return $planned === $quantities;
    }

    /**
     * @return array<string, int> purchasable key => quantity
     */
    private function cartQuantities(Cart $cart): array
    {
        $quantities = [];

        foreach ($cart->lines()->with('purchasable')->get() as $line) {
            $key = self::purchasableKey($line->purchasable, (string) $line->purchasable_type, (int) $line->purchasable_id);
            $quantities[$key] = ($quantities[$key] ?? 0) + (int) $line->quantity;
        }

        return $quantities;
    }

    /**
     * @return array<string, int> purchasable key => quantity
     */
    private function orderedQuantities(Order $order): array
    {
        $quantities = [];

        foreach ($order->items()->with('product')->get() as $item) {
            $key = self::purchasableKey($item->product, (string) $item->product_type, (int) $item->product_id);
            $quantities[$key] = ($quantities[$key] ?? 0) + (int) $item->quantity;
        }

        return $quantities;
    }

    /**
     * The key a plan line has for this purchasable: its morph class (as
     * SuggestAllocation writes it) and id.
     */
    private static function purchasableKey(mixed $purchasable, string $type, int $id): string
    {
        return ($purchasable instanceof Model ? $purchasable->getMorphClass() : $type).':'.$id;
    }

    private function resolveAllocationPlan(Cart $cart, mixed $checkout): AllocationPlan
    {
        return AllocationPlan::from(data_get($checkout, 'allocation_plan') ?? data_get($checkout, 'allocation'))
            ?? resolve(SuggestAllocation::class)->handle(
                $cart,
                (array) data_get($checkout, 'shipping_address', []),
            );
    }

    /**
     * What the order charges for shipping: the rate of every package of the
     * plan, or the single picked option for a plan without packages.
     *
     * @param  array<int, array<string, mixed>>  $shipmentRates  SelectedShipmentRates::asQuoted()
     */
    private function shippingTotal(AllocationPlan $allocationPlan, mixed $checkout, array $shipmentRates): int
    {
        if ($allocationPlan->shipments === []) {
            return (int) data_get($checkout, 'shipping_option.0.price', 0);
        }

        $total = 0;

        foreach ($allocationPlan->shipments as $shipmentDraft) {
            $total += $this->rateCost($shipmentRates[$shipmentDraft->inventory_id]);
        }

        return $total;
    }

    private function totalChangedMessage(int $total, ?string $droppedCoupon): string
    {
        $replace = ['total' => 'Rp'.number_format($total, 0, ',', '.'), 'code' => $droppedCoupon];

        return $droppedCoupon !== null
            ? __('Kode promo :code sudah tidak berlaku. Total pesananmu sekarang :total. Periksa lagi sebelum membuat pesanan.', $replace)
            : __('Harga di keranjangmu berubah. Total pesananmu sekarang :total. Periksa lagi sebelum membuat pesanan.', $replace);
    }

    /**
     * @param  array<int, array<string, mixed>>  $shipmentRates  SelectedShipmentRates::asQuoted()
     */
    private function storeShipments(Order $order, AllocationPlan $allocationPlan, array $shipmentRates): void
    {
        foreach ($allocationPlan->shipments as $shipmentDraft) {
            $rate = $shipmentRates[$shipmentDraft->inventory_id];
            $cost = $this->rateCost($rate);
            $rate = $this->normalizeRate($rate, $cost);

            $carrierCode = $this->rateString($rate, 'carrier_code');
            $serviceCode = $this->rateString($rate, 'service_code')
                ?? $this->rateString($rate, 'id');

            $shipment = OrderShipment::query()->create([
                'order_id' => $order->id,
                'inventory_id' => $shipmentDraft->inventory_id,
                // Shopper shipping driver that quoted the selected rate.
                'driver' => $this->rateString($rate, 'driver'),
                'carrier_id' => $this->carrierId($rate),
                'carrier_code' => $carrierCode,
                // As the checkout named it; the provider's own name ("JNT") stays in metadata.rate.
                'carrier_name' => $this->rateString($rate, 'carrier_name')
                    ?? $this->rateString($rate, 'shipping_name')
                    ?? $this->rateString($rate, 'name')
                    ?? ($carrierCode !== null ? strtoupper($carrierCode) : null),
                'service_code' => $serviceCode,
                'service_name' => $this->rateString($rate, 'service_name')
                    ?? $serviceCode,
                'cost' => $cost,
                'currency_code' => $this->rateString($rate, 'currency_code')
                    ?? $this->rateString($rate, 'currency')
                    ?? $order->currency_code,
                'status' => 'pending',
                'metadata' => $rate === [] ? null : ['rate' => $rate],
            ]);

            foreach ($shipmentDraft->lines as $line) {
                $shipment->lines()->create([
                    'purchasable_type' => $line['purchasable_type'],
                    'purchasable_id' => $line['purchasable_id'],
                    'qty' => $line['qty'],
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $rate
     */
    private function rateCost(array $rate): int
    {
        return (int) (data_get($rate, 'amount')
            ?? data_get($rate, 'price')
            ?? data_get($rate, 'cost')
            ?? 0);
    }

    /**
     * Let the driver that quoted the rate rewrite it into the shape its own
     * fulfilment needs (NormalizesSelectedRates). A rate without a driver
     * (checkout sessions older than driver tracking) goes to the single
     * configured fulfilling driver, as before.
     *
     * @param  array<string, mixed>  $rate
     * @return array<string, mixed>
     */
    private function normalizeRate(array $rate, int $cost): array
    {
        if ($rate === []) {
            return $rate;
        }

        $code = $this->rateString($rate, 'driver');
        $capabilities = resolve(ShippingCapabilities::class);

        try {
            $driver = $code !== null
                ? Shipping::driver($code)
                : $capabilities->fulfillerFor(new OrderShipment);
        } catch (Throwable) {
            $driver = null;
        }

        return $driver instanceof NormalizesSelectedRates
            ? $driver->normalizeSelectedRate($rate, $cost)
            : $rate;
    }

    /**
     * The Shopper carrier the selected rate belongs to, when it still exists.
     *
     * @param  array<string, mixed>  $rate
     */
    private function carrierId(array $rate): ?int
    {
        $id = data_get($rate, 'carrier_id');

        return is_numeric($id) && Carrier::query()->whereKey((int) $id)->exists() ? (int) $id : null;
    }

    /**
     * @param  array<string, mixed>  $rate
     */
    private function rateString(array $rate, string $key): ?string
    {
        $value = data_get($rate, $key);

        return is_scalar($value) && $value !== '' ? (string) $value : null;
    }

    /**
     * A payment reference created before the order (checkout sessions that
     * carry one) is recorded as the Initiate transaction of the order's own
     * payment driver.
     */
    private function storePaymentReference(Order $order, mixed $checkout): void
    {
        $reference = data_get($checkout, 'payment_reference')
            ?? data_get($checkout, 'payment.0.payment_reference')
            ?? data_get($checkout, 'payment.0.payment_id');

        if (! is_string($reference) || trim($reference) === '') {
            return;
        }

        PaymentTransaction::query()->updateOrCreate(
            [
                'order_id' => $order->id,
                'reference' => trim($reference),
            ],
            [
                'payment_method_id' => $order->payment_method_id,
                'driver' => $this->paymentDriver($order, $checkout),
                'type' => TransactionType::Initiate,
                'amount' => (int) $order->price_amount,
                'currency_code' => $order->currency_code,
                'status' => TransactionStatus::Pending,
                'metadata' => ['payment_reference' => trim($reference)],
            ],
        );
    }

    private function paymentDriver(Order $order, mixed $checkout): string
    {
        $order->loadMissing('paymentMethod');
        $driver = $order->paymentMethod?->driver ?? data_get($checkout, 'payment.0.driver');

        return is_string($driver) && trim($driver) !== '' ? trim($driver) : 'manual';
    }

    /**
     * Refuses a line that can no longer be bought and gives every line
     * today's catalog price, unsaved.
     */
    private function priceLinesNow(Cart $cart): void
    {
        $cart->load(['lines.purchasable']);

        foreach ($cart->lines as $line) {
            $purchasable = $line->purchasable;

            if (! $purchasable instanceof Model) {
                abort(422, __('Some products in your cart are no longer available. Please update your cart.'));
            }

            if (method_exists($purchasable, 'trashed') && $purchasable->trashed()) {
                abort(422, __('Some products in your cart are no longer available. Please update your cart.'));
            }

            $product = $purchasable instanceof ProductVariant
                ? $purchasable->product
                : $purchasable;

            if (! $product instanceof Product) {
                abort(422, __('Some products in your cart are no longer available. Please update your cart.'));
            }

            if (method_exists($product, 'trashed') && $product->trashed()) {
                abort(422, __('Some products in your cart are no longer available. Please update your cart.'));
            }

            if ($product->type === ProductType::External) {
                abort(422, __('Produk eksternal tidak dapat dibeli melalui checkout.'));
            }

            if (! $product->is_visible || ($product->published_at !== null && $product->published_at->isFuture())) {
                abort(422, __('Some products in your cart are no longer published. Please update your cart.'));
            }

            $livePrice = method_exists($purchasable, 'getPrice')
                ? $purchasable->getPrice($cart->currency_code)
                : null;

            // No price in the cart's currency any more (staff deleted it): the
            // price the line was added at is no catalog price of today.
            if ($livePrice === null) {
                abort(422, __('Harga produk belum tersedia.'));
            }

            if ((int) $livePrice->amount <= 0) {
                abort(422, __('Harga produk tidak valid.'));
            }

            $line->unit_price_amount = (int) $livePrice->amount;
        }
    }

    /**
     * Orders that use the same coupon go one at a time, from before anything
     * in their transaction references the discount (right after the cart
     * row, CartLock's order). Writing a cart line adjustment takes a FOR KEY
     * SHARE lock on the discount row, and reserving a use then locks it FOR
     * UPDATE: two checkouts that both held the shared lock deadlocked on
     * PostgreSQL.
     */
    private function lockCoupon(Cart $cart): void
    {
        if (blank($cart->coupon_code)) {
            return;
        }

        Discount::query()
            ->whereRaw('lower(code) = ?', [mb_strtolower(trim((string) $cart->coupon_code))])
            ->lockForUpdate()
            ->value('id');
    }

    /**
     * Holds the rows Shopper's LockingStockReserver locks for the cart's
     * lines (each purchasable that tracks inventory) in the store's stock
     * lock order (StockLock), with the components of each bundle among them.
     * Shopper takes them line by line in cart order: two orders of the same
     * products added in opposite orders, or an order and a staff allocation
     * move, each held a row the other needed (PostgreSQL 40P01). Shopper's
     * locks then re-lock rows held here. The lines' purchasables are read
     * again once held: their backorder flag is the one the order runs with.
     *
     * @return array<string, StockRecipe> "type:id" of each SKU whose stock the order moves => its recipe
     *
     * @throws BundleChanged
     */
    private function holdStockRows(Cart $cart): array
    {
        $recipes = StockLock::hold($cart->loadMissing('lines.purchasable')->lines
            ->map(static fn (CartLine $line): mixed => $line->purchasable)
            ->filter(static fn (mixed $purchasable): bool => $purchasable instanceof Model && $purchasable instanceof Stockable && $purchasable->tracksInventory()));
        $cart->lines->load('purchasable');

        return $recipes;
    }

    /**
     * A coupon that no longer gives a discount is taken off the cart. App
     * builds that confirm no total are told a coupon that ran out (or that
     * they already used) is gone instead of being charged the full price.
     *
     * @return string|null The coupon taken off the cart because it no longer applies
     */
    private function sanitizeCouponBeforeOrder(Cart $cart, bool $totalConfirmed): ?string
    {
        if (blank($cart->coupon_code)) {
            return null;
        }

        $discount = Discount::query()
            ->whereRaw('lower(code) = ?', [mb_strtolower(trim((string) $cart->coupon_code))])
            ->first();

        if (! $totalConfirmed && RefreshCartLines::usedByCustomer($discount, $cart)) {
            throw new DiscountLimitReachedException;
        }

        $code = resolve(RefreshCartLines::class)->dropLapsedCoupon($cart);

        if ($code !== null && ! $totalConfirmed && $discount?->hasReachedLimit()) {
            throw new DiscountLimitReachedException;
        }

        return $code;
    }
}
