<?php

declare(strict_types=1);

namespace App\Shipping;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Models\OrderShipment;
use Illuminate\Support\Collection;

/**
 * Provider-neutral keys of order_shipments.metadata that generic code
 * (customer pages, mobile API, cpanel presenter, allocation lock) reads.
 * Shipping drivers keep their raw provider answers in their own bucket
 * (metadata.<driver>) and write these neutral keys next to it:
 *
 *   tracking_history      list<{description, datetime, location}>, newest first or as the provider orders it
 *   fulfillment_error     last error registering the shipment with the provider (removed on success)
 *   pickup_requested_at   ISO-8601 time the provider accepted a pickup request
 *   booking_unanswered_at ISO-8601 time a booking was sent that the provider has not answered for certain: it may
 *                         hold one. Written before the request, removed by a definite refusal (bookingUnanswered())
 *   withdrawn_before_pickup_at  ISO-8601 time the parcel was cancelled while it waited for its courier
 *                               (OrderShipment::save(); ParcelHandover::withdrawnBeforePickup())
 *   cancelled_after_pickup_at   ISO-8601 time the parcel was cancelled while its courier had it
 *                               (OrderShipment::save(); ParcelHandover::cancelledAfterPickup())
 *   recovered_from_order_shipping_id  the Shopper row staff shipped by hand with once every parcel was cancelled
 *                               (MirrorManualShopperShipping; ReservedUnits)
 *
 * The provider order number lives in the order_shipments.external_reference
 * column, never in metadata.
 */
final class ShipmentMetadata
{
    public const TRACKING_HISTORY = 'tracking_history';

    public const FULFILLMENT_ERROR = 'fulfillment_error';

    public const PICKUP_REQUESTED_AT = 'pickup_requested_at';

    public const string BOOKING_UNANSWERED_AT = 'booking_unanswered_at';

    public const string WITHDRAWN_BEFORE_PICKUP_AT = 'withdrawn_before_pickup_at';

    public const string CANCELLED_AFTER_PICKUP_AT = 'cancelled_after_pickup_at';

    public const string RECOVERED_FROM_ORDER_SHIPPING_ID = 'recovered_from_order_shipping_id';

    public const RESHIPPED_TO_SHIPMENT_ID = 'reshipped_to_shipment_id';

    public const string RESHIP_OF_SHIPMENT_ID = 'reship_of_shipment_id';

    /**
     * Whether a shipment was superseded by an active (non-cancelled) replacement shipment on the same order.
     *
     * @param  Collection<int, OrderShipment>  $orderShipments
     */
    public static function isSupersededByReship(OrderShipment $shipment, Collection $orderShipments): bool
    {
        $replacementId = data_get($shipment->metadata, self::RESHIPPED_TO_SHIPMENT_ID);

        if (! is_numeric($replacementId)) {
            return false;
        }

        $targetId = (int) $replacementId;

        return $targetId !== (int) $shipment->id
            && $orderShipments->contains(static fn (OrderShipment $candidate): bool => (int) $candidate->id === $targetId
                && strtolower(trim((string) $candidate->status)) !== NormalizeShipmentStatus::CANCELLED);
    }

    /**
     * The freight line web, API and cpanel show for an order: its live
     * parcels' effective cost, else what its parcels recorded; null when the
     * order has no parcel.
     *
     * @param  Collection<int, OrderShipment>  $orderShipments
     */
    public static function freight(Collection $orderShipments): ?int
    {
        if ($orderShipments->isEmpty()) {
            return null;
        }

        $liveCost = (int) $orderShipments
            ->reject(static fn (OrderShipment $shipment): bool => strtolower(trim((string) $shipment->status)) === NormalizeShipmentStatus::CANCELLED
                || self::isSupersededByReship($shipment, $orderShipments))
            ->sum(static fn (OrderShipment $shipment): int => self::effectiveCost($shipment, $orderShipments));

        return $liveCost > 0
            ? $liveCost
            : (int) $orderShipments
                ->reject(static fn (OrderShipment $shipment): bool => self::isSupersededByReship($shipment, $orderShipments))
                ->sum('cost');
    }

