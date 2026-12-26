<?php

declare(strict_types=1);

namespace App\Integrations\KiriminAja\Exceptions;

use App\Shipping\ProviderRequestFailure;
use RuntimeException;
use Throwable;

/**
 * A KiriminAja API call failed: transport error, HTTP error, or an answer
 * with `status: false`. The message is staff-facing (stored as the shipment's
 * fulfillment_error, shown in cpanel).
 */
final class KiriminAjaException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $response
     */
    public function __construct(string $message, public readonly array $response = [], public readonly int $httpStatus = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }

    public static function notConfigured(): self
    {
        return new self('KiriminAja is not configured: set KIRIMINAJA_API_KEY (and KIRIMINAJA_BASE_URL in production).');
    }

    /** Whether KiriminAja may have carried out the request although it did not say so. */
    public function isUnanswered(): bool
    {
        $transport = $this->getPrevious();

        return $transport !== null
            ? ! ProviderRequestFailure::notSent($transport)
            : $this->httpStatus >= 500 || ($this->httpStatus >= 200 && $this->httpStatus < 300 && ! array_key_exists('status', $this->response));
    }

    public function isRateLimited(): bool
    {
        return $this->httpStatus === 429;
    }
}
