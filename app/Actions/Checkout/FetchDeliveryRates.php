<?php

declare(strict_types=1);

namespace App\Actions\Checkout;

use App\DTO\AllocationPlan;
use App\Shipping\ParcelQuote;
use App\Shipping\SelectedRate;
use App\Shipping\ShippingCapabilities;
use App\Shipping\ShippingQuoteContext;
use App\Shipping\ShippingQuoteFailure;
use App\Support\CarrierLogos;
use App\Support\CourierServiceExplainer;
use App\Support\EnabledCarriers;
use App\Support\OperatorSwitch;
use App\Support\ShipmentItemValue;
use Illuminate\Support\Collection;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Zone;
use Shopper\Shipping\Contracts\ShippingDriver;
use Shopper\Shipping\DataTransferObjects\Address as ShippingAddress;
use Shopper\Shipping\DataTransferObjects\Package;
use Shopper\Shipping\DataTransferObjects\ShippingRate;
use Shopper\Shipping\Facades\Shipping;
use Shopper\Shipping\Services\CarrierRateService;
use Throwable;

/**
 * Checkout delivery options for one parcel, provider-neutral:
 *
 * 1. Every configured real-time Shopper shipping driver quotes the carriers it
 *    owns (carriers.driver), one call per driver, through
 *    ShippingDriver::calculateRates(). Inputs Shopper's Address DTO cannot
 *    carry (destination id, pin point, warehouse, item value) travel in the
 *    neutral ShippingQuoteContext. Which driver answers first for a set of
 *    carriers is the drivers' own configuration (DelegatesQuotes), see
 *    ShippingCapabilities::quoteChains().
 * 2. With no provider configured, Shopper's own zone options are offered:
 *    manual carriers and carriers whose driver is not configured, exactly as
 *    Shopper's CarrierRateService prices them.
 * 3. When a configured provider returns nothing (half-configured, out of
 *    quota, failing, no service for the route) the result is empty and
 *    checkout explains why (ShippingQuoteContext::lastFailure()), as before
 *    provider drivers existed; the store setting
 *    shopper.shipping.fallback_to_zone_options offers the zone options then.
 *
 * Asking the providers (ask(), the only step that calls one) is kept apart
 * from applying the store's own terms to their answers (offer(): carriers
 * switched on and in the zone, zone options), so an order applies the terms
 * again under its lock to the same answers without another provider call.
 *
 * By default provider quotes and zone options are not mixed: zone options
 * are the keyless store's rates (the seeded "Reguler" flat rate) and would
 * undercut real courier quotes. A store that wants e.g. "Ambil di toko" next
 * to provider couriers opts in with shopper.shipping.combine_zone_options
 * (SHIPPING_COMBINE_ZONE_OPTIONS): the zone options of carriers no
 * configured provider owns are appended to the provider quotes, and are
 * still offered when the provider answers nothing.
 */
