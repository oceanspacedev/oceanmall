<?php

declare(strict_types=1);

namespace App\Integrations\Komerce\Services\Concerns;

use App\Integrations\Komerce\Exceptions\KomerceNotConfiguredException;
use App\Integrations\Komerce\Komerce;
use App\Integrations\Komerce\Support\KomerceCapabilities;
use App\Shipping\ProviderRequestFailure;
use App\Support\ProviderGate;
use Closure;
use Illuminate\Http\Client\PendingRequest;
use Throwable;

trait UsesKomerceHttp
{
    protected function paymentHttp(bool $allowUnentitled = false): PendingRequest
    {
        $this->ensureServiceEnabled($allowUnentitled ? Komerce::paymentConfigured() : Komerce::paymentEnabled());

        return ProviderGate::http('komerce.payment')->baseUrl($this->baseUrl('komerce.payment_base_url'))
            ->withResponseMiddleware(resolve(KomerceCapabilities::class)->responseObserver('payment'))
            ->connectTimeout($this->connectTimeout())
            ->timeout($this->timeout())
            ->acceptJson()
            ->asJson()
            ->withHeaders([
                'x-api-key' => $this->apiKey('komerce.payment_api_key'),
            ]);
    }

    protected function qrislyHttp(bool $allowUnentitled = false): PendingRequest
    {
        return $this->qrislyBaseHttp($allowUnentitled)
            ->asJson();
    }

    /**
     * QRISLY upload-qris is multipart/form-data. Do not send asJson().
     * Upload only needs the QRISLY product key (qris_id is the upload result).
     */
    protected function qrislyMultipartHttp(): PendingRequest
    {
        return $this->qrislyBaseHttp();
    }

    private function qrislyBaseHttp(bool $allowUnentitled = false): PendingRequest
    {
        $this->ensureServiceEnabled(
            $allowUnentitled
                ? Komerce::keyConfigured('komerce.qrisly_api_key')
                : Komerce::serviceEnabled('komerce.qrisly_api_key'),
        );

        return ProviderGate::http('komerce.qrisly')->baseUrl($this->baseUrl('komerce.qrisly_base_url'))
            ->withResponseMiddleware(resolve(KomerceCapabilities::class)->responseObserver('qrisly'))
            ->connectTimeout($this->connectTimeout())
            ->timeout($this->timeout())
            ->acceptJson()
            ->withHeaders([
                'X-API-Key' => $this->apiKey('komerce.qrisly_api_key'),
            ]);
    }

    protected function shippingCostHttp(): PendingRequest
    {
        $this->ensureServiceEnabled(Komerce::shippingCostEnabled());

        return ProviderGate::http('komerce.shipping_cost')->baseUrl($this->baseUrl('komerce.rajaongkir.cost_base_url'))
            ->withResponseMiddleware(resolve(KomerceCapabilities::class)->responseObserver('shipping_cost'))
            ->connectTimeout($this->connectTimeout())
            ->timeout($this->timeout())
            // Its POSTs only read (a tariff, a waybill): a repeat books nothing.
            ->withOptions([ProviderGate::READS => true])
            ->retry(2, 300, $this->retryReadOnConnectionFailure(), throw: true)
            ->acceptJson()
            ->asForm()
            ->withHeaders([
                'key' => $this->apiKey('komerce.shipping_cost_api_key'),
            ]);
    }

    protected function deliveryHttp(bool $allowUnentitled = false): PendingRequest
    {
        $this->ensureServiceEnabled(
            $allowUnentitled
                ? Komerce::shippingDeliveryConfigured()
                : Komerce::shippingDeliveryEnabled(),
        );

        return ProviderGate::http('komerce.shipping_delivery')->baseUrl($this->baseUrl('komerce.rajaongkir.delivery_base_url'))
            ->withResponseMiddleware(resolve(KomerceCapabilities::class)->responseObserver('shipping_delivery'))
            ->connectTimeout($this->connectTimeout())
            ->timeout($this->timeout())
            ->retry(2, 300, $this->retryUnsentOrReadOnConnectionFailure(), throw: true)
            ->acceptJson()
            ->asJson()
            ->withHeaders([
                'x-api-key' => $this->apiKey('komerce.shipping_delivery_api_key'),
            ]);
    }

    private function ensureServiceEnabled(bool $enabled): void
    {
        if (! $enabled) {
            throw KomerceNotConfiguredException::make();
        }
    }

    private function apiKey(string $configKey): string
    {
        $apiKey = trim((string) config($configKey, ''));

        if ($apiKey === '') {
            throw KomerceNotConfiguredException::make();
        }

        return $apiKey;
    }

    private function baseUrl(string $key): string
    {
        $url = rtrim((string) config($key, ''), '/');

        if ($url === '') {
            throw new KomerceNotConfiguredException("Komerce base URL [{$key}] is not configured.");
        }

        return $url;
    }

    /**
     * RajaOngkir hosts intermittently refuse/stall TCP connects; retry only
     * those (never HTTP 4xx/5xx responses, which are provider decisions).
     */
    protected function retryReadOnConnectionFailure(): Closure
    {
        return static fn (Throwable $exception): bool => ProviderRequestFailure::retryable($exception, 'GET');
    }

    /**
     * Shipping Delivery writes (store order, pickup request) are not
     * idempotent: a read timeout after Komerce accepted a store order would
     * book a second parcel when re-sent. Reads retry on any connection
     * failure; writes only when the request provably never left
     * (DNS / connect failure), see App\Shipping\ProviderRequestFailure.
     */
    protected function retryUnsentOrReadOnConnectionFailure(): Closure
    {
        return static fn (Throwable $exception, mixed $request = null, ?string $method = null): bool => ProviderRequestFailure::retryable($exception, $method);
    }

    protected function timeout(): int
    {
        return max(1, (int) config('komerce.timeout', 30));
    }

    protected function connectTimeout(): int
    {
        return min(5, $this->timeout());
    }
}
