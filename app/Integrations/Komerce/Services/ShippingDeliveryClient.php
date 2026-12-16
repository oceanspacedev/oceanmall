<?php

declare(strict_types=1);

namespace App\Integrations\Komerce\Services;

use App\Integrations\Komerce\Services\Concerns\UsesKomerceHttp;
use Illuminate\Http\Client\RequestException;
use InvalidArgumentException;
use RuntimeException;

final class ShippingDeliveryClient
{
    use UsesKomerceHttp;

    private const SEARCH_DESTINATION_ENDPOINT = '/tariff/api/v1/destination/search';

    private const CALCULATE_ENDPOINT = '/tariff/api/v1/calculate';

    private const STORE_ORDER_ENDPOINT = '/order/api/v1/orders/store';

    private const DETAIL_ORDER_ENDPOINT = '/order/api/v1/orders/detail';

    private const CANCEL_ORDER_ENDPOINT = '/order/api/v1/orders/cancel';

    private const REQUEST_PICKUP_ENDPOINT = '/order/api/v1/pickup/request';

    private const PRINT_LABEL_ENDPOINT = '/order/api/v1/orders/print-label';

    private const TRACK_ENDPOINT = '/order/api/v1/orders/history-airway-bill';

    /**
     * Supported RajaOngkir label page formats.
     *
     * @var list<string>
     */
    public const LABEL_PAGES = ['page_1', 'page_2', 'page_4', 'page_5', 'page_6'];

    public const DEFAULT_LABEL_PAGE = 'page_5';

    /**
     * Search a Shipping Delivery destination by address keyword.
     *
     * @return array<string, mixed>
     */
    public function searchDestinations(string $keyword): array
    {
        $keyword = trim($keyword);

        if ($keyword === '') {
            throw new InvalidArgumentException('Shipping Delivery destination keyword is required.');
        }

        try {
            $response = $this->deliveryHttp()
                ->get(self::SEARCH_DESTINATION_ENDPOINT, ['keyword' => $keyword]);
        } catch (RequestException $e) {
            if ($e->response->status() === 404) {
                return [];
            }

            throw $e;
        }

        if ($response->status() === 404) {
            return [];
        }

        $json = $response->throw()->json();

        return is_array($json) ? $json : [];
    }

    /**
     * Calculate a Shipping Delivery tariff.
     *
     * Shipping Delivery documents `weight` in kilograms. This method names and
     * validates that unit explicitly so it cannot be confused with the Shipping
     * Cost API, whose similarly named field is measured in grams.
     *
     * @return array<string, mixed>
     */
    public function calculate(
        int|string $shipperDestinationId,
        int|string $receiverDestinationId,
        string $originPinPoint,
        string $destinationPinPoint,
        float $weightKilograms,
        int $itemValue,
        ?bool $cod = null,
    ): array {
        $shipperDestinationId = $this->positiveDestinationId($shipperDestinationId, 'Shipper');
        $receiverDestinationId = $this->positiveDestinationId($receiverDestinationId, 'Receiver');
        $originPinPoint = $this->pinPoint($originPinPoint, 'Origin');
        $destinationPinPoint = $this->pinPoint($destinationPinPoint, 'Destination');

        if (! is_finite($weightKilograms) || $weightKilograms <= 0) {
            throw new InvalidArgumentException('Shipping Delivery weight must be greater than zero kilograms.');
        }

        if ($itemValue < 0) {
            throw new InvalidArgumentException('Shipping Delivery item value cannot be negative.');
        }

        $query = [
            'shipper_destination_id' => $shipperDestinationId,
            'receiver_destination_id' => $receiverDestinationId,
            'origin_pin_point' => $originPinPoint,
            'destination_pin_point' => $destinationPinPoint,
            'weight' => $weightKilograms,
            // Calculate rejects zero with 422. Apply checkout's minimum to sync and fulfillment quotes too.
            'item_value' => max(1, $itemValue),
        ];

        if ($cod !== null) {
            $query['cod'] = $cod ? 'yes' : 'no';
        }

        $response = $this->deliveryHttp()
            ->get(self::CALCULATE_ENDPOINT, $query)
            ->throw()
            ->json();

        if (! is_array($response)) {
            return [];
        }

        if ($this->isErrorEnvelope($response)) {
            throw new RuntimeException($this->envelopeMessage($response, 'Shipping Delivery tariff calculation returned an error response.'));
        }

        return $response;
    }

    /**
     * Payload follows the official store-order schema:
     * order_date, brand_name, shipper_*, receiver_*, shipping, shipping_type,
     * shipping_cost, payment_method, order_details, etc.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function storeOrder(array $payload): array
    {
        if ($payload === []) {
            throw new InvalidArgumentException('Shipping Delivery store-order payload cannot be empty.');
        }

        $response = $this->deliveryHttp()
            ->post(self::STORE_ORDER_ENDPOINT, $payload)
            ->throw()
            ->json();

        return is_array($response) ? $response : [];
    }

    /**
     * Fetch one Shipping Delivery order by its order number.
     *
     * @return array<string, mixed>
     */
    public function detailOrder(string $orderNo, bool $allowUnentitled = false): array
    {
        $orderNo = $this->orderNo($orderNo);

        $response = $this->deliveryHttp($allowUnentitled)
            ->get(self::DETAIL_ORDER_ENDPOINT, ['order_no' => $orderNo])
            ->throw()
            ->json();

        return is_array($response) ? $response : [];
    }

