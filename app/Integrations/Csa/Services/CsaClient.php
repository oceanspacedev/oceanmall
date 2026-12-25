<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Services;

use App\Integrations\Csa\Csa;
use App\Integrations\Csa\Exceptions\CsaApiException;
use App\Integrations\Csa\Exceptions\CsaNotConfiguredException;
use App\Support\ProviderGate;
use Illuminate\Http\Client\ConnectionException;

/**
 * HTTP client for Complete Group's CSA Core API (`bjual_x` & `bso_x`).
 *
 * Uses CSA's header convention:
 *   secretkey: <CSA_SECRET_KEY>
 *   Content-Type: application/json
 */
final class CsaClient
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array{http_status: int, body: array<string, mixed>, onsuccess: array<string, mixed>}
     */
    public function send(string $apiType, array $payload): array
    {
        if (! Csa::configured()) {
            throw CsaNotConfiguredException::make('CSA_BASE_URL dan CSA_SECRET_KEY harus diisi sebelum mengirim ke CSA.');
        }

        $url = Csa::endpoint($apiType);

        try {
            $response = ProviderGate::http('csa')->timeout((int) config('csa.timeout', 30))
                ->connectTimeout(10)
                ->withHeaders([
                    'secretkey' => Csa::secretKey(),
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ])
                ->post($url, $payload);
        } catch (ConnectionException $e) {
            throw new CsaApiException(
                message: 'Tidak dapat terhubung ke server CSA: '.$e->getMessage(),
                httpStatus: null,
                responsePayload: null,
                retryable: true,
                previous: $e,
            );
        }

        $status = $response->status();
        $decoded = $response->json();
        $body = is_array($decoded) ? $decoded : ['raw' => mb_substr($response->body(), 0, 500)];

        $retryable = $status === 429 || $status >= 500;

        if ($response->failed()) {
            $cerror = trim((string) data_get($body, 'onfail.cerror', data_get($body, 'message', '')));
            $message = $cerror !== '' ? $cerror : "CSA mengembalikan HTTP {$status}.";

            throw new CsaApiException(
                message: $message,
                httpStatus: $status,
                responsePayload: $body,
                retryable: $retryable,
            );
        }

        $result = $body['result'] ?? null;
        if ($result !== true) {
            $cerror = trim((string) data_get($body, 'onfail.cerror', data_get($body, 'error', '')));
            $message = $cerror !== '' ? $cerror : 'CSA menolak transaksi (result=false).';

            throw new CsaApiException(
                message: $message,
                httpStatus: $status,
                responsePayload: $body,
                retryable: false,
            );
        }

        $onsuccess = is_array($body['onsuccess'] ?? null) ? $body['onsuccess'] : [];

        return [
            'http_status' => $status,
            'body' => $body,
            'onsuccess' => $onsuccess,
        ];
    }
}
