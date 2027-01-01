<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Cart\RefreshCartLines;
use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\Checkout\FetchPaymentMethods;
use App\Actions\Checkout\InitiateOrderPayment;
use App\Actions\Checkout\PersistUserShippingAddress;
use App\Actions\Checkout\SaveCheckoutAddress;
use App\Actions\Checkout\SelectedShipmentRates;
use App\Actions\CreateOrder;
use App\Actions\GetCountriesByZone;
use App\Actions\Notify\NotifyOrderCustomer;
use App\Actions\Shipping\DispatchShipmentFulfillment;
use App\Actions\Warehouse\SuggestAllocation;
use App\DTO\AllocationPlan;
use App\DTO\CountryByZoneData;
use App\Enums\OrderNotificationType;
use App\Http\Controllers\Controller;
use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Payment\PaymentActions;
use App\Payment\PaymentMethodCatalog;
use App\Shipping\AddressDestination;
use App\Shipping\AddressRules;
use App\Shipping\SelectedRate;
use App\Shipping\ShippingCapabilities;
use App\Shipping\ShippingQuoteContext;
use App\Shipping\ShippingQuoteFailure;
use App\Support\AppSalesChannel;
use App\Support\CartChanged;
use App\Support\CartOwner;
use App\Support\CartPricing;
use App\Support\CheckoutCurrency;
use App\Support\CustomerCart;
use App\Support\CustomerCatalogPresenter;
use App\Support\CustomerCheckoutState;
use App\Support\OrderPaymentType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use LogicException;
use Shopper\Cart\Exceptions\InsufficientStockException;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\PaymentMethod;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class CheckoutController extends Controller
{
    public function __construct(
        private readonly CustomerCart $customerCart,
        private readonly CustomerCheckoutState $checkoutState,
        private readonly CustomerCatalogPresenter $presenter,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $this->customer($request);
        // The customer's cart (created when there is none) cleaned, priced
        // and loaded while it is held and checked as the customer's
        // (CartOwner::read()): the answer shows the lines and coupon it held
        // then. The quotes below read no line of it again.
        [$cart, $notices, $context, $stored] = CartOwner::app($user, null)?->read(static function (?Cart $cart): array {
            if (! $cart instanceof Cart) {
                throw new LogicException('CartOwner::read() creates the customer\'s cart.');
            }

            $notices = resolve(RefreshCartLines::class)->handle($cart);
            // The cart as stored now, priced in memory: the answer writes no
            // pricing row, and shows the coupon and total an order is charged.
            $context = resolve(CartPricing::class)->quote($cart);
            $cart->lines->loadMorph('purchasable', [
                ProductVariant::class => ['media', 'product.media'],
                Product::class => ['media'],
            ]);

            return [$cart, $notices, $context, CartCheckout::of($cart)];
        }, create: []) ?? throw new LogicException('A signed-in request has a cart owner.');
        $state = $stored->checkout();
        $address = is_array($state['shipping_address'] ?? null) ? $state['shipping_address'] : null;
        $capabilities = resolve(ShippingCapabilities::class);
        $destinationDriver = $capabilities->destinationDriverCode();

        $rates = [];
        $allocationPayload = null;
        $ratesByShipment = [];
        $quotePlan = null;
        // Checkout sells in rupiah only (CheckoutCurrency): a cart in another
        // currency is quoted no courier and listed no payment method.
        $sellable = CheckoutCurrency::accepts($cart->currency_code);
        $quote = is_array($address) && $cart->lines->isNotEmpty() && $sellable ? $this->quoteCart($cart, $address) : null;
        if ($quote !== null) {
            $rates = $quote['rates'];
            $ratesByShipment = $quote['by_shipment'];
            $quotePlan = $quote['plan'];
            if ($quotePlan instanceof AllocationPlan) {
                $inventoryIds = array_map(static fn ($s): int => $s->inventory_id, $quotePlan->shipments);
                $inventories = Inventory::query()->whereIn('id', $inventoryIds)->get()->keyBy('id');
                $allocationPayload = array_map(static fn ($s): array => [
                    'inventory_id' => $s->inventory_id,
                    'inventory_name' => $inventories->get($s->inventory_id)?->getAttribute('name') ?? (string) $s->inventory_id,
                    'lines' => $s->lines,
                ], $quotePlan->shipments);
            }
        }

        $hasSelectedShipping = is_array($state['shipping_option'][0] ?? null)
            || (is_array($state['shipping_options_by_shipment'] ?? null) && $state['shipping_options_by_shipment'] !== []);

        // A courier whose price changed or that is no longer offered is
        // picked again, as on web checkout: the order charges the picked rate.
        // So is one picked for a bundle staff relinked since (or a SKU they
        // made a bundle), and one for a cart no warehouse can ship now (no
        // plan). A plan that could not be read (no quote: a query or a
        // provider failed) says nothing about the cart: the courier stays.
        $selectedRates = resolve(SelectedShipmentRates::class);
        if ($hasSelectedShipping && (! $sellable || ($quote !== null && ! ($quotePlan instanceof AllocationPlan
            && $selectedRates->coverPlan($quotePlan, $state) && $selectedRates->stillQuoted($quotePlan, $state, $ratesByShipment)
            && $quotePlan->sameBundlesAs($state['allocation_plan'] ?? null))))) {
            unset($state['shipping_option'], $state['shipping_options_by_shipment'], $state['allocation_plan']);
            $stored->dropDelivery();
        }

        $countryId = is_array($address) ? (int) ($address['country_id'] ?? 0) : 0;
        if ($countryId < 1) {
            $countryId = (int) ($this->defaultCountry()?->countryId ?? 0);
        }

        $methods = $sellable ? $this->appPaymentMethods($countryId) : [];

        $context = $cart->lines->isEmpty() ? null : $context;
        $selectedByShipment = is_array($state['shipping_options_by_shipment'] ?? null)
            ? array_map(static fn ($r): int|string|null => is_array($r) ? SelectedRate::optionKeyOf($r) : null, $state['shipping_options_by_shipment'])
            : [];
        $ratesFeedback = $sellable ? $this->shippingRatesFeedback(
            $address,
            $cart->lines->isEmpty(),
            $allocationPayload,
            $rates,
            $ratesByShipment,
            $quote === null,
        ) : ['hint' => CheckoutCurrency::message(), 'failure' => ['reason' => 'checkout_currency', 'retry_at_wib' => null]];

        return response()->json([
            'data' => [
                'cart' => $this->presenter->cart($cart, $context, $notices),
                // Neutral destination keys plus rajaongkir_* aliases for app
                // builds released before the neutral keys existed. Like web
                // checkout, a destination outside today's driver vocabulary
                // (stale after a provider switch) is cleared, so the app never
                // posts a foreign id back as the current driver's. Without a
                // destination driver nothing reads the id and it is echoed;
                // an address without one gets a free-text legacy id so old
                // builds reuse it without a new search.
                'shipping_address' => is_array($address)
                    ? AddressDestination::withLegacyKeys($destinationDriver !== null
                        ? AddressDestination::forDriver($address, $capabilities->destinationDriverFamilyCodes())
                        : $address, freeTextFallback: $destinationDriver === null)
                    : null,
                // Echoed as the key it was picked by (one of shipping_rates),
                // with the `amount` the app reads also on picks stored before
                // the website wrote it (split deliveries).
                'shipping_option' => is_array($state['shipping_option'][0] ?? null)
                    ? [...SelectedRate::forCustomer(SelectedRate::priced($state['shipping_option'][0])), 'service_code' => SelectedRate::optionKeyOf($state['shipping_option'][0])]
                    : null,
                'shipping_rates' => array_map(SelectedRate::forCustomer(...), $rates),
                'allocation' => $allocationPayload,
                'shipping_rates_by_shipment' => $ratesByShipment === [] ? (object) [] : array_map(
                    static fn (array $rows): array => array_map(SelectedRate::forCustomer(...), $rows),
                    $ratesByShipment,
                ),
                'shipping_options_by_shipment' => $selectedByShipment === [] ? (object) [] : $selectedByShipment,
                'shipping_capabilities' => $capabilities->toApi(),
                'shipping_rates_hint' => $ratesFeedback['hint'],
                'shipping_rates_failure' => $ratesFeedback['failure'],
                'payment_methods' => $methods,
                // Picked for the checkout as shown here, not for an earlier one.
                'payment' => $this->checkoutState->payment($user, $stored),
                // The checkout this answer shows: place order sends it back,
                // and orders nothing once web or another request changed it.
                'checkout_revision' => $stored->version(),
                'saved_addresses' => resolve(PersistUserShippingAddress::class)->mapSavedAddressesForCheckout($user, withLegacyKeys: true),
            ],
        ]);
    }

    public function applySavedAddress(Request $request): JsonResponse
    {
        $data = $request->validate([
            'address_id' => ['required', 'integer'],
        ]);

        $user = $this->customer($request);
        CartChanged::unlessShownBy($request, $this->customerCart->open($user));
        $address = $user->addresses()->whereKey($data['address_id'])->firstOrFail();
        $mapped = resolve(PersistUserShippingAddress::class)->toCheckoutShippingAddress($address);
        if ($mapped === null) {
            return response()->json([
                'message' => array_values(AddressRules::errors($address->only(['phone_number', 'postal_code'])))[0]
                    ?? 'Alamat belum punya kecamatan tujuan. Pilih kecamatan dulu.',
            ], 422);
        }

        $this->saveAddress($user, $this->shownCart($request, $user), $mapped, $this->heldCheck($request, $user));

        return $this->show($request);
    }

    public function saveShippingAddress(Request $request): JsonResponse
    {
        // A screen of a cart ordered meanwhile saves nothing, not even to the
        // address book (and creates no cart).
        CartChanged::unlessShownBy($request, $this->customerCart->open($this->customer($request)));
        $capabilities = resolve(ShippingCapabilities::class);
        $destinationRule = $capabilities->requiresDestination()
            ? ['required', 'string', 'max:50']
            : ['nullable', 'string', 'max:50'];

        // Neutral fields; app builds already in the stores send rajaongkir_*
        // holding an id of today's destination driver (see fromRequest()).
        $request->merge(AddressDestination::fromRequest($request->all(), $capabilities->destinationDriverCode()));
        AddressRules::normalizePhone($request);

        $data = $this->validateWithLegacyErrorKeys($request, [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'street_address' => ['required', 'string', 'max:255'],
            'street_address_plus' => ['nullable', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:255'],
            'state' => ['nullable', 'string', 'max:255'],
            ...AddressRules::rules(),
            ...AddressDestination::rules($destinationRule),
            'latitude' => ['nullable', 'numeric'],
            'longitude' => ['nullable', 'numeric'],
        ]);

        $data = AddressDestination::normalize($data, $capabilities->destinationDriverCode());

        $zone = $this->defaultCountry();
        $data['country_id'] = $zone?->countryId;
        if (! $data['country_id']) {
            return response()->json(['message' => 'Wilayah pengiriman belum tersedia.'], 422);
        }

        if (filled($data['latitude'] ?? null) && filled($data['longitude'] ?? null) && blank($data[AddressDestination::PIN_POINT] ?? null)) {
            $data[AddressDestination::PIN_POINT] = $data['latitude'].','.$data['longitude'];
        }

        $user = $this->customer($request);

        $cart = $this->shownCart($request, $user);

        // Builds released before shipping_capabilities reusing an address (no
        // destination driver) send no province: keep the one of that region.
        $current = CartCheckout::of($cart)->shipping_address;
        if (! $request->has('state') && is_array($current)
            && (string) ($current['postal_code'] ?? '') === (string) $data['postal_code']
            && (string) ($current['city'] ?? '') === (string) $data['city']) {
            $data['state'] = $current['state'] ?? null;
        }

        // The address book and the cart are written together, or neither.
        // Another receiver voids the delivery and payment picked for the previous one.
        if (resolve(SaveCheckoutAddress::class)->handle($user, $cart, $data, $this->heldCheck($request, $user))) {
            $this->checkoutState->forget($user);
        }

        return $this->show($request);
    }

    public function saveShippingOption(Request $request): JsonResponse
    {
        $user = $this->customer($request);
        $cart = $this->customerCart->current($user);

        // Picked on the screen that offered it, for the checkout that screen
        // showed (checkout_revision): once the website saved another
        // receiver, the courier is not stored for an address the buyer did
        // not see. App builds released before it send none and pick for the
        // address stored now. Quoted for that address, and stored only while
        // the checkout still holds it.
        $stored = CartCheckout::of($cart);
        $shown = $request->input('checkout_revision');

        if ($shown !== null && $stored->version() !== $shown) {
            return response()->json(['message' => __('Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman.')], 422);
        }

        $address = $stored->shipping_address;
        if (! is_array($address)) {
            return response()->json(['message' => 'Alamat pengiriman belum diisi.'], 422);
        }

        if (! CheckoutCurrency::accepts($cart->currency_code)) {
            return response()->json(['message' => CheckoutCurrency::message()], 422);
        }

        ['plan' => $plan, 'by_shipment' => $ratesByShipment, 'rates' => $rates] = $this->quoteCart($cart, $address)
            ?? ['plan' => null, 'by_shipment' => [], 'rates' => []];

        if (! $plan instanceof AllocationPlan) {
            return response()->json(['message' => 'Opsi pengiriman tidak tersedia.'], 422);
        }

        $selectedRates = resolve(SelectedShipmentRates::class);

        if ($request->has('rates') && is_array($request->input('rates'))) {
            $data = $request->validate([
                'rates' => ['required', 'array'],
                'rates.*' => ['required'],
            ]);

            $selectedByShipment = [];
            $totalPrice = 0;

            foreach ($plan->shipments as $shipment) {
                $code = $data['rates'][$shipment->inventory_id] ?? $data['rates'][(string) $shipment->inventory_id] ?? null;
                if ($code === null || (! is_string($code) && ! is_int($code))) {
                    return response()->json(['message' => 'Pilih kurir untuk setiap paket pengiriman.'], 422);
                }

                $row = SelectedRate::pick($ratesByShipment[$shipment->inventory_id] ?? [], $code);
                if (! is_array($row)) {
                    return response()->json(['message' => 'Opsi pengiriman tidak tersedia.'], 422);
                }

                $selectedByShipment[$shipment->inventory_id] = $selectedRates->stamp(SelectedRate::fromQuote($row), $shipment);
                $totalPrice += (int) ($row['amount'] ?? 0);
            }

            if (count($plan->shipments) === 1) {
                $onlyRate = reset($selectedByShipment);

                return $this->pickDelivery($request, $stored, [is_array($onlyRate) ? $onlyRate : []], [], $plan);
            }

            return $this->pickDelivery($request, $stored, [SelectedRate::splitSummary($totalPrice, (string) $cart->currency_code)], $selectedByShipment, $plan);
        }

        $data = $request->validate([
            // Shopper service codes are string|int: Shopper zone options
            // (manual carriers) quote the CarrierOption id as an integer.
            'service_code' => ['required', static function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) && ! is_int($value)) {
                    $fail('validation.string')->translate();
                }
            }],
        ]);

        $selected = SelectedRate::pick($rates, $data['service_code']);

        if (! is_array($selected)) {
            return response()->json(['message' => 'Opsi pengiriman tidak tersedia.'], 422);
        }

        // Generic fields plus whatever details the quoting driver attached.
        // A cart split over several warehouses ships every package with the
        // picked service, each at its own rate; shipping_option then only
        // sums them up (what the app shows and the payment amount checks).
        $selectedByShipment = [];

        if (count($plan->shipments) > 1) {
            foreach ($plan->shipments as $shipment) {
                $row = SelectedRate::pick($ratesByShipment[$shipment->inventory_id] ?? [], $data['service_code']);

                if (! is_array($row)) {
                    return response()->json(['message' => 'Opsi pengiriman tidak tersedia.'], 422);
                }

                $selectedByShipment[$shipment->inventory_id] = $selectedRates->stamp(SelectedRate::fromQuote($row), $shipment);
            }

            return $this->pickDelivery($request, $stored, [SelectedRate::fromQuote($selected)], $selectedByShipment, $plan);
        }

        return $this->pickDelivery($request, $stored, [$selectedRates->stamp(SelectedRate::fromQuote($selected), $plan->shipments[0])], [], $plan);
    }

    public function placeOrder(Request $request): JsonResponse
    {
        $data = $request->validate([
            'payment_method_id' => ['required', 'integer'],
            // The total the app showed; builds released before it leave the key out.
            'expected_total' => ['sometimes', 'required', 'integer', 'min:0'],
            // The checkout the app showed (checkout_revision of the checkout
            // endpoint); builds released before it leave the key out and
            // order the checkout stored now (AGENTS.md).
            'checkout_revision' => ['nullable', 'string', 'max:64'],
        ]);

        $user = $this->customer($request);
        $method = PaymentMethod::query()->where('is_enabled', true)->find($data['payment_method_id']);
        if (! $method) {
            return response()->json(['message' => 'Metode pembayaran tidak valid.'], 422);
        }

        // The checkout this submit orders: the cart's stored delivery, read
        // once, and only while it is the one the app showed. CreateOrder
        // refuses it if another request changed it since.
        $cart = $this->customerCart->current($user);
        $stored = CartCheckout::of($cart);
        $confirmed = isset($data['checkout_revision']) ? (string) $data['checkout_revision'] : null;

        if ($confirmed !== null && $stored->version() !== $confirmed) {
            return response()->json(['message' => __('Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman.')], 422);
        }

        $checkout = $stored->checkout();

        $countryId = (int) (data_get($checkout, 'shipping_address.country_id')
            ?: $this->defaultCountry()?->countryId
            ?: 0);
        $options = $countryId > 0 ? resolve(FetchPaymentMethods::class)->handle($countryId) : [];
        $selected = collect($options)->first(fn (array $row): bool => (int) $row['id'] === (int) $method->id);
        if (! is_array($selected)) {
            return response()->json(['message' => 'Metode pembayaran tidak tersedia.'], 422);
        }

        // Confirm-first gateways (ConfirmsBeforeOrder: card / embedded form)
        // must be confirmed before the order exists, which only web checkout
        // can do; the app would be left with an order it cannot pay.
        if (PaymentActions::confirmFirstDriver($selected['driver'] ?? null) !== null) {
            return response()->json(['message' => 'Metode pembayaran ini hanya tersedia di website.'], 422);
        }

        // The method goes with this submit only: a refused submit leaves the
        // checkout as another device or tab sees it.
        $checkout['payment'] = [$selected];

        if ($cart->lines->isEmpty()) {
            return response()->json(['message' => 'Keranjang kosong.'], 422);
        }

        if (! is_array(data_get($checkout, 'shipping_option.0'))) {
            return response()->json(['message' => 'Pilih kurir pengiriman dulu.'], 422);
        }

        // Freight is added to the goods only in their currency.
        if (! resolve(SelectedShipmentRates::class)->inCurrency($checkout, (string) $cart->currency_code)) {
            return response()->json(['message' => SelectedShipmentRates::otherCurrencyMessage()], 422);
        }

        // Checkout sells in rupiah only (CreateOrder refuses it again).
        if (! CheckoutCurrency::accepts($cart->currency_code)) {
            return response()->json(['message' => CheckoutCurrency::message()], 422);
        }

        if (OrderPaymentType::methodIsCod($method)
            && ! OrderPaymentType::shippingRatesSupportCod($checkout)) {
            return response()->json(['message' => 'Kurir yang dipilih tidak mendukung Cash on Delivery (COD). Pilih kurir atau metode pembayaran lain.'], 422);
        }

        // Reject a method the gateway would refuse for this amount *before*
        // the order exists (e.g. QRIS above its maximum).
        $payable = (int) resolve(CartPricing::class)->quote($cart)->total
            + (int) data_get($checkout, 'shipping_option.0.amount', data_get($checkout, 'shipping_option.0.price', 0));
        if ($message = PaymentMethodCatalog::amountOutOfRange($selected, $payable)) {
            return response()->json(['message' => $message], 422);
        }

        try {
            $order = resolve(CreateOrder::class)->handle(
                $checkout,
                $cart,
                isset($data['expected_total']) ? (int) $data['expected_total'] : null,
                confirmedVersion: $confirmed,
            );
        } catch (HttpExceptionInterface $e) {
            return response()->json([
                'message' => $e->getMessage() !== '' ? $e->getMessage() : 'Gagal membuat pesanan.',
            ], $e->getStatusCode());
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'Gagal membuat pesanan. Coba lagi sebentar.'], 422);
        }

        // From here the order exists and the cart is completed: always answer
        // with the order number, even if the payment step fails, so the app can
        // open the order and offer "retry payment" instead of a dead end.
        $this->checkoutState->forget($user);
        AppSalesChannel::mark($order);

        try {
            $notificationType = ($selected['driver'] ?? 'manual') === 'manual'
                ? OrderNotificationType::OrderPlaced
                : OrderNotificationType::AwaitingPayment;
            resolve(NotifyOrderCustomer::class)->handle($order, $notificationType);
        } catch (Throwable $e) {
            report($e);
        }

        // Same shared step as web checkout: Shopper's PaymentProcessingService
        // for every driver, answered with the driver's neutral payment action.
        $action = null;
        $paymentError = null;

        try {
            ['result' => $result, 'action' => $action] = resolve(InitiateOrderPayment::class)->handle(
                $order,
                $selected,
                ['return_url' => route('payment.return.mobile', ['order' => $order->number])],
            );

            if (! $result->success) {
                $paymentError = 'Pesanan dibuat, tetapi pembayaran belum bisa dibuat. Coba bayar ulang dari halaman pesanan.';
            } elseif (OrderPaymentType::isCod($order)) {
                resolve(DispatchShipmentFulfillment::class)->handle($order);
            }
        } catch (Throwable $e) {
            report($e);
            $paymentError = 'Pesanan dibuat, tetapi pembayaran belum bisa dibuat. Coba bayar ulang dari halaman pesanan.';
        }

        return response()->json([
            'data' => [
                'order_id' => $order->id,
                'number' => $order->number,
                'amount' => (int) $order->price_amount,
                'currency' => $order->currency_code,
                'payment_status' => $order->refresh()->payment_status->value,
                'payment_action' => $action,
                // Legacy key for app builds that predate payment_action.
                'payment' => PaymentActions::legacyInstructions($action),
                'payment_error' => $paymentError,
                'can_retry_payment' => $paymentError !== null && resolve(PaymentActions::class)->canRetry($order),
            ],
        ], 201);
    }

    /**
     * Payment methods the app can pay with: every available method except
     * confirm-first ones (embedded card forms the app cannot render).
     *
     * @return list<array<string, mixed>>
     */
    private function appPaymentMethods(int $countryId): array
    {
        if ($countryId < 1) {
            return [];
        }

        return array_values(array_filter(
            resolve(FetchPaymentMethods::class)->handle($countryId),
            static fn (array $method): bool => PaymentActions::confirmFirstDriver($method['driver'] ?? null) === null,
        ));
    }

    /**
     * Quote every package of the cart's allocation plan. The app picks one
     * service for the whole cart, so the rows it is offered are the services
     * every package can ship with, priced as the sum of the packages. No plan
     * for a cart no warehouse can ship now; null when the plan could not be
     * read for another reason (reported).
     *
     * @param  array<string, mixed>  $address
     * @return array{plan: AllocationPlan|null, by_shipment: array<int, list<array<string, mixed>>>, rates: list<array<string, mixed>>}|null
     */
    private function quoteCart(Cart $cart, array $address): ?array
    {
        resolve(ShippingQuoteContext::class)->restoreFailure(null);

        try {
            $plan = resolve(SuggestAllocation::class)->handle($cart, $address);
        } catch (InsufficientStockException) {
            return ['plan' => null, 'by_shipment' => [], 'rates' => []];
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        if ($plan->shipments === []) {
            return ['plan' => null, 'by_shipment' => [], 'rates' => []];
        }

        $byShipment = resolve(FetchDeliveryRates::class)->forPlan($plan, $address, $cart);

        $rates = $byShipment[$plan->shipments[0]->inventory_id];

        if (count($plan->shipments) > 1) {
            $rates = array_values(array_filter(array_map(
                static function (array $rate) use ($byShipment): ?array {
                    $amount = 0;
                    $supportsCod = true;

                    foreach ($byShipment as $packageRates) {
                        $match = SelectedRate::pick($packageRates, $rate['service_code']);

                        if (! is_array($match)) {
                            return null;
                        }

                        foreach (['is_cod', 'kiriminaja_cod', 'available_for_cash_on_delivery'] as $flag) {
                            if (array_key_exists($flag, $match) && $match[$flag] === false) {
                                $supportsCod = false;
                            }
                        }

                        $amount += (int) ($match['amount'] ?? 0);
                    }

                    $combined = [...$rate, 'amount' => $amount, 'shipping_cost' => $amount];

                    if (! $supportsCod) {
                        $combined['is_cod'] = false;
                    }

                    return $combined;
                },
                $rates,
            )));
        }

        // Cheapest first; a stable sort keeps the provider order for ties.
        usort($rates, static fn (array $a, array $b): int => (int) ($a['amount'] ?? 0) <=> (int) ($b['amount'] ?? 0));

        return ['plan' => $plan, 'by_shipment' => $byShipment, 'rates' => $rates];
    }

    /**
     * Parity with Shop\CheckoutController::shippingRatesHint(): returns a
     * customer-facing Indonesian hint and structured failure reason whenever
     * single-package rates or any multi-package shipment lacks courier options.
     *
     * @param  array<string, mixed>|null  $address
     * @param  list<array<string, mixed>>|null  $allocation
     * @param  list<array<string, mixed>>  $rates
     * @param  array<int|string, list<array<string, mixed>>>  $ratesByShipment
     * @param  bool  $planReadFailed  The plan could not be read (no quote: a query or provider failed), not a real shortage.
     * @return array{hint: ?string, failure: ?array{reason: string, retry_at_wib: ?string}}
     */
    private function shippingRatesFeedback(
        ?array $address,
        bool $cartIsEmpty,
        ?array $allocation,
        array $rates,
        array $ratesByShipment,
        bool $planReadFailed,
    ): array {
        if ($address === null || $cartIsEmpty) {
            return ['hint' => null, 'failure' => null];
        }

        $allPackagesHaveRates = $ratesByShipment !== []
            ? ! collect($ratesByShipment)->contains(
                static fn (mixed $opts): bool => ! is_array($opts) || $opts === []
            )
            : $rates !== [];

        if ($allPackagesHaveRates) {
            return ['hint' => null, 'failure' => null];
        }

        $capabilities = resolve(ShippingCapabilities::class);
        $destinationDrivers = $capabilities->destinationDriverCode() !== null
            ? $capabilities->destinationDriverFamilyCodes()
            : null;

        if ($capabilities->requiresDestination()
            && AddressDestination::id($address, $destinationDrivers) === null) {
            return [
                'hint' => __('Kecamatan tujuan pengiriman belum dipilih. Silakan kembali ke langkah Alamat dan pilih kecamatan dari hasil pencarian otomatis.'),
                'failure' => ['reason' => 'no_destination', 'retry_at_wib' => null],
            ];
        }

        if ($allocation === null || $allocation === []) {
            // A plan that could not be read (no quote: a query or a provider
            // failing) says nothing about stock, and the courier stays: the app
            // gets retry wording and UNAVAILABLE, not no_allocation.
            if ($planReadFailed) {
                return [
                    'hint' => __('Gagal mengambil tarif ongkir (gangguan koneksi ke layanan pengiriman). Silakan muat ulang halaman atau coba lagi beberapa saat.'),
                    'failure' => ['reason' => ShippingQuoteFailure::UNAVAILABLE, 'retry_at_wib' => null],
                ];
            }

            return [
                'hint' => __('Stok produk di keranjang tidak dapat dipenuhi oleh lokasi gudang toko saat ini.'),
                'failure' => ['reason' => 'no_allocation', 'retry_at_wib' => null],
            ];
        }

        $failure = resolve(ShippingQuoteContext::class)->lastFailure();

        $context = [
            'country_id' => $address['country_id'] ?? null,
            'provider_failure' => $failure === null ? null : [
                'driver' => $failure->driver,
                'reason' => $failure->reason,
                'message' => $failure->message,
            ],
            'configured_drivers' => $capabilities->drivers()->keys()->all(),
            'hint' => 'Enable a carrier with a CarrierOption for this zone in /cpanel (Settings > Zones), configure a shipping provider, or set shopper.shipping.fallback_to_zone_options.',
        ];
        $fingerprint = sha1(json_encode([
            $context['country_id'],
            $address['postal_code'] ?? null,
            $address['city'] ?? null,
            AddressDestination::id($address),
            $failure?->driver,
            $failure?->reason,
            $context['configured_drivers'],
        ]) ?: '');

        if (Cache::add('checkout:no-shipping-option:'.$fingerprint, true, now()->addHour())) {
            Log::notice('Checkout found no shipping option for the address.', $context);
        }

        if ($failure?->isQuota()) {
            $retryAtWib = $failure->retryAfter?->copy()->setTimezone('Asia/Jakarta')->translatedFormat('d M Y H:i') ?? '00:00';

            return [
                'hint' => __('Batas cek ongkir harian toko ini sudah tercapai. Silakan coba lagi setelah :time WIB atau hubungi kami untuk menyelesaikan pesanan.', [
                    'time' => $retryAtWib,
                ]),
                'failure' => ['reason' => ShippingQuoteFailure::QUOTA, 'retry_at_wib' => $retryAtWib],
            ];
        }

        // The store's own setup (a warehouse without its pin point): a retry
        // cannot help, so the shopper is not told to try again.
        if ($failure?->isSetup()) {
            return [
                'hint' => __('Ongkos kirim belum bisa dihitung karena pengaturan pengiriman toko belum lengkap. Silakan hubungi kami untuk menyelesaikan pesanan.'),
                'failure' => ['reason' => ShippingQuoteFailure::SETUP, 'retry_at_wib' => null],
            ];
        }

        if ($failure !== null) {
            return [
                'hint' => __('Gagal mengambil tarif ongkir (gangguan koneksi ke layanan pengiriman). Silakan muat ulang halaman atau coba lagi beberapa saat.'),
                'failure' => ['reason' => ShippingQuoteFailure::UNAVAILABLE, 'retry_at_wib' => null],
            ];
        }

        return [
            'hint' => __('Belum ada opsi pengiriman untuk alamat ini. Silakan periksa kembali alamat pengiriman atau hubungi kami.'),
            'failure' => ['reason' => ShippingQuoteFailure::UNAVAILABLE, 'retry_at_wib' => null],
        ];
    }

    /**
     * Validate, and mirror errors on neutral destination fields under their
     * legacy rajaongkir_* names so older app builds still highlight the field.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validateWithLegacyErrorKeys(Request $request, array $rules): array
    {
        try {
            return $request->validate($rules);
        } catch (ValidationException $e) {
            $errors = $e->errors();

            foreach (AddressDestination::LEGACY_KEYS as $legacy => $neutral) {
                if (isset($errors[$neutral]) && ! isset($errors[$legacy])) {
                    $errors[$legacy] = $errors[$neutral];
                }
            }

            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  array<string, mixed>  $address
     * @param  (\Closure(Cart): void)|null  $heldCheck
     */
    private function saveAddress(User $user, Cart $cart, array $address, ?\Closure $heldCheck): void
    {
        // Another receiver voids the delivery and payment picked for the
        // previous one. An ordered cart, or another than the screen showed
        // once held, is refused (CartCheckout::holdOpen()).
        if (CartCheckout::saveAddress($cart, $address, $heldCheck)) {
            $this->checkoutState->forget($user);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $shippingOption
     * @param  array<int, array<string, mixed>>  $byShipment
     */
    private function pickDelivery(Request $request, CartCheckout $stored, array $shippingOption, array $byShipment, AllocationPlan $plan): JsonResponse
    {
        if (! $stored->pickDelivery($shippingOption, $byShipment, $plan)) {
            return response()->json(['message' => __('Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman.')], 422);
        }

        return $this->show($request);
    }

    /**
     * The account's open cart, while it is the cart the screen named
     * (`cart_id`, optional: CartChanged::unlessShownBy()).
     *
     * @throws CartChanged
     */
    private function shownCart(Request $request, User $user): Cart
    {
        $cart = $this->customerCart->current($user);
        CartChanged::unlessShownBy($request, $cart);

        return $cart;
    }

    /**
     * What an address write checks once it holds the cart
     * (CartCheckout::holdOpen()): still the customer's (CartOwner), and the
     * cart the screen named (CartChanged::heldCheck(), when it names one).
     *
     * @return \Closure(Cart): void
     */
    private function heldCheck(Request $request, User $user): \Closure
    {
        $owner = CartOwner::app($user, null);
        $shown = CartChanged::heldCheck($request);

        return static function (Cart $cart) use ($owner, $shown): void {
            $owner?->confirmHeld($cart);

            if ($shown !== null) {
                $shown($cart);
            }
        };
    }

    private function customer(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function defaultCountry(): ?CountryByZoneData
    {
        $countries = resolve(GetCountriesByZone::class)->handle();

        return $countries->firstWhere('countryCode', 'ID') ?? $countries->first();
    }
}