    /**
     * Effective shipping cost of a shipment on its order: reshipped parcels
     * record cost = 0 to avoid double-charging the customer, so inherit the
     * nearest positive ancestor cost along the same-order reship chain.
     *
     * @param  Collection<int, OrderShipment>  $orderShipments
     */
    public static function effectiveCost(OrderShipment $shipment, Collection $orderShipments): int
    {
        $recordedCost = max(0, (int) $shipment->cost);

        if ($recordedCost > 0) {
            return $recordedCost;
        }

        $rawSourceId = data_get($shipment->metadata, self::RESHIP_OF_SHIPMENT_ID);

        if (! is_numeric($rawSourceId)) {
            return $recordedCost;
        }

        $sourceId = (int) $rawSourceId;
        $visited = [(int) $shipment->id => true];

        for ($depth = 0; $depth < 10; $depth++) {
            if (isset($visited[$sourceId])) {
                break;
            }

            $visited[$sourceId] = true;
            $source = $orderShipments->first(static fn (OrderShipment $candidate): bool => (int) $candidate->id === $sourceId);

            if (! $source instanceof OrderShipment) {
                break;
            }

            if ((int) $source->cost > 0) {
                return (int) $source->cost;
            }

            $nextSourceId = data_get($source->metadata, self::RESHIP_OF_SHIPMENT_ID);

            if (! is_numeric($nextSourceId)) {
                break;
            }

            $sourceId = (int) $nextSourceId;
        }

        return $recordedCost;
    }

    /**
     * @return list<array{description: string, datetime: string|null, location: string|null}>
     */
    public static function trackingHistory(OrderShipment $shipment): array
    {
        $raw = data_get($shipment->metadata, self::TRACKING_HISTORY);

        if (! is_array($raw)) {
            return [];
        }

        $history = [];

        foreach ($raw as $event) {
            if (! is_array($event)) {
                continue;
            }

            $description = data_get($event, 'description') ?? data_get($event, 'desc');
            $datetime = data_get($event, 'datetime') ?? data_get($event, 'date');
            $location = data_get($event, 'location');

            $history[] = [
                'description' => is_scalar($description) && trim((string) $description) !== ''
                    ? (string) $description
                    : 'Paket diproses',
                'datetime' => is_scalar($datetime) && trim((string) $datetime) !== '' ? (string) $datetime : null,
                'location' => is_scalar($location) && trim((string) $location) !== '' ? (string) $location : null,
            ];
        }

        return $history;
    }

    public static function fulfillmentError(OrderShipment $shipment): ?string
    {
        $error = data_get($shipment->metadata, self::FULFILLMENT_ERROR);

        return is_string($error) && trim($error) !== '' ? $error : null;
    }

    public static function pickupRequested(OrderShipment $shipment): bool
    {
        return filled(data_get($shipment->metadata, self::PICKUP_REQUESTED_AT));
    }

    /** Whether a provider may hold a booking of the parcel whose number never reached the store. */
    public static function bookingUnanswered(OrderShipment $shipment): bool
    {
        return filled(data_get($shipment->metadata, self::BOOKING_UNANSWERED_AT)) && ! $shipment->isBooked();
    }

    /**
     * Names the unanswered booking of the parcel, null when it has none. A
     * later try has another name: what staff found at the provider before it
     * says nothing about it.
     */
    public static function unansweredBooking(OrderShipment $shipment): ?string
    {
        return self::bookingUnanswered($shipment)
            ? $shipment->id.'@'.data_get($shipment->metadata, self::BOOKING_UNANSWERED_AT)
            : null;
    }

    /**
     * Provider order number (order_shipments.external_reference), whatever the driver.
     */
    public static function externalReference(OrderShipment $shipment): ?string
    {
        $reference = $shipment->getAttribute('external_reference');

        return is_scalar($reference) && trim((string) $reference) !== '' ? trim((string) $reference) : null;
    }
}
