<?php

declare(strict_types=1);

namespace App\Actions\Checkout;

use App\DTO\AllocationPlan;
use App\DTO\ShipmentDraft;
use App\Shipping\PickedRateStatus;
use App\Shipping\SelectedRate;
use App\Support\OperatorSwitch;
use App\Support\OrderPaymentType;

/**
 * The shipping rate the customer picked for each package (shipment) of an
 * allocation plan, read from the cart's stored checkout (CartCheckout).
 *
 * A rate picked per package (shipping_options_by_shipment, keyed by
 * inventory id) wins. The single shipping_option is a package's rate only
 * when the plan has one package, it was quoted from that package's warehouse
 * (when it says so) and no per-package rates exist: next to per-package rates
 * it is just their summary. A plan whose every package has a rate is covered;
 * an order is never placed for a package without one (it would ship for Rp0),
 * nor at a rate of a provider the store no longer sells through.
 *
 * A rate saved with stamp() records the package it was quoted for (warehouse
 * and lines): once the plan changes that package (lines moved in or out of
 * the warehouse, a split plan merged), the rate no longer counts for it,
 * since its weight and item value, and so its price, were another package's.
 */
final class SelectedShipmentRates
{
    /**
     * Rate key holding the fingerprint of the package the rate was quoted for.
     */
    public const string QUOTED_FOR = 'quoted_for';

    /**
     * The rate as picked for this package: tagged with its warehouse and the
     * package it was quoted for.
     *
     * @param  array<string, mixed>  $rate
     * @return array<string, mixed>
     */
    public function stamp(array $rate, ShipmentDraft $shipmentDraft): array
    {
        return [
            ...$rate,
            'inventory_id' => $shipmentDraft->inventory_id,
            self::QUOTED_FOR => self::fingerprint($shipmentDraft),
        ];
    }

    /**
     * @return array<string, mixed> The selected rate, or [] when the package has none
     */
    public function forShipment(ShipmentDraft $shipmentDraft, mixed $checkout, int $shipmentCount): array
    {
        $ratesByShipment = data_get($checkout, 'shipping_options_by_shipment', []);

        if (is_array($ratesByShipment)) {
            foreach ([
                $shipmentDraft->inventory_id,
                (string) $shipmentDraft->inventory_id,
            ] as $key) {
                if (array_key_exists($key, $ratesByShipment) && is_array($ratesByShipment[$key])) {
                    return $this->quotedFor($ratesByShipment[$key], $shipmentDraft);
                }
            }

            foreach ($ratesByShipment as $rate) {
                if (
                    is_array($rate)
                    && (int) data_get($rate, 'inventory_id') === $shipmentDraft->inventory_id
                ) {
                    return $this->quotedFor($rate, $shipmentDraft);
                }
            }
        }

        if ($shipmentCount !== 1 || (is_array($ratesByShipment) && $ratesByShipment !== [])) {
            return [];
        }

        $globalRate = data_get($checkout, 'shipping_option.0');

        if (! is_array($globalRate)) {
            return [];
        }

        $quotedFrom = data_get($globalRate, 'inventory_id');

        if (is_numeric($quotedFrom) && (int) $quotedFrom !== $shipmentDraft->inventory_id) {
            return [];
        }

        return $this->quotedFor($globalRate, $shipmentDraft);
    }

