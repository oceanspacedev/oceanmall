<?php

declare(strict_types=1);

namespace App\Integrations\Komerce\Services;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Actions\Shipping\SyncOrderShippingFromShipments;
use App\Integrations\Komerce\Actions\Shipping\ReconcileKomerceShipment;
use App\Integrations\Komerce\Komerce;
use App\Integrations\Komerce\Shipping\KomerceShippingDriver;
use App\Integrations\Komerce\Shipping\RajaOngkirCourier;
use App\Integrations\Komerce\Shipping\RajaOngkirDriver;
use App\Integrations\Komerce\Support\KomerceLabelResponse;
use App\Integrations\Komerce\Support\KomerceShipments;
use App\Models\OrderShipment;
use App\Models\OrderShipmentLine;
use App\Shipping\AddressDestination;
use App\Shipping\DestinationCoordinateResolver;
use App\Shipping\InventoryOrigins;
use App\Shipping\ProviderRequestFailure;
use App\Shipping\ShipmentFulfillment;
use App\Shipping\ShipmentMetadata;
use App\Shipping\ShipmentNotFulfillable;
use App\Support\OrderShipmentOpsPresenter;
use App\Support\ShipmentItemValue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Shopper\Core\Enum\Dimension\Length;
use Shopper\Core\Enum\Dimension\Weight;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Shipping\Exceptions\ShippingException;
use Throwable;

/**
 * Komerce Shipping Delivery fulfilment of one warehouse shipment: Store Order
 * (reusing the Delivery tariff row selected at checkout, or re-quoting it),
 * pickup request, AWB and official label. Owned by KomerceShippingDriver
 * (FulfillsShipments); generic code never calls it directly.
 *
 * Provider state lives on metadata.komerce (the reference observer mirrors
 * the order number to order_shipments.external_reference). Errors are kept on
 * metadata.komerce.fulfillment_error and rethrown so the queue retries.
 */
final class KomerceDeliveryFulfillment
{
    /** metadata.komerce key older releases kept for ShipmentMetadata::BOOKING_UNANSWERED_AT; see holdUnanswered(). */
    private const string OLD_UNANSWERED_KEY = 'store_order_pending_at';

    private const RELATIONS = ['order.shippingAddress', 'order.items', 'order.customer', 'inventory', 'lines.purchasable'];

    public function __construct(private readonly ShippingDeliveryClient $delivery) {}

    public function fulfill(OrderShipment $shipment): void
    {
        // Store Order carries no idempotency key: the paid-order job, the
        // shipping:fulfill-paid sweep and the cpanel button must never send
        // it twice for one shipment. Whoever holds the lock books it; the
        // others leave it (order_no is re-read once the lock is held).
        $lock = Cache::lock('komerce:fulfill:'.$shipment->id, ShipmentFulfillment::LOCK_SECONDS);

        if (! $lock->get()) {
            return;
        }

        try {
            $this->fulfillLocked($shipment);
        } finally {
            $lock->release();
        }
    }

    private function fulfillLocked(OrderShipment $shipment): void
    {
        $shipment = OrderShipment::query()->with(self::RELATIONS)->findOrFail($shipment->id);

        if (trim((string) ($shipment->awb ?: $shipment->tracking_number)) !== '') {
            $this->clearFulfillmentError($shipment);

            return;
        }

        try {
            $this->execute($shipment);
            $this->clearFulfillmentError($shipment->refresh());
        } catch (ShipmentNotFulfillable $e) {
            // Not a provider failure: the order was closed / the parcel left.
            throw $e;
        } catch (ShippingException $e) {
            $this->persistFulfillmentError($shipment, $e->getMessage());

            throw new RuntimeException($e->getMessage(), 0, $e);
        } catch (RequestException|RuntimeException $e) {
            $this->persistFulfillmentError($shipment, $e->getMessage());

            throw $e;
        } catch (Throwable $e) {
            $wrapped = ShippingException::apiError('komerce', $e->getMessage());
            $this->persistFulfillmentError($shipment, $wrapped->getMessage());

            throw new RuntimeException($wrapped->getMessage(), 0, $e);
        }
    }

    /**
     * Record a final failure (the queue job exhausted its retries).
     */
    public function recordFailure(int $shipmentId, string $message): void
    {
        $shipment = OrderShipment::query()->find($shipmentId);

        if ($shipment instanceof OrderShipment) {
            $this->persistFulfillmentError($shipment, $message);
        }
    }

