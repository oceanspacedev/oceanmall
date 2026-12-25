<?php

declare(strict_types=1);

namespace App\Support;

use GuzzleHttp\Exception\ConnectException;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * A provider call ProviderGate refused: it never left this server. Shaped like
 * a connection that could not be opened (cURL 7, nothing written), so every
 * client treats it as one and ProviderRequestFailure::notSent() is true.
 */
final class ProviderBusy extends ConnectException
{
    /**
     * Buyers and staff may read it. It must not look like a used-up quota
     * ("limit", "too many", "429"), which the callers recognise by its text.
     */
    private const string MESSAGE = 'Layanan kurir atau pembayaran sedang lambat menjawab. Coba lagi sebentar lagi.';

    public function __construct(RequestInterface $request)
    {
        parent::__construct(self::MESSAGE, $request, null, ['errno' => 7, 'request_size' => 0]);
    }

    /**
     * Is this the refusal, or a provider error made of it? Told by the text:
     * the drivers' errors (Shopper's apiError()) keep nothing else of their cause.
     */
    public static function causedBy(Throwable $exception): bool
    {
        return str_contains($exception->getMessage(), self::MESSAGE);
    }
}