    /**
     * Cancel one Shipping Delivery order.
     *
     * The documented request schema contains only `order_no`; no undocumented
     * cancellation-reason field is invented here.
     *
     * @return array<string, mixed>
     */
    public function cancelOrder(string $orderNo): array
    {
        $response = $this->deliveryHttp()
            ->put(self::CANCEL_ORDER_ENDPOINT, [
                'order_no' => $this->orderNo($orderNo),
            ])
            ->throw()
            ->json();

        if (! is_array($response)) {
            return [];
        }

        if ($this->isErrorEnvelope($response)) {
            throw new RuntimeException($this->envelopeMessage($response, 'Komerce gagal membatalkan pengiriman.'));
        }

        return $response;
    }

    /**
     * Request pickup for one or more RajaOngkir delivery orders.
     *
     * Official payload: pickup_date, pickup_time, pickup_vehicle, orders[{order_no}].
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function requestPickup(array $payload): array
    {
        $response = $this->deliveryHttp()
            ->post(self::REQUEST_PICKUP_ENDPOINT, $payload)
            ->throw()
            ->json();

        return is_array($response) ? $response : [];
    }

    /**
     * Generate one or more shipping labels (resi) for RajaOngkir delivery orders.
     *
     * The order(s) must already have a scheduled pickup. Returns the API payload,
     * which contains a downloadable label path under `data.path`.
     *
     * @param  list<string>  $orderNos  One or more RajaOngkir delivery order numbers.
     * @return array<string, mixed>
     */
    public function printLabel(array $orderNos, string $page = self::DEFAULT_LABEL_PAGE): array
    {
        $orderNos = array_values(array_filter(
            array_map(static fn (mixed $orderNo): string => trim((string) $orderNo), $orderNos),
            static fn (string $orderNo): bool => $orderNo !== '',
        ));

        if ($orderNos === []) {
            throw new InvalidArgumentException('At least one delivery order number is required to print a label.');
        }

        if (! in_array($page, self::LABEL_PAGES, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported label page format [%s].', $page));
        }

        $query = http_build_query([
            'order_no' => implode(',', $orderNos),
            'page' => $page,
        ]);

        $response = $this->deliveryHttp()
            ->post(self::PRINT_LABEL_ENDPOINT.'?'.$query)
            ->throw()
            ->json();

        if (! is_array($response)) {
            throw new RuntimeException('Komerce print-label returned an invalid response.');
        }

        if ($this->isErrorEnvelope($response)) {
            $metaCodeRaw = data_get($response, 'meta.code');
            $metaCode = is_numeric($metaCodeRaw) ? (int) $metaCodeRaw : 0;
            $message = $this->envelopeMessage($response, 'Komerce print-label returned an error response.');

            if ($metaCode >= 400) {
                throw new RuntimeException(sprintf('HTTP request returned status code %d: %s', $metaCode, $message));
            }

            throw new RuntimeException($message);
        }

        return $response;
    }

    /**
     * Track an airway bill through the RajaOngkir delivery history endpoint.
     *
     * Docs require both courier name (`shipping`) and AWB (`airway_bill`).
     *
     * @return array<string, mixed>
     */
    public function track(string $airwayBill, string $shipping): array
    {
        $airwayBill = trim($airwayBill);
        $shipping = trim($shipping);

        if ($airwayBill === '' || $shipping === '') {
            throw new InvalidArgumentException('Tracking requires both shipping courier and airway_bill.');
        }

        $response = $this->deliveryHttp()
            ->get(self::TRACK_ENDPOINT, [
                'shipping' => $shipping,
                'airway_bill' => $airwayBill,
            ])
            ->throw()
            ->json();

        return is_array($response) ? $response : [];
    }

    private function positiveDestinationId(int|string $value, string $field): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        if ($id === false) {
            throw new InvalidArgumentException("{$field} destination id must be a positive integer.");
        }

        return $id;
    }

    private function pinPoint(string $value, string $field): string
    {
        $parts = array_map('trim', explode(',', trim($value)));

        if (count($parts) !== 2 || ! is_numeric($parts[0]) || ! is_numeric($parts[1])) {
            throw new InvalidArgumentException("{$field} pin point must use the latitude,longitude format.");
        }

        $latitude = (float) $parts[0];
        $longitude = (float) $parts[1];

        if (
            ! is_finite($latitude)
            || ! is_finite($longitude)
            || $latitude < -90
            || $latitude > 90
            || $longitude < -180
            || $longitude > 180
        ) {
            throw new InvalidArgumentException("{$field} pin point contains an invalid latitude or longitude.");
        }

        return $parts[0].','.$parts[1];
    }

    private function orderNo(string $orderNo): string
    {
        $orderNo = trim($orderNo);

        if ($orderNo === '') {
            throw new InvalidArgumentException('Shipping Delivery order number is required.');
        }

        return $orderNo;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function isErrorEnvelope(array $response): bool
    {
        if (($response['success'] ?? null) === false) {
            return true;
        }

        $status = strtolower(trim((string) (data_get($response, 'meta.status') ?? '')));
        if ($status !== '' && ! in_array($status, ['success', 'succeeded', 'ok'], true)) {
            return true;
        }

        $codeRaw = data_get($response, 'meta.code');

        return is_numeric($codeRaw) && ((int) $codeRaw < 200 || (int) $codeRaw >= 300);
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function envelopeMessage(array $response, string $fallback): string
    {
        foreach (['meta.message', 'message'] as $path) {
            $value = data_get($response, $path);

            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return $fallback;
    }
}
