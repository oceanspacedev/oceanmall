<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shop;

use App\Actions\Cart\RefreshCartLines;
use App\Actions\Checkout\BuildShippingPackages;
use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\Checkout\FetchPaymentMethods;
use App\Actions\Checkout\InitiateOrderPayment;
use App\Actions\Checkout\PersistUserShippingAddress;
use App\Actions\Checkout\SaveCheckoutAddress;
use App\Actions\Checkout\SelectedShipmentRates;
use App\Actions\CreateOrder;
use App\Actions\Notify\NotifyOrderCustomer;
use App\Actions\Shipping\DispatchShipmentFulfillment;
use App\Actions\Warehouse\SuggestAllocation;
use App\Actions\ZoneSessionManager;
use App\CheckoutSession;
use App\DTO\AllocationPlan;
use App\DTO\CheckoutPurchase;
use App\DTO\ShipmentDraft;
use App\Enums\OrderNotificationType;
use App\Http\Controllers\Controller;
use App\Models\CartCheckout;
use App\Models\ConfirmFirstOutcome;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Payment\ConfirmFirstAttempt;
use App\Payment\ConfirmFirstAttempts;
use App\Payment\Contracts\ConfirmsBeforeOrder;
use App\Payment\Drivers\ConfirmFirstStripeDriver;
use App\Payment\PaymentActions;
use App\Payment\PaymentMethodCatalog;
use App\Shipping\AddressDestination;
use App\Shipping\AddressRules;
use App\Shipping\SelectedRate;
use App\Shipping\ShippingCapabilities;
use App\Shipping\ShippingQuoteContext;
use App\Support\CartGone;
use App\Support\CartOwner;
use App\Support\CartPricing;
use App\Support\CartStock;
use App\Support\CheckoutChanged;
use App\Support\CheckoutCurrency;
use App\Support\CustomerCart;
use App\Support\CustomerGone;
use App\Support\OrderPaymentType;
use App\Support\PlacedOrder;
use App\Support\ShipmentItemValue;
use App\Support\WebCart;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Exceptions\CartCompletedException;
use Shopper\Cart\Exceptions\InsufficientStockException;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Events\Orders\OrderPaid;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Payment\Contracts\PaymentDriver;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class CheckoutController extends Controller
{
    /** Session key holding the payment action of the order just placed. */
    public const PAYMENT_ACTION_SESSION = 'payment_action';

    public function index(Request $request): RedirectResponse|Response
    {
        $persistAddress = resolve(PersistUserShippingAddress::class);

        // The session's cart cleaned, priced and given the default address
        // while it is held and checked as the session's (CartOwner::read()):
        // the page shows the lines, coupon and address it held then. Quotes
        // below read no line of it again.
        [$cart, $notices, $context, $stored] = CartOwner::web()->read(static function (?Cart $cart) use ($persistAddress): array {
            if (! $cart instanceof Cart || $cart->lines()->doesntExist()) {
                return [null, [], null, null];
            }

            $notices = resolve(RefreshCartLines::class)->handle($cart);
            // The cart as stored now, priced in memory: the page writes no pricing row.
            $pricing = resolve(CartPricing::class);
            $context = $pricing->quote($cart);
            $stored = CartCheckout::of($cart);

            // Returning customers: reuse default saved address (incl. district)
            // so they land on shipping rates instead of retyping the form.
            if ($cart->lines->isNotEmpty() && $stored->shipping_address === null && ($user = Auth::user())) {
                $defaultAddress = $user->addresses()
                    ->where('shipping_default', true)
                    ->orderByDesc('updated_at')
                    ->first()
                    ?? $user->addresses()->orderByDesc('updated_at')->first();
                $applied = $defaultAddress !== null ? $persistAddress->toCheckoutShippingAddress($defaultAddress) : null;

                if ($applied !== null) {
                    $applied['country_id'] ??= ZoneSessionManager::ensureSession()?->countryId;
                    $stored->applyDefaultAddress($cart, $applied);
                    // The cart address drives the tax and the order address.
                    $context = $pricing->quote($cart);
                }
            }

            return [$cart, $notices, $context, $stored];
        });

        if ($notices !== []) {
            Inertia::flash('toast', ['type' => 'info', 'message' => implode(' ', $notices)]);
        }

        if (! $cart instanceof Cart || $cart->lines->isEmpty() || ! $stored instanceof CartCheckout) {
            return redirect()->route('shop.cart');
        }

        $checkoutCartId = session()->get('checkout_cart_id');

        if ($checkoutCartId !== null && $checkoutCartId !== $cart->id) {
            ConfirmFirstAttempts::dropForm();
            session()->forget([CheckoutSession::KEY, 'checkout_cart_id']);
        }

        session()->put('checkout_cart_id', $cart->id);

        $checkout = CheckoutSession::of($cart, $stored);
        $shippingAddress = data_get($checkout, 'shipping_address');
        $shippingOption = data_get($checkout, 'shipping_option.0');
        $payment = data_get($checkout, 'payment.0');

        // A checkout saved before the receiver rules: the buyer completes the
        // address before anything is quoted or paid.
        $addressErrors = is_array($shippingAddress) && $shippingAddress !== [] ? AddressRules::errors($shippingAddress) : [];

        if ($addressErrors !== []) {
            ConfirmFirstAttempts::dropForm();
            $stored->dropDelivery();
            session()->forget(CheckoutSession::PAYMENT);
            $checkout = Arr::only($checkout, ['shipping_address']);
            $shippingOption = null;
            $payment = null;
            Inertia::flash('toast', ['type' => 'error', 'message' => implode(' ', [...$notices, ...$addressErrors])]);
        }

        $deliveryOptions = [];
        $allocation = null;
        $deliveryOptionsByShipment = [];
        // True only when a read was attempted and failed for a reason that says
        // nothing about the cart (a query or a provider), so the hint can tell
        // the buyer to retry rather than blame stock. No read attempted stays
        // false.
        $planReadFailed = false;

        // Checkout sells in rupiah only (CheckoutCurrency): a cart in another
        // currency is offered no courier and no payment method, and loses
        // one stored before.
        $sellable = CheckoutCurrency::accepts($cart->currency_code);

        if (! $sellable && ($shippingOption || data_get($checkout, 'shipping_options_by_shipment'))) {
            ConfirmFirstAttempts::dropForm();
            $stored->dropDelivery();
            $checkout = Arr::except($checkout, ['shipping_option', 'shipping_options_by_shipment', 'allocation_plan', 'payment']);
            $shippingOption = null;
            $payment = null;
        }

        if ($shippingAddress && $addressErrors === [] && $sellable) {
            resolve(ShippingQuoteContext::class)->restoreFailure(null);

            $packages = resolve(BuildShippingPackages::class)->handle($cart);

            $resolved = $this->resolveAllocationAndRates($cart, $shippingAddress);
            [$allocation, $deliveryOptionsByShipment, $plan] = $resolved ?? [null, [], null];
            $planReadFailed = $resolved === null;

            if (count($deliveryOptionsByShipment) === 1) {
                $deliveryOptions = reset($deliveryOptionsByShipment) ?: [];
            } elseif ($allocation !== null && count($deliveryOptionsByShipment) === 0) {
                // The goods value of the cart the page read (CartOwner::read()), never the session's cart read again.
                $deliveryOptions = resolve(FetchDeliveryRates::class)->handle($shippingAddress, $packages, itemValue: ShipmentItemValue::ofCart($cart), currency: (string) $cart->currency_code);
            }

            // The plan is recomputed on every render: when it no longer
            // matches the picked rates (the cart now splits or merges, ships
            // from another warehouse, or a package's lines changed), the
            // customer picks the courier again. So is a picked rate the
            // couriers now quote at another price (or no longer quote): the
            // page shows the quote, the order charges the picked rate. So is
            // one picked for a bundle staff relinked since, or for a SKU they
            // made a bundle (place order refuses it: the buyer confirmed
            // other goods), and one for a cart no warehouse can ship now (no
            // plan: a bundle relinked to a part out of stock, say), as no
            // pick is stored without one. A plan that could not be read (a
            // query or a provider failed) says nothing about the cart: the
            // courier and the payment stay.
            $selectedRates = resolve(SelectedShipmentRates::class);
            if ($shippingOption && $resolved !== null && ! ($plan instanceof AllocationPlan
                && $selectedRates->coverPlan($plan, $checkout) && $selectedRates->stillQuoted($plan, $checkout, $deliveryOptionsByShipment)
                && $plan->sameBundlesAs($checkout['allocation_plan'] ?? null))) {
                ConfirmFirstAttempts::dropForm();
                $stored->dropDelivery();
                $checkout = Arr::except($checkout, ['shipping_option', 'shipping_options_by_shipment', 'allocation_plan', 'payment']);
                $shippingOption = null;
                $payment = null;
            }
        }

        $paymentOptions = [];
        $countryId = data_get($shippingAddress, 'country_id')
            ?? ZoneSessionManager::ensureSession()?->countryId;

        // An embedded payment form prepared for another purchase (a price,
        // coupon, courier or address changed since) leaves the page with its
        // method: picking the method again prepares it for this purchase.
        // Its payment stays open, so a return from another tab is settled.
        $form = session()->get(ConfirmFirstAttempts::FORM);

        if (is_array($form)) {
            $live = CheckoutPurchase::of($cart, $checkout, (int) $context->total);
            ConfirmFirstAttempts::adoptLegacyForm($live);

            if (! ConfirmFirstAttempts::find((string) ($form['driver'] ?? ''), (string) ($form['reference'] ?? ''))?->paysFor($live)) {
                ConfirmFirstAttempts::dropForm();
                session()->forget(CheckoutSession::PAYMENT);
                $form = null;
                $payment = null;
            }
        }

        if ($countryId && $sellable) {
            // confirm_in_page: the method is paid in an embedded form before
            // the order exists (paymentAction kind 'client_secret').
            $paymentOptions = array_map(
                static fn (array $option): array => [
                    ...$option,
                    'confirm_in_page' => self::confirmFirstDriver($option['driver'] ?? null) !== null,
                ],
                resolve(FetchPaymentMethods::class)->handle((int) $countryId),
            );
        }

        $maxStep = match (true) {
            (bool) $shippingOption => 3,
            $shippingAddress && $addressErrors === [] => 2,
            default => 1,
        };

        $requestedStep = (int) $request->integer('step', $maxStep);
        $step = min(max($requestedStep, 1), $maxStep);

        $selectedByShipment = data_get($checkout, 'shipping_options_by_shipment', []);

        $user = Auth::user();
        $capabilities = resolve(ShippingCapabilities::class);
        $destinationDrivers = $capabilities->destinationDriverCode() !== null
            ? $capabilities->destinationDriverFamilyCodes()
            : null;

        $cart->lines->loadMorph('purchasable', [
            ProductVariant::class => ['media', 'product.media'],
            Product::class => ['media'],
        ]);

        return Inertia::render('shop/checkout', [
            'cart' => $cart,
            'cartContext' => $context,
            'totalTaxLabel' => total_tax_label((int) $context->taxTotal, $cart),
            'savedAddresses' => $user
                ? $persistAddress->mapSavedAddressesForCheckout($user)
                : [],
            // Neutral keys for the form (sessions saved before the neutral keys
            // still carry rajaongkir_*), destination only in today's vocabulary.
            'shippingAddress' => is_array($shippingAddress)
                ? AddressDestination::forDriver($shippingAddress, $destinationDrivers)
                : $shippingAddress,
            'deliveryOptions' => array_map(SelectedRate::forCustomer(...), $deliveryOptions),
            'selectedDeliveryOption' => is_array($shippingOption)
                ? SelectedRate::optionKeyOf(is_array($shippingOption[0] ?? null) ? $shippingOption[0] : $shippingOption)
                : null,
            'allocation' => $allocation,
            'deliveryOptionsByShipment' => array_map(
                static fn (array $rows): array => array_map(SelectedRate::forCustomer(...), $rows),
                $deliveryOptionsByShipment,
            ),
            'selectedRatesByShipment' => collect($selectedByShipment)->map(
                fn (mixed $rate): string => is_array($rate) ? (string) (SelectedRate::optionKeyOf($rate) ?? '') : (string) $rate
            )->all(),
            'paymentOptions' => $paymentOptions,
            'selectedPaymentMethod' => $payment['id'] ?? null,
            // The checkout this page shows: place order sends it back, and
            // orders nothing once another tab or the app changed it.
            'checkoutRevision' => $stored->version(),
            // Who and where that checkout ships to, with which couriers: the
            // payment step shows it next to the pay button.
            'confirmation' => $shippingOption ? self::confirmation($checkout) : null,
            'step' => $step,
            // Neutral payment action for a confirm-in-page method prepared
            // before the order exists (ConfirmsBeforeOrder): the page renders
            // the embedded form registered for `driver`.
            'paymentAction' => $this->preparedPaymentAction($form),
            'shippingCapabilities' => resolve(ShippingCapabilities::class)->toInertia(),
            'shippingRatesHint' => $sellable ? $this->shippingRatesHint(
                is_array($shippingAddress) ? $shippingAddress : null,
                $allocation,
                $deliveryOptions,
                $deliveryOptionsByShipment,
                $planReadFailed,
            ) : CheckoutCurrency::message(),
            'couponCode' => $cart->coupon_code,
        ]);
    }

    /**
     * The receiver, address and picked couriers of a checkout, as stored.
     *
     * @param  array<string, mixed>  $checkout
     * @return array<string, mixed>
     */
    private static function confirmation(array $checkout): array
    {
        $address = (array) ($checkout['shipping_address'] ?? []);
        $byShipment = array_filter((array) ($checkout['shipping_options_by_shipment'] ?? []), is_array(...));
        $rates = $byShipment !== [] ? array_values($byShipment) : [(array) data_get($checkout, 'shipping_option.0')];

        return [
            'receiver' => trim((string) ($address['first_name'] ?? '').' '.(string) ($address['last_name'] ?? '')),
            'phone_number' => $address['phone_number'] ?? null,
            'street_address' => $address['street_address'] ?? null,
            'street_address_plus' => $address['street_address_plus'] ?? null,
            'city' => $address['city'] ?? null,
            'state' => $address['state'] ?? null,
            'postal_code' => $address['postal_code'] ?? null,
            'shipping' => array_map(static fn (array $rate): array => [
                'carrier_name' => $rate['carrier_name'] ?? null,
                'service_name' => $rate['service_name'] ?? $rate['name'] ?? null,
                'amount' => (int) ($rate['price'] ?? $rate['amount'] ?? 0),
                'currency' => $rate['currency'] ?? 'IDR',
            ], $rates),
            'shipping_total' => (int) data_get($checkout, 'shipping_option.0.price', 0),
        ];
    }

    /**
     * Actionable copy when step 2 has no courier options.
     *
     * @param  array<string, mixed>|null  $shippingAddress
     * @param  list<array<string, mixed>>|null  $allocation
     * @param  list<array<string, mixed>>  $deliveryOptions
     * @param  array<int|string, list<array<string, mixed>>>  $deliveryOptionsByShipment
     * @param  bool  $planReadFailed  The plan could not be read (a query or provider failed), not a real shortage.
     */
    private function shippingRatesHint(
        ?array $shippingAddress,
        ?array $allocation,
        array $deliveryOptions,
        array $deliveryOptionsByShipment,
        bool $planReadFailed,
    ): ?string {
        if ($shippingAddress === null) {
            return null;
        }

        $allPackagesHaveRates = $deliveryOptionsByShipment !== []
            ? ! collect($deliveryOptionsByShipment)->contains(
                static fn (mixed $opts): bool => ! is_array($opts) || $opts === []
            )
            : $deliveryOptions !== [];

        if ($allPackagesHaveRates) {
            return null;
        }

        $capabilities = resolve(ShippingCapabilities::class);
        $destinationDrivers = $capabilities->destinationDriverCode() !== null
            ? $capabilities->destinationDriverFamilyCodes()
            : null;

        if ($capabilities->requiresDestination()
            && AddressDestination::id($shippingAddress, $destinationDrivers) === null) {
            return __('Kecamatan tujuan pengiriman belum dipilih. Silakan kembali ke langkah Alamat dan pilih kecamatan dari hasil pencarian otomatis.');
        }

        if ($allocation === null || $allocation === []) {
            // A plan that could not be read (a query or a provider failing)
            // says nothing about stock, and the courier stays: tell the buyer
            // to retry, not that the cart cannot be fulfilled.
            if ($planReadFailed) {
                return __('Gagal mengambil tarif ongkir (gangguan koneksi ke layanan pengiriman). Silakan muat ulang halaman atau coba lagi beberapa saat.');
            }

            return __('Stok produk di keranjang tidak dapat dipenuhi oleh lokasi gudang toko saat ini.');
        }

        $failure = resolve(ShippingQuoteContext::class)->lastFailure();

        // Shoppers get neutral copy; the configuration hint goes to the log,
        // once per address and cause per hour (every step-2/3 render and
        // status poll lands here, so a zone without CarrierOptions would
        // otherwise flood the log).
        $context = [
            'country_id' => $shippingAddress['country_id'] ?? null,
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
            $shippingAddress['postal_code'] ?? null,
            $shippingAddress['city'] ?? null,
            AddressDestination::id($shippingAddress),
            $failure?->driver,
            $failure?->reason,
            $context['configured_drivers'],
        ]) ?: '');

        if (Cache::add('checkout:no-shipping-option:'.$fingerprint, true, now()->addHour())) {
            Log::notice('Checkout found no shipping option for the address.', $context);
        }

        if ($failure?->isQuota()) {
            return __('Batas cek ongkir harian toko ini sudah tercapai. Silakan coba lagi setelah :time WIB atau hubungi kami untuk menyelesaikan pesanan.', [
                'time' => $failure->retryAfter?->copy()->setTimezone('Asia/Jakarta')->translatedFormat('d M Y H:i') ?? '00:00',
            ]);
        }

        // The store's own setup (a warehouse without its pin point): a reload
        // cannot help, so the shopper is not told to try again.
        if ($failure?->isSetup()) {
            return __('Ongkos kirim belum bisa dihitung karena pengaturan pengiriman toko belum lengkap. Silakan hubungi kami untuk menyelesaikan pesanan.');
        }

        if ($failure !== null) {
            return __('Gagal mengambil tarif ongkir (gangguan koneksi ke layanan pengiriman). Silakan muat ulang halaman atau coba lagi beberapa saat.');
        }

        return __('Belum ada opsi pengiriman untuk alamat ini. Silakan periksa kembali alamat pengiriman atau hubungi kami.');
    }

    public function saveShippingAddress(Request $request): RedirectResponse
    {
        // Only the cart the page showed (WebCart::shown()): a stale page saves
        // nothing, not even to the address book.
        $cart = resolve(WebCart::class)->shown($request);
        $capabilities = resolve(ShippingCapabilities::class);
        $destinationRule = $capabilities->requiresDestination()
            ? ['required', 'string', 'max:50']
            : ['nullable', 'string', 'max:50'];

        // Neutral fields; legacy rajaongkir_* names are still accepted and
        // numeric ids from JSON/Inertia are coerced before string rules.
        $request->merge(AddressDestination::fromRequest($request->all(), $capabilities->destinationDriverCode()));
        AddressRules::normalizePhone($request);

        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'street_address' => ['required', 'string', 'max:255'],
            'street_address_plus' => ['nullable', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:255'],
            'state' => ['nullable', 'string', 'max:255'],
            ...AddressRules::rules(),
            ...AddressDestination::rules($destinationRule),
        ]);

        $data = AddressDestination::normalize($data, $capabilities->destinationDriverCode());

        $zone = ZoneSessionManager::ensureSession();
        $data['country_id'] = $zone?->countryId;

        if (! $data['country_id']) {
            return back()->withErrors([
                'city' => 'Wilayah pengiriman belum tersedia. Muat ulang halaman lalu coba lagi.',
            ]);
        }

        $user = Auth::user();

        // A delivery option is quoted for one destination: after the address
        // changes the customer picks it again, so the order is never charged
        // the previous address's rate. The same address saved again (a saved
        // address tapped once more) keeps what was picked for it. The
        // address book and the cart are written together, or neither.
        if (resolve(SaveCheckoutAddress::class)->handle($user instanceof User ? $user : null, $cart, $data, CartOwner::web()->confirmHeld(...))) {
            ConfirmFirstAttempts::dropForm();
            session()->forget(CheckoutSession::PAYMENT);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Alamat pengiriman disimpan.',
        ]);

        return redirect()->route('shop.checkout.index');
    }

    public function saveShippingOption(Request $request): RedirectResponse
    {
        $cart = resolve(CartSessionManager::class)->current();
        if (! $cart) {
            return redirect()->route('shop.cart');
        }

        // Picked on the page that offered it, for the checkout that page
        // showed (its checkoutRevision): once another tab or the app saved
        // another receiver, the courier is not stored for an address the
        // buyer did not see. Quoted for the address stored now, and stored
        // only while it still holds that address.
        $stored = CartCheckout::of($cart);

        if ($stored->version() !== $request->input('checkout_revision')) {
            return back()->withErrors([$request->has('rates') ? 'rates' : 'service_code' => __('Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman.')]);
        }

        $shippingAddress = $stored->shipping_address;

        if (! $shippingAddress) {
            return redirect()->route('shop.checkout.index');
        }

        // The page offers couriers only for the packages of a plan
        // (resolveAllocationAndRates), and so does the app: a cart no
        // warehouse can ship now (sold out since the page loaded) picks
        // nothing, and no delivery is stored without the plan it was quoted for.
        $field = $request->has('rates') ? 'rates' : 'service_code';

        if (! CheckoutCurrency::accepts($cart->currency_code)) {
            return back()->withErrors([$field => CheckoutCurrency::message()]);
        }

        try {
            $allocationPlan = resolve(SuggestAllocation::class)->handle($cart, $shippingAddress);
        } catch (InsufficientStockException) {
            return back()->withErrors([$field => __('Some items in your cart are no longer in stock. Please update your cart and try again.')]);
        } catch (Throwable $e) {
            report($e);

            return back()->withErrors([$field => __('Unable to determine shipment allocation.')]);
        }

        if ($allocationPlan->shipments === []) {
            return back()->withErrors([$field => __('Unable to determine shipment allocation.')]);
        }

        if ($request->has('rates') && is_array($request->input('rates'))) {
            return $this->saveShippingOptionsByShipment($request, $cart, $stored, $allocationPlan);
        }

        $data = $request->validate([
            'service_code' => ['required'],
        ]);

        // A cart split over several warehouses needs a rate per package
        // (the `rates` map): one service_code would leave the others unpaid.
        if (count($allocationPlan->shipments) > 1) {
            return back()->withErrors(['service_code' => __('Please select a delivery option for all packages.')]);
        }

        $shipment = $allocationPlan->shipments[0];
        $deliveryOptions = resolve(FetchDeliveryRates::class)->handle(
            $shippingAddress,
            resolve(BuildShippingPackages::class)->handleFromLines($shipment->lines),
            $shipment->inventory_id,
            ShipmentItemValue::forCart($cart, $shipment->lines),
            (string) $cart->currency_code,
        );

        $selected = SelectedRate::pick($deliveryOptions, $data['service_code']);

        if (! $selected) {
            return back()->withErrors(['service_code' => __('Selected option is no longer available.')]);
        }

        // Generic fields plus whatever details the quoting driver attached,
        // and the package it was quoted for (a re-plan of it voids the rate).
        $picked = resolve(SelectedShipmentRates::class)->stamp(SelectedRate::fromQuote($selected), $shipment);

        if (! $stored->pickDelivery([$picked], [], $allocationPlan)) {
            return back()->withErrors(['service_code' => __('Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman.')]);
        }

        // A payment prepared for the previous delivery price is void too.
        ConfirmFirstAttempts::dropForm();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Opsi pengiriman dipilih.',
        ]);

        return redirect()->route('shop.checkout.index');
    }

    /**
     * Save per-shipment rates (multi-package path).
     */
    private function saveShippingOptionsByShipment(Request $request, Cart $cart, CartCheckout $stored, AllocationPlan $allocationPlan): RedirectResponse
    {
        $data = $request->validate([
            'rates' => ['required', 'array'],
            'rates.*' => ['required', 'string'],
        ]);

        $shippingAddress = (array) $stored->shipping_address;
        $buildPackages = resolve(BuildShippingPackages::class);
        $fetchRates = resolve(FetchDeliveryRates::class);

        $selectedRates = [];
        $totalPrice = 0;

        foreach ($allocationPlan->shipments as $shipmentDraft) {
            $inventoryId = $shipmentDraft->inventory_id;
            $serviceCode = $data['rates'][$inventoryId] ?? $data['rates'][(string) $inventoryId] ?? null;

            if (! $serviceCode) {
                return back()->withErrors(['rates' => __('Please select a delivery option for all packages.')]);
            }

            $shipmentPackages = $buildPackages->handleFromLines($shipmentDraft->lines);
            $options = $fetchRates->handle($shippingAddress, $shipmentPackages, $inventoryId, ShipmentItemValue::forCart($cart, $shipmentDraft->lines), (string) $cart->currency_code);
            $selected = SelectedRate::pick($options, $serviceCode);

            if (! $selected) {
                return back()->withErrors(['rates' => __('Selected option is no longer available.')]);
            }

            // Tied to the package it was quoted for (a re-plan of it voids the rate).
            $selectedRates[$inventoryId] = resolve(SelectedShipmentRates::class)
                ->stamp(SelectedRate::fromQuote($selected), $shipmentDraft);

            $totalPrice += (int) $selected['amount'];
        }

        if (! $stored->pickDelivery([SelectedRate::splitSummary($totalPrice, (string) $cart->currency_code)], $selectedRates, $allocationPlan)) {
            return back()->withErrors(['rates' => __('Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman.')]);
        }

        ConfirmFirstAttempts::dropForm();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Opsi pengiriman dipilih.',
        ]);

        return redirect()->route('shop.checkout.index');
    }

    /**
     * Save the payment method selection. For a confirm-first driver
     * (ConfirmsBeforeOrder) also prepare its payment for the cart total: the
     * order is created only once the provider confirms it (confirmReturn).
     * Every other driver creates the order in placeOrder.
     */
    public function preparePayment(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'payment_method_id' => ['required', 'integer'],
        ]);

        // Only the cart the page showed (WebCart::shown()).
        $cart = resolve(WebCart::class)->shown($request);

        if ($cart !== null && ($merged = $this->mergeGuestCartIntoAccount($cart)) !== null) {
            return $merged;
        }

        // No method is remembered or prepared for a cart checkout does not sell in.
        if ($cart !== null && ! CheckoutCurrency::accepts($cart->currency_code)) {
            return back()->withErrors(['payment' => CheckoutCurrency::message()]);
        }

        $stored = $cart !== null ? CartCheckout::of($cart) : null;

        [$selectedMethod, $error] = $this->resolveSelectedMethod((int) $data['payment_method_id'], $stored?->shipping_address);

        if ($error) {
            return $error;
        }

        $code = (string) ($selectedMethod['driver'] ?? '');
        $driver = self::confirmFirstDriver($code);

        if ($driver === null) {
            if ($stored !== null) {
                CheckoutSession::rememberPayment($selectedMethod, $stored);
            }

            ConfirmFirstAttempts::dropForm();

            return redirect()->route('shop.checkout.index', ['step' => 3]);
        }

        if (! $cart || ! $stored instanceof CartCheckout || $cart->lines->isEmpty()) {
            return redirect()->route('shop.cart');
        }

        // The method is remembered only once its payment is prepared: a
        // refused preparation leaves the session's pick as it was.
        $checkout = [...$stored->checkout(), 'payment' => [$selectedMethod]];
        $shippingOption = data_get($checkout, 'shipping_option.0');

        if (! is_array($shippingOption)) {
            return back()->withErrors(['shipping' => __('Please select a delivery option first.')]);
        }

        if ($addressErrors = AddressRules::errors((array) data_get($checkout, 'shipping_address', []))) {
            return redirect()->route('shop.checkout.index', ['step' => 1])->withErrors($addressErrors);
        }

        $plan = AllocationPlan::from($checkout['allocation_plan'] ?? null);
        if ($plan instanceof AllocationPlan && ! resolve(SelectedShipmentRates::class)->coverPlan($plan, $checkout)) {
            return back()->withErrors(['shipping' => __('Please select a delivery option for all packages.')]);
        }

        // The card pays the goods and the freight in one currency.
        if (! resolve(SelectedShipmentRates::class)->inCurrency($checkout, (string) $cart->currency_code)) {
            return back()->withErrors(['shipping' => SelectedShipmentRates::otherCurrencyMessage()]);
        }

        // What this payment pays for, its method included, is frozen into it.
        $purchase = CheckoutPurchase::of($cart, $checkout, (int) resolve(CartPricing::class)->quote($cart)->total);

        if ($message = PaymentMethodCatalog::amountOutOfRange($selectedMethod, $purchase->total)) {
            return back()->withErrors(['payment' => $message]);
        }

        if (ConfirmFirstAttempts::full()) {
            return back()->withErrors(['payment' => __('Ada :count pembayaran kartu yang belum selesai di sesi ini. Pilih metode pembayaran lain atau hubungi kami.', ['count' => ConfirmFirstAttempts::MAX_OPEN])]);
        }

        try {
            $prepared = $driver->prepareBeforeOrder($purchase->total, $purchase->currency, [
                'cart_id' => $cart->id,
                'customer_id' => Auth::id() ?? 0,
            ]);
        } catch (Throwable $e) {
            report($e);

            return back()->withErrors(['payment' => __('Unable to prepare payment. Please try again.')]);
        }

        ConfirmFirstAttempts::add(ConfirmFirstAttempt::prepared($code, $prepared['reference'], $purchase), $prepared['data']);
        CheckoutSession::rememberPayment($selectedMethod, $stored);

        return redirect()->route('shop.checkout.index', ['step' => 3]);
    }

    /**
     * Every driver but a confirm-first one: create the order, then initiate its payment
     * through Shopper's PaymentProcessingService (InitiateOrderPayment). The
     * driver's neutral payment action decides what the customer sees next:
     * instructions / QR on the success page, or a hosted payment page.
     * Confirm-first drivers (ConfirmsBeforeOrder) use confirmReturn.
     */
    public function placeOrder(Request $request): HttpResponse
    {
        $data = $request->validate([
            'payment_method_id' => ['required', 'integer'],
            // The total the page showed: the order is placed for that amount or not at all.
            'expected_total' => ['required', 'integer', 'min:0'],
            // The checkout the page showed (CartCheckout::version()).
            'checkout_revision' => ['nullable', 'string', 'max:64'],
        ]);

        // The checkout this submit orders: the cart's stored delivery, read
        // once, and only while it is the one the page showed. CreateOrder
        // refuses it if another request changed it since. A refused submit
        // changes nothing: no cart is created, no payment remembered.
        $cart = resolve(WebCart::class)->current();
        $confirmed = (string) ($data['checkout_revision'] ?? '');

        if (! $cart instanceof Cart) {
            return $this->alreadyOrdered($confirmed)
                ?? back()->withErrors(['order' => __('Checkout session is incomplete or expired.')]);
        }

        $stored = CartCheckout::of($cart);

        // A page that showed another checkout changes nothing, not even by
        // merging a guest cart.
        if ($stored->version() !== $confirmed) {
            return $this->alreadyOrdered($confirmed) ?? back()->withErrors(['order' => __('Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman.')]);
        }

        if (($merged = $this->mergeGuestCartIntoAccount($cart, $confirmed)) !== null) {
            return $merged;
        }

        $checkoutState = CheckoutSession::of($cart, $stored);

        [$selectedMethod, $error] = $this->resolveSelectedMethod((int) $data['payment_method_id'], $checkoutState['shipping_address'] ?? null);

        if ($error) {
            return $error;
        }

        if (self::confirmFirstDriver($selectedMethod['driver'] ?? null) !== null) {
            return back()->withErrors(['payment' => __('Gunakan formulir pembayaran di halaman ini untuk menyelesaikan pesanan.')]);
        }

        // Refuse a method the gateway would refuse for this total BEFORE the
        // order exists (QRIS above its maximum, a VA below its minimum), as
        // the app's checkout does.
        // Only for a real checkout: an empty cart or an expired session is
        // answered by CreateOrder with its own message, not "minimum amount".
        $shippingOption = data_get($checkoutState, 'shipping_option.0');

        if ($cart->lines->isNotEmpty() && is_array($shippingOption)) {
            // Freight is added to the goods only in their currency.
            if (! resolve(SelectedShipmentRates::class)->inCurrency($checkoutState, (string) $cart->currency_code)) {
                return back()->withErrors(['order' => SelectedShipmentRates::otherCurrencyMessage()]);
            }

            // Checkout sells in rupiah only (CreateOrder refuses it again).
            if (! CheckoutCurrency::accepts($cart->currency_code)) {
                return back()->withErrors(['order' => CheckoutCurrency::message()]);
            }

            $isCodMethod = strtolower(trim((string) ($selectedMethod['slug'] ?? ''))) === 'cod'
                || strtolower(trim((string) ($selectedMethod['payment_type'] ?? ''))) === 'cod';

            if ($isCodMethod && ! OrderPaymentType::shippingRatesSupportCod($checkoutState)) {
                return back()->withErrors(['payment' => __('Kurir yang dipilih tidak mendukung Cash on Delivery (COD). Pilih kurir atau metode pembayaran lain.')]);
            }

            $payable = (int) resolve(CartPricing::class)->quote($cart)->total
                + (int) data_get($shippingOption, 'price', 0);

            if ($message = PaymentMethodCatalog::amountOutOfRange($selectedMethod, $payable)) {
                return back()->withErrors(['payment' => $message]);
            }
        }

        $order = null;

        try {
            $order = resolve(CreateOrder::class)->handle([...$checkoutState, 'payment' => [$selectedMethod]], $cart, (int) $data['expected_total'], CheckoutSession::ended(...), $confirmed);

            // A card form another tab still shows for this cart would pay for
            // goods now ordered through this payment.
            ConfirmFirstAttempts::cancelForOrderedCart((int) $cart->id);

            // A notification that cannot be stored or mailed never stops the
            // checkout: the cart is still cleared and the payment initiated.
            // A manual / COD order has nothing to pay online: it is "placed",
            // not "awaiting payment".
            try {
                $notificationType = ($selectedMethod['driver'] ?? 'manual') === 'manual'
                    ? OrderNotificationType::OrderPlaced
                    : OrderNotificationType::AwaitingPayment;
                resolve(NotifyOrderCustomer::class)->handle($order, $notificationType);
            } catch (Throwable $e) {
                report($e);
            }

            // The order owns the reserved stock from here on: the customer
            // pays (or retries) on the order, never by re-ordering.
            session()->forget(CheckoutSession::KEY);
            resolve(CartSessionManager::class)->forget();

            ['result' => $result, 'action' => $action] = resolve(InitiateOrderPayment::class)->handle($order, $selectedMethod);

            if (OrderPaymentType::isCod($order)) {
                resolve(DispatchShipmentFulfillment::class)->handle($order);
            }
        } catch (HttpExceptionInterface $e) {
            // CreateOrder refuses with a customer-facing 422 (last unit sold
            // meanwhile, a package without a delivery option): show that
            // message instead of the generic error. Nothing was created.
            if ($order === null) {
                // Two submits of one page: this one waited for the other's order.
                if (($placed = $this->alreadyOrdered($confirmed)) !== null) {
                    return $placed;
                }

                $message = $e->getMessage() !== '' ? $e->getMessage() : __('An error occurred while placing your order. Please try again.');
                $stored = $e->getStatusCode() === 422 ? $cart->fresh() : null;

                // Only the cart page can change what sold out, and marks it.
                if ($stored instanceof Cart && CartStock::shortages($stored) !== []) {
                    Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

                    return redirect()->route('shop.cart')->withErrors(['order' => $message]);
                }

                return back()->withErrors(['order' => $message]);
            }

            report($e);

            return redirect()
                ->route('account.orders.show', $order)
                ->with('error', __('Your order was placed but payment setup failed. You can retry payment from this order page.'));
        } catch (CustomerGone $e) {
            // The account was deleted while the order waited for it: signed out.
            throw $e;
        } catch (Throwable $e) {
            // The other submit's order was written while this one asked for the
            // rates: Shopper refuses the ordered cart (CartCompletedException).
            if (! $e instanceof CartCompletedException) {
                report($e);
            }

            if ($order === null && ($placed = $this->alreadyOrdered($confirmed)) !== null) {
                return $placed;
            }

            if ($order !== null) {
                return redirect()
                    ->route('account.orders.show', $order)
                    ->with('error', __('Your order was placed but payment setup failed. You can retry payment from this order page.'));
            }

            return back()->withErrors(['order' => __('An error occurred while placing your order. Please try again.')]);
        }

        if (! $result->success) {
            return redirect()
                ->route('shop.checkout.success', $order)
                ->with('error', $result->message ?? __('Payment initiation failed.'));
        }

        if (($action['kind'] ?? null) === 'redirect' && is_string($action['data']['url'] ?? null)) {
            // Place order is an Inertia XHR: an external 302 would be followed
            // by the XHR itself (CORS-blocked). Inertia::location answers 409 +
            // X-Inertia-Location so the client does a full-page visit; plain
            // requests still get a 302.
            return Inertia::location($action['data']['url']);
        }

        session()->put(self::PAYMENT_ACTION_SESSION, $action);

        return redirect()->route('shop.checkout.success', $order);
    }

    /**
     * The order the submitted page already became: its answer was lost, or the
     * buyer went back and pressed the button again. Without it they read an
     * empty cart, and may buy the goods twice.
     */
    private function alreadyOrdered(string $checkoutVersion): ?RedirectResponse
    {
        $order = PlacedOrder::fromCheckout($checkoutVersion, (int) Auth::id());

        if (! $order instanceof Order) {
            return null;
        }

        Inertia::flash('toast', ['type' => 'info', 'message' => 'Keranjang ini sudah menjadi pesanan '.$order->number.'.']);

        return redirect()->route('account.orders.show', $order);
    }

    /**
     * The provider sends the customer back here after confirming a payment
     * prepared before the order existed (ConfirmsBeforeOrder): verify it, then
     * create the order.
     */
    public function confirmReturn(Request $request, string $driver): RedirectResponse
    {
        $confirmer = self::confirmFirstDriver($driver, servicing: true);
        $reference = $confirmer?->returnReference($request);

        // Only a payment this session prepared, never a reference the request
        // names alone.
        ConfirmFirstAttempts::adoptLegacyForm($this->livePurchase());
        $attempt = $reference !== null ? ConfirmFirstAttempts::find($driver, $reference) : null;

        if ($confirmer === null || $attempt === null) {
            return redirect()->route('shop.checkout.index')
                ->withErrors(['payment' => __('Invalid payment session.')]);
        }

        $lock = Cache::lock('checkout.confirm-return.'.$driver.'.'.$attempt->reference, 15);

        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            return redirect()->route('shop.checkout.index')
                ->withErrors(['payment' => __('Your payment is still being processed. Please wait a moment.')]);
        }

        try {
            return $this->finalizeConfirmedPayment($confirmer, $attempt, (string) $request->query('redirect_status', ''));
        } finally {
            $lock->release();
        }
    }

    /**
     * Return URL of releases before ConfirmsBeforeOrder (PaymentIntents
     * confirmed while the deploy happened still come back here).
     */
    public function stripeReturn(Request $request): RedirectResponse
    {
        return $this->confirmReturn($request, 'stripe');
    }

    /**
     * Old /checkout/payment/{number} links (the removed Stripe payment page,
     * in emails and browser history): the order page shows the order's
     * current payment action, like that page did once its session expired.
     */
    public function legacyPaymentPage(string $number): RedirectResponse
    {
        $order = Order::query()
            ->where('number', $number)
            ->where('customer_id', Auth::id())
            ->firstOrFail();

        return redirect()->route('shop.checkout.success', $order);
    }

    private function finalizeConfirmedPayment(ConfirmsBeforeOrder $confirmer, ConfirmFirstAttempt $attempt, string $redirectStatus): RedirectResponse
    {
        // Read under the lock: a return that loaded this session before an
        // earlier one saved it still finds the payment decided.
        if ($outcome = ConfirmFirstOutcome::of($attempt)) {
            return $this->decidedPayment($attempt, $outcome);
        }

        $status = $confirmer->confirmedStatus($attempt->reference, $attempt->amount, $attempt->currency);

        if (! in_array($status, [PaymentStatus::Paid, PaymentStatus::Authorized, PaymentStatus::Pending], true)) {
            // Not settled: the buyer may still complete it in its form.
            if (data_get(session()->get(ConfirmFirstAttempts::FORM), 'reference') === $attempt->reference) {
                ConfirmFirstAttempts::dropForm();
            }

            return redirect()->route('shop.checkout.index', ['step' => 3])
                ->withErrors(['payment' => __('Payment was not completed. Please try again.').' ('.($redirectStatus ?: 'unknown').')']);
        }

        // The order is the purchase this payment was prepared for, and only
        // while the session still holds that purchase: it never pays for
        // other goods, another receiver, courier or method.
        if (! $attempt->paysFor($this->livePurchase())) {
            return $this->refuseConfirmedPayment($confirmer, $attempt, $status, __('Isi checkout berubah setelah pembayaran kartu ini disiapkan.'), 'payment');
        }

        $orderedCartId = null;

        try {
            // A paid confirmation fires Shopper's OrderPaid (listeners run
            // after commit: customer notification, provider shipments).
            $order = DB::transaction(function () use ($confirmer, $attempt, $status, &$orderedCartId): Order {
                // The cart this payment was prepared for, by its id, never
                // the cart the session reads now (another tab or the app may
                // have ordered it and left another open) nor one created
                // here. Held as CreateOrder holds it (the customer for a
                // guest cart it takes, then the cart), and only then checked
                // against the frozen purchase: a cart ordered, changed or
                // deleted after the check above is refused, and the card
                // paid back.
                $cart = $this->preparedCart($attempt);
                $orderedCartId = (int) $cart->id;
                CreateOrder::hold($cart);
                $cart->refresh();

                abort_if($cart->isCompleted(), 409, __('Keranjang ini sudah menjadi pesanan.'));
                abort_unless(
                    $attempt->paysFor(CheckoutPurchase::of($cart, CheckoutSession::of($cart), (int) resolve(CartPricing::class)->quote($cart)->total)),
                    422,
                    __('Isi checkout berubah setelah pembayaran kartu ini disiapkan.'),
                );

                $order = resolve(CreateOrder::class)->handle((array) $attempt->purchase?->checkout, $cart, $attempt->amount, CheckoutSession::ended(...));

                abort_unless($attempt->purchase?->linesMatch($order) === true, 422, __('Harga atau isi barang berubah setelah pembayaran kartu ini disiapkan.'));

                // Refused by the unique key when another return decided the
                // payment first: then no order is committed or attached.
                ConfirmFirstOutcome::query()->create(['driver' => $attempt->driver, 'reference' => $attempt->reference, 'order_id' => $order->id]);

                $confirmer->attachOrder($order, $attempt->reference, $status);
                $order->update(['payment_status' => $status]);

                if ($status === PaymentStatus::Paid) {
                    event(new OrderPaid($order->refresh()));
                }

                return $order;
            });
        } catch (Throwable $e) {
            if ($outcome = ConfirmFirstOutcome::of($attempt)) {
                return $this->decidedPayment($attempt, $outcome);
            }

            $reason = $e instanceof HttpExceptionInterface && $e->getMessage() !== '' ? $e->getMessage() : __('Pesanan tidak dapat dibuat.');

            return $this->refuseConfirmedPayment($confirmer, $attempt, $status, $reason, 'order', $e);
        }

        ConfirmFirstAttempts::settle($attempt->reference);
        ConfirmFirstAttempts::dropForm();
        // A card form another tab prepared for this cart would pay for goods
        // now ordered through this payment.
        ConfirmFirstAttempts::cancelForOrderedCart((int) $orderedCartId);
        session()->forget([CheckoutSession::KEY, 'checkout_cart_id']);

        // The session lets go of the cart it ordered, not of another it holds now.
        if ((int) session()->get(self::cartSessionKey()) === $orderedCartId) {
            resolve(CartSessionManager::class)->forget();
        }

        return redirect()->route('shop.checkout.success', $order);
    }

    /**
     * The cart a card payment was prepared for: the one its purchase froze,
     * or for a purchase a session stored before it recorded the cart, the
     * cart the session names (the frozen hash names the cart too, so
     * another cart never matches it). Never created.
     *
     * @throws CartGone The cart is gone
     */
    private function preparedCart(ConfirmFirstAttempt $attempt): Cart
    {
        $id = $attempt->purchase?->cartId ?? session()->get(self::cartSessionKey());
        $cart = is_numeric($id) ? Cart::query()->find((int) $id) : null;

        return $cart instanceof Cart ? $cart : throw new CartGone;
    }

    private static function cartSessionKey(): string
    {
        return (string) config('shopper.cart.session.key', 'shopper_cart');
    }

    /**
     * The return of a payment an earlier return decided: its order, or what
     * became of the money.
     */
    private function decidedPayment(ConfirmFirstAttempt $attempt, ConfirmFirstOutcome $outcome): RedirectResponse
    {
        ConfirmFirstAttempts::settle($attempt->reference);

        if ($outcome->order_id !== null) {
            session()->forget([CheckoutSession::KEY, 'checkout_cart_id']);

            return redirect()->route('shop.checkout.success', ['order' => Order::query()->whereKey($outcome->order_id)->value('public_id')]);
        }

        return redirect()->route('shop.checkout.index', ['step' => 3])
            ->withErrors(['payment' => $this->unusedPaymentMessage($attempt, $outcome->reversed_at !== null)]);
    }

    /**
     * A confirmed payment that does not become an order. One still processing
     * cannot be cancelled yet: it stays open, so the next return finds it
     * settled at the provider. Otherwise the return that claims it reverses it
     * once, and the buyer is told what happens to the money.
     *
     * @param  'payment'|'order'  $field  payment: back to the payment step; order: back to the cart
     */
    private function refuseConfirmedPayment(ConfirmsBeforeOrder $confirmer, ConfirmFirstAttempt $attempt, PaymentStatus $status, string $reason, string $field, ?Throwable $cause = null): RedirectResponse
    {
        $back = $field === 'order' ? redirect()->route('shop.cart') : redirect()->route('shop.checkout.index', ['step' => 3]);

        if ($status === PaymentStatus::Pending) {
            Log::warning('Confirm-first payment still processing did not become an order', ['driver' => $attempt->driver, 'reference' => $attempt->reference, 'amount' => $attempt->amount, 'reason' => $cause?->getMessage() ?? $reason]);

            return $back->withErrors([$field => __(':reason Pembayaran :amount masih diproses bank, jadi belum bisa dibatalkan. Buka lagi halaman konfirmasi pembayaran beberapa menit lagi, atau hubungi kami.', [
                'reason' => $reason,
                'amount' => 'Rp'.number_format($attempt->amount, 0, ',', '.'),
            ])]);
        }

        $claim = ConfirmFirstOutcome::query()->createOrFirst(['driver' => $attempt->driver, 'reference' => $attempt->reference]);

        if (! $claim->wasRecentlyCreated) {
            return $this->decidedPayment($attempt, $claim);
        }

        $reversed = $this->attemptPaymentReversal($confirmer, $attempt, $status);
        ConfirmFirstAttempts::settle($attempt->reference);

        if ($reversed) {
            $claim->update(['reversed_at' => now()]);
        }

        report(new RuntimeException(sprintf(
            'Confirmed %s payment %s (status=%s, amount=%d %s, auto_reversed=%s) did not become an order: %s',
            $attempt->driver,
            $attempt->reference,
            $status->value,
            $attempt->amount,
            $attempt->currency,
            $reversed ? 'yes' : 'no',
            $cause?->getMessage() ?? $reason,
        ), 0, $cause));

        return $back->withErrors([$field => $this->unusedPaymentMessage($attempt, $reversed, $reason)]);
    }

    private function unusedPaymentMessage(ConfirmFirstAttempt $attempt, bool $reversed, string $reason = ''): string
    {
        $replace = ['reason' => $reason, 'amount' => 'Rp'.number_format($attempt->amount, 0, ',', '.')];

        return trim($reversed
            ? __(':reason Pembayaran :amount tidak dipakai untuk pesanan: sudah kami batalkan dan dananya kembali ke kartumu sesuai waktu proses bank. Periksa checkout lalu bayar lagi.', $replace)
            : __(':reason Pembayaran :amount tidak dipakai untuk pesanan. Hubungi kami untuk pengembalian dananya.', $replace));
    }

    private function attemptPaymentReversal(ConfirmsBeforeOrder $confirmer, ConfirmFirstAttempt $attempt, PaymentStatus $status): bool
    {
        if (! $confirmer instanceof PaymentDriver) {
            return false;
        }

        try {
            if ($status === PaymentStatus::Authorized) {
                return $confirmer->cancelPayment($attempt->reference)->success;
            }

            if ($status === PaymentStatus::Paid && $confirmer->supportsRefunds() && $attempt->amount > 0) {
                $refundAmount = $confirmer instanceof ConfirmFirstStripeDriver
                    ? ConfirmFirstStripeDriver::toStripeAmount($attempt->amount, $attempt->currency)
                    : $attempt->amount;

                return $confirmer->refundPayment($attempt->reference, $refundAmount, 'requested_by_customer')->success;
            }
        } catch (Throwable $e) {
            report($e);
        }

        return false;
    }

    /**
     * What the session's checkout buys now, read without a lock for the
     * checks before a confirmed card payment becomes an order: it picks a
     * legacy form's purchase and refuses early a payment the session no
     * longer matches. It writes nothing and shows nothing; the order's
     * transaction holds the cart the payment was prepared for and compares
     * the frozen purchase again as held (finalizeConfirmedPayment()), so a
     * cart that changed, changed hands or was ordered after this read is
     * refused there.
     */
    private function livePurchase(): ?CheckoutPurchase
    {
        $cart = resolve(CartSessionManager::class)->current();

        if (! $cart || $cart->lines->isEmpty()) {
            return null;
        }

        return CheckoutPurchase::of($cart, CheckoutSession::of($cart), (int) resolve(CartPricing::class)->quote($cart)->total);
    }

    /**
     * A signed-in session that still holds a guest cart (the login merge did
     * not run for it) while the customer has another open cart: the guest
     * cart joins that cart through the login merge, and the buyer checks
     * the merged cart before ordering. An order never adopts a second open
     * cart (CreateOrder refuses it).
     *
     * A place order names the guest cart's checkout it confirmed
     * ($checkoutVersion): the merge checks it again once it holds both
     * carts, and another checkout merges nothing. Products the account's
     * cart cannot price stay on the guest cart, named in the notice.
     */
    private function mergeGuestCartIntoAccount(Cart $cart, ?string $checkoutVersion = null): ?RedirectResponse
    {
        $user = Auth::user();

        if (! $user instanceof User || $cart->customer_id !== null) {
            return null;
        }

        $customers = resolve(CustomerCart::class);
        $open = $customers->open($user);

        if (! $open instanceof Cart || $open->id === $cart->id) {
            return null;
        }

        try {
            $unpriced = $customers->mergeSessionCart($user, $cart, $checkoutVersion);
        } catch (CheckoutChanged $e) {
            return back()->withErrors(['order' => $e->getMessage()]);
        }

        ConfirmFirstAttempts::dropForm();
        session()->forget([CheckoutSession::KEY, 'checkout_cart_id']);
        $message = __('Isi keranjang ini sudah digabung dengan keranjang di akunmu. Periksa lagi keranjang dan pengirimanmu sebelum membuat pesanan.');

        if ($unpriced !== []) {
            $message .= ' '.CustomerCart::unpricedNotice($unpriced, (string) ($customers->open($user)?->currency_code ?? ''));
        }
        Inertia::flash('toast', ['type' => 'info', 'message' => $message]);

        return redirect()->route('shop.cart')->withErrors(['order' => $message]);
    }

    /**
     * The confirm-first payment driver for a code, when it is ready.
     */
    public static function confirmFirstDriver(?string $code, bool $servicing = false): ?ConfirmsBeforeOrder
    {
        return PaymentActions::confirmFirstDriver($code, $servicing);
    }

    /**
     * @return array{driver: string, kind: string, data: array<string, mixed>}|null
     */
    private function preparedPaymentAction(mixed $prepared): ?array
    {
        if (! is_array($prepared) || ! is_string($prepared['driver'] ?? null) || ! is_array($prepared['data'] ?? null)) {
            return null;
        }

        if (self::confirmFirstDriver($prepared['driver']) === null) {
            return null;
        }

        return [
            'driver' => $prepared['driver'],
            'kind' => 'client_secret',
            'data' => [
                ...$prepared['data'],
                'return_url' => route('shop.checkout.confirm-return', ['driver' => $prepared['driver']]),
            ],
        ];
    }

    /**
     * The cart's allocation plan for the address and each package's rates:
     * [allocationArray, deliveryOptionsByShipment, plan], without a plan for
     * a cart no warehouse can ship now. Null when the plan could not be read
     * for another reason (reported).
     *
     * @param  array<string, mixed>  $shippingAddress
     * @return array{0: array<string, mixed>|null, 1: array<int|string, array<int, array<string, mixed>>>, 2: AllocationPlan|null}|null
     */
    private function resolveAllocationAndRates(Cart $cart, array $shippingAddress): ?array
    {
        try {
            $plan = resolve(SuggestAllocation::class)->handle($cart, $shippingAddress);
        } catch (InsufficientStockException) {
            return [null, [], null];
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        $allocationArray = array_map(
            static fn (ShipmentDraft $draft): array => [
                'inventory_id' => $draft->inventory_id,
                'lines' => $draft->lines,
            ],
            $plan->shipments,
        );

        $inventoryIds = array_column($allocationArray, 'inventory_id');
        $inventories = Inventory::query()
            ->whereIn('id', $inventoryIds)
            ->get()
            ->keyBy('id');

        foreach ($allocationArray as &$draft) {
            $inv = $inventories->get($draft['inventory_id']);
            $draft['inventory_name'] = $inv?->getAttribute('name') ?? (string) $draft['inventory_id'];
        }
        unset($draft);

        return [$allocationArray, resolve(FetchDeliveryRates::class)->forPlan($plan, $shippingAddress, $cart), $plan];
    }

    /**
     * @param  array<string, mixed>|null  $shippingAddress
     * @return array{0: array<string, mixed>|null, 1: RedirectResponse|null}
     */
    private function resolveSelectedMethod(int $paymentMethodId, ?array $shippingAddress): array
    {
        $countryId = data_get($shippingAddress, 'country_id')
            ?? ZoneSessionManager::ensureSession()?->countryId;

        if (! $countryId) {
            return [null, redirect()->route('shop.checkout.index')];
        }

        $paymentOptions = resolve(FetchPaymentMethods::class)->handle((int) $countryId);
        $selected = collect($paymentOptions)
            ->first(fn (array $method): bool => $method['id'] === $paymentMethodId);

        if (! $selected) {
            return [null, back()->withErrors(['payment_method_id' => __('Selected payment method is no longer available.')])];
        }

        return [$selected, null];
    }
}