final readonly class FetchDeliveryRates
{
    public function __construct(
        private ShippingCapabilities $capabilities,
        private ShippingQuoteContext $context,
    ) {}

    /**
     * @param  array<string, mixed>  $shippingAddress
     * @param  array<int, Package>  $packages
     * @return array<int, array<string, mixed>>
     */
    public function handle(array $shippingAddress, array $packages, ?int $originInventoryId = null, ?int $itemValue = null, ?string $currency = null): array
    {
        return $this->offer($this->ask($shippingAddress, $packages, $originInventoryId, $itemValue, $currency));
    }

    /**
     * What every configured provider answers for one parcel: the only step
     * that calls a provider (or reads its own cache of an earlier answer).
     *
     * @param  array<string, mixed>  $shippingAddress
     * @param  array<int, Package>  $packages
     * @param  string|null  $currency  The goods' currency (the cart's): offer() keeps only rates in it
     */
    public function ask(array $shippingAddress, array $packages, ?int $originInventoryId = null, ?int $itemValue = null, ?string $currency = null): ParcelQuote
    {
        $chains = $this->capabilities->quoteChains();
        $currency = $currency !== null && $currency !== '' ? strtoupper($currency) : null;

        return new ParcelQuote(
            $shippingAddress,
            $packages,
            $itemValue,
            count($chains),
            $chains !== [] ? $this->askProviders($chains, $shippingAddress, $packages, $originInventoryId, $itemValue, $currency) : [],
            $currency,
        );
    }

    /**
     * The delivery options checkout offers for the providers' answers, on the
     * store's terms as the database holds them now: carriers switched off or
     * taken out of the zone since the providers were asked are not offered,
     * and zone options are priced as they are now. Asks no provider.
     *
     * Only rates in the goods' currency (the quote's) are offered: freight
     * and goods are never added across currencies. A cart filled in one
     * zone and sent to an address of a zone with another currency is
     * offered no courier there. A provider answer with no rate in that
     * currency counts as no answer: it neither wins over another answer nor
     * keeps the zone-option fallback out.
     *
     * @return array<int, array<string, mixed>>
     */
    public function offer(ParcelQuote $quote): array
    {
        $countryId = $quote->shippingAddress['country_id'] ?? null;
        $zone = $countryId ? resolve(ResolveZoneForCountry::class)->handle($countryId) : null;
        $providerRates = $this->providerRates($quote, $zone);

        if ($providerRates !== []) {
            return self::combineZoneOptions() && $zone instanceof Zone
                ? [...$providerRates, ...$this->zoneOptions($zone, $quote)]
                : $providerRates;
        }

        // A configured provider that answered nothing: no courier (checkout
        // explains why) unless the store opted into its zone options, as a
        // fallback or next to the couriers (then "Ambil di toko" must not
        // vanish exactly when the couriers fail).
        if ($quote->quoteChains > 0 && ! self::fallbackToZoneOptions() && ! self::combineZoneOptions()) {
            return [];
        }

        return $zone instanceof Zone ? $this->zoneOptions($zone, $quote) : [];
    }

    /**
     * What checkout offers each package of the plan, keyed by inventory id:
     * quoted from the package's warehouse for its lines and their goods value.
     *
     * @param  array<string, mixed>  $shippingAddress
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function forPlan(AllocationPlan $plan, array $shippingAddress, Cart $cart): array
    {
        return array_map($this->offer(...), $this->askForPlan($plan, $shippingAddress, $cart));
    }

    /**
     * What the providers answer for each package of the plan, keyed by
     * inventory id (see forPlan()).
     *
     * @param  array<string, mixed>  $shippingAddress
     * @return array<int, ParcelQuote>
     */
    public function askForPlan(AllocationPlan $plan, array $shippingAddress, Cart $cart): array
    {
        $buildPackages = resolve(BuildShippingPackages::class);
        $quotes = [];

        foreach ($plan->shipments as $shipment) {
            $quotes[$shipment->inventory_id] = $this->ask(
                $shippingAddress,
                $buildPackages->handleFromLines($shipment->lines),
                $shipment->inventory_id,
                ShipmentItemValue::forCart($cart, $shipment->lines),
                (string) $cart->currency_code,
            );
        }

        return $quotes;
    }

    /**
     * Store setting (config shopper.shipping.fallback_to_zone_options): offer
     * Shopper's zone options when a configured provider returns nothing.
     */
    public static function fallbackToZoneOptions(): bool
    {
        return filter_var(config('shopper.shipping.fallback_to_zone_options', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Store setting (config shopper.shipping.combine_zone_options): offer
     * Shopper's zone options (manual carriers, e.g. "Ambil di toko") NEXT TO
     * the provider quotes. Carriers a configured provider owns are never
     * priced from zone options, so courier quotes are not duplicated.
     */
    public static function combineZoneOptions(): bool
    {
        return filter_var(config('shopper.shipping.combine_zone_options', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Each chain asks its drivers in turn until one quotes a courier the
     * store offers here; every answer is kept, in the order asked.
     *
     * @param  array<string, list<ShippingDriver>>  $chains
     * @param  array<string, mixed>  $shippingAddress
     * @param  array<int, Package>  $packages
     * @param  string|null  $currency  The goods' currency: an answer with no rate in it does not end the chain
     * @return list<array{owner: string, driver: string, rates: list<ShippingRate>, details: array<string, array<string, mixed>>}>
     */
    private function askProviders(
        array $chains,
        array $shippingAddress,
        array $packages,
        ?int $originInventoryId,
        ?int $itemValue,
        ?string $currency,
    ): array {
        $countryId = $shippingAddress['country_id'] ?? null;
        $zone = $countryId ? resolve(ResolveZoneForCountry::class)->handle($countryId) : null;
        $from = $this->buildOriginAddress();
        $to = $this->buildDestinationAddress($shippingAddress);
        $origin = $originInventoryId !== null
            ? Inventory::query()->find($originInventoryId)
            : (Inventory::query()->where('is_default', true)->first() ?? Inventory::query()->first());

        $this->context->begin($shippingAddress, $origin, $itemValue ?? $this->cartItemValue());
        $answers = [];

        try {
            foreach ($chains as $owner => $drivers) {
                [$offered, $excluded] = $this->carriersOffered($owner, $zone);
                $couriers = $offered->map(static fn (Carrier $carrier): string => EnabledCarriers::courierCode($carrier))->all();
                $previousFailure = $this->context->lastFailure();
                $chainFailure = null;
                $chainSucceeded = false;

                foreach ($drivers as $index => $driver) {
                    $this->context->forCouriers($couriers, $excluded);

                    try {
                        $rates = $driver->calculateRates($from, $to, $packages);
                    } catch (Throwable $e) {
                        report($e);

                        if (! $driver->isConfigured() && $index < array_key_last($drivers)) {
                            continue;
                        }

                        $chainFailure = [$driver->code(), $e->getMessage()];

                        continue;
                    }

                    $answer = $this->answer($owner, $driver, $rates);
                    $answers[] = $answer;

                    if (self::inCurrency($this->formatProviderRates($answer, $offered, $excluded, count($chains) > 1), $currency) !== []) {
                        $chainSucceeded = true;

                        break;
                    }
                }

                if ($chainSucceeded) {
                    $this->context->restoreFailure($previousFailure);
                } elseif ($chainFailure !== null && ! $this->context->lastFailure()?->isQuota()) {
                    $this->context->markFailure($chainFailure[0], ShippingQuoteFailure::UNAVAILABLE, $chainFailure[1]);
                }
            }
        } finally {
            $this->context->end();
        }

        return $answers;
    }

    /**
     * A driver's rates with the details it attached to each of them
     * (ShippingQuoteContext::describe()), which the context forgets once
     * the quote ends.
     *
     * @param  iterable<mixed>  $rates
     * @return array{owner: string, driver: string, rates: list<ShippingRate>, details: array<string, array<string, mixed>>}
     */
    private function answer(string $owner, ShippingDriver $driver, iterable $rates): array
    {
        $kept = [];
        $details = [];

        foreach ($rates as $rate) {
            if ($rate instanceof ShippingRate) {
                $kept[] = $rate;
                $details[(string) $rate->serviceCode] = $this->context->details($driver->code(), $rate->serviceCode);
            }
        }

        return ['owner' => $owner, 'driver' => $driver->code(), 'rates' => $kept, 'details' => $details];
    }

    /**
     * The rows of the first answer of each chain that quotes a courier the
     * store offers here now.
     *
     * @return array<int, array<string, mixed>>
     */
    private function providerRates(ParcelQuote $quote, ?Zone $zone): array
    {
        $rows = [];
        $sold = [];
        $carriers = [];

        foreach ($quote->answers as $answer) {
            $owner = $answer['owner'];

            if (isset($sold[$owner])) {
                continue;
            }

            [$offered, $excluded] = $carriers[$owner] ??= $this->carriersOffered($owner, $zone);
            $formatted = self::inCurrency($this->formatProviderRates($answer, $offered, $excluded, $quote->quoteChains > 1), $quote->currency);

            if ($formatted !== []) {
                $sold[$owner] = true;
                array_push($rows, ...$formatted);
            }
        }

        return $rows;
    }

    /**
     * The enabled carriers a driver owns (narrowed to the zone when it has a
     * zone), oldest first, and the courier codes it must not quote: switched
     * off by staff, or not delivering in the zone.
     *
     * @return array{0: Collection<int, Carrier>, 1: list<string>}
     */
    private function carriersOffered(string $owner, ?Zone $zone): array
    {
        $carriers = Carrier::query()->where('driver', $owner)->orderBy('id')->get();
        $zoneCarrierIds = $zone instanceof Zone ? $zone->carriers()->allRelatedIds()->all() : null;

        [$offered, $withdrawn] = $carriers->partition(static fn (Carrier $carrier): bool => (bool) $carrier->is_enabled
            && ($zoneCarrierIds === null || in_array($carrier->id, $zoneCarrierIds, false)));
        $codes = static fn (Carrier $carrier): string => EnabledCarriers::courierCode($carrier);

        return [$offered->values(), array_values(array_diff($withdrawn->map($codes)->all(), $offered->map($codes)->all()))];
    }

    /**
     * A rate is sold through the carrier that offers its courier here (the
     * chain owner's, enabled and in the zone): never through another row of
     * the same courier that staff switched off or took out of the zone.
     *
     * @param  array{owner: string, driver: string, rates: list<ShippingRate>, details: array<string, array<string, mixed>>}  $answer
     * @param  Collection<int, Carrier>  $carriers  The chain owner's offered carriers, oldest first
     * @param  list<string>  $excluded  Courier codes the store does not sell here
     * @return array<int, array<string, mixed>>
     */
    private function formatProviderRates(array $answer, Collection $carriers, array $excluded, bool $namespaced = false): array
    {
        $logos = resolve(CarrierLogos::class);
        $formatted = [];

        foreach ($answer['rates'] as $rate) {
            $carrierCode = strtolower(trim($rate->carrierCode));

            // Couriers switched off in cpanel, or outside the zone, stay hidden even when the provider offers them.
            if (in_array($carrierCode, $excluded, true)) {
                continue;
            }

            $details = $answer['details'][(string) $rate->serviceCode] ?? [];
            $lookup = strtolower(trim((string) ($details['carrier_slug'] ?? $carrierCode)));
            $carrier = $carriers->first(static fn (Carrier $carrier): bool => EnabledCarriers::courierCode($carrier) === $lookup)
                ?? $carriers->first(static fn (Carrier $carrier): bool => strtolower((string) $carrier->slug) === $lookup);

            $formatted[] = [
                // Several providers can quote the same courier service under one
                // code ('sicepat:REG' from RajaOngkir and from KiriminAja): with
                // more than one quote chain the option key is namespaced by its
                // chain owner, so the customer's pick never lands on another
                // provider. The driver's own code travels as
                // provider_service_code (SelectedRate stores that one).
                'service_code' => $namespaced ? SelectedRate::optionKey($answer['owner'], $rate->serviceCode) : $rate->serviceCode,
                'provider_service_code' => $rate->serviceCode,
                'service_name' => $rate->serviceName,
                'amount' => $rate->amount,
                'currency' => $rate->currency,
                'carrier_code' => $carrierCode,
                'estimated_days' => $rate->estimatedDays,
                'description' => CourierServiceExplainer::explain($carrierCode, $rate->serviceName),
                'carrier_name' => $carrier?->name ?? $details['carrier_name'] ?? $rate->carrierCode,
                'carrier_logo' => $carrier instanceof Carrier
                    ? $logos->forCarrier($carrier)
                    : ($logos->forCode($lookup) ?? $details['carrier_logo'] ?? null),
                // Shopper shipping driver that quoted the rate (order_shipments.driver).
                'driver' => $answer['driver'],
                // Shopper carrier of the rate (order_shipments.carrier_id).
                'carrier_id' => $carrier?->id,
                ...array_diff_key($details, array_flip(['carrier_slug', 'carrier_name', 'carrier_logo'])),
            ];
        }

        return $formatted;
    }

    /**
     * Shopper's own zone options (CarrierRateService manual rates) for manual
     * carriers and carriers whose provider driver is not configured.
     *
     * @return array<int, array<string, mixed>>
     */
    private function zoneOptions(Zone $zone, ParcelQuote $quote): array
    {
        $service = resolve(CarrierRateService::class);
        $from = $this->buildOriginAddress();
        $to = $this->buildDestinationAddress($quote->shippingAddress);

        $carriers = $zone->carriers()
            ->where('is_enabled', true)
            ->get()
            // A carrier whose driver is not registered (its provider module
            // was removed) has no Shopper driver to price it: skip it quietly
            // instead of letting Shipping::driver() throw on every quote.
            ->filter(static fn (Carrier $carrier): bool => self::driverRegistered($carrier))
            ->reject(fn (Carrier $carrier): bool => $this->driverConfigured($service, $carrier));

        $options = $zone->shippingOptions()
            ->where('is_enabled', true)
            ->get()
            ->keyBy('id');

        $rows = [];

        foreach ($carriers as $carrier) {
            try {
                $rates = $service->getRatesForCarrier($carrier, $from, $to, $quote->packages, $zone);
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            foreach ($rates as $rate) {
                $option = is_int($rate->serviceCode) ? $options->get($rate->serviceCode) : null;

                $rows[] = [
                    'service_code' => $rate->serviceCode,
                    'service_name' => $rate->serviceName,
                    'amount' => $rate->amount,
                    'currency' => $rate->currency,
                    'carrier_code' => $rate->carrierCode,
                    'estimated_days' => $rate->estimatedDays,
                    'description' => $option?->description,
                    'carrier_name' => $carrier->name ?? $rate->carrierCode,
                    'carrier_logo' => $service->getLogoUrl($carrier),
                    'driver' => 'manual',
                    'carrier_id' => $carrier->id,
                ];
            }
        }

        return self::inCurrency($rows, $quote->currency);
    }

    /**
     * The rows priced in $currency; every row when no currency is given (a
     * quote for no cart).
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private static function inCurrency(array $rows, ?string $currency): array
    {
        if ($currency === null) {
            return $rows;
        }

        return array_values(array_filter($rows, static fn (array $rate): bool => SelectedRate::currencyOf($rate) === $currency));
    }

    private static function driverRegistered(Carrier $carrier): bool
    {
        $driver = trim((string) $carrier->driver);

        return $driver === '' || in_array($driver, Shipping::availableDrivers(), true);
    }

    /**
     * A carrier whose provider driver is configured is quoted by that driver
     * (above), never priced from its zone options. The operator switch
     * (shopper.shipping.drivers.{code}.enabled = false) also keeps it out:
     * Shopper's CarrierRateService would call the provider API for it.
     */
    private function driverConfigured(CarrierRateService $service, Carrier $carrier): bool
    {
        // Also a provider the store does not sell through
        // (App\Support\ActiveProvider): its carriers are never offered.
        if (filled($carrier->driver) && $carrier->driver !== 'manual'
            && OperatorSwitch::state(OperatorSwitch::SHIPPING, (string) $carrier->driver) !== null
            && ! OperatorSwitch::on(OperatorSwitch::SHIPPING, (string) $carrier->driver)) {
            return true;
        }

        try {
            return $service->isDriverConfigured($carrier);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Item value of the session cart, for callers that did not pass one
     * (every request path passes the value of the cart it read: checkout
     * page, courier pick, order, staff reallocation). Read without a lock:
     * it only sizes the courier tariff asked for, writes nothing and shows
     * no cart content; the order quotes again from the cart it holds.
     * Never creates a cart: on the stateless API cartSession() would mint a
     * fresh empty cart and hide the real one.
     */
    private function cartItemValue(): int
    {
        try {
            if (! request()->hasSession()) {
                return 0;
            }

            $cart = resolve(CartSessionManager::class)->current();

            return $cart === null ? 0 : ShipmentItemValue::ofCart($cart);
        } catch (Throwable) {
            return 0;
        }
    }

    private function buildOriginAddress(): ShippingAddress
    {
        return once(function (): ShippingAddress {
            $countryId = shopper_setting('country_id');
            $country = $countryId ? Country::query()->find($countryId) : null;

            return new ShippingAddress(
                firstName: shopper_setting('name') ?? '',
                lastName: '',
                street: shopper_setting('street_address') ?? '',
                city: shopper_setting('city') ?? '',
                postalCode: shopper_setting('postal_code') ?? '',
                state: shopper_setting('state') ?? '',
                country: $country?->cca2 ?? '',
                phone: shopper_setting('phone_number'),
            );
        });
    }

    /**
     * @param  array<string, mixed>  $shippingAddress
     */
    private function buildDestinationAddress(array $shippingAddress): ShippingAddress
    {
        $country = Country::query()->find($shippingAddress['country_id'] ?? null);

        return new ShippingAddress(
            firstName: $shippingAddress['first_name'] ?? '',
            lastName: $shippingAddress['last_name'] ?? '',
            street: $shippingAddress['street_address'] ?? '',
            city: $shippingAddress['city'] ?? '',
            postalCode: $shippingAddress['postal_code'] ?? '',
            state: $shippingAddress['state'] ?? '',
            country: $country?->cca2 ?? '',
            street2: $shippingAddress['street_address_plus'] ?? null,
            phone: $shippingAddress['phone_number'] ?? null,
            email: auth()->user()?->email,
        );
    }
}
