<?php

declare(strict_types=1);

namespace App\Shipping;

use Carbon\CarbonInterface;

/**
 * Why a shipping driver could not quote (as opposed to legitimately having
 * no service for the route). Read by checkout to choose a neutral hint.
 */
final readonly class ShippingQuoteFailure
{
    /** The provider's daily / plan quota is used up until $retryAfter. */
    public const QUOTA = 'quota';

    /** Transport or provider error (timeout, 5xx, error envelope). */
    public const UNAVAILABLE = 'unavailable';

    /**
     * The store's own shipping setup is incomplete (a warehouse without the
     * pin point its provider needs): trying again changes nothing, staff
     * have to complete it (App\Shipping\WarehousePinPoints).
     */
    public const SETUP = 'setup';

    public function __construct(
        public string $driver,
        public string $reason,
        public string $message = '',
        public ?CarbonInterface $retryAfter = null,
    ) {}

    public function isQuota(): bool
    {
        return $this->reason === self::QUOTA;
    }

    public function isSetup(): bool
    {
        return $this->reason === self::SETUP;
    }
}