    /**
     * Whether every package of the plan has a selected rate.
     */
    public function coverPlan(AllocationPlan $plan, mixed $checkout): bool
    {
        $shipmentCount = count($plan->shipments);

        foreach ($plan->shipments as $shipmentDraft) {
            $rate = $this->forShipment($shipmentDraft, $checkout, $shipmentCount);

            if ($rate === []) {
                return false;
            }

            // The store sells through one shipping provider at a time
            // (App\Support\ActiveProvider): a rate picked from a provider
            // the store moved away from since (or switched off) is picked
            // again from the current one.
            $driver = $rate['driver'] ?? null;

            if (is_string($driver) && $driver !== ''
                && OperatorSwitch::state(OperatorSwitch::SHIPPING, $driver) !== null
                && ! OperatorSwitch::on(OperatorSwitch::SHIPPING, $driver)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether every package's pick is still quoted as it was picked. A rate
     * whose terms changed or that is no longer offered is picked again before
     * an order charges it.
     *
     * @param  array<int|string, array<int, array<string, mixed>>>  $quotesByShipment  FetchDeliveryRates::forPlan()
     */
    public function stillQuoted(AllocationPlan $plan, mixed $checkout, array $quotesByShipment): bool
    {
        return $this->compare($plan, $checkout, $quotesByShipment) === PickedRateStatus::Offered;
    }

    /**
     * The picks held against what checkout offers the plan's packages now,
     * for an order about to charge them. FetchDeliveryRates quotes provider
     * couriers even for an address no enabled zone serves: no order is
     * written for one, nor for a pick priced in another currency than the
     * goods (its amount is never added to theirs).
     *
     * @param  array<int|string, array<int, array<string, mixed>>>  $quotesByShipment  FetchDeliveryRates::forPlan()
     * @param  string|null  $currency  The goods' currency (the cart's)
     */
    public function offeredNow(AllocationPlan $plan, mixed $checkout, array $quotesByShipment, ?string $currency = null): PickedRateStatus
    {
        if ($currency !== null && ! $this->inCurrency($checkout, $currency)) {
            return PickedRateStatus::OtherCurrency;
        }

        $countryId = data_get($checkout, 'shipping_address.country_id');

        if ($plan->shipments !== []
            && (! is_numeric($countryId) || resolve(ResolveZoneForCountry::class)->handle((int) $countryId) === null)) {
            return PickedRateStatus::Withdrawn;
        }

        return $this->compare($plan, $checkout, $quotesByShipment);
    }

    /**
     * What a buyer is told when the delivery picked is priced in another
     * currency than the cart.
     */
    public static function otherCurrencyMessage(): string
    {
        return __('Opsi pengiriman tidak tersedia untuk mata uang keranjang ini.');
    }

    /**
     * Whether every picked rate is priced in the goods' currency: the rate
     * of each package, else the single pick. Checkout refuses to add or
     * charge any other.
     */
    public function inCurrency(mixed $checkout, string $currency): bool
    {
        $byShipment = array_filter((array) data_get($checkout, 'shipping_options_by_shipment', []), is_array(...));
        $picks = $byShipment !== [] ? $byShipment : array_filter([data_get($checkout, 'shipping_option.0')], is_array(...));

        foreach ($picks as $rate) {
            if (SelectedRate::currencyOf($rate) !== strtoupper($currency)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Each package's pick on the terms its quote carries now: the provider's
     * own tariff row (cashback, fees, estimate), for picks offeredNow() found
     * offered (same service, driver, carrier, COD terms and price).
     *
     * @param  array<int|string, array<int, array<string, mixed>>>  $quotesByShipment  FetchDeliveryRates::forPlan()
     * @return array<int, array<string, mixed>> Keyed by inventory id
     */
    public function asQuoted(AllocationPlan $plan, mixed $checkout, array $quotesByShipment): array
    {
        $rates = [];

        foreach ($plan->shipments as $shipmentDraft) {
            $picked = $this->forShipment($shipmentDraft, $checkout, count($plan->shipments));
            $quote = $this->quoteOf($picked, $shipmentDraft, $quotesByShipment);

            $rates[$shipmentDraft->inventory_id] = $quote === null ? $picked : [...$picked, ...SelectedRate::fromQuote($quote)];
        }

        return $rates;
    }

    /**
     * Withdrawn when any package's pick is no longer quoted as picked (its
     * service, the driver and store carrier quoting it, its COD terms),
     * repriced when one is quoted at another price.
     *
     * @param  array<int|string, array<int, array<string, mixed>>>  $quotesByShipment
     */
    private function compare(AllocationPlan $plan, mixed $checkout, array $quotesByShipment): PickedRateStatus
    {
        $status = PickedRateStatus::Offered;

        foreach ($plan->shipments as $shipmentDraft) {
            $picked = $this->forShipment($shipmentDraft, $checkout, count($plan->shipments));
            $quote = $this->quoteOf($picked, $shipmentDraft, $quotesByShipment);

            if ($quote === null
                || ($quote['driver'] ?? null) !== ($picked['driver'] ?? null)
                || self::carrierId($quote) !== self::carrierId($picked)
                || OrderPaymentType::rateSupportsCod($quote) !== OrderPaymentType::rateSupportsCod($picked)) {
                return PickedRateStatus::Withdrawn;
            }

            if ((int) ($quote['amount'] ?? 0) !== (int) ($picked['amount'] ?? $picked['price'] ?? 0)) {
                $status = PickedRateStatus::Repriced;
            }
        }

        return $status;
    }

    /**
     * The row of the package's quotes the pick was made from.
     *
     * @param  array<string, mixed>  $picked
     * @param  array<int|string, array<int, array<string, mixed>>>  $quotesByShipment
     * @return array<string, mixed>|null
     */
    private function quoteOf(array $picked, ShipmentDraft $shipmentDraft, array $quotesByShipment): ?array
    {
        return SelectedRate::pick($quotesByShipment[$shipmentDraft->inventory_id] ?? [], SelectedRate::optionKeyOf($picked));
    }

    /**
     * @param  array<string, mixed>  $rate
     */
    private static function carrierId(array $rate): ?int
    {
        return is_numeric($rate['carrier_id'] ?? null) ? (int) $rate['carrier_id'] : null;
    }

    /**
     * Same warehouse and same lines (order-insensitive).
     */
    public static function fingerprint(ShipmentDraft $shipmentDraft): string
    {
        $lines = array_map(
            static fn (array $line): string => $line['purchasable_type'].':'.(int) $line['purchasable_id'].':'.(int) $line['qty'],
            $shipmentDraft->lines,
        );
        sort($lines);

        return sha1($shipmentDraft->inventory_id.'|'.implode(',', $lines));
    }

    /**
     * The rate (without its fingerprint) when it was quoted for this package,
     * or when it predates fingerprints; [] when it was quoted for another one.
     *
     * @param  array<string, mixed>  $rate
     * @return array<string, mixed>
     */
    private function quotedFor(array $rate, ShipmentDraft $shipmentDraft): array
    {
        $quotedFor = $rate[self::QUOTED_FOR] ?? null;

        if (is_string($quotedFor) && ! hash_equals($quotedFor, self::fingerprint($shipmentDraft))) {
            return [];
        }

        unset($rate[self::QUOTED_FOR]);

        return $rate;
    }
}