    private function execute(OrderShipment $shipment): void
    {
        $delivery = $this->delivery;

        if (is_scalar($shipment->awb) && trim((string) $shipment->awb) !== '') {
            return;
        }

        if (KomerceShipments::registeredElsewhere($shipment)) {
            // Another provider already holds this parcel (a legacy shipment
            // routed here as the only fulfilment driver): never book a second
            // pickup with Komerce Delivery.
            throw new RuntimeException(sprintf(
                'Shipment is already registered with another provider [%s]; it is not registered with Komerce.',
                ShipmentMetadata::externalReference($shipment),
            ));
        }

        $metadata = $this->decodeMetadata($shipment->metadata);
        $deliveryOrderId = $this->firstScalar($metadata, [
            'komerce.order_id',
            'komerce.store_order_response.data.order_id',
        ]);
        $deliveryOrderNo = $this->firstScalar($metadata, ['komerce.order_no']);
        $storeResponse = $this->arrayAt($metadata, 'komerce.store_order_response');

        if ($deliveryOrderNo !== null) {
            $shipment = resolve(ReconcileKomerceShipment::class)->handle($shipment);
            $shipment->refresh();

            if (strtolower((string) $shipment->status) === NormalizeShipmentStatus::CANCELLED) {
                throw new RuntimeException(sprintf(
                    'Komerce delivery [%s] is cancelled. Pickup is blocked so local data stays aligned with Komerce.',
                    $deliveryOrderNo,
                ));
            }

            if (is_scalar($shipment->awb) && trim((string) $shipment->awb) !== '') {
                return;
            }

            $metadata = $this->decodeMetadata($shipment->metadata);
            $deliveryOrderId = $this->firstScalar($metadata, [
                'komerce.order_id',
                'komerce.store_order_response.data.order_id',
            ]);
            $storeResponse = $this->arrayAt($metadata, 'komerce.store_order_response');
        }

        if ($deliveryOrderNo === null) {
            if ($deliveryOrderId !== null) {
                throw new RuntimeException('Stored Komerce delivery metadata has an order_id without an order_no.');
            }

            // An earlier Store Order got no definite answer (timeout, 5xx,
            // crash): Komerce may hold that order already and there is no
            // lookup by our reference, so never POST it again blindly.
            $this->holdUnanswered($shipment);

            $payload = $this->storeOrderPayload($shipment);

            ShipmentFulfillment::assertEligible($shipment);
            $this->rememberStoreOrderAttempt($shipment);

            try {
                $storeResponse = $delivery->storeOrder($payload);
            } catch (Throwable $e) {
                if (! $this->storeOrderMayExist($e)) {
                    $this->forgetStoreOrderAttempt($shipment);

                    throw $e;
                }

                throw new RuntimeException(self::storeOrderUnknownMessage(), 0, $e);
            }

            try {
                $this->assertSuccessfulEnvelope($storeResponse, 'store-order');
            } catch (RuntimeException $e) {
                // An answer cut off on the way says nothing about the order.
                if (! is_scalar(data_get($storeResponse, 'meta.status')) && ($storeResponse['success'] ?? null) !== false) {
                    throw new RuntimeException(self::storeOrderUnknownMessage(), 0, $e);
                }

                // Komerce answered and rejected it: nothing was created.
                $this->forgetStoreOrderAttempt($shipment);

                throw $e;
            }

            $deliveryOrderId = $this->firstScalar($storeResponse, ['data.order_id']);
            $deliveryOrderNo = $this->firstScalar($storeResponse, ['data.order_no']);

            if ($deliveryOrderId === null || $deliveryOrderNo === null) {
                // "success" without an order number: the order may exist.
                throw new RuntimeException('Komerce store-order response must include data.order_id and data.order_no.');
            }

            $shipment->forceFill([
                'metadata' => $this->metadataAfterStore(
                    $shipment,
                    $deliveryOrderId,
                    $deliveryOrderNo,
                    $storeResponse,
                ),
            ])->save();
        } elseif ($deliveryOrderId === null) {
            throw new RuntimeException('Stored Komerce delivery metadata is missing its order_id.');
        }

        $pickupVehicle = $this->requiredString(config('komerce.pickup_vehicle'), 'Komerce pickup vehicle');
        if (! in_array($pickupVehicle, ['Motor', 'Mobil', 'Truk'], true)) {
            throw new RuntimeException('Komerce pickup vehicle must be Motor, Mobil, or Truk.');
        }

        // Official RajaOngkir pickup_order guidelines: Motor <= 5 kg, Truk required >= 10 kg.
        $shipmentWeightKg = $this->shipmentWeightKilograms($shipment);
        if ($shipmentWeightKg >= 10.0) {
            $pickupVehicle = 'Truk';
        } elseif ($shipmentWeightKg > 5.0 && $pickupVehicle === 'Motor') {
            $pickupVehicle = 'Mobil';
        }

        $rawPickupTime = $this->requiredString(config('komerce.pickup_time'), 'Komerce pickup time');
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $rawPickupTime) !== 1) {
            throw new RuntimeException('Komerce pickup time must use the HH:mm or HH:mm:ss format.');
        }

        // Official RajaOngkir pickup_order docs specify HH:mm (sending HH:mm:ss
        // causes JNT to return an empty AWB and LION to return status=failed).
        $pickupTime = substr($rawPickupTime, 0, 5);

        ShipmentFulfillment::assertEligible($shipment);

        // Unlike Store Order, a repeated pickup request cannot book a second
        // parcel: it names the existing order_no. A retry after an unanswered
        // pickup first reconciles the order above (detail by order_no) and
        // stops once Komerce shows its AWB; only an order Komerce still holds
        // without an AWB is asked for a pickup again.
        $pickupResponse = $delivery->requestPickup([
            'pickup_date' => $this->pickupDate($pickupTime),
            'pickup_time' => $pickupTime,
            'pickup_vehicle' => $pickupVehicle,
            'orders' => [
                ['order_no' => $deliveryOrderNo],
            ],
        ]);

        $pickupItem = $this->successfulPickupItem($pickupResponse, $deliveryOrderNo);
        $awb = trim((string) ($pickupItem['awb'] ?? ''));
        // There was no resi when the pickup was asked for.
        $knownBefore = '';
        if ($awb === '') {
            $knownBefore = self::storedResi($shipment->fresh());
            $detail = $delivery->detailOrder($deliveryOrderNo);
            $awb = trim((string) (data_get($detail, 'data.awb') ?? ''));
        }

        $labelResponse = $awb !== '' ? $this->printOfficialLabel($delivery, $deliveryOrderNo) : null;

        $shipment->getConnection()->transaction(function () use ($shipment, $deliveryOrderId, $deliveryOrderNo, $awb, $knownBefore, $storeResponse, $pickupResponse, $labelResponse): void {
            // A resi stored since this one was asked for comes from a later
            // answer (webhook, tracking sync).
            $stored = self::storedResi($shipment->holdStored());
            $resi = $stored !== $knownBefore ? $stored : ($awb ?: $stored);

            $shipment->forceFill([
                'awb' => $resi ?: null,
                'tracking_number' => $resi ?: null,
                'status' => $resi !== '' ? 'labeled' : 'pending',
                'metadata' => $this->metadataAfterPickup(
                    $shipment,
                    $deliveryOrderId,
                    $deliveryOrderNo,
                    $resi,
                    $storeResponse,
                    $pickupResponse,
                    $labelResponse,
                ),
            ])->save();
        });

        // Komerce may have cancelled the delivery while it answered (webhook,
        // its dashboard): a withdrawn parcel stays withdrawn.
        if (strtolower((string) $shipment->status) === NormalizeShipmentStatus::CANCELLED) {
            throw new ShipmentNotFulfillable(sprintf('Komerce delivery [%s] was cancelled while its pickup was being requested.', $deliveryOrderNo));
        }

        // Keep order-level shipping badges/notifications in sync as soon as
        // the warehouse delivery order is labeled (don't wait for webhook).
        $order = $shipment->order()->first();
        if ($order instanceof Order) {
            resolve(SyncOrderShippingFromShipments::class)->handle($order);
        }
    }

    /**
     * Build store-order payload matching
     * https://rajaongkir.com/docs/delivery-order-api/Store_order/store_order
     *
     * @return array<string, mixed>
     */
    public function storeOrderPayload(OrderShipment $shipment): array
    {
        /** @var Order|null $order */
        $order = $shipment->order;

        if (! $order instanceof Order) {
            throw new RuntimeException('Shipment is missing an order.');
        }

        $inventory = $shipment->inventory;
        if (! $inventory instanceof Model) {
            throw new RuntimeException('Shipment is missing its inventory pickup location.');
        }

        $originId = $this->requiredPositiveInteger(
            $this->originId($inventory),
            'Shipment inventory RajaOngkir origin id',
        );

        $shippingAddress = $this->shippingAddress($order);
        $destinationId = $this->requiredPositiveInteger(
            $this->destinationId($shippingAddress),
            'Order RajaOngkir destination id',
        );

        $paymentMethod = $this->paymentMethod($order);
        $codValue = $paymentMethod === 'COD' ? $this->codValueForShipment($order, $shipment) : null;
        $deliveryRate = $this->deliveryRate($shipment, $codValue);
        $orderDetails = $this->orderDetails($shipment, $order);
        if ($orderDetails === []) {
            throw new RuntimeException('Shipment must contain at least one order detail.');
        }

        $carrierName = $this->requiredString($deliveryRate['shipping_name'] ?? null, 'Delivery rate shipping_name');
        $shippingType = $this->requiredString($deliveryRate['service_name'] ?? null, 'Delivery rate service_name');
        $shippingCost = $this->requiredNonNegativeInteger(
            $deliveryRate['shipping_cost'] ?? null,
            'Delivery rate shipping_cost',
        );
        $shippingCashback = $this->requiredNonNegativeInteger(
            $deliveryRate['shipping_cashback'] ?? null,
            'Delivery rate shipping_cashback',
        );
        $serviceFee = $this->requiredNonNegativeInteger(
            $deliveryRate['service_fee'] ?? null,
            'Delivery rate service_fee',
        );

        if ($shippingCost < 1) {
            throw new RuntimeException('Delivery rate shipping_cost must be greater than zero.');
        }

        if ($shippingCashback > $shippingCost) {
            throw new RuntimeException('Delivery rate shipping_cashback cannot exceed shipping_cost.');
        }

        $toleranceAmount = max(
            (int) config('komerce.shipping_cost_tolerance_amount', 0),
            (int) round($shippingCost * ((float) config('komerce.shipping_cost_tolerance_percent', 0) / 100)),
        );

        $expectedCost = $this->expectedCostForRateValidation($shipment, $order);

        if ($expectedCost !== null && abs($expectedCost - $shippingCost) > $toleranceAmount) {
            throw new RuntimeException('Shipment cost does not match the persisted Shipping Delivery rate.');
        }

        $shipperAddress = $this->formattedAddress([
            $inventory->getAttribute('street_address'),
            $inventory->getAttribute('street_address_plus'),
            $inventory->getAttribute('city'),
            $inventory->getAttribute('postal_code'),
        ], 'Shipment inventory address');
        $receiverAddress = $this->formattedAddress([
            data_get($shippingAddress, 'street_address'),
            data_get($shippingAddress, 'street_address_plus'),
            data_get($shippingAddress, 'city'),
            data_get($shippingAddress, 'postal_code'),
        ], 'Order receiver address');

        $shipperEmail = $this->requiredEmail($inventory->getAttribute('email'), 'Shipment inventory email');
        $receiverEmail = $this->firstValidEmail([
            data_get($shippingAddress, 'email'),
            $order->customer?->email,
        ]) ?? $shipperEmail;
        $additionalCost = $this->requiredNonNegativeInteger(
            $deliveryRate['additional_cost'] ?? 0,
            'Delivery rate additional_cost',
        );
        if ($codValue !== null) {
            $orderDetails = $this->codOrderDetails($orderDetails, max(0, $codValue - $shippingCost - $additionalCost));
        }

        $payload = [
            'order_date' => now('Asia/Jakarta')->format('Y-m-d'),
            'brand_name' => $this->requiredString(
                shopper_setting('name') ?: shopper_setting('legal_name') ?: config('app.name'),
                'Store brand name',
            ),
            'shipper_name' => $this->requiredString($inventory->getAttribute('name'), 'Shipment inventory name'),
            'shipper_phone' => $this->requiredPhone(
                $inventory->getAttribute('phone_number') ?: shopper_setting('phone_number'),
                'Shipment inventory phone',
            ),
            'shipper_destination_id' => $originId,
            'shipper_address' => $shipperAddress,
            'shipper_email' => $shipperEmail,
            'receiver_name' => $this->receiverName($shippingAddress),
            'receiver_phone' => $this->requiredPhone(
                data_get($shippingAddress, 'phone_number'),
                'Order receiver phone',
            ),
            'receiver_destination_id' => $destinationId,
            'receiver_address' => $receiverAddress,
            'receiver_email' => $receiverEmail,
            'shipping' => $carrierName,
            'shipping_type' => $shippingType,
            'shipping_cost' => $shippingCost,
            'shipping_cashback' => $shippingCashback,
            'payment_method' => $paymentMethod,
            'service_fee' => $paymentMethod === 'COD' ? $serviceFee : 0,
            'additional_cost' => $additionalCost,
            // A COD parcel is booked at the checkout amount, its lines priced to
            // match. Otherwise Komerce checks it against the goods these lines
            // declare plus the shipping and additional cost (Store Order:
            // "product total + shipping cost + additional cost"), so it is never
            // taken from a checkout quote made for another goods value.
            'grand_total' => $codValue ?? array_sum(array_column($orderDetails, 'subtotal')) + $shippingCost + $additionalCost,
            'cod_value' => $codValue ?? 0,
            'insurance_value' => $this->requiredNonNegativeInteger(
                $deliveryRate['insurance_value'] ?? 0,
                'Delivery rate insurance_value',
            ),
            'order_details' => $orderDetails,
        ];

        $originPinPoint = $this->originPinPoint($shipment);
        if ($originPinPoint !== null) {
            $payload['origin_pin_point'] = $originPinPoint;
        }

        $destinationPinPoint = $this->destinationPinPoint($shipment);
        if ($destinationPinPoint !== null) {
            $payload['destination_pin_point'] = $destinationPinPoint;
        }

        return $payload;
    }

    /**
     * Reshipped parcels carry cost = 0 so customer totals are never double-charged,
     * while Store Order still sends the real courier shipping_cost. Validate
     * against the original shipment's cost on the same order when available.
     */
    private function expectedCostForRateValidation(OrderShipment $shipment, Order $order): ?int
    {
        $recordedCost = (int) $shipment->cost;
        $rawSourceId = data_get($shipment->metadata, ShipmentMetadata::RESHIP_OF_SHIPMENT_ID);

        if ($recordedCost !== 0 || ! filled($rawSourceId)) {
            return $recordedCost;
        }

        if (! is_numeric($rawSourceId)) {
            return $recordedCost;
        }

        $sourceId = (int) $rawSourceId;
        $visited = [(int) $shipment->id => true];

        for ($depth = 0; $depth < 10; $depth++) {
            if (isset($visited[$sourceId])) {
                return $recordedCost;
            }

            $visited[$sourceId] = true;
            $source = OrderShipment::query()
                ->where('order_id', $order->id)
                ->find($sourceId);

            if (! $source instanceof OrderShipment) {
                return $recordedCost;
            }

            if ((int) $source->cost > 0) {
                return (int) $source->cost;
            }

            $nextSourceId = data_get($source->metadata, ShipmentMetadata::RESHIP_OF_SHIPMENT_ID);

            if (! filled($nextSourceId)) {
                return null;
            }

            if (! is_numeric($nextSourceId)) {
                return $recordedCost;
            }

            $sourceId = (int) $nextSourceId;
        }

        return $recordedCost;
    }

    private function codValueForShipment(Order $order, OrderShipment $shipment): int
    {
        $allocated = resolve(OrderShipmentOpsPresenter::class)->allocateCodAmounts($order);

        return $allocated[(int) $shipment->id] ?? max(0, (int) $order->price_amount);
    }

    /**
     * Komerce requires the COD total to match its item subtotals plus shipping.
     *
     * @param  list<array<string, mixed>>  $details
     * @return list<array<string, mixed>>
     */
    private function codOrderDetails(array $details, int $goodsValue): array
    {
        $gross = array_sum(array_column($details, 'subtotal'));
        if ($gross === $goodsValue) {
            return $details;
        }

        $totalWeight = $gross ?: array_sum(array_column($details, 'qty'));
        $pricedDetails = [];
        $weight = 0;
        $allocated = 0;

        foreach ($details as $detail) {
            $weight += $gross > 0 ? $detail['subtotal'] : $detail['qty'];
            $cumulative = (int) round($goodsValue * ($weight / $totalWeight));
            $subtotal = $cumulative - $allocated;
            $allocated = $cumulative;
            $unitPrice = intdiv($subtotal, $detail['qty']);
            $extraUnits = $subtotal % $detail['qty'];
            $regularUnits = $detail['qty'] - $extraUnits;

            $pricedDetails[] = array_replace($detail, [
                'product_price' => $unitPrice,
                'qty' => $regularUnits,
                'subtotal' => $unitPrice * $regularUnits,
            ]);

            if ($extraUnits > 0) {
                $pricedDetails[] = array_replace($detail, [
                    'product_price' => $unitPrice + 1,
                    'qty' => $extraUnits,
                    'subtotal' => ($unitPrice + 1) * $extraUnits,
                ]);
            }
        }

        return $pricedDetails;
    }

    /**
     * @return array<string, mixed>
     */
    private function shippingAddress(Order $order): array
    {
        $address = $order->shippingAddress;
        $metadata = $this->decodeMetadata($order->getAttribute('metadata'));
        $metadataAddress = data_get($metadata, 'shipping_address', []);

        if (! is_array($metadataAddress)) {
            $metadataAddress = [];
        }

        $shippingAddress = [
            'first_name' => $address?->first_name ?? data_get($metadataAddress, 'first_name'),
            'last_name' => $address?->last_name ?? data_get($metadataAddress, 'last_name'),
            'street_address' => $address?->street_address ?? data_get($metadataAddress, 'street_address'),
            'street_address_plus' => $address?->street_address_plus ?? data_get($metadataAddress, 'street_address_plus'),
            'postal_code' => $address?->postal_code ?? data_get($metadataAddress, 'postal_code'),
            'city' => $address?->city ?? data_get($metadataAddress, 'city'),
            'state' => $address?->getAttribute('state') ?? data_get($metadataAddress, 'state'),
            'phone_number' => $address?->phone_number
                ?? $address?->phone
                ?? data_get($metadataAddress, 'phone_number')
                ?? data_get($metadata, 'phone_number'),
            'email' => $address?->getAttribute('email') ?? data_get($metadataAddress, 'email'),
            'country_name' => $address?->country_name,
        ];

        // Neutral destination fields (legacy rajaongkir_* keys are read too).
        foreach (AddressDestination::fromInput([...$metadata, ...$metadataAddress]) as $key => $value) {
            $shippingAddress[$key] = $value;
        }

        foreach ([
            'country_id',
            'latitude',
            'longitude',
        ] as $key) {
            $value = $metadataAddress[$key]
                ?? $metadata[$key]
                ?? $address?->getAttribute($key);

            if (is_scalar($value) && trim((string) $value) !== '') {
                $shippingAddress[$key] = $value;
            }
        }

        return $shippingAddress;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function orderDetails(OrderShipment $shipment, Order $order): array
    {
        $order->loadMissing('items');

        return $shipment->lines
            ->map(function (OrderShipmentLine $line) use ($order): array {
                $purchasable = $line->purchasable;
                if (! $purchasable instanceof Model) {
                    throw new RuntimeException(sprintf('Shipment line [%d] has no purchasable model.', $line->getKey()));
                }

                $qty = (int) $line->qty;
                if ($qty < 1) {
                    throw new RuntimeException(sprintf('Shipment line [%d] quantity must be greater than zero.', $line->getKey()));
                }

                $weight = $this->weightGrams($purchasable);
                $name = $this->requiredString(
                    $purchasable->getAttribute('name'),
                    sprintf('Shipment line [%d] product name', $line->getKey()),
                );
                $variantName = $this->requiredString(
                    $purchasable->getAttribute('sku'),
                    sprintf('Shipment line [%d] product variant/SKU', $line->getKey()),
                );

                $unitPrice = $this->unitPriceForLine($order, $line, $purchasable);

                return [
                    'product_name' => $name,
                    'product_variant_name' => $variantName,
                    'product_price' => $unitPrice,
                    'product_weight' => $weight,
                    'product_width' => $this->dimensionCentimeters($purchasable, 'width'),
                    'product_height' => $this->dimensionCentimeters($purchasable, 'height'),
                    'product_length' => $this->dimensionCentimeters($purchasable, 'depth'),
                    'qty' => $qty,
                    'subtotal' => $unitPrice * $qty,
                ];
            })
            ->values()
            ->all();
    }

    private function unitPriceForLine(Order $order, OrderShipmentLine $line, mixed $purchasable): int
    {
        if (! $purchasable instanceof Model) {
            throw new RuntimeException(sprintf('Shipment line [%d] has no purchasable model.', $line->getKey()));
        }

        foreach ($order->items as $item) {
            $sameMorph = (string) $item->getAttribute('product_type') === $purchasable->getMorphClass()
                && (int) $item->getAttribute('product_id') === (int) $purchasable->getKey();

            if ($sameMorph) {
                return $this->requiredNonNegativeInteger(
                    $item->getAttribute('unit_price_amount'),
                    sprintf('Shipment line [%d] order item unit price', $line->getKey()),
                );
            }
        }

        throw new RuntimeException(sprintf(
            'Shipment line [%d] has no matching immutable order item price.',
            $line->getKey(),
        ));
    }

    private function weightGrams(Model $model): int
    {
        $raw = $model->getAttribute('weight_value');
        $unit = $model->getAttribute('weight_unit');

        if ((! is_numeric($raw) || (float) $raw <= 0) && method_exists($model, 'product') && $model->product) {
            $raw = $model->product->getAttribute('weight_value');
            $unit = $model->product->getAttribute('weight_unit');
        }

        if (! is_numeric($raw) || (float) $raw <= 0) {
            return 100;
        }

        $value = (float) $raw;

        if ($unit instanceof Weight) {
            $unit = $unit->value;
        }

        return match (strtolower(trim((string) ($unit ?: Weight::KG->value)))) {
            Weight::G->value => (int) ceil($value),
            Weight::KG->value => (int) ceil($value * 1000),
            Weight::LBS->value => (int) ceil($value * 453.59237),
            default => (int) ceil($value * 1000),
        };
    }

    private function dimensionCentimeters(Model $model, string $dimension): int
    {
        $raw = $model->getAttribute($dimension.'_value');
        $unit = $model->getAttribute($dimension.'_unit');

        if ((! is_numeric($raw) || (float) $raw <= 0) && method_exists($model, 'product') && $model->product) {
            $raw = $model->product->getAttribute($dimension.'_value');
            $unit = $model->product->getAttribute($dimension.'_unit');
        }

        if (! is_numeric($raw) || (float) $raw <= 0) {
            return 1;
        }

        if ($unit instanceof Length) {
            $unit = $unit->value;
        }

        $centimeters = match (strtolower(trim((string) $unit))) {
            Length::CM->value => (float) $raw,
            Length::M->value => (float) $raw * 100,
            Length::MM->value => (float) $raw / 10,
            Length::FT->value => (float) $raw * 30.48,
            Length::IN->value => (float) $raw * 2.54,
            default => (float) $raw,
        };

        return max(1, (int) ceil($centimeters));
    }

    private function receiverName(array $shippingAddress): string
    {
        $name = trim(implode(' ', array_filter([
            data_get($shippingAddress, 'first_name'),
            data_get($shippingAddress, 'last_name'),
        ], static fn (mixed $part): bool => is_scalar($part) && trim((string) $part) !== '')));

        return $this->requiredString($name, 'Order receiver name');
    }

    private function paymentMethod(Order $order): string
    {
        $metadata = $this->decodeMetadata($order->getAttribute('metadata'));
        $paymentType = strtolower(trim((string) (data_get($metadata, 'komerce.payment_type')
            ?? data_get($metadata, 'payment.payment_type', ''))));

        if ($paymentType === '') {
            $order->loadMissing('paymentMethod');
            $methodMeta = $this->decodeMetadata($order->paymentMethod?->metadata);
            $paymentType = strtolower(trim((string) ($methodMeta['payment_type'] ?? '')));
        }

        if ($paymentType === '' && str_contains(strtolower((string) ($order->paymentMethod?->slug ?? '')), 'qris')) {
            $paymentType = 'qris';
        }

        if ($paymentType === '') {
            $paymentType = 'bank_transfer';
        }

        // Shipping Delivery store-order `payment_method` is how the shipment is
        // billed to the courier (official example: "BANK TRANSFER"), not the
        // customer's checkout channel. Live store rejects "QRIS" with
        // "Please fill correct payment method". Prepaid VA/QRIS → BANK TRANSFER.
        return match ($paymentType) {
            'cod' => 'COD',
            'bank_transfer', 'qris', 'va' => 'BANK TRANSFER',
            default => throw new RuntimeException('Order is missing its persisted Komerce payment type.'),
        };
    }

    private function pickupDate(string $pickupTime): string
    {
        $earliest = now('Asia/Jakarta')->toImmutable()->addMinutes(90);
        $slot = $earliest->setTimeFromTimeString($pickupTime);

        return ($slot->lt($earliest) ? $slot->addDay() : $slot)->toDateString();
    }

    private function persistFulfillmentError(OrderShipment $shipment, string $message): void
    {
        $fresh = OrderShipment::query()->find($shipment->id) ?? $shipment;
        $metadata = $this->decodeMetadata($fresh->metadata);
        $komerce = is_array($metadata['komerce'] ?? null) ? $metadata['komerce'] : [];
        $komerce['fulfillment_error'] = $message;
        $komerce['fulfillment_failed_at'] = now()->toIso8601String();
        $metadata['komerce'] = $komerce;

        $fresh->forceFill(['metadata' => $metadata])->save();
    }

    private function clearFulfillmentError(OrderShipment $shipment): void
    {
        $metadata = $this->decodeMetadata($shipment->metadata);
        $komerce = is_array($metadata['komerce'] ?? null) ? $metadata['komerce'] : [];

        if (! isset($komerce['fulfillment_error']) && ! isset($komerce['fulfillment_failed_at'])) {
            return;
        }

        unset($komerce['fulfillment_error'], $komerce['fulfillment_failed_at']);
        $metadata['komerce'] = $komerce;
        $shipment->forceFill(['metadata' => $metadata])->save();
    }

    /**
     * @param  array<string, mixed>  $shipment
     * @param  array<int, string>  $paths
     */
    private function firstScalar(array $shipment, array $paths): ?string
    {
        foreach ($paths as $path) {
            $value = data_get($shipment, $path);

            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function assertSuccessfulEnvelope(array $response, string $operation): void
    {
        $status = data_get($response, 'meta.status');
        $metaCode = data_get($response, 'meta.code');

        if (
            ($response['success'] ?? null) === false
            || ! is_scalar($status)
            || ! in_array(strtolower(trim((string) $status)), ['success', 'succeeded', 'ok'], true)
            || (is_numeric($metaCode) && ((int) $metaCode < 200 || (int) $metaCode >= 300))
        ) {
            $message = $this->firstScalar($response, ['meta.message', 'message']) ?? 'unknown provider error';

            throw new RuntimeException(sprintf('Komerce %s failed: %s.', $operation, $message));
        }
    }

    /**
     * @param  array<string, mixed>  $pickupResponse
     * @return array<string, mixed>
     */
    private function successfulPickupItem(array $pickupResponse, string $deliveryOrderNo): array
    {
        $this->assertSuccessfulEnvelope($pickupResponse, 'pickup');

        $items = data_get($pickupResponse, 'data');
        if (! is_array($items) || ! array_is_list($items)) {
            throw new RuntimeException('Komerce pickup response data must be a list of order results.');
        }

        foreach ($items as $item) {
            if (! is_array($item) || (string) ($item['order_no'] ?? '') !== $deliveryOrderNo) {
                continue;
            }

            $status = strtolower(trim((string) ($item['status'] ?? '')));
            if ($status !== 'success') {
                throw new RuntimeException(sprintf(
                    'Komerce menolak penjemputan pesanan %s (status: %s). Coba ulang, atau minta penjemputan di dasbor Komerce.',
                    $deliveryOrderNo,
                    $status !== '' ? $status : 'missing',
                ));
            }

            return $item;
        }

        throw new RuntimeException(sprintf(
            'Komerce pickup response did not include order [%s].',
            $deliveryOrderNo,
        ));
    }

    /**
     * @param  array<string, mixed>  $storeResponse
     * @return array<string, mixed>
     */
    private function metadataAfterStore(
        OrderShipment $shipment,
        string $deliveryOrderId,
        string $deliveryOrderNo,
        array $storeResponse,
    ): array {
        $metadata = $this->decodeMetadata($shipment->metadata);
        $komerce = data_get($metadata, 'komerce', []);

        if (! is_array($komerce)) {
            $komerce = [];
        }

        $metadata['komerce'] = array_filter(array_merge($komerce, [
            'order_id' => $deliveryOrderId,
            'order_no' => $deliveryOrderNo,
            'store_order_response' => $storeResponse,
        ]), static fn (mixed $value): bool => $value !== null);
        unset($metadata[ShipmentMetadata::BOOKING_UNANSWERED_AT]);

        return $metadata;
    }

    /**
     * Recorded BEFORE Store Order is sent, removed once Komerce answers
     * (order number stored, or a definite rejection). When it survives, the
     * outcome is unknown and the shipment waits for staff reconciliation.
     */
    private function rememberStoreOrderAttempt(OrderShipment $shipment): void
    {
        $shipment->forceFill(['metadata' => [
            ...$this->decodeMetadata($shipment->metadata),
            ShipmentMetadata::BOOKING_UNANSWERED_AT => now()->toIso8601String(),
        ]])->save();
    }

    private function forgetStoreOrderAttempt(OrderShipment $shipment): void
    {
        $metadata = $this->decodeMetadata($shipment->metadata);
        unset($metadata[ShipmentMetadata::BOOKING_UNANSWERED_AT]);
        $shipment->forceFill(['metadata' => $metadata])->save();
    }

    private static function storedResi(?OrderShipment $shipment): string
    {
        return trim((string) ($shipment?->awb ?: $shipment?->tracking_number));
    }

    /**
     * Refuses a parcel Komerce may hold already. A mark an older release left
     * under its own key becomes the neutral one, which the staff move reads.
     */
    private function holdUnanswered(OrderShipment $shipment): void
    {
        $metadata = $this->decodeMetadata($shipment->metadata);

        if (isset($metadata['komerce'][self::OLD_UNANSWERED_KEY])) {
            $metadata[ShipmentMetadata::BOOKING_UNANSWERED_AT] ??= $metadata['komerce'][self::OLD_UNANSWERED_KEY];
            unset($metadata['komerce'][self::OLD_UNANSWERED_KEY]);
            $shipment->forceFill(['metadata' => $metadata])->save();
        }

        if (filled($metadata[ShipmentMetadata::BOOKING_UNANSWERED_AT] ?? null)) {
            throw new RuntimeException(self::storeOrderUnknownMessage());
        }
    }

    /**
     * Could Komerce have created the order although we got no answer? Yes
     * after a read timeout / empty reply or a 5xx; no when the request never
     * left (DNS / connect failure), was refused with a 4xx, or failed before
     * sending (not configured, invalid payload).
     */
    private function storeOrderMayExist(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return ! ProviderRequestFailure::notSent($exception);
        }

        if ($exception instanceof RequestException) {
            return $exception->response->serverError();
        }

        return false;
    }

    private static function storeOrderUnknownMessage(): string
    {
        return __('Komerce did not confirm the store order for this shipment, so it may already exist at Komerce. It is not sent again automatically: check the Komerce dashboard before booking this shipment again.');
    }

    /**
     * @param  array<string, mixed>  $storeResponse
     * @param  array<string, mixed>  $pickupResponse
     * @param  array<string, mixed>|null  $labelResponse
     * @return array<string, mixed>
     */
    private function metadataAfterPickup(
        OrderShipment $shipment,
        string $deliveryOrderId,
        string $deliveryOrderNo,
        string $awb,
        array $storeResponse,
        array $pickupResponse,
        ?array $labelResponse = null,
    ): array {
        $metadata = $this->metadataAfterStore(
            $shipment,
            $deliveryOrderId,
            $deliveryOrderNo,
            $storeResponse,
        );

        $labelUrl = is_array($labelResponse) ? KomerceLabelResponse::absoluteUrl($labelResponse) : null;

        $metadata['komerce'] = array_filter(array_merge($metadata['komerce'], [
            'awb' => $awb !== '' ? $awb : null,
            'tracking_number' => $awb !== '' ? $awb : null,
            'pickup_response' => $pickupResponse,
            'label_response' => $labelResponse,
            'label_url' => $labelUrl,
        ]), static fn (mixed $value): bool => $value !== null);

        if ($awb === '') {
            unset($metadata['komerce']['awb'], $metadata['komerce']['tracking_number']);
        }
        unset($metadata['komerce']['fulfillment_error'], $metadata['komerce']['fulfillment_failed_at']);

        return $metadata;
    }

    /**
     * Official print-label after pickup. Failure must not drop the AWB.
     *
     * @return array<string, mixed>|null
     */
    private function printOfficialLabel(ShippingDeliveryClient $delivery, string $deliveryOrderNo): ?array
    {
        try {
            $response = $delivery->printLabel([$deliveryOrderNo]);
        } catch (Throwable $e) {
            Log::warning('RajaOngkir print-label failed after pickup.', [
                'order_no' => $deliveryOrderNo,
                'message' => $e->getMessage(),
            ]);

            return null;
        }

        return $response !== [] ? $response : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function arrayAt(array $metadata, string $path): array
    {
        $value = data_get($metadata, $path);

        return is_array($value) ? $value : [];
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
     * @return array<string, mixed>
     */
    private function deliveryRate(OrderShipment $shipment, ?int $codValue): array
    {
        $rate = data_get($this->decodeMetadata($shipment->metadata), 'rate');
        if (is_array($rate) && $this->isOfficialDeliveryTariff($rate)) {
            // Checkout quotes with is_cod=false (service_fee=0) before the customer
            // chooses a payment method. Komerce Store Order rejects COD orders whose
            // service_fee is 0 ("service fee is invalid"), so re-quote with is_cod=true.
            $quotedTotal = (int) ($rate['grandtotal'] ?? $rate['grand_total'] ?? 0);
            if ($codValue === null || ($quotedTotal === $codValue
                && ((int) ($rate['service_fee'] ?? 0) > 0 || ($rate['cod_quoted'] ?? false) === true))) {
                return $rate;
            }

            $codRate = $this->rateFromDeliveryCalculate($shipment, $rate, $codValue);

            return $codRate ?? $rate;
        }

        $fromCalculate = $this->rateFromDeliveryCalculate($shipment, is_array($rate) ? $rate : [], $codValue);

        if ($fromCalculate !== null) {
            return $fromCalculate;
        }

        throw new RuntimeException(
            'RajaOngkir store-order membutuhkan tarif Delivery calculate (termasuk shipping_cashback). Isi pinpoint gudang dan tujuan. Angka Cost dengan cashback 0 ditolak API.',
        );
    }

    /**
     * Official Delivery GET /tariff/api/v1/calculate. Live store rejects Cost cashback 0.
     *
     * @param  array<string, mixed>  $costRate
     * @return array<string, mixed>|null
     */
    private function rateFromDeliveryCalculate(OrderShipment $shipment, array $costRate, ?int $codValue): ?array
    {
        $originPin = $this->originPinPoint($shipment);
        $destinationPin = $this->destinationPinPoint($shipment);

        if ($originPin === null || $destinationPin === null) {
            return null;
        }

        $inventory = $shipment->inventory;
        $originId = $this->requiredPositiveInteger(
            $this->originId($inventory),
            'Shipment inventory RajaOngkir origin id',
        );
        $destinationId = $this->requiredPositiveInteger(
            $this->destinationId($this->shippingAddress($shipment->order)),
            'Order RajaOngkir destination id',
        );

        $weightKilograms = $this->shipmentWeightKilograms($shipment);
        $itemValue = $codValue === null
            ? $this->shipmentItemValue($shipment)
            : max(1, $codValue - (int) $this->expectedCostForRateValidation($shipment, $shipment->order));
        $wantedName = RajaOngkirCourier::deliveryName(
            (string) ($costRate['carrier_code'] ?? $shipment->carrier_code ?? ''),
            is_string($costRate['shipping_name'] ?? null) ? (string) $costRate['shipping_name'] : (string) ($shipment->carrier_name ?? ''),
        );
        $serviceCandidates = RajaOngkirCourier::deliveryServiceCandidates(
            (string) ($costRate['service_name'] ?? $costRate['service'] ?? $shipment->service_name ?? $shipment->service_code ?? ''),
            $wantedName,
        );

        $isCod = $codValue !== null;

        $response = resolve(ShippingDeliveryClient::class)->calculate(
            $originId,
            $destinationId,
            $originPin,
            $destinationPin,
            $weightKilograms,
            $itemValue,
            $isCod,
        );

        $carrierRows = [];
        foreach (['calculate_reguler', 'calculate_cargo', 'calculate_instant'] as $bucket) {
            $rows = data_get($response, 'data.'.$bucket, []);
            if (! is_array($rows)) {
                continue;
            }
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                if (strtoupper((string) ($row['shipping_name'] ?? '')) === strtoupper($wantedName)) {
                    $carrierRows[] = $row;
                }
            }
        }

        foreach ($serviceCandidates as $candidate) {
            foreach ($carrierRows as $row) {
                if (strtoupper((string) ($row['service_name'] ?? '')) === $candidate) {
                    return [
                        'provider' => 'shipping_delivery',
                        'shipping_name' => (string) $row['shipping_name'],
                        'service_name' => (string) $row['service_name'],
                        'shipping_cost' => (int) $row['shipping_cost'],
                        'shipping_cashback' => (int) ($row['shipping_cashback'] ?? 0),
                        'service_fee' => $isCod ? (int) ($row['service_fee'] ?? 0) : 0,
                        'additional_cost' => 0,
                        'grandtotal' => (int) ($row['grandtotal'] ?? 0),
                        'cod_value' => $isCod ? (int) ($row['grandtotal'] ?? 0) : 0,
                        'cod_quoted' => $isCod,
                        'insurance_value' => 0,
                    ];
                }
            }
        }

        return null;
    }

    private function originPinPoint(OrderShipment $shipment): ?string
    {
        $inventory = $shipment->inventory;

        return DestinationCoordinateResolver::formatPinPoint(
            $inventory?->getAttribute('latitude'),
            $inventory?->getAttribute('longitude'),
        );
    }

    private function destinationPinPoint(OrderShipment $shipment): ?string
    {
        $order = $shipment->order;
        if (! $order instanceof Order) {
            return null;
        }

        $address = $this->shippingAddress($order);
        $originPin = $this->originPinPoint($shipment);

        $pin = resolve(DestinationCoordinateResolver::class)
            ->resolve($address, $originPin);

        if ($pin !== null) {
            $this->persistDestinationPinPoint($order, $pin);
        }

        return $pin;
    }

    private function persistDestinationPinPoint(Order $order, string $pin): void
    {
        $metadata = $this->decodeMetadata($order->getAttribute('metadata'));
        if (! isset($metadata['shipping_address']) || ! is_array($metadata['shipping_address'])) {
            $metadata['shipping_address'] = [];
        }

        if (AddressDestination::pinPoint($metadata['shipping_address']) === null) {
            $metadata['shipping_address'][AddressDestination::PIN_POINT] = $pin;
            $order->update(['metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)]);
        }
    }

    /**
     * Komerce Delivery uses the shared RajaOngkir/Komerce destination vocabulary.
     */
    private function originId(?Model $inventory): ?string
    {
        if (! $inventory instanceof Inventory) {
            return null;
        }

        $origins = resolve(InventoryOrigins::class);
        $primary = Komerce::shippingCostEnabled() ? RajaOngkirDriver::CODE : KomerceShippingDriver::CODE;
        $fallback = Komerce::shippingCostEnabled() ? KomerceShippingDriver::CODE : RajaOngkirDriver::CODE;

        return $origins->get($inventory, $primary) ?? $origins->get($inventory, $fallback);
    }

    /**
     * @param  array<string, mixed>  $shippingAddress
     */
    private function destinationId(array $shippingAddress): ?string
    {
        $primary = Komerce::shippingCostEnabled() ? RajaOngkirDriver::CODE : KomerceShippingDriver::CODE;
        $fallback = Komerce::shippingCostEnabled() ? KomerceShippingDriver::CODE : RajaOngkirDriver::CODE;

        return AddressDestination::id($shippingAddress, $primary)
            ?? AddressDestination::id($shippingAddress, $fallback);
    }

    private function shipmentWeightKilograms(OrderShipment $shipment): float
    {
        $grams = 0;
        foreach ($shipment->lines as $line) {
            $purchasable = $line->purchasable;
            if ($purchasable instanceof Model) {
                $grams += $this->weightGrams($purchasable) * max(1, (int) $line->qty);
            }
        }

        return max(0.01, $grams / 1000);
    }

    private function shipmentItemValue(OrderShipment $shipment): int
    {
        $order = $shipment->order;

        if (! $order instanceof Order) {
            return 0;
        }

        $shipment->loadMissing('lines');

        if ($shipment->lines->isEmpty()) {
            $order->loadMissing('items');
            $itemsTotal = 0;

            foreach ($order->items as $item) {
                $itemsTotal += (int) $item->getAttribute('unit_price_amount') * max(1, (int) $item->getAttribute('quantity'));
            }

            return max(0, $itemsTotal);
        }

        $lines = $shipment->lines->map(static fn ($line): array => [
            'purchasable_type' => (string) $line->purchasable_type,
            'purchasable_id' => (int) $line->purchasable_id,
            'qty' => (int) $line->qty,
        ])->values()->all();

        return ShipmentItemValue::forOrder($order, $lines);
    }

    /**
     * @param  array<string, mixed>  $rate
     */
    private function isOfficialDeliveryTariff(array $rate): bool
    {
        $source = strtolower(trim((string) ($rate['provider'] ?? $rate['source'] ?? '')));

        if (! in_array($source, ['shipping_delivery', 'komship'], true)) {
            return false;
        }

        return isset($rate['shipping_name'], $rate['service_name'], $rate['shipping_cost']);
    }

    private function requiredPositiveInteger(mixed $value, string $field): int
    {
        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($parsed === false) {
            throw new RuntimeException("{$field} must be a positive integer.");
        }

        return $parsed;
    }

    private function requiredNonNegativeInteger(mixed $value, string $field): int
    {
        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        if ($parsed === false) {
            throw new RuntimeException("{$field} must be a non-negative integer.");
        }

        return $parsed;
    }

    private function requiredString(mixed $value, string $field): string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        if ($value === '') {
            throw new RuntimeException("{$field} is required.");
        }

        return $value;
    }

    private function requiredEmail(mixed $value, string $field): string
    {
        $value = $this->requiredString($value, $field);

        if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException("{$field} must be a valid email address.");
        }

        return $value;
    }

    /**
     * @param  list<mixed>  $candidates
     */
    private function firstValidEmail(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (! is_scalar($candidate)) {
                continue;
            }

            $email = trim((string) $candidate);

            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                return $email;
            }
        }

        return null;
    }

    private function requiredPhone(mixed $value, string $field): string
    {
        $phone = preg_replace('/[\s().-]+/', '', $this->requiredString($value, $field));

        if (! is_string($phone) || preg_match('/^(?:0|62)[0-9]{7,14}$/', $phone) !== 1) {
            throw new RuntimeException("{$field} must start with 0 or 62 and contain a real Indonesian phone number.");
        }

        return $phone;
    }

    /**
     * @param  list<mixed>  $parts
     */
    private function formattedAddress(array $parts, string $field): string
    {
        $present = array_values(array_filter(
            $parts,
            static fn (mixed $part): bool => is_scalar($part) && trim((string) $part) !== '',
        ));
        $value = implode(', ', array_map(static fn (mixed $part): string => trim((string) $part), $present));

        return $this->requiredString($value, $field);
    }
}
